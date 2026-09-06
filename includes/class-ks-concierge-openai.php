<?php
/**
 * AI provider relay (Embeddings + Chat Completions), usage accounting and the
 * cost-limit circuit breaker for Kashiwazaki SEO Concierge.
 *
 * Supports OpenAI, GLM (Z.AI), Ollama and any OpenAI-compatible custom endpoint,
 * selected independently for embeddings and chat. The class name is retained for
 * backward compatibility with the loader and hooks.
 *
 * @package Kashiwazaki_SEO_Concierge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ks_Concierge_OpenAI
 */
class Ks_Concierge_OpenAI {

	const API_BASE = 'https://api.openai.com/v1';

	/**
	 * Option holding the last failure per role (embed|chat).
	 */
	const ERROR_OPTION = 'ks_concierge_last_error';

	/**
	 * Approximate per-1K-token pricing in USD (input/output) for estimation.
	 *
	 * @var array<string,array{in:float,out:float}>
	 */
	protected static $pricing = array(
		'text-embedding-3-small' => array(
			'in'  => 0.00002,
			'out' => 0.0,
		),
		'text-embedding-3-large' => array(
			'in'  => 0.00013,
			'out' => 0.0,
		),
		'gpt-4o-mini'            => array(
			'in'  => 0.00015,
			'out' => 0.00060,
		),
		'gpt-4o'                 => array(
			'in'  => 0.0025,
			'out' => 0.0100,
		),
	);

	/**
	 * Approximate per-1K-token pricing for GLM (Z.AI) models (estimates; override
	 * via the ks_concierge_pricing filter for exact billing).
	 *
	 * @var array<string,array{in:float,out:float}>
	 */
	protected static $pricing_zai = array(
		'glm-4.6'     => array(
			'in'  => 0.0006,
			'out' => 0.0022,
		),
		'glm-4.5'     => array(
			'in'  => 0.0006,
			'out' => 0.0022,
		),
		'glm-4.5-air' => array(
			'in'  => 0.0002,
			'out' => 0.0011,
		),
		'embedding-3' => array(
			'in'  => 0.00005,
			'out' => 0.0,
		),
		'embedding-2' => array(
			'in'  => 0.00005,
			'out' => 0.0,
		),
	);

	/**
	 * Resolve per-1K-token pricing for a role's model, or null when the provider
	 * is paid but the price cannot be resolved (e.g. a custom endpoint with no
	 * price set) — the caller then applies the token backstop.
	 *
	 * @param string $role  embed|chat.
	 * @param string $model Model id.
	 * @return array{in:float,out:float,free?:bool}|null
	 */
	protected static function price_for( $role, $model ) {
		$provider = Ks_Concierge_Settings::get_provider( $role );

		// Local endpoints cost nothing; flat-rate subscriptions cost the same
		// whatever the volume, so neither accrues estimated USD. Charging them
		// the unknown-model rate below would build a fictional bill and trip the
		// USD cap on spend that never happened.
		if ( Ks_Concierge_Settings::is_local_free( $role ) || Ks_Concierge_Settings::is_flat_rate( $role ) ) {
			return array(
				'in'   => 0.0,
				'out'  => 0.0,
				'free' => true,
			);
		}

		if ( 'custom' === $provider ) {
			$in  = (float) Ks_Concierge_Settings::get( 'embed' === $role ? 'custom_embed_price_in' : 'custom_chat_price_in', 0 );
			// Embeddings have no output tokens, so only chat carries an out price.
			$out = ( 'embed' === $role ) ? 0.0 : (float) Ks_Concierge_Settings::get( 'custom_chat_price_out', 0 );
			if ( $in <= 0 && $out <= 0 ) {
				return null; // Unresolved: token backstop applies.
			}
			// Custom prices are entered per MILLION tokens; convert to per-1K.
			return array(
				'in'  => $in / 1000,
				'out' => $out / 1000,
			);
		}

		$table = ( 'zai' === $provider ) ? self::$pricing_zai : self::$pricing;
		if ( isset( $table[ $model ] ) ) {
			return $table[ $model ];
		}

		/**
		 * Filter per-1K-token pricing for a provider/model, returning
		 * array{in:float,out:float} to resolve, or null to leave unresolved.
		 *
		 * @param array|null $price    Resolved price or null.
		 * @param string     $provider Provider id.
		 * @param string     $model    Model id.
		 * @param string     $role     embed|chat.
		 */
		$filtered = apply_filters( 'ks_concierge_pricing', null, $provider, $model, $role );
		if ( is_array( $filtered ) && isset( $filtered['in'], $filtered['out'] ) ) {
			return array(
				'in'  => (float) $filtered['in'],
				'out' => (float) $filtered['out'],
			);
		}

		// Unknown model on a known paid provider: conservative non-zero estimate
		// so the USD breaker still engages.
		$is_embed = ( false !== strpos( $model, 'embedding' ) );
		return $is_embed
			? array(
				'in'  => 0.00013,
				'out' => 0.0,
			)
			: array(
				'in'  => 0.0025,
				'out' => 0.0100,
			);
	}

