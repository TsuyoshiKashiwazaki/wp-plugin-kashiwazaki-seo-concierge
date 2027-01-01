<?php
/**
 * Settings storage, defaults and API key encryption for Kashiwazaki SEO Concierge.
 *
 * @package Kashiwazaki_SEO_Concierge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ks_Concierge_Settings
 *
 * Central access point for plugin options. Stores the option schema, provides
 * typed getters, and handles best-effort at-rest encryption of the OpenAI API key.
 */
class Ks_Concierge_Settings {

	const OPTION_KEY = 'ks_concierge_settings';

	/**
	 * Selectable providers.
	 *
	 * @var string[]
	 */
	const PROVIDERS = array( 'openai', 'zai', 'ollama', 'custom' );

	/**
	 * Answer-AI model a fresh install starts with, and the one the settings
	 * screen suggests when OpenAI is selected.
	 */
	const DEFAULT_CHAT_MODEL = 'gpt-6-luna';

	/**
	 * Option recording that an upgrade replaced a saved model, until the
	 * administrator next saves the AI settings.
	 */
	const MODEL_REPLACED_KEY = 'ks_concierge_model_replaced';

	/**
	 * OpenAI chat models that stop answering on 2027-01-14, all with the same
	 * replacement named by OpenAI (gpt-6-luna).
	 *
	 * Changing the default does nothing for a site that has saved its settings,
	 * because the old name is stored there; the v10 migration uses this list.
	 *
	 * @see https://developers.openai.com/api/docs/deprecations
	 */
	const RETIRED_OPENAI_CHAT_MODELS = array(
		'gpt-4o',
		'gpt-4o-2024-08-06',
		'gpt-4o-2024-11-20',
		'gpt-4o-mini',
		'gpt-4o-mini-2024-07-18',
		'gpt-4.1',
		'gpt-4.1-2025-04-14',
		'gpt-4.1-mini',
		'gpt-4.1-mini-2025-04-14',
	);

