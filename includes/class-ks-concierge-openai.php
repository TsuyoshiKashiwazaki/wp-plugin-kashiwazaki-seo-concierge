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
	 * The spend reservation held for the request currently in flight.
	 *
	 * `nano` accumulates across retries: each attempt reserves its own worst case,
	 * so a call that is retried holds two reservations and both have to come back.
	 * The period keys are those the reservation was taken in, so a request that
	 * straddles a UTC boundary settles against the counters it actually charged.
	 *
	 * @var array{day:string,month:string,nano:int}|null
	 */
	protected static $pending_cost = null;

	/**
	 * Counter-key prefixes for the call-count reservations.
	 */
	const COUNTER_DAY   = 'req:day:';
	const COUNTER_MONTH = 'req:month:';

	/**
	 * Counter-key prefixes for the spend reservations, in nano-dollars.
	 *
	 * Separate from the usage table: that table records what a call actually cost
	 * once the response came back, which is too late to decide whether to send.
	 */
	const COST_DAY   = 'cost:day:';
	const COST_MONTH = 'cost:month:';

	/**
	 * Counter-key prefix for the hourly share of the daily allowance.
	 */
	const COUNTER_HOUR = 'req:hour:';

	/**
	 * How many hours the daily allowance is spread over.
	 *
	 * The endpoint answers anonymous visitors, so a scripted caller can reach it —
	 * Origin is a CSRF control, not authentication, and no header proves a human.
	 * What can be bounded is the damage: without this, such a caller drains the
	 * whole day's allowance in minutes and the widget then refuses every real
	 * visitor until midnight UTC. Spreading the allowance means the worst case is
	 * a degraded hour rather than a dead day, and the site recovers on its own.
	 */
	const HOURLY_DIVISOR = 6;

	/**
	 * Approximate per-1K-token pricing in USD (input/output) for estimation.
	 *
	 * Standard short-context rates from https://developers.openai.com/api/docs/pricing
	 * (2027-01-01). A model missing here is charged at the unknown-model rate in
	 * price_for(), which is off in either direction: about 90 times too high for
	 * gpt-6-luna, so the spend cap closes the widget on a few cents of real use,
	 * and too low for the "pro" models.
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
		'gpt-6.3-astra'          => array(
			'in'  => 0.008,
			'out' => 0.04,
		),
		'gpt-6.2-astra'          => array(
			'in'  => 0.008,
			'out' => 0.04,
		),
		'gpt-6.2-sol'            => array(
			'in'  => 0.002,
			'out' => 0.01,
		),
		'gpt-6.1-sol'            => array(
			'in'  => 0.002,
			'out' => 0.01,
		),
		'gpt-6.1-terra'          => array(
			'in'  => 0.001,
			'out' => 0.005,
		),
		'gpt-6-astra'            => array(
			'in'  => 0.01,
			'out' => 0.05,
		),
		'gpt-6-sol'              => array(
			'in'  => 0.002,
			'out' => 0.01,
		),
		'gpt-6-luna'             => array(
			'in'  => 0.0001,
			'out' => 0.0005,
		),
		'gpt-5.6-sol'            => array(
			'in'  => 0.005,
			'out' => 0.03,
		),
		'gpt-5.6-terra'          => array(
			'in'  => 0.002,
			'out' => 0.012,
		),
		'gpt-5.6-luna'           => array(
			'in'  => 0.0002,
			'out' => 0.0012,
		),
		'gpt-5.5'                => array(
			'in'  => 0.005,
			'out' => 0.03,
		),
		'gpt-5.5-pro'            => array(
			'in'  => 0.03,
			'out' => 0.18,
		),
		'gpt-5.4'                => array(
			'in'  => 0.0025,
			'out' => 0.015,
		),
		'gpt-5.4-pro'            => array(
			'in'  => 0.03,
			'out' => 0.18,
		),
		'gpt-5.4-mini'           => array(
			'in'  => 0.00075,
			'out' => 0.0045,
		),
		'gpt-5.4-nano'           => array(
			'in'  => 0.0002,
			'out' => 0.00125,
		),
		'gpt-5.2'                => array(
			'in'  => 0.00175,
			'out' => 0.014,
		),
		'gpt-5.2-pro'            => array(
			'in'  => 0.021,
			'out' => 0.168,
		),
		'gpt-5.1'                => array(
			'in'  => 0.00125,
			'out' => 0.01,
		),
		'gpt-4.1'                => array(
			'in'  => 0.002,
			'out' => 0.008,
		),
		'gpt-4.1-mini'           => array(
			'in'  => 0.0004,
			'out' => 0.0016,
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

		// Unknown model on a known paid provider. The figures below were the most
		// expensive entries in the table above, which makes them the price of the
		// dearest model known at the time — not a ceiling. A model released since
		// then can cost more, and then the estimate is under the real price and
		// the USD cap is passed with real money. Padded so an unknown model is
		// assumed dearer than anything currently listed.
		$is_embed = ( false !== strpos( $model, 'embedding' ) );
		return $is_embed
			? array(
				'in'  => 0.00052,
				'out' => 0.0,
			)
			: array(
				'in'  => 0.0100,
				'out' => 0.0400,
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
		// Read the reservation counters, not the usage table: reservations exist
		// before the send (and include calls still in flight), which is what a
		// pre-send check has to account for. The usage table is the record of what
		// completed, and is written too late to gate anything.
		if ( $daily > 0 && self::reserved_cost( self::COST_DAY . gmdate( 'Y-m-d' ) ) >= $daily ) {
			return true;
		}
		if ( $monthly > 0 && self::reserved_cost( self::COST_MONTH . gmdate( 'Y-m' ) ) >= $monthly ) {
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
		// Validate the ELEMENTS, not just the array. Every provider rejects an
		// empty string ("input cannot be an empty string"), and the caller is
		// billed for the attempt before the refusal is known, so a single
		// unusable page would otherwise burn one request per reindex run for as
		// long as it stays listed. Invalid UTF-8 is stripped here too: wp_json_encode()
		// below would drop those bytes anyway, which can turn a non-empty string
		// into an empty one after the caller has already checked it.
		$count_in = count( $inputs );
		$inputs   = array_values(
			array_filter(
				array_map(
					static function ( $text ) {
						return trim( (string) wp_check_invalid_utf8( (string) $text, true ) );
					},
					$inputs
				),
				static function ( $text ) {
					return '' !== $text;
				}
			)
		);
		if ( count( $inputs ) !== $count_in ) {
			// Refuse the whole call rather than silently embedding a shorter list:
			// callers map vectors back to their inputs positionally, so dropping an
			// element would attach one page's vector to a different page.
			//
			// Deliberately NOT recorded as a provider failure. Nothing was sent, so
			// the service is not at fault, and this branch is reachable from the
			// public /ask endpoint: recording here would let any visitor raise the
			// admin error notice at will and overwrite a real failure (an expired
			// key, say) with a message that points nowhere. The reindex caller
			// records its own page-scoped notice instead.
			return new WP_Error(
				'ks_concierge_embed_input_empty',
				__( '埋め込みに送る文章が空でした。', 'kashiwazaki-seo-concierge' )
			);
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
		$has_usage = isset( $response['usage']['prompt_tokens'] ) || isset( $response['usage']['total_tokens'] );
		$prompt    = isset( $response['usage']['prompt_tokens'] )
			? (int) $response['usage']['prompt_tokens']
			: ( isset( $response['usage']['total_tokens'] ) ? (int) $response['usage']['total_tokens'] : 0 );
		self::record_usage( 'embed', $model, $prompt, 0, $has_usage );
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
	 * Add the output-token ceiling to a chat request body.
	 *
	 * Shared by every chat path. The cap was originally added to the structured
	 * call only, which left the plain-text path — the one the public endpoint uses
	 * for low-match and conversational replies — sending unbounded requests, so
	 * the protection could be walked around by asking a question that took that
	 * branch.
	 *
	 * Without a ceiling a single reply can run to whatever the model will produce,
	 * which is billed by the token and makes the spend cap unpredictable. The
	 * widget shows a short answer plus a candidate list, so the default sits well
	 * above what a correct response needs; a site that wants longer answers can
	 * raise it.
	 *
	 * The parameter name differs by service and cannot be sent as both. OpenAI's
	 * current models reject max_tokens outright ("'max_tokens' is not supported
	 * with this model. Use 'max_completion_tokens' instead"), while
	 * OpenAI-compatible endpoints — Ollama among them — still only understand
	 * max_tokens, and this plugin already avoids sending keys such an endpoint
	 * would refuse (see the dimensions parameter in embed()).
	 *
	 * @param array  $body     Request body.
	 * @param string $model    Model id.
	 * @param string $provider Provider id.
	 * @return array
	 */
	protected static function with_output_cap( array $body, $model, $provider ) {
		$max_out = (int) apply_filters( 'ks_concierge_chat_max_output_tokens', 1500, $model, $provider );
		if ( $max_out <= 0 ) {
			return $body;
		}
		if ( 'openai' === $provider ) {
			$body['max_completion_tokens'] = $max_out;
		} else {
			$body['max_tokens'] = $max_out;
		}
		return $body;
	}

	/**
	 * Add the reasoning-effort setting to a chat request body, where one is needed.
	 *
	 * gpt-6-luna reasons at "medium" unless told otherwise, and reasoning tokens
	 * are billed as output and count against max_completion_tokens. Under the
	 * ceiling above, a reply can therefore spend the whole allowance thinking and
	 * come back empty, which the visitor sees as "no page found". Picking a page
	 * from a short list does not need it, so the model is asked to answer directly,
	 * as the non-reasoning model it replaces did.
	 *
	 * Sent only for the model documented to accept "none": others reject that
	 * value (gpt-6.2-sol) or the whole parameter (gpt-4.x, compatible endpoints).
	 *
	 * @param array  $body     Request body.
	 * @param string $model    Model id.
	 * @param string $provider Provider id.
	 * @return array
	 */
	protected static function with_reasoning_effort( array $body, $model, $provider ) {
		$effort = ( 'openai' === $provider && 'gpt-6-luna' === $model ) ? 'none' : '';
		/**
		 * Filter the reasoning_effort sent with a chat request; '' sends none.
		 *
		 * @param string $effort   none|low|medium|high|… or ''.
		 * @param string $model    Model id.
		 * @param string $provider Provider id.
		 */
		$effort = (string) apply_filters( 'ks_concierge_chat_reasoning_effort', $effort, $model, $provider );
		if ( '' !== $effort ) {
			$body['reasoning_effort'] = $effort;
		}
		return $body;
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
		$model    = (string) Ks_Concierge_Settings::get( 'chat_model', Ks_Concierge_Settings::DEFAULT_CHAT_MODEL );
		$mode     = (string) Ks_Concierge_Settings::get( 'chat_structured_mode', 'auto' );
		if ( 'auto' === $mode ) {
			$mode = ( 'openai' === $provider ) ? 'json_schema' : 'json_object';
		}

		$body = array(
			'model'    => $model,
			'messages' => $messages,
		);
		$body = self::with_output_cap( $body, $model, $provider );
		$body = self::with_reasoning_effort( $body, $model, $provider );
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
		$has_usage  = isset( $response['usage']['prompt_tokens'] ) || isset( $response['usage']['completion_tokens'] );
		$prompt     = isset( $response['usage']['prompt_tokens'] ) ? (int) $response['usage']['prompt_tokens'] : 0;
		$completion = isset( $response['usage']['completion_tokens'] ) ? (int) $response['usage']['completion_tokens'] : 0;
		self::record_usage( 'chat', $model, $prompt, $completion, $has_usage );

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
		$model    = (string) Ks_Concierge_Settings::get( 'chat_model', Ks_Concierge_Settings::DEFAULT_CHAT_MODEL );
		$provider = Ks_Concierge_Settings::get_provider( 'chat' );
		$body     = self::with_output_cap(
			array(
				'model'    => $model,
				'messages' => $messages,
			),
			$model,
			$provider
		);
		$body     = self::with_reasoning_effort( $body, $model, $provider );
		$response = self::request( '/chat/completions', $body, 'chat' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$has_usage  = isset( $response['usage']['prompt_tokens'] ) || isset( $response['usage']['completion_tokens'] );
		$prompt     = isset( $response['usage']['prompt_tokens'] ) ? (int) $response['usage']['prompt_tokens'] : 0;
		$completion = isset( $response['usage']['completion_tokens'] ) ? (int) $response['usage']['completion_tokens'] : 0;
		self::record_usage( 'chat', $model, $prompt, $completion, $has_usage );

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
	 * Record a page-level embedding failure for the settings screen.
	 *
	 * Distinct from a role failure: the provider is working, one specific page
	 * cannot be embedded. Recording it through the same option keeps a single
	 * place for the admin notice to read, while the dedicated code lets that
	 * notice give page-specific advice instead of "check your API key".
	 *
	 * @param string $url    Page URL that failed.
	 * @param string $reason Human-readable reason.
	 * @return void
	 */
	public static function record_page_embed_failure( $url, $reason ) {
		$all = get_option( self::ERROR_OPTION, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all['embed_page'] = array(
			'code'     => 'ks_concierge_page_unembeddable',
			'message'  => $reason,
			'url'      => $url,
			'provider' => Ks_Concierge_Settings::get_provider( 'embed' ),
			'model'    => (string) Ks_Concierge_Settings::get( 'embeddings_model', '' ),
			'time'     => time(),
		);
		update_option( self::ERROR_OPTION, $all, false );
	}

	/**
	 * Drop the page-level embedding failure notice.
	 *
	 * Recording without a matching clear leaves the notice on screen for ever,
	 * naming a URL that may since have been fixed, excluded or deleted — and it
	 * is the operator's only signal, so a stale one makes the channel useless.
	 *
	 * @param string $url Clear only this URL's notice; empty clears any.
	 * @return void
	 */
	public static function clear_page_embed_failure( $url = '' ) {
		$all = get_option( self::ERROR_OPTION, array() );
		if ( ! is_array( $all ) || ! isset( $all['embed_page'] ) ) {
			return;
		}
		if ( '' !== $url ) {
			$recorded = isset( $all['embed_page']['url'] ) ? (string) $all['embed_page']['url'] : '';
			if ( $recorded !== $url ) {
				return;
			}
		}
		unset( $all['embed_page'] );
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
		$encoded = wp_json_encode( $body );
		if ( false === $encoded ) {
			// Sending false as the body posts an empty request, and the provider's
			// generic 400 would be recorded as if the endpoint had refused valid
			// input. Name the real cause instead.
			return new WP_Error(
				'ks_concierge_encode_failed',
				__( 'リクエストを組み立てられませんでした（送信する文字列に不正な文字が含まれています）。', 'kashiwazaki-seo-concierge' )
			);
		}
		$args = array(
			'timeout' => $timeout,
			'headers' => $headers,
			'body'    => $encoded,
		);
		// Remembered so record_usage() can settle the reservation down to what the
		// call actually cost once the token counts come back. Any reservation left
		// over from an earlier call that never settled is released first, rather
		// than being overwritten and stranded in the counter for the rest of the
		// period.
		self::release_pending_cost();
		// Held per counter key rather than as one period pair: a retry that crosses
		// a UTC boundary reserves against the new day or month, and settling the
		// whole amount against the period the request started in would leave the
		// new one holding a reservation nothing ever returns.
		self::$pending_cost = array();

		$attempts = 0;
		$result   = null;
		// Wrapped so that every way out of the loop below — a 4xx, a transport
		// failure, an unparseable 2xx, an exception — gives back the spend it
		// reserved. Only a call that reaches record_usage() settles its own
		// reservation to the real figure; everything else must release, and doing
		// that at each exit separately is how most of them came to be missing it.
		$settled = false;
		try {
		while ( $attempts < 2 ) {
			$attempts++;
			// Claim a slot against the call-count cap before the send, so failed
			// responses (4xx/5xx) and retries also count and cannot bypass the cap
			// in a failure loop — and so concurrent senders are separated. The
			// breaker check above reads totals, which every simultaneous caller
			// sees at the same under-budget value; only the number returned here is
			// unique to this attempt, so it is what decides whether to go ahead.
			// Both periods are fixed once, before either reservation, so a request
			// that straddles a UTC boundary returns its slots to the periods it
			// took them from.
			$day_key   = self::COUNTER_DAY . gmdate( 'Y-m-d' );
			$month_key = self::COUNTER_MONTH . gmdate( 'Y-m' );
			$d_limit   = (int) Ks_Concierge_Settings::get( 'request_limit_daily', 0 );
			$m_limit   = (int) Ks_Concierge_Settings::get( 'request_limit_monthly', 0 );

			$slot   = self::reserve_slot( $day_key );
			$m_slot = self::reserve_slot( $month_key );

			// Hourly share of the daily allowance. See HOURLY_DIVISOR.
			$hour_key   = self::COUNTER_HOUR . gmdate( 'Y-m-d-H' );
			$hour_slot  = 0;
			$hour_limit = 0;
			if ( $d_limit > 0 ) {
				$divisor    = (int) apply_filters( 'ks_concierge_hourly_divisor', self::HOURLY_DIVISOR );
				$divisor    = max( 1, $divisor );
				$hour_limit = (int) ceil( $d_limit / $divisor );
				$hour_slot  = self::reserve_slot( $hour_key );
			}

			// Spend is held the same way. The USD caps were previously judged from
			// the recorded total, which is only written after a response arrives —
			// so concurrent callers at the boundary all read the same under-budget
			// figure and all sent, and the cap only ever constrained yesterday.
			// The worst case is reserved now and settled to the real figure once
			// the answer (and its token counts) exist.
			$cost_day_key   = self::COST_DAY . gmdate( 'Y-m-d' );
			$cost_month_key = self::COST_MONTH . gmdate( 'Y-m' );
			$max_nano       = self::max_cost_nano( $role, (string) ( isset( $body['model'] ) ? $body['model'] : '' ), $body );
			$cost_daily     = (float) Ks_Concierge_Settings::get( 'cost_limit_daily', 0 );
			$cost_monthly   = (float) Ks_Concierge_Settings::get( 'cost_limit_monthly', 0 );
			$cost_over      = false;
			$held_nano      = 0;
			$day_nano       = 0;
			$month_nano     = 0;
			$cost_unavailable_tokens = false;
			// A paid endpoint whose price is unknown reserves nothing in USD, and the
			// token cap it would fall back on is read from the usage table — written
			// only after a response. Concurrent callers would all read the same
			// under-budget figure. Reserve the tokens themselves so that cap is
			// enforced the same way the others are.
			// Flat-rate subscriptions are included: they accrue no money, so the USD
			// cap can never fire and the token cap is the only bound on a runaway
			// loop there — which is exactly what the settings screen tells the
			// operator to use for them. Only genuinely local endpoints, which meter
			// nothing at all, are outside this.
			if ( null === $max_nano && ! Ks_Concierge_Settings::is_local_free( $role ) ) {
				$t_daily   = (int) Ks_Concierge_Settings::get( 'token_limit_daily', 0 );
				$t_monthly = (int) Ks_Concierge_Settings::get( 'token_limit_monthly', 0 );
				if ( $t_daily > 0 || $t_monthly > 0 ) {
					// Padded like the USD reservation, and settled by the same
					// divisor afterwards. Reserving the raw estimate while settling
					// it down by the safety factor would let an endpoint that hides
					// its usage pass roughly three times the token cap.
					$tok_safety = (float) apply_filters( 'ks_concierge_cost_reserve_safety', 3.0, $role, (string) ( isset( $body['model'] ) ? $body['model'] : '' ) );
					if ( $tok_safety < 1.0 ) {
						$tok_safety = 1.0;
					}
					$est_tokens = (int) ceil( self::max_tokens_estimate( $body ) * $tok_safety );
					$tok_day    = self::COST_DAY . 'tok:' . $role . ':' . gmdate( 'Y-m-d' );
					$tok_month  = self::COST_MONTH . 'tok:' . $role . ':' . gmdate( 'Y-m' );
					$td         = self::add_to_counter( $tok_day, $est_tokens );
					$tm         = self::add_to_counter( $tok_month, $est_tokens );
					foreach ( array( $tok_day, $tok_month ) as $held_key ) {
						if ( ! isset( self::$pending_cost[ $held_key ] ) ) {
							self::$pending_cost[ $held_key ] = 0;
						}
						self::$pending_cost[ $held_key ] += $est_tokens;
					}
					if ( ( $t_daily > 0 && $td > $t_daily ) || ( $t_monthly > 0 && $tm > $t_monthly ) ) {
						$cost_over = true;
					}
					if ( $td <= 0 || $tm <= 0 ) {
						$cost_unavailable_tokens = true;
					}
				}
			}
			if ( null !== $max_nano && ( $cost_daily > 0 || $cost_monthly > 0 ) ) {
				$held_nano  = $max_nano;
				$day_nano   = self::add_to_counter( $cost_day_key, $max_nano );
				$month_nano = self::add_to_counter( $cost_month_key, $max_nano );
				$cost_over  = ( $cost_daily > 0 && $day_nano > (int) round( $cost_daily * 1000000000 ) )
					|| ( $cost_monthly > 0 && $month_nano > (int) round( $cost_monthly * 1000000000 ) );
				foreach ( array( $cost_day_key, $cost_month_key ) as $held_key ) {
					if ( ! isset( self::$pending_cost[ $held_key ] ) ) {
						self::$pending_cost[ $held_key ] = 0;
					}
					self::$pending_cost[ $held_key ] += $max_nano;
				}
			}

			// A reservation that could not be taken (a failed write, a replaced
			// $wpdb that answered nothing) leaves the cap unenforceable, so refuse
			// rather than send an uncounted paid request.
			// A reservation that could not be taken at all is a different problem
			// from being over the cap — the counter table is missing or unwritable
			// — and telling the operator to look at their spending limits would
			// send them after the wrong thing entirely.
			// A cost counter that would not write leaves the spend cap unenforced for
			// this call, which is the same situation as a missing request counter.
			$cost_unavailable = ( $held_nano > 0 && ( $day_nano <= 0 || $month_nano <= 0 ) )
				|| ! empty( $cost_unavailable_tokens );
			$unavailable      = ( $slot <= 0 || $m_slot <= 0 || $cost_unavailable )
				|| ( $hour_limit > 0 && $hour_slot <= 0 );
			$over        = $cost_over
				|| ( $d_limit > 0 && $slot > $d_limit )
				|| ( $m_limit > 0 && $m_slot > $m_limit )
				|| ( $hour_limit > 0 && $hour_slot > $hour_limit );
			if ( $unavailable || $over ) {
				// The spend reservation is handed back by the finally block below,
				// which covers this exit like every other.
				// Give back only what was actually taken: releasing a counter that
				// never recorded this attempt would decrement someone else's slot.
				if ( $slot > 0 ) {
					self::release_slot( $day_key );
				}
				if ( $m_slot > 0 ) {
					self::release_slot( $month_key );
				}
				if ( $hour_slot > 0 ) {
					self::release_slot( $hour_key );
				}
				if ( $unavailable ) {
					return new WP_Error(
						'ks_concierge_counter_unavailable',
						__( '利用回数を記録できなかったため、呼び出しを中止しました（プラグインのデータベーステーブルが作成されていない可能性があります）。プラグインを再有効化してください。', 'kashiwazaki-seo-concierge' )
					);
				}
				if ( $hour_limit > 0 && $hour_slot > $hour_limit ) {
					// Distinguished from the daily and monthly caps: this one clears
					// within the hour, and telling the operator to wait for tomorrow
					// (or to raise a limit they are nowhere near) would be wrong.
					return new WP_Error(
						'ks_concierge_hourly_limit',
						__( '短時間に集中したため、一時的に呼び出しを止めています（1時間以内に自動で回復します）。', 'kashiwazaki-seo-concierge' )
					);
				}
				return new WP_Error( 'ks_concierge_cost_limit', __( 'AI spending limit reached; request blocked.', 'kashiwazaki-seo-concierge' ) );
			}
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
		// Handed to the caller, which reads the token counts and settles the
		// reservation in record_usage(). Not released here.
		$settled = true;
		return $data;
		} finally {
			if ( ! $settled ) {
				self::release_pending_cost();
			}
		}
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
	 * Whether a failure is about the site as a whole rather than one page.
	 *
	 * A missing key, a tripped cap, an unwritable counter table: none of these say
	 * anything about the page being processed. Recording them against a page marks
	 * a perfectly good URL as failing, and after enough attempts parks it and
	 * names it on the settings screen as the thing to exclude — sending the
	 * operator after a page while the real fault is site-wide.
	 *
	 * @param WP_Error|mixed $error Failure to classify.
	 * @return bool
	 */
	public static function is_site_wide_failure( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$code = (string) $error->get_error_code();

		// Listed the other way round: everything is treated as site-wide unless it
		// is one of the few failures that a specific page can actually cause.
		// Enumerating the site-wide codes instead meant every new or overlooked
		// code defaulted to "blame the page", which is the expensive direction —
		// good URLs collect failure strikes, get parked for a week and are named on
		// the settings screen as the thing to exclude, while the real fault is the
		// key, the endpoint or the model.
		//
		// A page can only be at fault for what its own text caused:
		//  - ks_concierge_embed_input_empty: this page yielded nothing to embed.
		//  - ks_concierge_http_400 / 413 / 422: the payload built from this page
		//    was refused (too long, malformed for the model).
		//  - ks_concierge_refusal: the model declined this particular content.
		// Everything else — a missing key, a bad base URL, a wrong model name, a
		// provider outage, a tripped cap, a response shape the parser cannot read
		// (ks_concierge_embed_empty, ks_concierge_parse), a 404 from a mistyped
		// endpoint, a 402 for an unpaid account — is the same for every page in
		// the batch.
		// 400 and 422 are deliberately NOT here. They do arise from one page's
		// text being unacceptable, but they arise just as readily from a wrong
		// model name, a dimension count the model does not offer or a
		// response_format the endpoint does not support — and the two are
		// indistinguishable from the status alone. The costs are not symmetric:
		// calling a configuration fault "this page's fault" gives every page in
		// the site a failure strike and parks it for a week, while calling a
		// page fault site-wide only ends the batch early and retries next run.
		// 413 stays page-specific because a payload too large is a statement
		// about the payload, which is built from this page alone.
		$page_specific = array(
			'ks_concierge_embed_input_empty',
			'ks_concierge_http_413',
			'ks_concierge_refusal',
		);
		return ! in_array( $code, $page_specific, true );
	}

	/**
	 * Reserve one slot against a named counter and report the number taken.
	 *
	 * Called for every actual API call attempt (including failed responses and
	 * retries) so the call-count cap cannot be bypassed by a loop of failing
	 * requests. Reading the total and then sending is not enough on its own: any
	 * number of concurrent senders read the same under-budget total and all
	 * proceed, so the cap is only ever enforced against yesterday's traffic. The
	 * slot is therefore claimed first and the caller judged on the number it was
	 * given.
	 *
	 * Two details make the number trustworthy:
	 *
	 * - It comes back through $wpdb->insert_id, not a follow-up SELECT
	 *   LAST_INSERT_ID(). That value is per connection, and a drop-in db.php
	 *   replacement can route a bare SELECT to a read replica — a different
	 *   connection, which would answer 0 or someone else's number.
	 * - The counters table has no AUTO_INCREMENT column. On a table that has one,
	 *   an INSERT that actually inserts generates a row id and that id overwrites
	 *   what LAST_INSERT_ID(expr) put in place, so the first call of each period
	 *   would read back the table's next id — a number in the hundreds of
	 *   thousands on a mature site — and be refused as over the cap.
	 *
	 * @param string $key Counter key (e.g. "req:2026-09-09").
	 * @return int This attempt's position in that counter (0 when unavailable).
	 */
	protected static function reserve_slot( $key ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_counters';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (counter_key, counter_value, updated_at)
				 VALUES (%s, LAST_INSERT_ID(1), %s)
				 ON DUPLICATE KEY UPDATE counter_value = LAST_INSERT_ID( counter_value + 1 ), updated_at = VALUES(updated_at)",
				$key,
				current_time( 'mysql', true )
			)
		);
		if ( false === $ok ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Hand back whatever spend reservation is still held for this request.
	 *
	 * Every path out of send() that does not reach record_usage() has to release,
	 * and there are several: a 4xx, a transport failure, a second 5xx, a 2xx whose
	 * body will not parse. Releasing at each of them separately is how the release
	 * came to be missing from most of them, so it is done in one place that every
	 * exit runs through instead.
	 *
	 * @return void
	 */
	protected static function release_pending_cost() {
		if ( ! is_array( self::$pending_cost ) ) {
			return;
		}
		foreach ( self::$pending_cost as $key => $nano ) {
			if ( (int) $nano > 0 ) {
				self::add_to_counter( $key, -(int) $nano );
			}
		}
		self::$pending_cost = null;
	}

	/**
	 * Note that a provider returned a billed response without token counts.
	 *
	 * The estimate charged in that case is the plugin's own, not the provider's,
	 * and the operator needs to know the figures on the usage screen are estimates
	 * rather than wonder why a cap fired early.
	 *
	 * @param string $role embed|chat.
	 * @return void
	 */
	protected static function record_unmetered( $role ) {
		$all = get_option( self::ERROR_OPTION, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all['unmetered'] = array(
			'code'     => 'ks_concierge_usage_missing',
			'role'     => $role,
			'provider' => Ks_Concierge_Settings::get_provider( $role ),
			'time'     => time(),
		);
		update_option( self::ERROR_OPTION, $all, false );
	}

	/**
	 * Spend held against a counter, in USD.
	 *
	 * @param string $key Counter key.
	 * @return float
	 */
	public static function reserved_cost( $key ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_counters';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$nano = (int) $wpdb->get_var( $wpdb->prepare( "SELECT counter_value FROM {$table} WHERE counter_key = %s", $key ) );
		return $nano / 1000000000;
	}

	/**
	 * Add to a counter and report its new total.
	 *
	 * The same claim-then-judge shape as reserve_slot(), but for an amount rather
	 * than a single slot: spend has to be held against the cap before the request
	 * is sent, because reading the recorded total first lets every concurrent
	 * caller see the same under-budget figure and all send.
	 *
	 * @param string $key    Counter key.
	 * @param int    $amount Amount to add (may be negative to settle a reservation).
	 * @return int New total (0 when unavailable).
	 */
	protected static function add_to_counter( $key, $amount ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'ks_concierge_counters';
		$amount = (int) $amount;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (counter_key, counter_value, updated_at)
				 VALUES (%s, LAST_INSERT_ID( GREATEST( %d, 0 ) ), %s)
				 ON DUPLICATE KEY UPDATE
				 counter_value = LAST_INSERT_ID( GREATEST( CAST( counter_value AS SIGNED ) + %d, 0 ) ),
				 updated_at = VALUES(updated_at)",
				$key,
				$amount,
				current_time( 'mysql', true ),
				$amount
			)
		);
		if ( false === $ok ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Worst-case token count for one call.
	 *
	 * One token per character, not the conventional four: that figure is an
	 * English average, and Japanese runs far denser. A reservation that
	 * under-counts is worse than one that over-counts, since the surplus is
	 * returned moments later while a shortfall is spent.
	 *
	 * @param array $body Request body.
	 * @return int
	 */
	protected static function max_tokens_estimate( array $body ) {
		$chars = 0;
		if ( isset( $body['input'] ) ) {
			foreach ( (array) $body['input'] as $one ) {
				$chars += strlen( (string) $one );
			}
		}
		if ( isset( $body['messages'] ) ) {
			foreach ( (array) $body['messages'] as $msg ) {
				$chars += isset( $msg['content'] ) ? strlen( (string) $msg['content'] ) : 0;
			}
		}
		$out = 0;
		if ( isset( $body['max_completion_tokens'] ) ) {
			$out = (int) $body['max_completion_tokens'];
		} elseif ( isset( $body['max_tokens'] ) ) {
			$out = (int) $body['max_tokens'];
		}
		return $chars + $out;
	}

	/**
	 * Highest possible cost of one call, in nano-dollars.
	 *
	 * Reserving requires knowing the worst case before the answer exists. The
	 * input size is known, and the output is bounded by the ceiling with_output_cap()
	 * puts on every chat request, so the maximum is computable. Embeddings have no
	 * output tokens at all.
	 *
	 * @param string $role  embed|chat.
	 * @param string $model Model id.
	 * @param array  $body  Request body.
	 * @return int|null Nano-dollars, or null when the price is unknown (free/local/unresolved).
	 */
	protected static function max_cost_nano( $role, $model, array $body ) {
		$price = self::price_for( $role, $model );
		if ( null === $price || ! empty( $price['free'] ) ) {
			return null;
		}
		// A reservation is only as good as its worst case, and two things here are
		// estimates rather than facts: how many tokens the text becomes, and what
		// the model charges when it is not in the price table. Both are padded, and
		// the padding is deliberately generous — reserving too much only delays a
		// call until the reservation settles moments later, while reserving too
		// little lets the spend cap be passed with real money.
		$safety = (float) apply_filters( 'ks_concierge_cost_reserve_safety', 3.0, $role, $model );
		if ( $safety < 1.0 ) {
			$safety = 1.0;
		}
		$chars = 0;
		if ( isset( $body['input'] ) ) {
			foreach ( (array) $body['input'] as $one ) {
				$chars += strlen( (string) $one );
			}
		}
		if ( isset( $body['messages'] ) ) {
			foreach ( (array) $body['messages'] as $msg ) {
				$chars += isset( $msg['content'] ) ? strlen( (string) $msg['content'] ) : 0;
			}
		}
		// One token per character, not the conventional four. That figure is an
		// English average; Japanese, and any text that tokenises badly, run far
		// denser, and this method must not under-count.
		$in_tokens = $chars;
		$out_tokens = 0;
		if ( isset( $body['max_completion_tokens'] ) ) {
			$out_tokens = (int) $body['max_completion_tokens'];
		} elseif ( isset( $body['max_tokens'] ) ) {
			$out_tokens = (int) $body['max_tokens'];
		}
		$usd = ( $in_tokens / 1000 ) * (float) $price['in'] + ( $out_tokens / 1000 ) * (float) $price['out'];
		return (int) ceil( $usd * $safety * 1000000000 );
	}

	/**
	 * Give back a slot reserved by reserve_slot().
	 *
	 * @param string $key Counter key the slot was taken from.
	 * @return void
	 */
	protected static function release_slot( $key ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_counters';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET counter_value = counter_value - 1 WHERE counter_key = %s AND counter_value > 0", $key ) );
	}

	/**
	 * Delete reservation counters for periods that are over.
	 *
	 * One row is created per day and per month and nothing else removes them. The
	 * previous period is kept so a request that began just before a UTC boundary
	 * can still return its reservation.
	 *
	 * @return int Rows removed.
	 */
	public static function prune_counters() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_counters';
		// Derived arithmetically rather than with strtotime(): its relative
		// formats are evaluated in PHP's default timezone, which another plugin
		// can change, and the keys these must match are gmdate() strings. A day
		// off here would delete the counter a live period is still counting into.
		$now         = time();
		$first_of_mo = gmmktime( 0, 0, 0, (int) gmdate( 'n', $now ), 1, (int) gmdate( 'Y', $now ) );
		// Deleted by period rather than by an exact key list. The list missed the
		// per-role token counters entirely — their keys carry the role in the
		// middle — so the sweep removed them daily and the token cap they enforce
		// reset with them. Matching on the period the key ends with keeps every
		// counter of the current and previous periods, whatever its shape.
		$suffixes = array(
			gmdate( 'Y-m-d', $now ),
			gmdate( 'Y-m-d', $now - DAY_IN_SECONDS ),
			gmdate( 'Y-m', $now ),
			gmdate( 'Y-m', $first_of_mo - DAY_IN_SECONDS ),
			gmdate( 'Y-m-d-H', $now ),
			gmdate( 'Y-m-d-H', $now - HOUR_IN_SECONDS ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table}
				 WHERE counter_key NOT LIKE %s AND counter_key NOT LIKE %s
				   AND counter_key NOT LIKE %s AND counter_key NOT LIKE %s
				   AND counter_key NOT LIKE %s AND counter_key NOT LIKE %s",
				'%' . $wpdb->esc_like( $suffixes[0] ),
				'%' . $wpdb->esc_like( $suffixes[1] ),
				'%' . $wpdb->esc_like( $suffixes[2] ),
				'%' . $wpdb->esc_like( $suffixes[3] ),
				'%' . $wpdb->esc_like( $suffixes[4] ),
				'%' . $wpdb->esc_like( $suffixes[5] )
			)
		);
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

		// Settle the reservation taken before the send. The held figure was the
		// worst case (full input estimate plus the output ceiling); the difference
		// is handed back so a day of short answers does not consume the budget of
		// a day of long ones. Settled against the period the reservation was taken
		// in, not the period this line happens to run in.
		if ( is_array( self::$pending_cost ) && ! $has_usage && ! $local_free ) {
			// The provider answered 2xx but reported no token counts. Settling to
			// zero would let a paid endpoint that omits `usage` run to the request
			// cap without ever registering against the spend cap, so something has
			// to be charged — but the figure held is the worst case used to decide
			// whether to send at all (padded by the safety factor and counting one
			// token per byte), which is several times the real price. Charging that
			// would trip a monthly cap at a fraction of its real budget and leave
			// the site refusing calls for the rest of the month.
			//
			// The padding is therefore removed and the unpadded estimate kept: high
			// enough that an endpoint hiding its usage cannot spend unmetered, close
			// enough that the cap still means roughly what it says.
			$safety = (float) apply_filters( 'ks_concierge_cost_reserve_safety', 3.0, $role, $model );
			if ( $safety < 1.0 ) {
				$safety = 1.0;
			}
			foreach ( self::$pending_cost as $key => $held ) {
				$keep  = (int) round( (int) $held / $safety );
				$delta = $keep - (int) $held;
				if ( 0 !== $delta ) {
					self::add_to_counter( $key, $delta );
				}
			}
			self::$pending_cost = null;
			// Recorded so the estimate is visible rather than only implied by a
			// breaker that trips for no stated reason.
			self::record_unmetered( $role );
		}
		if ( is_array( self::$pending_cost ) ) {
			// Settled against each counter that was actually charged. A retry that
			// crossed a UTC boundary reserved against two days (or two months), and
			// both have to come back down to the real figure.
			$today     = self::COST_DAY . gmdate( 'Y-m-d' );
			$month     = self::COST_MONTH . gmdate( 'Y-m' );
			$tok_today = self::COST_DAY . 'tok:' . $role . ':' . gmdate( 'Y-m-d' );
			$tok_month = self::COST_MONTH . 'tok:' . $role . ':' . gmdate( 'Y-m' );
			$tokens    = (int) $prompt_tokens + (int) $completion_tokens;
			foreach ( self::$pending_cost as $key => $held ) {
				$held = (int) $held;
				if ( $held <= 0 ) {
					continue;
				}
				// Money and tokens are held in different counters and settle to
				// different figures. Comparing a token counter against the USD
				// total would settle it to zero, which releases the whole
				// reservation and leaves the token cap counting nothing.
				if ( $key === $tok_today || $key === $tok_month ) {
					$actual = $tokens;
				} elseif ( $key === $today || $key === $month ) {
					$actual = (int) $cost_nano;
				} else {
					// A period only a retry touched: release it entirely.
					$actual = 0;
				}
				$delta = $actual - $held;
				if ( 0 !== $delta ) {
					self::add_to_counter( $key, $delta );
				}
			}
			self::$pending_cost = null;
		}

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
		$table = $wpdb->prefix . 'ks_concierge_counters';
		// The count lives in the reservation counters, not in the usage table:
		// reservations are taken before the send (so a refused or failed call is
		// counted too) and the usage row is only written afterwards, from the
		// response. Reading the usage row here would report 0 for ever and leave
		// the pre-send breaker permanently open.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT counter_value FROM {$table} WHERE counter_key = %s", self::COUNTER_DAY . $day ) );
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
		$table = $wpdb->prefix . 'ks_concierge_counters';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT counter_value FROM {$table} WHERE counter_key = %s", self::COUNTER_MONTH . $month ) );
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