	/**
	 * Whether a usable API key (or no-key provider) is configured for a role.
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function has_key( $role = 'chat' ) {
		return Ks_Concierge_Settings::has_key( $role );
	}

	/**
	 * Why a role cannot answer right now, or null when it can.
	 *
	 * Callers that skip the request entirely (no key, cap reached) must go
	 * through this so the reason is recorded like any other failure. Returning
	 * the visitor-facing fallback without recording leaves the administrator
	 * with no signal at all — the screen keeps saying everything is fine while
	 * every answer is a canned notice.
	 *
	 * @param string $role embed|chat.
	 * @return WP_Error|null
	 */
	public static function availability_error( $role ) {
		if ( Ks_Concierge_Settings::custom_base_missing( $role ) ) {
			$error = new WP_Error( 'ks_concierge_bad_base', __( 'カスタム (OpenAI互換) の接続先URLが未設定のため、AI呼び出しを停止しています。', 'kashiwazaki-seo-concierge' ) );
		} elseif ( ! Ks_Concierge_Settings::has_key( $role ) ) {
			$error = new WP_Error( 'ks_concierge_no_key', __( 'AI API key is not configured.', 'kashiwazaki-seo-concierge' ) );
		} elseif ( self::is_breaker_open( $role ) ) {
			$error = new WP_Error( 'ks_concierge_cost_limit', __( 'AI spending limit reached; requests are blocked until the limit resets or is raised.', 'kashiwazaki-seo-concierge' ) );
		} else {
			return null;
		}
		self::record_error( $role, $error );
		return $error;
	}

	/**
	 * Record a failure produced outside request(), then hand it back unchanged
	 * so callers can `return self::fail( ... )`.
	 *
	 * request() only sees transport-level outcomes. A 2xx response that is then
	 * refused, empty or unparseable is just as much a failure for the visitor,
	 * and without this it would clear the previous error and record nothing.
	 *
	 * @param string   $role  embed|chat.
	 * @param WP_Error $error Failure.
	 * @return WP_Error
	 */
	protected static function fail( $role, $error ) {
		self::record_error( $role, $error );
		return $error;
	}