	/**
	 * Cached settings array.
	 *
	 * @var array<string,mixed>|null
	 */
	protected static $cache = null;

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'api_key_cipher'     => '',
			'sitemap_url'        => '',
			'llms_txt_url'       => '',
			'llms_txt_enabled'   => true,
			// Provider selection (embeddings / chat are independent). Empty
			// api_base means the provider default is used. Backward compatible:
			// both default to OpenAI and reuse the legacy api_key_cipher.
			'embed_provider'        => 'openai',
			'embed_api_base'        => '',
			'embed_api_key_cipher'  => '',
			'chat_provider'         => 'openai',
			'chat_api_base'         => '',
			'chat_api_key_cipher'   => '',
			// API keys are kept per provider, so switching the provider dropdown
			// selects that provider's own key instead of sending the previously
			// selected provider's key to the new endpoint (a guaranteed 401 that
			// surfaces only as the visitor-facing "no page found" fallback).
			// Shape: array<provider-id, cipher>.
			'embed_api_key_ciphers' => array(),
			'chat_api_key_ciphers'  => array(),
			'chat_structured_mode'  => 'auto',
			// Custom-provider per-million-token prices (USD). 0 = unresolved, in
			// which case the token backstop applies (see cost limits below).
			'custom_embed_price_in'  => 0.0,
			'custom_chat_price_in'   => 0.0,
			'custom_chat_price_out'  => 0.0,
			'custom_embed_paid'      => true,
			'custom_chat_paid'       => true,
			'chat_model'         => self::DEFAULT_CHAT_MODEL,
			'embeddings_model'   => 'text-embedding-3-small',
			'embeddings_dims'    => 1536,
			'candidate_count'    => 10,
			'reindex_interval'   => 'daily',
			'tab_label'          => '',
			'widget_title'       => '',
			'bot_avatar'         => '',
			'accent_color'       => '#1e73be',
			'initial_message'    => '',
			'suggest_chips'      => array(),
			'display_condition'  => 'all',
			'system_prompt'      => '',
			'prompt_template'    => 'general',
			'exclude_rules'      => '',
			'priority_rules'     => '',
			'reachability_check' => true,
			'log_ip'             => true,
			'trust_cloudflare'   => false,
			'trusted_proxies'    => '',
			'rate_limit'         => 20,
			'rate_window'        => 60,
			'max_question_len'   => 500,
			'blocklist'          => '',
			'pii_mode'           => 'mask',
			'log_retention_days' => 90,
			'consent_required'   => false,
			// Non-zero defaults so a fresh install on a public endpoint is not
			// exposed to unbounded OpenAI charges. Admins can raise or disable (0).
			'cost_limit_daily'   => 5.0,
			'cost_limit_monthly' => 50.0,
			// Non-zero token backstop for paid providers whose per-token price is
			// not resolvable (e.g. a custom endpoint with no price set), so such a
			// provider is never left effectively uncapped. 0 disables (admin opt).
			'token_limit_daily'   => 200000,
			'token_limit_monthly' => 5000000,
			// Absolute cap on the number of paid API calls (embeddings + chat) per
			// UTC day / month. A hard runaway backstop independent of price: even if
			// a loop or misconfiguration drives many calls, this stops them. Set
			// generously so a normal full-site reindex is not blocked; the USD cap
			// above remains the primary spend guarantee. 0 disables (admin opt).
			'request_limit_daily'   => 10000,
			'request_limit_monthly' => 200000,
			'ga4_measurement_id' => '',
		);
	}

	/**
	 * Get all settings, merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION_KEY, array() );
			$stored      = is_array( $stored ) ? $stored : array();
			self::$cache = wp_parse_args( $stored, self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * Drop the in-process settings cache, so the next read reloads from storage.
	 * Needed after a migration writes the option behind this class's back.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		return $default;
	}

	/**
	 * Persist the settings array (already sanitized by the caller).
	 *
	 * @param array<string,mixed> $values Settings to store.
	 * @return void
	 */
	public static function update( array $values ) {
		update_option( self::OPTION_KEY, $values, false );
		self::$cache = null;
	}

	/**
	 * Default API base URL for a provider and role.
	 *
	 * @param string $provider openai|zai|ollama|custom.
	 * @param string $role     embed|chat.
	 * @return string
	 */
	public static function provider_default_base( $provider, $role ) {
		switch ( $provider ) {
			case 'zai':
				return ( 'embed' === $role )
					? 'https://api.z.ai/api/paas/v4'
					: 'https://api.z.ai/api/coding/paas/v4';
			case 'ollama':
				// Ollama Cloud (ollama.com). A local Ollama user can override this
				// with http://localhost:11434/v1 (detected as local/free by host).
				return 'https://ollama.com/v1';
			case 'openai':
			case 'custom':
			default:
				return 'https://api.openai.com/v1';
		}
	}

	/**
	 * Resolve the effective API base URL for a role.
	 *
	 * An empty stored base means "the provider's own host" — except for a custom
	 * endpoint, which has no host of its own. Returning the OpenAI default there
	 * would send the custom endpoint's key, the site content and every visitor
	 * question to a vendor the administrator never chose, so an empty custom
	 * base resolves to '' and callers refuse to send (see custom_base_missing()).
	 *
	 * @param string $role embed|chat.
	 * @return string Base URL without trailing slash, or '' for a custom endpoint whose URL was never saved (a legacy slash-only value also ends up as '').
	 */
	public static function get_api_base( $role ) {
		$provider = self::get_provider( $role );
		$base     = (string) self::get( ( 'embed' === $role ) ? 'embed_api_base' : 'chat_api_base', '' );
		$base     = trim( $base );
		if ( '' === $base ) {
			if ( 'custom' === $provider ) {
				return '';
			}
			$base = self::provider_default_base( $provider, $role );
		}
		return untrailingslashit( $base );
	}

	/**
	 * Whether a role is set to a custom endpoint whose base URL was never saved.
	 *
	 * Installs configured before the save-time check existed can be in this
	 * state; the request path refuses to send and the settings screen shows a
	 * notice until a URL is entered.
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function custom_base_missing( $role ) {
		if ( 'custom' !== self::get_provider( $role ) ) {
			return false;
		}
		return '' === trim( (string) self::get( ( 'embed' === $role ) ? 'embed_api_base' : 'chat_api_base', '' ) );
	}

	/**
	 * Normalise a base URL typed by the administrator (settings save and picker).
	 *
	 * A bare host ("relay.example.com/v1") gets https:// here, not from
	 * esc_url_raw(): its https-first completion only exists from WordPress 6.9,
	 * while this plugin supports 6.0, and older cores would prepend http:// and
	 * send the API key in clear text. A scheme-less "host:port/path" is refused
	 * outright ('' — the caller asks for http:// or https://) whatever the host
	 * looks like, since the plugin cannot know whether that port speaks TLS.
	 * Relative values ('/v1', '#x', '?q') and anything that already carries a
	 * scheme are left to esc_url_raw(), so the callers' scheme/host check can
	 * reject what is not an absolute http(s) URL.
	 *
	 * @param string $raw Form value.
	 * @return string Sanitised URL, or '' when the value is unusable.
	 */
	public static function sanitize_base_input( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '#^(?:[a-z0-9.\-]+|\[[0-9a-f:.]+\]):\d+(?:/|$)#i', $raw ) ) {
			return '';
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $raw ) && ! in_array( $raw[0], array( '/', '#', '?' ), true ) ) {
			$raw = 'https://' . $raw;
		}
		return esc_url_raw( $raw, array( 'https', 'http' ) );
	}

	/**
	 * Resolve the provider for a role.
	 *
	 * @param string $role embed|chat.
	 * @return string openai|zai|ollama|custom.
	 */
	public static function get_provider( $role ) {
		$key      = ( 'embed' === $role ) ? 'embed_provider' : 'chat_provider';
		$provider = (string) self::get( $key, 'openai' );
		return in_array( $provider, self::PROVIDERS, true ) ? $provider : 'openai';
	}

	/**
	 * Human-readable name of the service a role's questions are sent to.
	 *
	 * Used in the visitor consent notice and the suggested privacy policy text,
	 * which must name the party that actually receives the question. Naming a
	 * fixed provider there while the administrator has selected another one
	 * would make the visitor consent to a transfer that is not the one taking
	 * place. A custom endpoint has no brand name, so its host is shown.
	 *
	 * @param string $role embed|chat.
	 * @return string
	 */
	public static function provider_label( $role ) {
		$provider = self::get_provider( $role );
		if ( self::is_local_free( $role ) ) {
			return __( 'このサイトのサーバー内のAI', 'kashiwazaki-seo-concierge' );
		}
		switch ( $provider ) {
			case 'openai':
				return 'OpenAI';
			case 'zai':
				return 'Z.AI (GLM)';
			case 'ollama':
				return 'Ollama Cloud';
			default:
				$host = (string) wp_parse_url( self::get_api_base( $role ), PHP_URL_HOST );
				/* translators: %s: API endpoint host name. */
				return '' !== $host ? sprintf( __( '外部AIサービス (%s)', 'kashiwazaki-seo-concierge' ), $host ) : __( '外部AIサービス', 'kashiwazaki-seo-concierge' );
		}
	}

	/**
	 * The distinct services a visitor's question reaches, as a display string.
	 *
	 * A question is sent twice — once to find pages, once to write the answer —
	 * and the two roles can use different services, so both are named unless
	 * they are the same.
	 *
	 * @return string
	 */
	public static function recipient_label() {
		$embed = self::provider_label( 'embed' );
		$chat  = self::provider_label( 'chat' );
		if ( $embed === $chat ) {
			return $embed;
		}
		/* translators: 1: search AI service name, 2: answer AI service name. */
		return sprintf( __( '%1$s と %2$s', 'kashiwazaki-seo-concierge' ), $embed, $chat );
	}

	/**
	 * Whether a host is a loopback address (the request never leaves the box, so
	 * it needs no API key and incurs no metered cost).
	 *
	 * @param string $base Base URL.
	 * @return bool
	 */
	public static function base_host_is_local( $base ) {
		$host = (string) wp_parse_url( (string) $base, PHP_URL_HOST );
		$host = strtolower( trim( $host, '[]' ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/**
	 * Whether a role's endpoint is local/free (no key required, cost caps do not
	 * apply). This is decided by the endpoint host, not the provider name: a
	 * loopback Ollama is free/keyless, but Ollama Cloud (api host) needs an API
	 * key and is metered like any other remote provider.
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function is_local_free( $role ) {
		return self::base_host_is_local( self::get_api_base( $role ) );
	}

	/**
	 * Backward-compatible provider-only check. Treats Ollama as local/free only
	 * by name; callers that know the role should prefer is_local_free( $role ).
	 *
	 * @param string $provider Provider id.
	 * @return bool
	 */
	public static function provider_is_local_free( $provider ) {
		return 'ollama' === $provider;
	}

	/**
	 * Whether a role's provider bills a flat subscription rather than per token.
	 *
	 * Such a provider must not accrue estimated USD: the per-token price table
	 * has no entry for its models, so the unknown-model fallback would invent a
	 * per-token cost, and the USD cap would eventually stop answering while the
	 * real invoice never moved. Volume is still bounded — the token and request
	 * caps apply — but the money gauge is meaningless here and is left at zero.
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function is_flat_rate( $role ) {
		$provider = self::get_provider( $role );
		$flat     = ( 'ollama' === $provider ) && ! self::is_local_free( $role );
		/**
		 * Filter whether a role's provider is billed as a flat subscription.
		 *
		 * @param bool   $flat     Whether billing is flat-rate.
		 * @param string $provider Provider id.
		 * @param string $role     embed|chat.
		 */
		return (bool) apply_filters( 'ks_concierge_is_flat_rate', $flat, $provider, $role );
	}

	/**
	 * Resolve the effective API key for a role.
	 *
	 * Resolution order (P = the role's provider):
	 *   1. role constant (KS_CONCIERGE_EMBED_API_KEY / KS_CONCIERGE_CHAT_API_KEY)
	 *   2. shared constant KS_CONCIERGE_API_KEY — ONLY when P = openai
	 *   3. the role's key stored for P (embed_api_key_ciphers / chat_api_key_ciphers)
	 *   4. shared api_key_cipher — ONLY when P = openai
	 *
	 * The openai-only gate on steps 2 and 4 prevents an OpenAI key from ever
	 * being sent to a GLM/Ollama/custom endpoint.
	 *
	 * @param string $role embed|chat.
	 * @return string Empty string when no key is configured.
	 */
	public static function get_api_key( $role = 'chat' ) {
		return self::get_api_key_for( $role, self::get_provider( $role ) );
	}

	/**
	 * Resolve the API key for a role against an explicit provider.
	 *
	 * Same four-step order as documented above, so callers that need a key for a
	 * provider other than the saved one (the settings screen's model picker) get
	 * exactly the key the plugin itself would use once that provider is saved.
	 *
	 * @param string $role     embed|chat.
	 * @param string $provider openai|zai|ollama|custom.
	 * @return string Plain key, or '' when none applies.
	 */
	public static function get_api_key_for( $role, $provider ) {
		$role       = ( 'embed' === $role ) ? 'embed' : 'chat';
		$role_const = ( 'embed' === $role ) ? 'KS_CONCIERGE_EMBED_API_KEY' : 'KS_CONCIERGE_CHAT_API_KEY';

		// 1. Role-specific constant (applies to this role for any provider).
		if ( defined( $role_const ) && '' !== (string) constant( $role_const ) ) {
			return (string) constant( $role_const );
		}
		// 2. Shared legacy constant — openai only.
		if ( 'openai' === $provider && defined( 'KS_CONCIERGE_API_KEY' ) && '' !== (string) constant( 'KS_CONCIERGE_API_KEY' ) ) {
			return (string) constant( 'KS_CONCIERGE_API_KEY' );
		}
		// 3. The key saved for this provider. Keys of other providers are never
		// used: sending one to a different endpoint only produces a 401.
		$cipher = self::provider_cipher( $role, $provider );
		if ( '' !== $cipher ) {
			$plain = self::decrypt( $cipher );
			if ( false !== $plain && '' !== $plain ) {
				return $plain;
			}
		}
		// 4. Shared legacy cipher — openai only.
		if ( 'openai' === $provider ) {
			$shared = (string) self::get( 'api_key_cipher', '' );
			if ( '' !== $shared ) {
				$plain = self::decrypt( $shared );
				return ( false === $plain ) ? '' : $plain;
			}
		}
		return '';
	}

	/**
	 * The key that belongs to one provider only, ignoring the role-wide constant.
	 *
	 * Steps 2-4 of get_api_key_for(): the shared OpenAI constant and cipher
	 * (openai only) and the cipher saved for the provider itself. The role-wide
	 * wp-config constant is deliberately left out because it is not tied to a
	 * provider — it was configured for whichever provider is saved — so a caller
	 * that talks to a provider other than the saved one (the settings screen's
	 * model picker) never sends it to a different vendor.
	 *
	 * @param string $role     embed|chat.
	 * @param string $provider openai|zai|ollama|custom.
	 * @return string Plain key, or '' when none is stored for that provider.
	 */
	public static function get_stored_provider_key( $role, $provider ) {
		$role = ( 'embed' === $role ) ? 'embed' : 'chat';
		if ( 'openai' === $provider && defined( 'KS_CONCIERGE_API_KEY' ) && '' !== (string) constant( 'KS_CONCIERGE_API_KEY' ) ) {
			return (string) constant( 'KS_CONCIERGE_API_KEY' );
		}
		$cipher = self::provider_cipher( $role, $provider );
		if ( '' !== $cipher ) {
			$plain = self::decrypt( $cipher );
			if ( false !== $plain && '' !== $plain ) {
				return $plain;
			}
		}
		if ( 'openai' === $provider ) {
			$shared = (string) self::get( 'api_key_cipher', '' );
			if ( '' !== $shared ) {
				$plain = self::decrypt( $shared );
				return ( false === $plain ) ? '' : $plain;
			}
		}
		return '';
	}

	/**
	 * The stored cipher for a role/provider pair, or an empty string.
	 *
	 * @param string $role     embed|chat.
	 * @param string $provider Provider id.
	 * @return string
	 */
	public static function provider_cipher( $role, $provider ) {
		$map = self::get( ( 'embed' === $role ) ? 'embed_api_key_ciphers' : 'chat_api_key_ciphers', array() );
		if ( ! is_array( $map ) || ! isset( $map[ $provider ] ) ) {
			return '';
		}
		return (string) $map[ $provider ];
	}

	/**
	 * Whether a key is on file for the role's currently selected provider. Used by
	 * the settings screen to report "saved" per provider rather than per role, so
	 * changing the provider dropdown immediately shows that its key is missing.
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function has_stored_key( $role = 'chat' ) {
		if ( self::api_key_is_constant( $role ) ) {
			return true;
		}
		$provider = self::get_provider( $role );
		if ( '' !== self::provider_cipher( $role, $provider ) ) {
			return true;
		}
		// Legacy shared cipher, still honoured for OpenAI.
		return 'openai' === $provider && '' !== (string) self::get( 'api_key_cipher', '' );
	}

	/**
	 * Whether a usable API key (or no-key-needed provider) is configured for a role.
	 *
	 * Local providers (Ollama) need no key, so they are always "ready".
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function has_key( $role = 'chat' ) {
		if ( self::is_local_free( $role ) ) {
			return true;
		}
		return '' !== self::get_api_key( $role );
	}

	/**
	 * Whether the role's API key is injected through a wp-config constant.
	 *
	 * @param string $role embed|chat.
	 * @return bool
	 */
	public static function api_key_is_constant( $role = 'chat' ) {
		$role_const = ( 'embed' === $role ) ? 'KS_CONCIERGE_EMBED_API_KEY' : 'KS_CONCIERGE_CHAT_API_KEY';
		if ( defined( $role_const ) && '' !== (string) constant( $role_const ) ) {
			return true;
		}
		return 'openai' === self::get_provider( $role )
			&& defined( 'KS_CONCIERGE_API_KEY' )
			&& '' !== (string) constant( 'KS_CONCIERGE_API_KEY' );
	}

	/**
	 * Derive a 32-byte encryption key from the WordPress salts.
	 *
	 * @return string Raw 32-byte key.
	 */
	protected static function derive_key() {
		$salt = wp_salt( 'secure_auth' );
		return hash_hmac( 'sha256', 'ks_concierge_api_key', $salt, true );
	}

	/**
	 * Encrypt a plaintext API key for at-rest storage.
	 *
	 * Note: this is best-effort obfuscation to avoid storing the key in
	 * plaintext. It does not protect against an attacker with simultaneous
	 * read access to both wp-config.php and the database.
	 *
	 * @param string $plain Plaintext value.
	 * @return string Base64( nonce . ciphertext ) or empty string on failure.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return '';
		}
		try {
			$key    = self::derive_key();
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, $key );
		} catch ( Exception $e ) {
			return '';
		}
		return base64_encode( $nonce . $cipher );
	}

	/**
	 * Decrypt a stored API key.
	 *
	 * @param string $stored Base64( nonce . ciphertext ).
	 * @return string|false Plaintext or false on failure.
	 */
	public static function decrypt( $stored ) {
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return false;
		}
		$raw = base64_decode( (string) $stored, true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return false;
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$plain = sodium_crypto_secretbox_open( $cipher, $nonce, self::derive_key() );
		} catch ( Exception $e ) {
			return false;
		}
		return ( false === $plain ) ? false : $plain;
	}
}