	/**
	 * Whether the cost circuit breaker is currently tripped for a role.
	 *
	 * Two gates: (1) the shared USD total cap (embed + chat) preserves the
	 * existing total-spend semantics; (2) a per-role token backstop engages only
	 * when the role's provider is paid but its price is unresolvable. Local/free
	 * providers (Ollama) never trip the breaker.
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function is_breaker_open( $role = 'chat' ) {
		$provider = Ks_Concierge_Settings::get_provider( $role );
		// Absolute call-count cap applies regardless of provider (a runaway loop
		// is bad even against a free local endpoint).
		if ( self::total_requests_tripped() ) {
			return true;
		}
		if ( Ks_Concierge_Settings::is_local_free( $role ) ) {
			return self::total_cost_tripped();
		}

		if ( self::total_cost_tripped() ) {
			return true;
		}

		// Token backstop: for paid providers whose price cannot be resolved, and
		// for flat-rate subscriptions, where the USD cap can never fire and the
		// token cap is therefore the only bound on a runaway loop.
		$model = (string) Ks_Concierge_Settings::get( 'embed' === $role ? 'embeddings_model' : 'chat_model', '' );
		if ( null === self::price_for( $role, $model ) || Ks_Concierge_Settings::is_flat_rate( $role ) ) {
			$t_daily   = (int) Ks_Concierge_Settings::get( 'token_limit_daily', 0 );
			$t_monthly = (int) Ks_Concierge_Settings::get( 'token_limit_monthly', 0 );
			if ( $t_daily > 0 && self::usage_tokens( $role, gmdate( 'Y-m-d' ) ) >= $t_daily ) {
				return true;
			}
			if ( $t_monthly > 0 && self::usage_tokens_month( $role, gmdate( 'Y-m' ) ) >= $t_monthly ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the shared USD total cap (daily or monthly) is exceeded.
	 *
	 * @return bool
	 */
	protected static function total_cost_tripped() {
		$daily   = (float) Ks_Concierge_Settings::get( 'cost_limit_daily', 0 );
		$monthly = (float) Ks_Concierge_Settings::get( 'cost_limit_monthly', 0 );
		if ( $daily <= 0 && $monthly <= 0 ) {
			return false;
		}
		if ( $daily > 0 && self::usage_cost( gmdate( 'Y-m-d' ) ) >= $daily ) {
			return true;
		}
		if ( $monthly > 0 && self::usage_cost_month( gmdate( 'Y-m' ) ) >= $monthly ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether the absolute API call-count cap (daily or monthly) is exceeded.
	 * A hard runaway backstop independent of price/tokens.
	 *
	 * @return bool
	 */
	protected static function total_requests_tripped() {
		$daily   = (int) Ks_Concierge_Settings::get( 'request_limit_daily', 0 );
		$monthly = (int) Ks_Concierge_Settings::get( 'request_limit_monthly', 0 );
		if ( $daily <= 0 && $monthly <= 0 ) {
			return false;
		}
		if ( $daily > 0 && self::usage_requests( gmdate( 'Y-m-d' ) ) >= $daily ) {
			return true;
		}
		if ( $monthly > 0 && self::usage_requests_month( gmdate( 'Y-m' ) ) >= $monthly ) {
			return true;
		}
		return false;
	}

	/**
	 * Create embeddings for one or more input strings (embed role/provider).
	 *
	 * @param string[] $inputs Input texts.
	 * @return array{vectors:array<int,float[]>}|WP_Error
	 */
	public static function embed( array $inputs ) {
		if ( empty( $inputs ) ) {
			return array( 'vectors' => array() );
		}
		$provider = Ks_Concierge_Settings::get_provider( 'embed' );
		$model    = (string) Ks_Concierge_Settings::get( 'embeddings_model', 'text-embedding-3-small' );
		$dims     = (int) Ks_Concierge_Settings::get( 'embeddings_dims', 1536 );
		$body     = array(
			'model' => $model,
			'input' => array_values( $inputs ),
		);
		// The OpenAI-only "dimensions" parameter (text-embedding-3-*); other
		// providers use fixed-dimension models and reject it. It is sent only when
		// the configured size differs from the model's native size: the default
		// install (3-small + 1536) keeps its original payload, which matters for
		// OpenAI-compatible relays that reject unknown body keys, while 3-large +
		// 1536 is pinned instead of silently returning 3072 values that would
		// disagree with every stored vector.
		if ( 'openai' === $provider && 0 === strpos( $model, 'text-embedding-3' ) && $dims > 0 ) {
			$native = ( false !== strpos( $model, '-3-large' ) ) ? 3072 : 1536;
			if ( $dims !== $native ) {
				$body['dimensions'] = $dims;
			}
		}
		$response = self::request( '/embeddings', $body, 'embed' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$vectors = array();
		if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			foreach ( $response['data'] as $item ) {
				if ( isset( $item['embedding'] ) && is_array( $item['embedding'] ) ) {
					$vectors[] = array_map( 'floatval', $item['embedding'] );
				}
			}
		}
		$prompt = isset( $response['usage']['prompt_tokens'] )
			? (int) $response['usage']['prompt_tokens']
			: ( isset( $response['usage']['total_tokens'] ) ? (int) $response['usage']['total_tokens'] : 0 );
		self::record_usage( 'embed', $model, $prompt, 0, true );
		if ( count( $vectors ) < count( $inputs ) ) {
			// A 2xx response that carries no usable vectors is still a failure for
			// the caller. Without this the transport-level success would clear the
			// previous error and nothing would be recorded, leaving search quietly
			// broken with a clean settings screen.
			return self::fail(
				'embed',
				new WP_Error(
					'ks_concierge_embed_empty',
					__( 'The embedding service returned no usable vectors.', 'kashiwazaki-seo-concierge' )
				)
			);
		}
		self::clear_error( 'embed' );
		return array( 'vectors' => $vectors );
	}

	/**
	 * Call Chat Completions for the chat role/provider, requesting JSON output
	 * according to chat_structured_mode (auto|json_schema|json_object|none).
	 *
	 * @param array  $messages Chat messages.
	 * @param array  $schema   JSON schema definition (without name wrapper).
	 * @param string $name     Schema name.
	 * @return array|WP_Error Decoded object or WP_Error.
	 */
	public static function chat_structured( array $messages, array $schema, $name = 'ks_concierge_answer' ) {
		$provider = Ks_Concierge_Settings::get_provider( 'chat' );
		$model    = (string) Ks_Concierge_Settings::get( 'chat_model', 'gpt-4o-mini' );
		$mode     = (string) Ks_Concierge_Settings::get( 'chat_structured_mode', 'auto' );
		if ( 'auto' === $mode ) {
			$mode = ( 'openai' === $provider ) ? 'json_schema' : 'json_object';
		}

		$body = array(
			'model'    => $model,
			'messages' => $messages,
		);
		if ( 'json_schema' === $mode ) {
			$body['response_format'] = array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => $name,
					'strict' => true,
					'schema' => $schema,
				),
			);
		} elseif ( 'json_object' === $mode ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}
		// 'none': no response_format; the prompt instructs JSON-only output and
		// the caller post-validates candidate URLs and forces a fallback when no
		// valid candidate is returned.

		$response = self::request( '/chat/completions', $body, 'chat' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$prompt     = isset( $response['usage']['prompt_tokens'] ) ? (int) $response['usage']['prompt_tokens'] : 0;
		$completion = isset( $response['usage']['completion_tokens'] ) ? (int) $response['usage']['completion_tokens'] : 0;
		self::record_usage( 'chat', $model, $prompt, $completion, true );

		if ( ! empty( $response['choices'][0]['message']['refusal'] ) ) {
			return self::fail( 'chat', new WP_Error( 'ks_concierge_refusal', __( 'The model declined to answer.', 'kashiwazaki-seo-concierge' ) ) );
		}
		$content = isset( $response['choices'][0]['message']['content'] ) ? $response['choices'][0]['message']['content'] : '';
		$parsed  = self::decode_json_lenient( (string) $content );
		if ( ! is_array( $parsed ) ) {
			return self::fail( 'chat', new WP_Error( 'ks_concierge_parse', __( 'Could not parse the AI response.', 'kashiwazaki-seo-concierge' ) ) );
		}
		self::clear_error( 'chat' );
		return $parsed;
	}

	/**
	 * Call Chat Completions for a plain-text reply, with no structured output.
	 *
	 * For prose-only replies (the small-talk concierge message) a JSON envelope
	 * buys nothing and costs reliability: providers that ignore response_format —
	 * Ollama and other OpenAI-compatible endpoints do — answer in prose anyway,
	 * which then fails JSON parsing and degrades to the canned fallback. Asking
	 * for prose directly works on every provider.
	 *
	 * @param array $messages Chat messages.
	 * @return string|WP_Error Reply text, or WP_Error.
	 */
	public static function chat_text( array $messages ) {
		$model    = (string) Ks_Concierge_Settings::get( 'chat_model', 'gpt-4o-mini' );
		$response = self::request(
			'/chat/completions',
			array(
				'model'    => $model,
				'messages' => $messages,
			),
			'chat'
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$prompt     = isset( $response['usage']['prompt_tokens'] ) ? (int) $response['usage']['prompt_tokens'] : 0;
		$completion = isset( $response['usage']['completion_tokens'] ) ? (int) $response['usage']['completion_tokens'] : 0;
		self::record_usage( 'chat', $model, $prompt, $completion, true );

		if ( ! empty( $response['choices'][0]['message']['refusal'] ) ) {
			return self::fail( 'chat', new WP_Error( 'ks_concierge_refusal', __( 'The model declined to answer.', 'kashiwazaki-seo-concierge' ) ) );
		}
		$content = isset( $response['choices'][0]['message']['content'] ) ? trim( (string) $response['choices'][0]['message']['content'] ) : '';
		if ( '' === $content ) {
			// Reasoning models can spend the whole response on internal reasoning
			// and return empty content; treat that as unavailable.
			return self::fail( 'chat', new WP_Error( 'ks_concierge_empty', __( 'The AI returned an empty response.', 'kashiwazaki-seo-concierge' ) ) );
		}
		self::clear_error( 'chat' );
		return $content;
	}

	/**
	 * Decode a JSON object that may be wrapped in prose or a code fence (common
	 * with non-strict providers). Returns null when no object can be decoded.
	 *
	 * @param string $content Raw model content.
	 * @return array|null
	 */
	protected static function decode_json_lenient( $content ) {
		$content = trim( $content );
		$direct  = json_decode( $content, true );
		if ( is_array( $direct ) ) {
			return $direct;
		}
		$start = strpos( $content, '{' );
		$end   = strrpos( $content, '}' );
		if ( false !== $start && false !== $end && $end > $start ) {
			$slice  = substr( $content, $start, $end - $start + 1 );
			$parsed = json_decode( $slice, true );
			if ( is_array( $parsed ) ) {
				return $parsed;
			}
		}
		return null;
	}

	/**
	 * Fetch the provider's model catalogue for a role (GET {base}/models).
	 *
	 * The settings screen passes the provider / base URL / key currently on the
	 * form so the picker can list models for a provider that is not saved yet.
	 * Key and base are bound together: the form's base URL is honoured only when
	 * the form also supplies the key that goes with it. A key already stored for
	 * a provider is sent only to that provider's saved or default base — never to
	 * a base typed into the form — so this endpoint cannot be used to carry a
	 * stored key off to an arbitrary host. Remote hosts are fetched through
	 * wp_safe_remote_get() (private and reserved addresses refused, no redirects).
	 * Two endpoints bypass that check: a loopback host (a local Ollama), and the
	 * base already saved for this role, which is what send() posts to unvalidated
	 * for real traffic — refusing it here would protect nothing.
	 *
	 * Results are cached per role / provider / base / key fingerprint for one
	 * hour; $refresh bypasses the cache. An empty list is never cached, so the
	 * next click simply asks the vendor again.
	 *
	 * This GET /models probe is not routed through send(), so it is neither
	 * counted by nor blocked by the cost breaker. OpenAI, Z.AI and Ollama Cloud
	 * do not bill it; a custom endpoint is whatever the administrator points at,
	 * but the probe is one explicit click, cached for an hour, admin-only.
	 *
	 * @param string $role     embed|chat.
	 * @param bool   $refresh  Ignore the cached list.
	 * @param array  $override Optional form values: provider, api_base, api_key.
	 * @return array{models:string[],provider:string,base:string,cached:bool,fetched_at:int,notice:string}|WP_Error
	 */
	public static function list_models( $role, $refresh = false, array $override = array() ) {
		$role  = ( 'embed' === $role ) ? 'embed' : 'chat';
		$saved = Ks_Concierge_Settings::get_provider( $role );

		$provider = $saved;
		if ( isset( $override['provider'] ) && '' !== (string) $override['provider'] ) {
			if ( ! in_array( $override['provider'], Ks_Concierge_Settings::PROVIDERS, true ) ) {
				return new WP_Error( 'ks_concierge_bad_provider', __( 'サービスの指定が正しくありません。', 'kashiwazaki-seo-concierge' ) );
			}
			$provider = $override['provider'];
		}

		$typed_key  = isset( $override['api_key'] ) ? trim( (string) $override['api_key'] ) : '';
		$typed_base = isset( $override['api_base'] ) ? untrailingslashit( trim( (string) $override['api_base'] ) ) : '';
		$saved_base = ( $provider === $saved ) ? Ks_Concierge_Settings::get_api_base( $role ) : '';
		$notice     = '';

		// The form's base URL is used only together with a key typed on the same
		// form; otherwise the provider's stored or default base applies, and the
		// response says so rather than silently probing a different endpoint.
		$base = ( '' !== $typed_key ) ? $typed_base : '';
		if ( '' === $base ) {
			$base = ( $provider === $saved )
				? $saved_base
				: untrailingslashit( Ks_Concierge_Settings::provider_default_base( $provider, $role ) );
			if ( '' !== $typed_base && $typed_base !== $base ) {
				$notice = __( '入力した接続先URLを試すにはAPIキーも入力してください。今回は保存済み（または既定）の接続先に問い合わせました。', 'kashiwazaki-seo-concierge' );
			}
		}

		// A custom endpoint has no vendor of its own: its stored key belongs to its
		// stored base, and its "default" base is another vendor's host. So the
		// picker only talks to a custom endpoint whose URL is actually known — the
		// one saved for this role, or one typed together with its key.
		if ( 'custom' === $provider ) {
			$stored_custom_base = trim( (string) Ks_Concierge_Settings::get( ( 'embed' === $role ) ? 'embed_api_base' : 'chat_api_base', '' ) );
			$custom_known       = ( '' !== $typed_key && '' !== $typed_base ) || ( $provider === $saved && '' !== $stored_custom_base );
			if ( ! $custom_known ) {
				return new WP_Error( 'ks_concierge_bad_base', __( 'カスタム（OpenAI互換）は「接続先URL」と「APIキー」を入力してから「モデル一覧を取得」を押してください。', 'kashiwazaki-seo-concierge' ) );
			}
		}

		$scheme = strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === (string) wp_parse_url( $base, PHP_URL_HOST ) ) {
			return new WP_Error( 'ks_concierge_bad_base', __( '接続先URLの形式が正しくありません。http:// または https:// で始まるURLを指定してください。', 'kashiwazaki-seo-concierge' ) );
		}
		$is_local = Ks_Concierge_Settings::base_host_is_local( $base );
		// The base already saved for this role is what send() posts to for real
		// traffic, unvalidated; refusing it here would protect nothing and only
		// block the picker on hosts or ports WordPress' safe fetch does not allow.
		$is_saved_base = ( $provider === $saved && $base === $saved_base );
		$use_safe      = ! $is_local && ! $is_saved_base;
		if ( $use_safe && ! wp_http_validate_url( $base ) ) {
			return new WP_Error( 'ks_concierge_bad_base', __( 'この接続先URLには送信できません（内部ネットワーク・無効なホスト、または 80 / 443 / 8080 以外のポートは拒否されます）。', 'kashiwazaki-seo-concierge' ) );
		}

		if ( '' !== $typed_key ) {
			$key = $typed_key;
		} elseif ( $provider === $saved ) {
			$key = Ks_Concierge_Settings::get_api_key_for( $role, $provider );
		} else {
			// A provider other than the saved one: the request goes to that
			// provider's own host, so only the key stored for that very provider
			// may travel with it. The role-wide wp-config constant is skipped — it
			// was set up for the saved provider and must not reach another vendor.
			$key = Ks_Concierge_Settings::get_stored_provider_key( $role, $provider );
		}
		if ( '' === $key && ! $is_local ) {
			return new WP_Error( 'ks_concierge_no_key', __( 'このサービスのAPIキーがまだありません。「APIキー」欄に入力してから「モデル一覧を取得」を押してください（保存は不要です）。', 'kashiwazaki-seo-concierge' ) );
		}

		// Cache per credential as well: a salted fingerprint of the key (never the
		// key itself) keeps lists fetched with different accounts apart.
		$fingerprint = ( '' === $key ) ? 'nokey' : substr( hash_hmac( 'sha256', $key, wp_salt( 'auth' ) ), 0, 12 );
		$cache_key   = 'ks_concierge_models_' . $role . '_' . substr( sha1( $provider . '|' . $base ), 0, 12 ) . '_' . $fingerprint;
		if ( ! $refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['models'] ) && is_array( $cached['models'] ) ) {
				$cached['cached'] = true;
				$cached['notice'] = $notice;
				return $cached;
			}
		}

		$headers = array( 'Accept' => 'application/json' );
		if ( '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$default_timeout = ( 'embed' === $role ) ? 30 : 60; // Same defaults as send().
		$args            = array(
			'timeout'     => (int) apply_filters( 'ks_concierge_ai_timeout', $default_timeout, $role ),
			'headers'     => $headers,
			'redirection' => 0,
		);
		$result = $use_safe
			? wp_safe_remote_get( $base . '/models', $args )
			: wp_remote_get( $base . '/models', $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		$data = json_decode( wp_remote_retrieve_body( $result ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'ks_concierge_http_' . $code, self::error_message( $result ) );
		}
		$ids = array();
		foreach ( (array) ( isset( $data['data'] ) ? $data['data'] : array() ) as $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) && is_string( $item['id'] ) && '' !== $item['id'] ) {
				$ids[] = $item['id'];
			}
		}
		$ids = self::filter_model_ids( array_values( array_unique( $ids ) ), $provider, $role );
		rsort( $ids, SORT_NATURAL | SORT_FLAG_CASE );
		$out = array(
			'models'     => array_values( $ids ),
			'provider'   => $provider,
			'base'       => $base,
			'cached'     => false,
			'fetched_at' => time(),
		);
		if ( ! empty( $out['models'] ) ) {
			set_transient( $cache_key, $out, HOUR_IN_SECONDS );
		}
		$out['notice'] = $notice; // Depends on the form values, so never cached.
		return $out;
	}

	/**
	 * Keep only the model ids a role can use from a provider's full catalogue.
	 *
	 * Only OpenAI's list is narrowed: it mixes chat, embedding, audio, image,
	 * moderation and dated snapshot ids, so the chat picker keeps current chat
	 * models and the embed picker keeps embedding models. Every other provider
	 * (Ollama Cloud, Z.AI, a custom endpoint) passes through untouched — their
	 * embedding models (bge-m3, multilingual-e5, …) do not carry "embed" in the
	 * id, and their chat lists are already chat-only.
	 *
	 * @param string[] $ids      Model ids.
	 * @param string   $provider Provider id.
	 * @param string   $role     embed|chat.
	 * @return string[]
	 */
	public static function filter_model_ids( array $ids, $provider, $role ) {
		if ( 'openai' === $provider ) {
			if ( 'embed' === $role ) {
				$ids = array_filter( $ids, function ( $id ) {
					return false !== stripos( $id, 'embed' );
				} );
			} else {
				$ids = array_filter( $ids, function ( $id ) {
					if ( ! preg_match( '/^(gpt-|chatgpt-|o[1-9])/', $id ) ) {
						return false;
					}
					// Non-chat families that do start with gpt-/chatgpt-/oN (legacy
					// completion models such as davinci/babbage/code-* never pass the
					// prefix gate above, so they are not listed here).
					if ( preg_match( '/embedding|tts|whisper|audio|realtime|transcribe|moderation|image|search|instruct|deep-research|computer-use/', $id ) ) {
						return false;
					}
					// Dated snapshots (…-2025-03-11, …-0613) duplicate their alias.
					if ( preg_match( '/-\d{4}-\d{2}-\d{2}$/', $id ) || preg_match( '/-(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])$/', $id ) ) {
						return false;
					}
					return true;
				} );
			}
		}
		/**
		 * Filter the model ids offered in the settings picker.
		 *
		 * @param string[] $ids      Filtered ids.
		 * @param string   $provider Provider id.
		 * @param string   $role     embed|chat.
		 */
		return array_values( (array) apply_filters( 'ks_concierge_model_ids', array_values( $ids ), $provider, $role ) );
	}

	/**
	 * Perform an authenticated POST request to the role's provider endpoint.
	 *
	 * @param string $endpoint Path beginning with a slash.
	 * @param array  $body     Request payload.
	 * @param string $role     embed|chat.
	 * @return array|WP_Error Decoded JSON array on success.
	 */
	protected static function request( $endpoint, array $body, $role ) {
		$result = self::send( $endpoint, $body, $role );
		if ( is_wp_error( $result ) ) {
			self::record_error( $role, $result );
		}
		// Deliberately does NOT clear on a 2xx: the response can still turn out to
		// be a refusal, an empty body or unparseable, and clearing here would wipe
		// the previous record a moment before fail() writes it again — defeating
		// the de-duplication and writing to the database on every request during a
		// sustained outage. Callers clear once they have a usable result.
		return $result;
	}

	/**
	 * Remember why a role's last AI call failed. Without this the only symptom of
	 * a bad key, a wrong endpoint or a tripped cap is the visitor-facing "no page
	 * found" fallback, with nothing shown to the administrator.
	 *
	 * @param string   $role  embed|chat.
	 * @param WP_Error $error Failure.
	 * @return void
	 */
	protected static function record_error( $role, $error ) {
		$all = get_option( self::ERROR_OPTION, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$entry = array(
			'code'     => (string) $error->get_error_code(),
			// Provider messages can be long; keep enough to identify the cause.
			'message'  => mb_substr( (string) $error->get_error_message(), 0, 300 ),
			'provider' => Ks_Concierge_Settings::get_provider( $role ),
			'model'    => (string) Ks_Concierge_Settings::get( ( 'embed' === $role ) ? 'embeddings_model' : 'chat_model', '' ),
			'time'     => time(),
		);
		// While a cap stays tripped this runs on every request, and only the
		// timestamp differs — which would be a database write per request for as
		// long as the outage lasts. Refresh the timestamp at most once a minute
		// when nothing else about the failure changed.
		$previous = isset( $all[ $role ] ) && is_array( $all[ $role ] ) ? $all[ $role ] : null;
		if ( null !== $previous ) {
			$same = true;
			foreach ( array( 'code', 'message', 'provider', 'model' ) as $field ) {
				if ( ( isset( $previous[ $field ] ) ? $previous[ $field ] : null ) !== $entry[ $field ] ) {
					$same = false;
					break;
				}
			}
			if ( $same && ( $entry['time'] - (int) ( isset( $previous['time'] ) ? $previous['time'] : 0 ) ) < MINUTE_IN_SECONDS ) {
				return;
			}
		}
		$all[ $role ] = $entry;
		update_option( self::ERROR_OPTION, $all, false );
	}

	/**
	 * Drop a role's recorded failure after a successful call.
	 *
	 * @param string $role embed|chat.
	 * @return void
	 */
	protected static function clear_error( $role ) {
		$all = get_option( self::ERROR_OPTION, array() );
		if ( ! is_array( $all ) || ! isset( $all[ $role ] ) ) {
			return;
		}
		unset( $all[ $role ] );
		update_option( self::ERROR_OPTION, $all, false );
	}

	/**
	 * The role's last recorded failure, or null when the last call succeeded.
	 *
	 * @param string $role embed|chat.
	 * @return array{code:string,message:string,provider:string,model:string,time:int}|null
	 */
	public static function last_error( $role ) {
		$all = get_option( self::ERROR_OPTION, array() );
		return ( is_array( $all ) && isset( $all[ $role ] ) && is_array( $all[ $role ] ) ) ? $all[ $role ] : null;
	}

	/**
	 * Perform the request itself; see request() for the documented behaviour.
	 *
	 * @param string $endpoint Path beginning with a slash.
	 * @param array  $body     Request payload.
	 * @param string $role     embed|chat.
	 * @return array|WP_Error Decoded JSON array on success.
	 */
	protected static function send( $endpoint, array $body, $role ) {
		// Hard cost guard at the HTTP chokepoint for every billed call: no matter
		// which caller (or buggy/looping code path) reaches here, a tripped
		// daily/monthly cap or token backstop blocks the paid request before it
		// is sent. The one request that does not pass through here is the
		// unmetered GET /models probe in list_models(), which is admin-only and
		// deliberately unaffected by a tripped spend cap.
		if ( self::is_breaker_open( $role ) ) {
			return new WP_Error( 'ks_concierge_cost_limit', __( 'AI spending limit reached; request blocked.', 'kashiwazaki-seo-concierge' ) );
		}

		$provider = Ks_Concierge_Settings::get_provider( $role );
		$base     = Ks_Concierge_Settings::get_api_base( $role );
		$key      = Ks_Concierge_Settings::get_api_key( $role );
		// A custom endpoint whose URL was never saved resolves to '' on purpose:
		// refusing here keeps its key from travelling to another vendor's host.
		if ( '' === $base ) {
			return new WP_Error( 'ks_concierge_bad_base', __( '接続先URLが未設定または無効なため、AI呼び出しを停止しています。AI・モデル で接続先URLを確認してください。', 'kashiwazaki-seo-concierge' ) );
		}
		if ( '' === $key && ! Ks_Concierge_Settings::is_local_free( $role ) ) {
			return new WP_Error( 'ks_concierge_no_key', __( 'AI API key is not configured.', 'kashiwazaki-seo-concierge' ) );
		}

		$default_timeout = ( 'embed' === $role ) ? 30 : 60;
		/**
		 * Filter the AI request timeout (seconds). Local models may need longer
		 * on first load.
		 *
		 * @param int    $timeout Default timeout.
		 * @param string $role    embed|chat.
		 */
		$timeout = (int) apply_filters( 'ks_concierge_ai_timeout', $default_timeout, $role );

		$headers = array( 'Content-Type' => 'application/json' );
		if ( '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$args = array(
			'timeout' => $timeout,
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
		);

		$attempts = 0;
		$result   = null;
		while ( $attempts < 2 ) {
			$attempts++;
			// Count every actual call attempt against the call-count cap, before
			// the send, so failed responses (4xx/5xx) and retries also count and
			// cannot bypass the cap in a failure loop.
			self::record_request();
			$result = wp_remote_post( $base . $endpoint, $args );
			if ( ! is_wp_error( $result ) ) {
				$code = (int) wp_remote_retrieve_response_code( $result );
				if ( $code >= 200 && $code < 300 ) {
					break;
				}
				if ( $code >= 400 && $code < 500 && 429 !== $code ) {
					return new WP_Error( 'ks_concierge_http_' . $code, self::error_message( $result ) );
				}
			}
			if ( $attempts < 2 ) {
				// Honour Retry-After on a rate-limited response: retrying after a
				// fixed 0.4s during a throttle window just burns the second attempt
				// and hands the visitor the fallback. Capped so a long server-side
				// backoff cannot hold the request open past its timeout.
				$wait_us = 400000;
				if ( ! is_wp_error( $result ) && 429 === (int) wp_remote_retrieve_response_code( $result ) ) {
					$retry_after = (int) wp_remote_retrieve_header( $result, 'retry-after' );
					if ( $retry_after > 0 ) {
						$wait_us = min( $retry_after, 5 ) * 1000000;
					}
				}
				usleep( $wait_us );
			}
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		$data = json_decode( wp_remote_retrieve_body( $result ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'ks_concierge_http_' . $code, self::error_message( $result ) );
		}
		return $data;
	}

	/**
	 * Extract a human-readable error message from a response.
	 *
	 * @param array|WP_Error $result HTTP result.
	 * @return string
	 */
	protected static function error_message( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		$data = json_decode( wp_remote_retrieve_body( $result ), true );
		if ( isset( $data['error']['message'] ) ) {
			return (string) $data['error']['message'];
		}
		return __( 'AI API request failed.', 'kashiwazaki-seo-concierge' );
	}

	/**
	 * Record token usage and write-time estimated cost for the current UTC day.
	 *
	 * Cost is computed in nano-dollars (1e-9 USD) integers at the price in effect
	 * now, so it is exact for tiny requests and correct across mid-period price
	 * or provider changes.
	 *
	 * @param string $role              embed|chat.
	 * @param string $model             Model id (empty when unknown/error).
	 * @param int    $prompt_tokens     Input (prompt) tokens.
	 * @param int    $completion_tokens Output (completion) tokens.
	 * @param bool   $has_usage         Whether token counts were received.
	 * @return void
	 */
	/**
	 * Increment the call-count for today by one. Called for every actual API
	 * call attempt (including failed responses and retries) so the call-count
	 * cap cannot be bypassed by a loop of failing requests.
	 *
	 * @return void
	 */
	protected static function record_request() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_usage';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (day, requests) VALUES (%s, 1) ON DUPLICATE KEY UPDATE requests = requests + 1",
				gmdate( 'Y-m-d' )
			)
		);
	}

	protected static function record_usage( $role, $model, $prompt_tokens, $completion_tokens, $has_usage ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_usage';
		$day   = gmdate( 'Y-m-d' );

		// A local endpoint accrues neither money nor a usable token count. A
		// flat-rate subscription accrues no money either, but its tokens still
		// count: the token cap is what bounds a runaway loop there, since the
		// USD cap can never fire.
		$local_free = Ks_Concierge_Settings::is_local_free( $role );
		$no_cost    = $local_free || Ks_Concierge_Settings::is_flat_rate( $role );

		$cost_nano = 0;
		if ( $has_usage && '' !== $model && ! $no_cost ) {
			$price = self::price_for( $role, $model );
			if ( is_array( $price ) && empty( $price['free'] ) ) {
				$usd       = ( ( $prompt_tokens / 1000 ) * $price['in'] ) + ( ( $completion_tokens / 1000 ) * $price['out'] );
				$cost_nano = (int) round( $usd * 1000000000 );
			}
		}
		$count_tokens = ( $has_usage && ! $local_free );
		$total        = (int) $prompt_tokens + (int) $completion_tokens;
		$embed_tokens = ( 'embed' === $role && $count_tokens ) ? $total : 0;
		$chat_tokens  = ( 'chat' === $role && $count_tokens ) ? $total : 0;
		$embed_nano   = ( 'embed' === $role ) ? $cost_nano : 0;
		$chat_nano    = ( 'chat' === $role ) ? $cost_nano : 0;
		$est_cost     = $cost_nano / 1000000000;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (day, embed_tokens, chat_tokens, requests, est_cost_usd, cost_embed_nano, cost_chat_nano)
				 VALUES (%s, %d, %d, 0, %f, %d, %d)
				 ON DUPLICATE KEY UPDATE
				 embed_tokens = embed_tokens + VALUES(embed_tokens),
				 chat_tokens = chat_tokens + VALUES(chat_tokens),
				 est_cost_usd = est_cost_usd + VALUES(est_cost_usd),
				 cost_embed_nano = cost_embed_nano + VALUES(cost_embed_nano),
				 cost_chat_nano = cost_chat_nano + VALUES(cost_chat_nano)",
				$day,
				(int) $embed_tokens,
				(int) $chat_tokens,
				$est_cost,
				(int) $embed_nano,
				(int) $chat_nano
			)
		);
		// phpcs:enable
	}

	/**
	 * Total estimated cost (USD) for a single UTC day, from nano-dollar columns.
	 *
	 * @param string $day Y-m-d.
	 * @return float
	 */
	public static function usage_cost( $day ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_usage';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT (cost_embed_nano + cost_chat_nano) FROM {$table} WHERE day = %s", $day ) );
		return (float) $val / 1000000000;
	}

	/**
	 * Total estimated cost (USD) for a UTC month, from nano-dollar columns.
	 *
	 * @param string $month Y-m.
	 * @return float
	 */
	public static function usage_cost_month( $month ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_usage';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(cost_embed_nano + cost_chat_nano) FROM {$table} WHERE day LIKE %s", $wpdb->esc_like( $month ) . '%' ) );
		return (float) $val / 1000000000;
	}

	/**
	 * Total number of paid API calls (embeddings + chat) for a single UTC day.
	 *
	 * @param string $day Y-m-d.
	 * @return int
	 */
	public static function usage_requests( $day ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_usage';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT requests FROM {$table} WHERE day = %s", $day ) );
		return (int) $val;
	}

	/**
	 * Total number of paid API calls (embeddings + chat) for a UTC month.
	 *
	 * @param string $month Y-m.
	 * @return int
	 */
	public static function usage_requests_month( $month ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_usage';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(requests) FROM {$table} WHERE day LIKE %s", $wpdb->esc_like( $month ) . '%' ) );
		return (int) $val;
	}

	/**
	 * Role token total for a single UTC day.
	 *
	 * @param string $role embed|chat.
	 * @param string $day  Y-m-d.
	 * @return int
	 */
	public static function usage_tokens( $role, $day ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'ks_concierge_usage';
		$column = ( 'embed' === $role ) ? 'embed_tokens' : 'chat_tokens';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE day = %s", $day ) );
		return (int) $val;
	}

	/**
	 * Role token total for a UTC month.
	 *
	 * @param string $role  embed|chat.
	 * @param string $month Y-m.
	 * @return int
	 */
	public static function usage_tokens_month( $role, $month ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'ks_concierge_usage';
		$column = ( 'embed' === $role ) ? 'embed_tokens' : 'chat_tokens';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT SUM({$column}) FROM {$table} WHERE day LIKE %s", $wpdb->esc_like( $month ) . '%' ) );
		return (int) $val;
	}
}
