<?php
/**
 * Admin UI for Kashiwazaki SEO Concierge: menu, settings tabs, plugin action
 * link, analytics view and the pre-publish test sandbox.
 *
 * @package Kashiwazaki_SEO_Concierge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ks_Concierge_Admin
 */
class Ks_Concierge_Admin {

	const MENU_SLUG  = 'kashiwazaki-seo-concierge';
	const NONCE_NAME = 'ks_concierge_settings_nonce';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_save_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . KS_CONCIERGE_BASENAME, array( $this, 'action_links' ) );
		add_action( 'wp_ajax_ks_concierge_sandbox', array( $this, 'ajax_sandbox' ) );
		add_action( 'wp_ajax_ks_concierge_models', array( $this, 'ajax_models' ) );
	}

	/**
	 * Add the top-level admin menu at position 81.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_menu_page(
			'Kashiwazaki SEO Concierge',
			'Kashiwazaki SEO Concierge',
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			'dashicons-format-chat',
			81
		);
	}

	/**
	 * Add a "設定" link on the plugins.php row.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url      = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$settings = '<a href="' . esc_url( $url ) . '">' . esc_html__( '設定', 'kashiwazaki-seo-concierge' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * Enqueue admin assets on the settings page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		// Use the file modification time as a cache-busting version so asset
		// updates are picked up by browsers without bumping the plugin version.
		$css_path = KS_CONCIERGE_DIR . 'assets/css/ks-concierge-admin.css';
		$js_path  = KS_CONCIERGE_DIR . 'assets/js/ks-concierge-admin.js';
		$css_ver  = file_exists( $css_path ) ? KS_CONCIERGE_VERSION . '.' . filemtime( $css_path ) : KS_CONCIERGE_VERSION;
		$js_ver   = file_exists( $js_path ) ? KS_CONCIERGE_VERSION . '.' . filemtime( $js_path ) : KS_CONCIERGE_VERSION;
		wp_enqueue_style( 'ks-concierge-admin', KS_CONCIERGE_URL . 'assets/css/ks-concierge-admin.css', array(), $css_ver );
		wp_enqueue_script( 'ks-concierge-admin', KS_CONCIERGE_URL . 'assets/js/ks-concierge-admin.js', array(), $js_ver, true );
		// WordPress media library picker, used by the chat reply icon field.
		wp_enqueue_media();
		wp_localize_script(
			'ks-concierge-admin',
			'ksConciergeAdmin',
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'nonce'            => wp_create_nonce( 'ks_concierge_sandbox' ),
				'modelsNonce'      => wp_create_nonce( 'ks_concierge_models' ),
				'refetchLabel'     => __( '再取得', 'kashiwazaki-seo-concierge' ),
				// Per-provider default base URL + suggested model, so switching the
				// provider dropdown repopulates the base/model fields client-side.
				'providerDefaults' => array(
					'embed' => array(
						'openai' => array( 'base' => Ks_Concierge_Settings::provider_default_base( 'openai', 'embed' ), 'model' => 'text-embedding-3-small' ),
						'custom' => array( 'base' => '', 'model' => '' ),
					),
					'chat'  => array(
						'openai' => array( 'base' => Ks_Concierge_Settings::provider_default_base( 'openai', 'chat' ), 'model' => Ks_Concierge_Settings::DEFAULT_CHAT_MODEL ),
						'zai'    => array( 'base' => Ks_Concierge_Settings::provider_default_base( 'zai', 'chat' ), 'model' => 'glm-4.6' ),
						// No suggested model: Ollama Cloud retires and replaces its
						// catalogue often (qwen3-coder:480b, suggested here until
						// now, was retired on 2026-07-15 and answers HTTP 410), so
						// any name hard-coded here becomes a trap. Left blank for
						// the admin to fill from the current list on ollama.com.
						'ollama' => array( 'base' => Ks_Concierge_Settings::provider_default_base( 'ollama', 'chat' ), 'model' => '' ),
						'custom' => array( 'base' => '', 'model' => '' ),
					),
				),
			)
		);
	}

	/**
	 * Persist settings when the form is submitted.
	 *
	 * @return void
	 */
	public function maybe_save_settings() {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'ks_concierge_save_settings', self::NONCE_NAME );

		$current = Ks_Concierge_Settings::all();
		$in      = wp_unslash( $_POST );

		// Each tab submits only its own fields, so start from the stored values
		// and update only the fields belonging to the submitted tab. Rebuilding
		// the whole array from $_POST would wipe other tabs' settings.
		$values = $current;
		$tab    = isset( $in['ks_active_tab'] ) ? sanitize_key( $in['ks_active_tab'] ) : '';

		switch ( $tab ) {
			case 'general':
				$values['sitemap_url']      = isset( $in['sitemap_url'] ) ? esc_url_raw( $in['sitemap_url'] ) : '';
				$values['llms_txt_url']     = isset( $in['llms_txt_url'] ) ? esc_url_raw( $in['llms_txt_url'] ) : '';
				$values['llms_txt_enabled'] = ! empty( $in['llms_txt_enabled'] );
				break;
			case 'ai':
				$chat_providers             = array( 'openai', 'zai', 'ollama', 'custom' );
				// Embeddings only accepts providers that serve an embeddings endpoint.
				$embed_providers            = array( 'openai', 'custom' );
				$values['chat_structured_mode'] = isset( $in['chat_structured_mode'] ) && in_array( $in['chat_structured_mode'], array( 'auto', 'json_schema', 'json_object', 'none' ), true ) ? $in['chat_structured_mode'] : 'auto';

				// Provider, endpoint and model form one set per role and are saved
				// together or not at all. Saving them independently produced
				// impossible combinations — switching the provider while leaving the
				// model box empty stored the new provider next to the old provider's
				// model — and the screen still said "saved".
				// Roles whose provider/base/model could not be applied. Their API key
				// must not be saved either: the key belongs to the service the admin
				// was switching to, and storing it under the still-current provider
				// would file it against the wrong service.
				$ai_rolled_back = array();
				$ai_roles = array(
					'embed' => array(
						'label'      => __( '検索AI', 'kashiwazaki-seo-concierge' ),
						'providers'  => $embed_providers,
						'model_key'  => 'embeddings_model',
					),
					'chat'  => array(
						'label'      => __( '回答AI', 'kashiwazaki-seo-concierge' ),
						'providers'  => $chat_providers,
						'model_key'  => 'chat_model',
					),
				);
				foreach ( $ai_roles as $ai_role => $ai_def ) {
					$provider_key = $ai_role . '_provider';
					$base_key     = $ai_role . '_api_base';
					$model_key    = $ai_def['model_key'];

					$provider = isset( $in[ $provider_key ] ) ? sanitize_key( (string) $in[ $provider_key ] ) : '';
					if ( ! in_array( $provider, $ai_def['providers'], true ) ) {
						// Never fall back to a default service silently: the base URL and
						// key posted alongside belong to the service that was chosen.
						add_settings_error(
							'ks_concierge',
							'ks_concierge_provider_invalid_' . $ai_role,
							sprintf(
								/* translators: %s: role label (search AI / answer AI). */
								__( '%s のサービスの指定が正しくありません。この項目（サービス・接続先・モデル名）は変更前の内容のままにしました。', 'kashiwazaki-seo-concierge' ),
								$ai_def['label']
							),
							'error'
						);
						$ai_rolled_back[ $ai_role ] = true;
						continue;
					}
					$raw_base = isset( $in[ $base_key ] ) ? trim( (string) $in[ $base_key ] ) : '';
					// A bare hostname becomes https://… (own completion, so the result does
					// not depend on the core version) — a key is never sent in clear text
					// because the scheme was left out.
					$base     = Ks_Concierge_Settings::sanitize_base_input( $raw_base );
					$model    = isset( $in[ $model_key ] ) ? sanitize_text_field( $in[ $model_key ] ) : '';

					// Only an absolute http(s) URL with a host is a usable base — the same
					// test list_models() applies. sanitize_base_input() completes a bare
					// host to https://… and blanks a scheme-less "host:port/path", but
					// relative values ('/v1', '//host/v1', '#x', '?q') come through
					// unchanged, and an empty base means "provider default" — for a
					// custom endpoint that default is another vendor's host. Either way
					// this role would silently send its key, the site content and every
					// visitor question somewhere the administrator did not choose, or
					// nowhere at all. Keep the stored set instead.
					$base_scheme = strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
					$base_ok     = ( '' !== $base && in_array( $base_scheme, array( 'http', 'https' ), true ) && '' !== (string) wp_parse_url( $base, PHP_URL_HOST ) );
					if ( ( '' !== $raw_base && ! $base_ok ) || ( 'custom' === $provider && ! $base_ok ) ) {
						add_settings_error(
							'ks_concierge',
							'ks_concierge_base_invalid_' . $ai_role,
							sprintf(
								/* translators: %s: role label (search AI / answer AI). */
								__( '%s の接続先URLが正しくありません。http:// または https:// で始まるURLを入力してください（カスタム (OpenAI互換) では必須です）。この項目（サービス・接続先・モデル名）は変更前の内容のままにしました。', 'kashiwazaki-seo-concierge' ),
								$ai_def['label']
							),
							'error'
						);
						$ai_rolled_back[ $ai_role ] = true;
						continue; // Leave provider, base and model exactly as stored.
					}
					if ( '' === trim( $model ) ) {
						add_settings_error(
							'ks_concierge',
							'ks_concierge_model_required_' . $model_key,
							sprintf(
								/* translators: %s: role label (search AI / answer AI). */
								__( '%s のモデル名が空欄です。使うサービスのモデル名を入力してください。この項目（サービス・接続先・モデル名）は変更前の内容のままにしました。', 'kashiwazaki-seo-concierge' ),
								$ai_def['label']
							),
							'error'
						);
						$ai_rolled_back[ $ai_role ] = true;
						continue; // Leave provider, base and model exactly as stored.
					}
					$values[ $provider_key ] = $provider;
					$values[ $base_key ]     = $base;
					$values[ $model_key ]    = $model;
				}
				// Assigned after the loop above, so the rollback wins: the vector
				// size belongs to the same set as the embed provider and model. A
				// new dimension count beside the previous model changes the index
				// signature and strands every stored vector.
				if ( empty( $ai_rolled_back['embed'] ) ) {
					$values['embeddings_dims'] = isset( $in['embeddings_dims'] ) ? absint( $in['embeddings_dims'] ) : 1536;
				}
				$values['candidate_count']  = isset( $in['candidate_count'] ) ? min( 20, max( 1, absint( $in['candidate_count'] ) ) ) : 10;
				$values['system_prompt']    = isset( $in['system_prompt'] ) ? sanitize_textarea_field( $in['system_prompt'] ) : '';
				$values['custom_embed_price_in']  = isset( $in['custom_embed_price_in'] ) ? max( 0, (float) $in['custom_embed_price_in'] ) : 0;
				$values['custom_chat_price_in']   = isset( $in['custom_chat_price_in'] ) ? max( 0, (float) $in['custom_chat_price_in'] ) : 0;
				$values['custom_chat_price_out']  = isset( $in['custom_chat_price_out'] ) ? max( 0, (float) $in['custom_chat_price_out'] ) : 0;
				// Per-role, per-provider keys; updated only when a new value is
				// entered so existing ciphers are preserved on save. Storing them
				// under the provider selected in this same submission keeps each
				// service's key on file, so switching the dropdown back and forth
				// no longer sends one service's key to another.
				foreach ( array( 'embed', 'chat' ) as $role ) {
					$map_key = $role . '_api_key_ciphers';
					if ( ! isset( $values[ $map_key ] ) || ! is_array( $values[ $map_key ] ) ) {
						$values[ $map_key ] = array();
					}
					// The legacy single-slot cipher was folded into the map on load;
					// clearing it here (before any rollback skip) keeps a stale copy
					// from lingering for a role whose save was rolled back.
					$values[ $role . '_api_key_cipher' ] = '';
					if ( ! empty( $ai_rolled_back[ $role ] ) ) {
						if ( isset( $in[ $role . '_api_key' ] ) && '' !== trim( (string) $in[ $role . '_api_key' ] ) ) {
							add_settings_error(
								'ks_concierge',
								'ks_concierge_key_not_saved_' . $role,
								sprintf(
									/* translators: %s: role label (search AI / answer AI). */
									__( '%s のAPIキーも保存していません。サービスの設定が確定していないため、どのサービスのキーとして保存すべきか決められないためです。サービス・接続先URL・モデル名を正しく入力してから、キーをもう一度貼り付けて保存してください。', 'kashiwazaki-seo-concierge' ),
									( 'embed' === $role ) ? __( '検索AI', 'kashiwazaki-seo-concierge' ) : __( '回答AI', 'kashiwazaki-seo-concierge' )
								),
								'error'
							);
						}
						continue;
					}
					$field = $role . '_api_key';
					if ( isset( $in[ $field ] ) && '' !== trim( (string) $in[ $field ] ) ) {
						$cipher = Ks_Concierge_Settings::encrypt( sanitize_text_field( $in[ $field ] ) );
						if ( '' === $cipher ) {
							// Encryption unavailable (no libsodium) or it failed.
							// Storing the empty result would silently discard the
							// entered key and wipe the one already on file, while
							// the screen reported a successful save. The rest of
							// this role's settings are rolled back too: keeping a
							// new provider next to no key for it is the mismatch
							// this whole block exists to prevent.
							$rollback_keys = array( $role . '_provider', $role . '_api_base', ( 'embed' === $role ) ? 'embeddings_model' : 'chat_model' );
							if ( 'embed' === $role ) {
								// The vector size belongs to the same set: a new
								// dimension count next to the previous model is a
								// combination the search index cannot serve.
								$rollback_keys[] = 'embeddings_dims';
							}
							foreach ( $rollback_keys as $rollback_key ) {
								$values[ $rollback_key ] = $current[ $rollback_key ];
							}
							$ai_rolled_back[ $role ] = true;
							add_settings_error(
								'ks_concierge',
								'ks_concierge_encrypt_failed_' . $role,
								sprintf(
									/* translators: %s: role label (search AI / answer AI). */
									__( '%s のAPIキーを暗号化して保存できませんでした（この環境では libsodium が使えません）。キーは変更していません。wp-config.php に定数で設定する方法もあります。', 'kashiwazaki-seo-concierge' ),
									( 'embed' === $role ) ? __( '検索AI', 'kashiwazaki-seo-concierge' ) : __( '回答AI', 'kashiwazaki-seo-concierge' )
								),
								'error'
							);
						} else {
							$values[ $map_key ][ $values[ $role . '_provider' ] ] = $cipher;
						}
					}

				}
				break;
			case 'index':
				// Restricted to recurrences WordPress actually knows: sanitize_key()
				// alone lets any string through, and an unknown one makes
				// wp_schedule_event() fail silently later.
				$interval_in                  = isset( $in['reindex_interval'] ) ? sanitize_key( $in['reindex_interval'] ) : 'daily';
				$values['reindex_interval']   = array_key_exists( $interval_in, wp_get_schedules() ) ? $interval_in : 'daily';
				$values['exclude_rules']      = isset( $in['exclude_rules'] ) ? sanitize_textarea_field( $in['exclude_rules'] ) : '';
				$values['priority_rules']     = isset( $in['priority_rules'] ) ? sanitize_textarea_field( $in['priority_rules'] ) : '';
				$priority_rules_changed       = ( $values['priority_rules'] !== $current['priority_rules'] );
				$values['reachability_check'] = ! empty( $in['reachability_check'] );
				break;
			case 'display':
				$values['tab_label']          = isset( $in['tab_label'] ) ? sanitize_text_field( $in['tab_label'] ) : '';
				$values['widget_title']       = isset( $in['widget_title'] ) ? sanitize_text_field( $in['widget_title'] ) : '';
				$values['bot_avatar']         = isset( $in['bot_avatar'] ) ? esc_url_raw( trim( (string) $in['bot_avatar'] ) ) : '';
				$values['accent_color']       = isset( $in['accent_color'] ) ? ( sanitize_hex_color( $in['accent_color'] ) ? sanitize_hex_color( $in['accent_color'] ) : '#1e73be' ) : '#1e73be';
				$values['initial_message']    = isset( $in['initial_message'] ) ? sanitize_textarea_field( $in['initial_message'] ) : '';
				$values['suggest_chips']      = isset( $in['suggest_chips'] ) ? $this->sanitize_lines( $in['suggest_chips'] ) : array();
				$values['display_condition']  = isset( $in['display_condition'] ) ? sanitize_key( $in['display_condition'] ) : 'all';
				$values['ga4_measurement_id'] = isset( $in['ga4_measurement_id'] ) ? sanitize_text_field( $in['ga4_measurement_id'] ) : '';
				break;
			case 'privacy':
				$values['rate_limit']         = isset( $in['rate_limit'] ) ? absint( $in['rate_limit'] ) : 20;
				$values['rate_window']        = isset( $in['rate_window'] ) ? absint( $in['rate_window'] ) : 60;
				$values['max_question_len']   = isset( $in['max_question_len'] ) ? absint( $in['max_question_len'] ) : 500;
				$values['blocklist']          = isset( $in['blocklist'] ) ? sanitize_textarea_field( $in['blocklist'] ) : '';
				$values['pii_mode']           = isset( $in['pii_mode'] ) && in_array( $in['pii_mode'], array( 'mask', 'block' ), true ) ? $in['pii_mode'] : 'mask';
				$values['log_retention_days'] = isset( $in['log_retention_days'] ) ? absint( $in['log_retention_days'] ) : 90;
				$values['consent_required']   = ! empty( $in['consent_required'] );
				$values['log_ip']             = ! empty( $in['log_ip'] );
				$values['trust_cloudflare']   = ! empty( $in['trust_cloudflare'] );
				$values['trusted_proxies']    = isset( $in['trusted_proxies'] ) ? sanitize_textarea_field( $in['trusted_proxies'] ) : '';
				$values['cost_limit_daily']   = isset( $in['cost_limit_daily'] ) ? max( 0, (float) $in['cost_limit_daily'] ) : 0;
				$values['cost_limit_monthly'] = isset( $in['cost_limit_monthly'] ) ? max( 0, (float) $in['cost_limit_monthly'] ) : 0;
				$values['token_limit_daily']   = isset( $in['token_limit_daily'] ) ? absint( $in['token_limit_daily'] ) : 0;
				$values['token_limit_monthly'] = isset( $in['token_limit_monthly'] ) ? absint( $in['token_limit_monthly'] ) : 0;
				$values['request_limit_daily']   = isset( $in['request_limit_daily'] ) ? absint( $in['request_limit_daily'] ) : 0;
				$values['request_limit_monthly'] = isset( $in['request_limit_monthly'] ) ? absint( $in['request_limit_monthly'] ) : 0;
				break;
			default:
				// Unknown tab: nothing to update.
				return;
		}

		$old_sig = Ks_Concierge_Embeddings::current_embed_sig();
		Ks_Concierge_Settings::update( $values );
		if ( 'ai' === $tab && empty( $ai_rolled_back['chat'] ) ) {
			// The answer-AI model has now been confirmed or changed by hand.
			delete_option( Ks_Concierge_Settings::MODEL_REPLACED_KEY );
		}

		// Priority is otherwise only assigned while indexing, so a rule change had
		// no effect on pages already indexed. Re-apply it now, which also drops
		// answers cached under the previous ordering.
		if ( ! empty( $priority_rules_changed ) ) {
			// Recomputed inline only while the index is small enough to finish
			// inside the save request. Beyond that the work is handed to the
			// existing reindex job, so a large site does not hit the PHP time
			// limit on a settings save.
			$page_count = Ks_Concierge_Cache::page_count();
			/**
			 * Filter the index size above which priority recalculation is deferred.
			 *
			 * @param int $max Page count handled inline.
			 */
			$inline_max = (int) apply_filters( 'ks_concierge_priority_inline_max', 2000 );
			if ( $page_count > $inline_max ) {
				// Dedicated job: the reindex only refreshes priority as a side
				// effect of discovery, which it skips while a drain is already
				// running, so it cannot be relied on to apply this change.
				delete_option( Ks_Concierge_Cache::PRIORITY_STATE_KEY );
				wp_schedule_single_event( time() + 5, Ks_Concierge_Cache::PRIORITY_HOOK );
				add_settings_error(
					'ks_concierge',
					'ks_concierge_priority_deferred',
					sprintf(
						/* translators: %s: number of indexed pages. */
						__( '優先ルールを保存しました。対象が %s ページと多いため、既存ページへの反映はバックグラウンドで行います。', 'kashiwazaki-seo-concierge' ),
						number_format_i18n( $page_count )
					),
					'info'
				);
				$reprioritized = 0;
			} else {
				$reprioritized = ( new Ks_Concierge_Cache() )->recalculate_priorities();
			}
			if ( $reprioritized > 0 ) {
				add_settings_error(
					'ks_concierge',
					'ks_concierge_priority_recalculated',
					sprintf(
						/* translators: %s: number of pages whose priority changed. */
						__( '優先ルールの変更を既存の %s ページに反映しました。', 'kashiwazaki-seo-concierge' ),
						number_format_i18n( $reprioritized )
					),
					'info'
				);
			}
		}
		$new_sig = Ks_Concierge_Embeddings::current_embed_sig();

		// Embedding configuration changed: start a fresh reindex drain so the new
		// signature's index builds. Existing vectors stay until overwritten (no
		// wipe); search already filters to the current signature.
		if ( $old_sig !== $new_sig ) {
			// Requested rather than deleted, for the same reason as the rebuild
			// button: a delete issued while a scheduled run holds the lock is
			// overwritten when that run writes its own state back.
			update_option( Ks_Concierge_Cache::RESTART_KEY, 1, false );
			// The embedding configuration is the most common site-wide cause of
			// parked pages (a model whose vector size does not match the configured
			// dimensions parks every page in turn). Releasing them here is what
			// makes the corrected setting take effect now rather than after the
			// retry window.
			( new Ks_Concierge_Cache() )->clear_embed_parking();
			// Scheduled unconditionally. The recurring event for this hook is
			// always registered, so gating on wp_next_scheduled() meant the
			// rebuild was never queued and search stayed empty until the next
			// scheduled run — with the screen reporting only "saved".
			wp_schedule_single_event( time() + 5, Ks_Concierge_Cache::CRON_HOOK );
			add_settings_error(
				'ks_concierge',
				'ks_concierge_reindex_queued',
				__( '検索AIの設定が変わったため、インデックスの再構築を開始しました。完了するまでは新しい設定での検索結果が揃いません（インデックスタブで進捗を確認できます）。', 'kashiwazaki-seo-concierge' ),
				'warning'
			);
		}

		// Reschedule cron if the interval changed. The old event is cleared only
		// after the new one is in place: wp_schedule_event() returns false for a
		// recurrence wp_get_schedules() does not know, and clearing first would
		// leave the site with no reindex event at all while the screen still
		// reported a successful save.
		if ( $values['reindex_interval'] !== $current['reindex_interval'] ) {
			wp_clear_scheduled_hook( Ks_Concierge_Cache::CRON_HOOK );
			$scheduled = wp_schedule_event( time() + HOUR_IN_SECONDS, $values['reindex_interval'], Ks_Concierge_Cache::CRON_HOOK );
			if ( false === $scheduled ) {
				// Fall back to the previous interval, then to 'daily', so the site is
				// never left without a reindex schedule.
				$fallback = isset( $current['reindex_interval'] ) ? (string) $current['reindex_interval'] : 'daily';
				if ( false === wp_schedule_event( time() + HOUR_IN_SECONDS, $fallback, Ks_Concierge_Cache::CRON_HOOK ) ) {
					$fallback  = 'daily';
					$scheduled = wp_schedule_event( time() + HOUR_IN_SECONDS, $fallback, Ks_Concierge_Cache::CRON_HOOK );
				}
				if ( false === $scheduled && false === wp_next_scheduled( Ks_Concierge_Cache::CRON_HOOK ) ) {
					// Every candidate failed and the hook is genuinely unscheduled.
					// Saying "we applied daily" here would be a false reassurance:
					// indexing has actually stopped, so say so.
					add_settings_error(
						'ks_concierge',
						'ks_concierge_cron_failed',
						__( '自動更新の予約に失敗しました。インデックスが更新されなくなっています。WP-Cron が無効化されていないか確認し、インデックスタブの「今すぐ再構築」で手動更新してください。', 'kashiwazaki-seo-concierge' ),
						'error'
					);
				} else {
					$values['reindex_interval'] = $fallback;
					Ks_Concierge_Settings::update( $values );
					add_settings_error(
						'ks_concierge',
						'ks_concierge_bad_interval',
						sprintf(
							/* translators: %s: the interval actually applied. */
							__( '選んだ更新間隔はこのサイトで使えないため、「%s」で設定しました。', 'kashiwazaki-seo-concierge' ),
							$fallback
						),
						'warning'
					);
				}
			}
		}

		// Exclusion rules changed: re-apply to already-indexed pages and refresh the
		// search index immediately, so adding/removing a path rule takes effect
		// without waiting for the next full reindex.
		if ( $values['exclude_rules'] !== $current['exclude_rules'] ) {
			( new Ks_Concierge_Cache() )->apply_exclude_rules();
		}

		// Reachability check turned off: restore pages demoted to 'unreachable' to
		// 'active' so they re-enter search (the recovery probe no longer runs).
		$reach_was_on = ! isset( $current['reachability_check'] ) || ! empty( $current['reachability_check'] );
		if ( isset( $values['reachability_check'] ) && $reach_was_on && empty( $values['reachability_check'] ) ) {
			( new Ks_Concierge_Cache() )->restore_unreachable();
		}

		add_settings_error( 'ks_concierge', 'saved', __( '設定を保存しました。', 'kashiwazaki-seo-concierge' ), 'updated' );
	}

	/**
	 * Sanitize a textarea into an array of trimmed lines.
	 *
	 * @param string $raw Raw textarea content.
	 * @return string[]
	 */
	protected function sanitize_lines( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
			$line = sanitize_text_field( $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Render the settings page with tabs.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array(
			'general'   => __( '一般', 'kashiwazaki-seo-concierge' ),
			'ai'        => __( 'AI・モデル', 'kashiwazaki-seo-concierge' ),
			'index'     => __( 'インデックス', 'kashiwazaki-seo-concierge' ),
			'display'   => __( '表示', 'kashiwazaki-seo-concierge' ),
			'privacy'   => __( 'プライバシー・安全', 'kashiwazaki-seo-concierge' ),
			'analytics' => __( '分析', 'kashiwazaki-seo-concierge' ),
			'sandbox'   => __( 'サンドボックス', 'kashiwazaki-seo-concierge' ),
			'manual'    => __( '説明書', 'kashiwazaki-seo-concierge' ),
		);
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'general';
		}
		$s = Ks_Concierge_Settings::all();
		?>
		<div class="wrap ks-concierge-admin">
			<style>
				.ks-concierge-admin .ks-help{position:relative;display:inline-block;margin-left:6px;vertical-align:middle;cursor:help}
				.ks-concierge-admin .ks-help-mark{display:inline-flex;align-items:center;justify-content:center;width:17px;height:17px;border-radius:50%;background:#2271b1;color:#fff;font-size:11px;font-weight:700;line-height:1}
				.ks-concierge-admin .ks-help-bubble{position:absolute;left:calc(100% + 12px);top:50%;transform:translateY(-50%);width:300px;max-width:min(50vw,420px);background:#1d2327;color:#fff;font-size:12px;font-weight:400;line-height:1.6;padding:9px 12px;border-radius:6px;box-shadow:0 4px 18px rgba(0,0,0,.3);opacity:0;visibility:hidden;transition:opacity .12s;z-index:100001;white-space:normal;text-align:left}
				.ks-concierge-admin .ks-help-bubble:after{content:"";position:absolute;right:100%;top:50%;transform:translateY(-50%);border:6px solid transparent;border-right-color:#1d2327}
				.ks-concierge-admin .ks-help:hover .ks-help-bubble,.ks-concierge-admin .ks-help:focus .ks-help-bubble{opacity:1;visibility:visible}
				.ks-concierge-admin .form-table th{position:relative}
			</style>
			<h1>Kashiwazaki SEO Concierge</h1>
			<?php settings_errors( 'ks_concierge' ); ?>
			<?php
			// Surface the last AI failure. A bad key or endpoint otherwise shows up
			// only as the visitor-facing "no page found" reply, with no clue here.
			$role_labels = array(
				'embed' => __( '検索AI', 'kashiwazaki-seo-concierge' ),
				'chat'  => __( '回答AI', 'kashiwazaki-seo-concierge' ),
			);
			foreach ( $role_labels as $err_role => $role_label ) :
				$last = Ks_Concierge_OpenAI::last_error( $err_role );
				if ( ! $last ) {
					continue;
				}
				?>
				<div class="notice notice-error"><p>
					<?php
					printf(
						/* translators: 1: role label, 2: provider id, 3: model name, 4: local time, 5: error message. */
						esc_html__( '%1$s（%2$s / %3$s）の呼び出しが失敗しています。%4$s：%5$s', 'kashiwazaki-seo-concierge' ),
						esc_html( $role_label ),
						esc_html( isset( $last['provider'] ) ? $last['provider'] : '' ),
						esc_html( isset( $last['model'] ) ? $last['model'] : '' ),
						esc_html( isset( $last['time'] ) ? wp_date( 'Y-m-d H:i', (int) $last['time'] ) : '' ),
						esc_html( isset( $last['message'] ) ? $last['message'] : '' )
					);
					?>
					<br><?php echo esc_html( self::error_advice( isset( $last['code'] ) ? (string) $last['code'] : '' ) ); ?>
				</p></div>
			<?php endforeach; ?>
			<?php
			// The saved model was changed by an upgrade, not by the administrator.
			$replaced = get_option( Ks_Concierge_Settings::MODEL_REPLACED_KEY, array() );
			if ( is_array( $replaced ) && ! empty( $replaced['from'] ) && ! empty( $replaced['to'] ) ) :
				?>
				<div class="notice notice-info"><p>
					<?php
					printf(
						/* translators: 1: previous model name, 2: new model name. */
						esc_html__( '回答AIのモデルを %1$s から %2$s に変更しました。%1$s は 2027年1月14日に OpenAI での提供が終わり、そのままでは回答できなくなるためです。別のモデルを使う場合は「AI・モデル」タブで変更してください（このタブを保存すると、この表示は消えます）。', 'kashiwazaki-seo-concierge' ),
						esc_html( $replaced['from'] ),
						esc_html( $replaced['to'] )
					);
					?>
				</p></div>
				<?php
			endif;

			// A strict origin check that refuses everyone looks, from here, exactly
			// like everything working: the widget simply never answers. Surface it.
			$origin_refused = get_option( 'ks_concierge_origin_refused', array() );
			if ( is_array( $origin_refused ) && ! empty( $origin_refused['origin'] ) && ( time() - (int) $origin_refused['time'] ) < DAY_IN_SECONDS ) :
				?>
				<div class="notice notice-warning is-dismissible"><p>
					<?php
					printf(
						/* translators: 1: refused origin, 2: expected origins. */
						esc_html__( 'ウィジェットからのリクエストを拒否しました（送信元 %1$s、想定 %2$s）。サイトアドレスの設定と実際の配信URLが食い違っている可能性があります。', 'kashiwazaki-seo-concierge' ),
						esc_html( $origin_refused['origin'] ),
						esc_html( isset( $origin_refused['expected'] ) ? $origin_refused['expected'] : '' )
					);
					?>
				</p></div>
				<?php
			endif;

			// The provider billed without reporting token counts, so the figures on
			// the usage screen are this plugin's estimate rather than a measurement.
			$unmetered = Ks_Concierge_OpenAI::last_error( 'unmetered' );
			if ( $unmetered && ( time() - (int) $unmetered['time'] ) < DAY_IN_SECONDS ) :
				?>
				<div class="notice notice-warning is-dismissible"><p>
					<?php esc_html_e( '接続先が使用トークン数を返さないため、利用量と料金は当プラグインの概算です。上限に達した場合は、実際の請求額と差がある可能性があります。', 'kashiwazaki-seo-concierge' ); ?>
				</p></div>
				<?php
			endif;

			// A page that cannot be embedded is not a provider failure: the key,
			// the endpoint and the model are all fine, one specific URL has no
			// usable text. Shown separately so its advice points at the page.
			$page_err = Ks_Concierge_OpenAI::last_error( 'embed_page' );
			if ( $page_err ) :
				?>
				<div class="notice notice-warning is-dismissible"><p>
					<?php
					printf(
						/* translators: 1: local time, 2: page URL, 3: reason. */
						esc_html__( '%1$s：%2$s を検索データに追加できませんでした。%3$s', 'kashiwazaki-seo-concierge' ),
						esc_html( isset( $page_err['time'] ) ? wp_date( 'Y-m-d H:i', (int) $page_err['time'] ) : '' ),
						esc_html( isset( $page_err['url'] ) ? $page_err['url'] : '' ),
						esc_html( isset( $page_err['message'] ) ? $page_err['message'] : '' )
					);
					?>
					<br><?php esc_html_e( 'このページは再試行の対象から一時的に外しました。インデックスタブの除外ルールで恒久的に除外できます。', 'kashiwazaki-seo-concierge' ); ?>
				</p></div>
			<?php endif; ?>
			<?php if ( ! Ks_Concierge_OpenAI::has_key( 'embed' ) || ! Ks_Concierge_OpenAI::has_key( 'chat' ) ) : ?>
				<div class="notice notice-warning"><p>
					<?php
					printf(
						/* translators: %s: AI/model settings tab link. */
						esc_html__( 'ページ検索用AI または 回答生成用AI の APIキーが未設定です。%s で設定するまで回答を生成できません（Ollama ローカルはキー不要）。', 'kashiwazaki-seo-concierge' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=ai' ) ) . '">' . esc_html__( 'AI・モデル', 'kashiwazaki-seo-concierge' ) . '</a>'
					);
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( Ks_Concierge_Settings::custom_base_missing( 'embed' ) || Ks_Concierge_Settings::custom_base_missing( 'chat' ) ) : ?>
				<div class="notice notice-error"><p>
					<?php
					printf(
						/* translators: %s: AI/model settings tab link. */
						esc_html__( 'カスタム (OpenAI互換) の接続先URLが未設定のため、AI呼び出しを停止しています。%s で接続先URLを入力してください。', 'kashiwazaki-seo-concierge' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=ai' ) ) . '">' . esc_html__( 'AI・モデル', 'kashiwazaki-seo-concierge' ) . '</a>'
					);
					?>
				</p></div>
			<?php endif; ?>
			<?php
			$ks_last_index = (int) get_option( 'ks_concierge_last_reindex', 0 );
			if ( ! $ks_last_index ) :
				?>
				<div class="notice notice-info"><p>
					<?php
					printf(
						/* translators: %s: index tab link. */
						esc_html__( 'インデックスがまだ構築されていません。%s で「今すぐ再構築」を実行してください。', 'kashiwazaki-seo-concierge' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=index' ) ) . '">' . esc_html__( 'インデックス', 'kashiwazaki-seo-concierge' ) . '</a>'
					);
					?>
				</p></div>
			<?php endif; ?>
			<?php
			// A manual rebuild processes one batch inline and hands the rest to cron,
			// so this cannot claim completion: on a site with hundreds of pages most
			// of them are still unprocessed at this moment. Report what actually
			// happened, and where the remaining progress can be seen.
			if ( isset( $_GET['reindexed'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$reindex_state = get_option( Ks_Concierge_Cache::STATE_KEY, array() );
				$still_running = is_array( $reindex_state ) && ! empty( $reindex_state['active'] );
				?>
				<div class="notice notice-<?php echo $still_running ? 'info' : 'success'; ?> is-dismissible"><p>
					<?php
					if ( $still_running ) {
						esc_html_e( 'インデックスの再構築を開始しました。残りはバックグラウンドで順次処理します（このタブの「インデックスの状態」で進捗を確認できます）。', 'kashiwazaki-seo-concierge' );
					} else {
						esc_html_e( 'インデックスの再構築が完了しました。', 'kashiwazaki-seo-concierge' );
					}
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['linkcheck'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'リンク到達性チェックを開始しました（バックグラウンドで順次実行します）。', 'kashiwazaki-seo-concierge' ); ?></p></div>
			<?php endif; ?>

			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=' . $key ) ); ?>" class="nav-tab <?php echo $active === $key ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</h2>

			<?php if ( 'manual' === $active ) : ?>
				<?php $this->render_manual(); ?>
			<?php elseif ( 'analytics' === $active ) : ?>
				<?php $this->render_analytics(); ?>
			<?php elseif ( 'sandbox' === $active ) : ?>
				<?php $this->render_sandbox(); ?>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=' . $active ) ); ?>">
					<?php wp_nonce_field( 'ks_concierge_save_settings', self::NONCE_NAME ); ?>
					<input type="hidden" name="ks_active_tab" value="<?php echo esc_attr( $active ); ?>" />
					<?php $this->render_tab( $active, $s ); ?>
					<?php submit_button( __( '設定を保存', 'kashiwazaki-seo-concierge' ) ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the beginner-friendly manual tab.
	 *
	 * @return void
	 */
	protected function render_manual() {
		$ai_url    = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=ai' );
		$index_url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=index' );
		?>
		<style>
			.ks-manual{max-width:880px}
			.ks-manual .ks-sec{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:4px 22px 18px;margin:0 0 18px;box-shadow:0 1px 1px rgba(0,0,0,.04)}
			.ks-manual .ks-sec>h2{font-size:15px;margin:16px 0 10px;padding-bottom:8px;border-bottom:2px solid #f0f0f1;display:flex;align-items:center;gap:8px}
			.ks-manual .ks-sec>h2 .ks-ico{font-size:18px}
			.ks-manual p{line-height:1.85;margin:.4em 0}
			.ks-manual .ks-flow{display:flex;gap:10px;flex-wrap:wrap;align-items:stretch;margin:6px 0}
			.ks-manual .ks-flow .ks-box{flex:1;min-width:240px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;padding:12px 14px}
			.ks-manual .ks-flow .ks-arrow{align-self:center;font-size:22px;color:#8c8f94}
			.ks-manual .ks-box b{display:block;margin-bottom:4px;color:#1d2327}
			.ks-manual ol.ks-steps{counter-reset:step;list-style:none;margin:6px 0;padding:0}
			.ks-manual ol.ks-steps>li{position:relative;padding:12px 14px 12px 52px;margin:0 0 10px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;line-height:1.8}
			.ks-manual ol.ks-steps>li:before{counter-increment:step;content:counter(step);position:absolute;left:14px;top:12px;width:26px;height:26px;border-radius:50%;background:#2271b1;color:#fff;font-weight:600;text-align:center;line-height:26px}
			.ks-manual table.ks-tbl{border-collapse:collapse;width:100%;margin:6px 0}
			.ks-manual table.ks-tbl th,.ks-manual table.ks-tbl td{border:1px solid #dcdcde;padding:8px 12px;text-align:left;vertical-align:top;font-size:13px}
			.ks-manual table.ks-tbl th{background:#f6f7f7;white-space:nowrap;width:150px}
			.ks-manual .ks-note{border-left:4px solid #72aee6;background:#f0f6fc;padding:10px 14px;border-radius:0 4px 4px 0;margin:6px 0}
			.ks-manual .ks-warn{border-left:4px solid #dba617;background:#fcf9e8;padding:10px 14px;border-radius:0 4px 4px 0;margin:6px 0}
			.ks-manual dl.ks-ts{margin:4px 0}
			.ks-manual dl.ks-ts dt{font-weight:600;margin:10px 0 2px}
			.ks-manual dl.ks-ts dd{margin:0 0 0 1.2em;color:#50575e}
		</style>
		<div class="ks-manual">
			<div class="ks-sec">
				<h2><span class="ks-ico">📘</span><?php esc_html_e( 'このプラグインは何ができる？', 'kashiwazaki-seo-concierge' ); ?></h2>
				<p><?php esc_html_e( 'サイト訪問者が入力した質問に対して、あなたのサイトの内容をもとにAIが自動で回答するチャットボットです。「サイト内検索＋AI回答」を組み合わせた案内役（コンシェルジュ）と考えてください。', 'kashiwazaki-seo-concierge' ); ?></p>
			</div>

			<div class="ks-sec">
				<h2><span class="ks-ico">⚙️</span><?php esc_html_e( '仕組み（2つのAIが連携）', 'kashiwazaki-seo-concierge' ); ?></h2>
				<div class="ks-flow">
					<div class="ks-box"><b><?php esc_html_e( '① ページ検索用AI', 'kashiwazaki-seo-concierge' ); ?></b><?php esc_html_e( '質問に関係するページをサイト内から探します。事前に全ページを「検索データ（索引）」に変換しておきます。', 'kashiwazaki-seo-concierge' ); ?></div>
					<div class="ks-arrow">→</div>
					<div class="ks-box"><b><?php esc_html_e( '② 回答生成用AI', 'kashiwazaki-seo-concierge' ); ?></b><?php esc_html_e( '見つかったページの内容をもとに、人間向けの回答文を作ります。', 'kashiwazaki-seo-concierge' ); ?></div>
				</div>
				<div class="ks-note"><?php esc_html_e( 'この2つは別々のAIサービスを指定できます（例：検索＝OpenAI、回答＝GLM や Ollama Cloud）。', 'kashiwazaki-seo-concierge' ); ?></div>
			</div>

			<div class="ks-sec">
				<h2><span class="ks-ico">🚀</span><?php esc_html_e( '使い始める3ステップ', 'kashiwazaki-seo-concierge' ); ?></h2>
				<ol class="ks-steps">
					<li><?php printf( wp_kses( /* translators: %s: AI tab link */ __( '<a href="%s">AI・モデル</a>タブで、使うAIサービスとAPIキーを設定します（Ollamaローカルはキー不要）。', 'kashiwazaki-seo-concierge' ), array( 'a' => array( 'href' => array() ) ) ), esc_url( $ai_url ) ); ?></li>
					<li><?php esc_html_e( '一般タブで、サイトマップのURL（索引する対象ページの一覧）を設定します。', 'kashiwazaki-seo-concierge' ); ?></li>
					<li><?php printf( wp_kses( /* translators: %s: index tab link */ __( '<a href="%s">インデックス</a>タブで「今すぐ再構築」を1回押します。これで全ページの検索データが作られます（最初の1回だけ。以後は自動更新）。', 'kashiwazaki-seo-concierge' ), array( 'a' => array( 'href' => array() ) ) ), esc_url( $index_url ) ); ?></li>
				</ol>
			</div>

			<div class="ks-sec">
				<h2><span class="ks-ico">🗂️</span><?php esc_html_e( '各タブの役割', 'kashiwazaki-seo-concierge' ); ?></h2>
				<table class="ks-tbl">
					<tr><th><?php esc_html_e( '一般', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( '基本動作とサイトマップなど索引対象の設定。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'AI・モデル', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( '検索AI・回答AIのプロバイダ／APIキー／モデルの設定。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'インデックス', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( '検索データの作成・更新（今すぐ再構築／自動更新間隔／除外ルール）。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
					<tr><th><?php esc_html_e( '表示', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( 'チャットボットの見た目・文言・表示位置。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'プライバシー・安全', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( '個人情報の扱いと、1日の上限金額・問合せ回数（暴走課金の防止）。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
					<tr><th><?php esc_html_e( '分析', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( 'よく聞かれた質問・回答できなかった質問などの確認。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'サンドボックス', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( '公開せず管理画面上で質問を試して動作確認。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
				</table>
			</div>

			<div class="ks-sec">
				<h2><span class="ks-ico">🤖</span><?php esc_html_e( 'どのAIを選べばいい？', 'kashiwazaki-seo-concierge' ); ?></h2>
				<table class="ks-tbl">
					<tr><th><?php esc_html_e( '検索（埋め込み）', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( 'OpenAI が安価で確実（例 text-embedding-3-small。大量ページでも数円程度）。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
					<tr><th><?php esc_html_e( '回答（チャット）', 'kashiwazaki-seo-concierge' ); ?></th><td><?php esc_html_e( 'OpenAI / GLM(Z.AI) / Ollama Cloud から選択（各自のアカウントのAPIキー）。応答の速さはサービスにより異なります。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
				</table>
				<div class="ks-warn"><?php esc_html_e( '注意：GLMのコーディングプランと Ollama Cloud は「回答」専用で、埋め込み（検索）には使えません。検索はOpenAIなどの埋め込み対応サービスが必要です。', 'kashiwazaki-seo-concierge' ); ?></div>
			</div>

			<div class="ks-sec">
				<h2><span class="ks-ico">💰</span><?php esc_html_e( '料金が心配なときは', 'kashiwazaki-seo-concierge' ); ?></h2>
				<p><?php esc_html_e( '「プライバシー・安全」タブで、1日・1か月の上限金額（USD）と、API問合せ回数の上限を設定できます。上限に達すると、それ以上はAIへ送信されず自動で停止するので、想定外の高額請求を防げます。', 'kashiwazaki-seo-concierge' ); ?></p>
			</div>

			<div class="ks-sec">
				<h2><span class="ks-ico">🔧</span><?php esc_html_e( 'うまく動かないとき', 'kashiwazaki-seo-concierge' ); ?></h2>
				<dl class="ks-ts">
					<dt><?php esc_html_e( '「該当するページが見つかりませんでした」と出る', 'kashiwazaki-seo-concierge' ); ?></dt>
					<dd><?php esc_html_e( '① 索引がまだ作られていない（インデックスタブで再構築）／② 回答AIのキー未設定や接続不可（AI・モデルタブを確認）。', 'kashiwazaki-seo-concierge' ); ?></dd>
					<dt><?php esc_html_e( 'APIキー未設定の警告が出る', 'kashiwazaki-seo-concierge' ); ?></dt>
					<dd><?php esc_html_e( 'AI・モデルタブで検索AI・回答AIそれぞれにキーを入れてください（Ollamaローカルは不要）。', 'kashiwazaki-seo-concierge' ); ?></dd>
					<dt><?php esc_html_e( '設定後の動作確認', 'kashiwazaki-seo-concierge' ); ?></dt>
					<dd><?php esc_html_e( 'サンドボックスタブで実際に質問して、回答が出るか確認してください。', 'kashiwazaki-seo-concierge' ); ?></dd>
				</dl>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a settings tab body.
	 *
	 * @param string $tab Tab key.
	 * @param array  $s   Settings.
	 * @return void
	 */
	protected function render_tab( $tab, $s ) {
		echo '<table class="form-table" role="presentation">';
		switch ( $tab ) {
			case 'general':
				$this->field_text( 'sitemap_url', __( 'サイトマップのURL', 'kashiwazaki-seo-concierge' ), $s['sitemap_url'], '', __( '索引する対象ページの一覧（sitemap.xml）のURL。WordPressなら通常 https://サイト名/wp-sitemap.xml です。ここに載っているページがチャットの検索対象になります。', 'kashiwazaki-seo-concierge' ) );
				$this->field_text( 'llms_txt_url', __( 'llms.txt のURL（任意）', 'kashiwazaki-seo-concierge' ), $s['llms_txt_url'], '', __( 'AI向けのページ一覧ファイル「llms.txt」がある場合のURL。無ければ空欄でOKです。', 'kashiwazaki-seo-concierge' ) );
				$this->field_checkbox( 'llms_txt_enabled', __( 'llms.txt も読み込む', 'kashiwazaki-seo-concierge' ), $s['llms_txt_enabled'], __( '上のllms.txtも索引対象に含めるか。通常はサイトマップだけで十分なので、無効のままで構いません。', 'kashiwazaki-seo-concierge' ) );
				break;
			case 'ai':
				$chat_provider_opts  = array(
					'openai' => 'OpenAI',
					'zai'    => 'GLM (Z.AI)',
					'ollama' => 'Ollama Cloud',
					'custom' => __( 'カスタム (OpenAI互換)', 'kashiwazaki-seo-concierge' ),
				);
				// Embeddings dropdown only lists providers that actually serve an
				// embeddings endpoint. GLM (coding plan) and Ollama Cloud do not.
				$embed_provider_opts = array(
					'openai' => 'OpenAI',
					'custom' => __( 'カスタム (OpenAI互換)', 'kashiwazaki-seo-concierge' ),
				);

				echo '<tr><td colspan="2"><p class="description">' . esc_html__( '「検索AI」が質問に関係するページを探し、「回答AI」がその内容から回答文を作ります。2つは別々のサービスを指定できます。各項目の「?」マークにカーソルを合わせると説明が出ます。', 'kashiwazaki-seo-concierge' ) . '</p></td></tr>';

				echo '<tr><td colspan="2"><hr><strong>' . esc_html__( '① 検索AI（質問に関係するページを探す）', 'kashiwazaki-seo-concierge' ) . '</strong></td></tr>';
				$this->field_select( 'embed_provider', __( '検索AI：使うサービス', 'kashiwazaki-seo-concierge' ), $s['embed_provider'], $embed_provider_opts, __( '関連ページを探す検索AIに使うサービス。OpenAIが安価で確実です（GLMやOllama Cloudは検索には使えません）。', 'kashiwazaki-seo-concierge' ) );
				$this->field_text( 'embed_api_base', __( '検索AI：接続先URL', 'kashiwazaki-seo-concierge' ), (string) $s['embed_api_base'], ( 'custom' === $s['embed_provider'] ) ? '' : Ks_Concierge_Settings::provider_default_base( $s['embed_provider'], 'embed' ), __( '検索AIの接続先。OpenAI なら空欄でOK（既定URLが自動で使われ、今後サービス側の既定URLが変わっても追従します）。カスタム (OpenAI互換) では必須です。https:// から始まるURLを入力してください。', 'kashiwazaki-seo-concierge' ) );
				$this->field_password( 'embed_api_key', __( '検索AI：APIキー', 'kashiwazaki-seo-concierge' ), Ks_Concierge_Settings::has_stored_key( 'embed' ), __( '検索AIサービスのAPIキー。各自のアカウントで取得して貼り付けます。キーは上で選んだサービスごとに保存されるので、サービスを切り替えたら、そのサービスのキーを一度入力してください。安全のため保存後は表示されません（入力した時だけ更新されます）。', 'kashiwazaki-seo-concierge' ) );
				$this->field_model( 'embeddings_model', __( '検索AI：モデル名', 'kashiwazaki-seo-concierge' ), $s['embeddings_model'], 'embed', __( '使う埋め込みモデルの名前。「モデル一覧を取得」を押すと、選んだサービスの埋め込みモデルだけを取り寄せて選べます。OpenAIなら text-embedding-3-small（安価・推奨）または text-embedding-3-large（高精度）。モデルを変えたら下の「次元数」も合わせてください（-small は 1536、-large は 3072）。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'embeddings_dims', __( '検索AI：次元数', 'kashiwazaki-seo-concierge' ), $s['embeddings_dims'], __( '検索データの精細さ（ベクトルの次元数）。OpenAIの3系のみ変更可。通常は既定のままでOKです。', 'kashiwazaki-seo-concierge' ) );

				echo '<tr><td colspan="2"><hr><strong>' . esc_html__( '② 回答AI（見つけたページから回答文を作る）', 'kashiwazaki-seo-concierge' ) . '</strong></td></tr>';
				$this->field_select( 'chat_provider', __( '回答AI：使うサービス', 'kashiwazaki-seo-concierge' ), $s['chat_provider'], $chat_provider_opts, __( '回答文を作る回答AIに使うサービス。OpenAI・GLM・Ollama Cloud などから選べます。', 'kashiwazaki-seo-concierge' ) );
				$this->field_text( 'chat_api_base', __( '回答AI：接続先URL', 'kashiwazaki-seo-concierge' ), (string) $s['chat_api_base'], ( 'custom' === $s['chat_provider'] ) ? '' : Ks_Concierge_Settings::provider_default_base( $s['chat_provider'], 'chat' ), __( '回答AIの接続先。OpenAI・GLM・Ollama Cloud なら空欄でOK（既定URLが自動で使われ、今後変わっても追従します）。カスタム (OpenAI互換) では必須です。ローカルの Ollama は http://localhost:11434/v1 のように入力します。', 'kashiwazaki-seo-concierge' ) );
				$this->field_password( 'chat_api_key', __( '回答AI：APIキー', 'kashiwazaki-seo-concierge' ), Ks_Concierge_Settings::has_stored_key( 'chat' ), __( '回答AIサービスのAPIキー。ローカルOllama以外は必須です。キーは上で選んだサービスごとに保存されるので、サービスを切り替えたら、そのサービスのキーを一度入力してください。保存後は表示されません（入力した時だけ更新）。', 'kashiwazaki-seo-concierge' ) );
				$this->field_model( 'chat_model', __( '回答AI：モデル名', 'kashiwazaki-seo-concierge' ), $s['chat_model'], 'chat', __( '使うモデルの名前。「モデル一覧を取得」を押すと、保存済みのサービス・APIキーで現在使えるモデルを取り寄せて選べます（OpenAI・GLM・Ollama Cloud 共通）。一覧にない名前を直接入力することもできます。OpenAIなら gpt-6-luna（安価・高速）が無難です。', 'kashiwazaki-seo-concierge' ) );
				$this->field_select( 'chat_structured_mode', __( '回答の出力形式（上級者向け）', 'kashiwazaki-seo-concierge' ), $s['chat_structured_mode'], array(
					'auto'        => __( '自動（おすすめ）', 'kashiwazaki-seo-concierge' ),
					'json_schema' => 'json_schema (strict)',
					'json_object' => 'json_object',
					'none'        => __( 'なし（プロンプト整形のみ）', 'kashiwazaki-seo-concierge' ),
				), __( 'AIにJSON形式で回答させる方式。通常は「自動」のままでOKです。特殊なAPIで不具合が出る時だけ変更します。', 'kashiwazaki-seo-concierge' ) );

				echo '<tr><td colspan="2"><hr><strong>' . esc_html__( '③ 詳細設定（通常は変更不要）', 'kashiwazaki-seo-concierge' ) . '</strong></td></tr>';
				$this->field_number( 'candidate_count', __( '検索する候補ページ数', 'kashiwazaki-seo-concierge' ), $s['candidate_count'], __( '1回の質問で探す関連ページの最大数（1〜20）。多いほど精度が上がる可能性がありますが、コストと時間も少し増えます。既定は10。', 'kashiwazaki-seo-concierge' ) );
				$this->field_textarea( 'system_prompt', __( 'AIへの指示文（任意）', 'kashiwazaki-seo-concierge' ), $s['system_prompt'], __( '回答AIの口調や方針を指定する文。空欄なら、丁寧な案内役として既定の動きをします。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'custom_embed_price_in', __( 'カスタム検索AIの入力単価（上級者）', 'kashiwazaki-seo-concierge' ), $s['custom_embed_price_in'], __( '「カスタム」プロバイダを使う場合の、検索AI入力料金（100万トークンあたりUSD）。コスト計算用。OpenAI等を使うなら0のままでOK。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'custom_chat_price_in', __( 'カスタム回答AIの入力単価（上級者）', 'kashiwazaki-seo-concierge' ), $s['custom_chat_price_in'], __( '「カスタム」プロバイダの回答AI入力料金（100万トークンあたりUSD）。OpenAI等を使うなら0のままでOK。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'custom_chat_price_out', __( 'カスタム回答AIの出力単価（上級者）', 'kashiwazaki-seo-concierge' ), $s['custom_chat_price_out'], __( '「カスタム」プロバイダの回答AI出力料金（100万トークンあたりUSD）。OpenAI等を使うなら0のままでOK。', 'kashiwazaki-seo-concierge' ) );
				echo '<tr><td colspan="2"><p class="description">' . esc_html__( 'カスタムプロバイダで単価が0（未設定）の場合は、プライバシー・安全タブのトークン上限が課金の歯止めとして適用されます。', 'kashiwazaki-seo-concierge' ) . '</p></td></tr>';
				break;
			case 'index':
				// render_tab() opened a form-table before the switch. Close it (the
				// "状態" block below is not a form-table) and reopen one for "設定".
				echo '</table>';

				$cache        = new Ks_Concierge_Cache();
				$counts       = $cache->status_counts();
				$broken_total = (int) $counts['unreachable'] + (int) $counts['broken'];

				// ── 状態 ──
				echo '<h2 class="title" style="font-size:1.1em;margin:1em 0 .3em;">' . esc_html__( 'インデックスの状態', 'kashiwazaki-seo-concierge' ) . '</h2>';
				$last = (int) get_option( 'ks_concierge_last_reindex', 0 );
				echo '<p>' . esc_html__( '最終更新:', 'kashiwazaki-seo-concierge' ) . ' ' . ( $last ? esc_html( gmdate( 'Y-m-d H:i', $last ) . ' UTC' ) : '—' ) . '</p>';
				echo '<p style="font-size:1.05em;">' . sprintf(
					/* translators: 1: searchable, 2: excluded, 3: link-broken (unreachable+broken), 4: total. */
					esc_html__( '検索対象 %1$s ・ 除外 %2$s ・ リンク切れ %3$s （全 %4$s）', 'kashiwazaki-seo-concierge' ),
					'<strong>' . esc_html( number_format_i18n( $counts['active'] ) ) . '</strong>',
					esc_html( number_format_i18n( $counts['excluded'] ) ),
					'<strong>' . esc_html( number_format_i18n( $broken_total ) ) . '</strong>',
					esc_html( number_format_i18n( $counts['total'] ) )
				) . '</p>';
				echo '<p class="description">' . esc_html__( '「検索対象」だけが回答に使われます。', 'kashiwazaki-seo-concierge' ) . '</p>';

				// 操作（nonce 付きリンク。入れ子 <form> は不可なので <a> で）
				$reindex_url   = wp_nonce_url( admin_url( 'admin-post.php?action=ks_concierge_reindex_now' ), 'ks_concierge_reindex_now' );
				$linkcheck_url = wp_nonce_url( admin_url( 'admin-post.php?action=ks_concierge_check_links_now' ), 'ks_concierge_check_links_now' );
				// アクションは縦に1行ずつ。各ボタンの直後に「?」を置くことで、どちらの
				// 説明かが一目で分かる（横並びだと「?」がボタン間で曖昧になる）。
				echo '<p style="margin:.4em 0;">';
				echo '<a href="' . esc_url( $reindex_url ) . '" class="button button-secondary">' . esc_html__( '今すぐ再構築', 'kashiwazaki-seo-concierge' ) . '</a>';
				echo $this->help_icon( __( 'サイトマップ／llms.txt から全ページを読み込み直し、検索データ（索引）を作り直します。設定変更や記事更新をすぐ反映したいときに押します。', 'kashiwazaki-seo-concierge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</p>';
				echo '<p style="margin:.4em 0;">';
				echo '<a href="' . esc_url( $linkcheck_url ) . '" class="button button-secondary">' . esc_html__( 'リンクを今すぐチェック', 'kashiwazaki-seo-concierge' ) . '</a>';
				echo $this->help_icon( __( '全ページの到達性を順次確認します。分割実行のため完了まで数分かかる場合があります。', 'kashiwazaki-seo-concierge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</p>';

				// リンク切れ一覧（unreachable + broken、最新50件）
				$unavailable = $cache->get_unavailable_pages( 50 );
				if ( ! empty( $unavailable ) ) {
					$caption = ( $broken_total > count( $unavailable ) )
						/* translators: 1: total link-broken, 2: shown count. */
						? sprintf( esc_html__( 'リンク切れ %1$s 件（最新 %2$s 件を表示）', 'kashiwazaki-seo-concierge' ), esc_html( number_format_i18n( $broken_total ) ), esc_html( number_format_i18n( count( $unavailable ) ) ) )
						/* translators: %s: total link-broken. */
						: sprintf( esc_html__( 'リンク切れ（全 %s 件）', 'kashiwazaki-seo-concierge' ), esc_html( number_format_i18n( $broken_total ) ) );
					echo '<p class="description" style="margin:.5em 0 .2em;">' . $caption . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo '<table class="widefat striped" style="max-width:900px;margin:0 0 8px;"><thead><tr>';
					echo '<th>' . esc_html__( 'ページURL', 'kashiwazaki-seo-concierge' ) . '</th>';
					echo '<th style="width:140px">' . esc_html__( '種別・状態', 'kashiwazaki-seo-concierge' ) . '</th>';
					echo '<th style="width:160px">' . esc_html__( '確認日時', 'kashiwazaki-seo-concierge' ) . '</th></tr></thead><tbody>';
					foreach ( $unavailable as $row ) {
						if ( 'broken' === (string) $row->status ) {
							$kind = esc_html__( 'ソースから消失', 'kashiwazaki-seo-concierge' );
						} else {
							$kind = ( null !== $row->http_status ) ? esc_html( (string) (int) $row->http_status ) : esc_html__( 'エラー', 'kashiwazaki-seo-concierge' );
						}
						echo '<tr><td><a href="' . esc_url( $row->url ) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr( $row->url ) . '">' . esc_html( $this->short_url( $row->url ) ) . '</a></td>';
						echo '<td>' . $kind . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						echo '<td>' . esc_html( $row->http_checked_at ? $row->http_checked_at . ' UTC' : '—' ) . '</td></tr>';
					}
					echo '</tbody></table>';
				}

				// ── 設定 ──（form-table 一本化。長い説明はツールチップへ）
				echo '<h2 class="title" style="font-size:1.1em;margin:1.5em 0 .3em;">' . esc_html__( '設定', 'kashiwazaki-seo-concierge' ) . '</h2>';
				echo '<table class="form-table" role="presentation">';
				$this->field_select( 'reindex_interval', __( '自動更新の間隔', 'kashiwazaki-seo-concierge' ), $s['reindex_interval'], array(
					'hourly'     => __( '毎時', 'kashiwazaki-seo-concierge' ),
					'twicedaily' => __( '1日2回', 'kashiwazaki-seo-concierge' ),
					'daily'      => __( '毎日', 'kashiwazaki-seo-concierge' ),
					'weekly'     => __( '毎週', 'kashiwazaki-seo-concierge' ),
				), __( 'サイト内容を取り込み直す頻度。通常は毎日でOK。即時反映は「今すぐ再構築」。低トラフィックのサイトはサーバー実cron（DISABLE_WP_CRON）を推奨。', 'kashiwazaki-seo-concierge' ) );
				$this->field_textarea( 'exclude_rules', __( '検索から除外するURL', 'kashiwazaki-seo-concierge' ), $s['exclude_rules'], __( '検索から外したいURLの一部を1行ずつ。例：/tag/ や /category/。保存で即反映。', 'kashiwazaki-seo-concierge' ) );
				$this->field_textarea( 'priority_rules', __( '優先して表示するURL', 'kashiwazaki-seo-concierge' ), $s['priority_rules'], __( '重要ページのURLの一部を1行ずつ。2つのはたらきがあります。(1) 検索の結果が同点になったとき、ここに登録したページを先に出します（関連度そのものは書き換えません）。(2) 該当ページが見つからなかったときの「代わりの案内」に使います。空欄だとその代替案内は表示されません。保存すると既存のページにも即座に反映します。', 'kashiwazaki-seo-concierge' ) );
				$this->field_checkbox( 'reachability_check', __( 'リンク到達性チェック', 'kashiwazaki-seo-concierge' ), ! empty( $s['reachability_check'] ), __( '見つからない（404）・エラー（403・500・タイムアウト等）のページを回答候補から自動で外します。直れば自動で戻ります。', 'kashiwazaki-seo-concierge' ) );
				break;
			case 'display':
				$this->field_text( 'tab_label', __( 'チャットを開くボタンの文言', 'kashiwazaki-seo-concierge' ), $s['tab_label'], '', __( 'サイト右下に出る開閉ボタンの文字。空欄なら「なにかお探しですか？」が表示されます。', 'kashiwazaki-seo-concierge' ) );
				$this->field_text( 'widget_title', __( 'チャット画面のタイトル', 'kashiwazaki-seo-concierge' ), $s['widget_title'], '', __( 'チャットを開いた時に上部（タイトルバー）に表示される見出し。空欄なら「Kashiwazaki SEO Concierge」が表示されます。', 'kashiwazaki-seo-concierge' ) );
				$this->field_image( 'bot_avatar', __( '回答アイコン画像', 'kashiwazaki-seo-concierge' ), $s['bot_avatar'], __( 'ボットの回答の横に表示するアイコン画像。ロボットのイラストでも、ご自身の顔写真でも自由に設定できます。空欄なら表示されません。', 'kashiwazaki-seo-concierge' ) );
				$this->field_text( 'accent_color', __( 'テーマカラー', 'kashiwazaki-seo-concierge' ), $s['accent_color'], '', __( 'チャットの見た目の色。#1e73be のような「#」付きのカラーコードで指定します。', 'kashiwazaki-seo-concierge' ) );
				$this->field_textarea( 'initial_message', __( '最初に表示するあいさつ', 'kashiwazaki-seo-concierge' ), $s['initial_message'], __( 'チャットを開いた時に、ボットが最初に表示するメッセージです。', 'kashiwazaki-seo-concierge' ) );
				$this->field_textarea( 'suggest_chips', __( '質問の例（クリックで送信・1行に1つ）', 'kashiwazaki-seo-concierge' ), implode( "\n", (array) $s['suggest_chips'] ), __( '入力欄の上に表示する質問例。訪問者がクリックするとその質問が送られます。1行に1つ書きます。', 'kashiwazaki-seo-concierge' ) );
				$this->field_select( 'display_condition', __( 'チャットを表示するページ', 'kashiwazaki-seo-concierge' ), $s['display_condition'], array(
					'all'        => __( '全ページ', 'kashiwazaki-seo-concierge' ),
					'front_page' => __( 'トップページのみ', 'kashiwazaki-seo-concierge' ),
					'singular'   => __( '個別の投稿・固定ページのみ', 'kashiwazaki-seo-concierge' ),
				), __( 'チャットウィジェットを表示するページの範囲。通常は「全ページ」でOKです。', 'kashiwazaki-seo-concierge' ) );
				$this->field_text( 'ga4_measurement_id', __( 'GA4 測定ID（任意）', 'kashiwazaki-seo-concierge' ), $s['ga4_measurement_id'], '', __( 'Googleアナリティクス4で利用状況を計測する場合の測定ID（G-XXXXXXX）。不要なら空欄でOKです。', 'kashiwazaki-seo-concierge' ) );
				break;
			case 'privacy':
				echo '<tr><td colspan="2"><hr><strong>' . esc_html__( '💰 料金の上限（暴走課金の防止）', 'kashiwazaki-seo-concierge' ) . '</strong></td></tr>';
				$this->field_number( 'cost_limit_daily', __( '1日の上限金額（USD）', 'kashiwazaki-seo-concierge' ), $s['cost_limit_daily'], __( '1日にAIへ使う金額の上限（米ドル）。これを超えると自動で停止し、それ以上は課金されません。既定は$5。0にすると無制限（非推奨）。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'cost_limit_monthly', __( '1か月の上限金額（USD）', 'kashiwazaki-seo-concierge' ), $s['cost_limit_monthly'], __( '1か月にAIへ使う金額の上限（米ドル）。超えると自動停止。既定は$50。0で無制限（非推奨）。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'request_limit_daily', __( '1日の問い合わせ回数の上限', 'kashiwazaki-seo-concierge' ), $s['request_limit_daily'], __( '1日にAIへ送るリクエスト数の上限。訪問者の質問だけでなく、インデックス再構築の処理や、失敗したときの再試行も1回として数えます。無限ループなどの暴走を防ぐ保険です。既定は10000。0で無効。', 'kashiwazaki-seo-concierge' ) );
				// The hourly share is derived, not configured, so it is shown here:
				// it fires six times sooner than the daily cap and would otherwise
				// look like the widget refusing for no reason.
				$hourly_div = (int) apply_filters( 'ks_concierge_hourly_divisor', 6 );
				$hourly_div = max( 1, $hourly_div );
				echo '<tr><th>' . esc_html__( '1時間あたりの上限（自動計算）', 'kashiwazaki-seo-concierge' ) . '</th><td>'
					. esc_html( sprintf(
						/* translators: 1: hourly cap, 2: divisor. */
						__( '%1$d 回（1日の上限の 1/%2$d）。短時間の集中アクセスで1日分を使い切らないための上限です。超えた場合は1時間以内に自動で回復します。', 'kashiwazaki-seo-concierge' ),
						(int) ceil( max( 0, (int) $s['request_limit_daily'] ) / $hourly_div ),
						$hourly_div
					) )
					. '</td></tr>';
				$this->field_number( 'request_limit_monthly', __( '1か月の問い合わせ回数の上限', 'kashiwazaki-seo-concierge' ), $s['request_limit_monthly'], __( '1か月にAIへ送る回数の上限。既定は200000。0で無効。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'token_limit_daily', __( '1日のトークン上限（上級者）', 'kashiwazaki-seo-concierge' ), $s['token_limit_daily'], __( '金額で止められない場合の保険。1日のトークン数の上限です。月額定額のサービス（Ollama Cloud など）や料金を自動計算できないサービスでは金額上限が働かないため、「1日の問い合わせ回数の上限」とこの項目が歯止めになります。その場合は両方とも0（無効）にしないでください。OpenAI など従量課金のみを使う場合は0でも構いません。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'token_limit_monthly', __( '1か月のトークン上限（上級者）', 'kashiwazaki-seo-concierge' ), $s['token_limit_monthly'], __( '同上の1か月版。OpenAI等を使うなら0（無効）でOK。', 'kashiwazaki-seo-concierge' ) );

				echo '<tr><td colspan="2"><hr><strong>' . esc_html__( '🛡️ 不正利用・個人情報の対策', 'kashiwazaki-seo-concierge' ) . '</strong></td></tr>';
				$this->field_number( 'rate_limit', __( '連投制限：回数', 'kashiwazaki-seo-concierge' ), $s['rate_limit'], __( '同じ訪問者が短時間に送れる質問の回数上限。いたずらや過剰アクセスを防ぎます。既定は20。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'rate_window', __( '連投制限：時間（秒）', 'kashiwazaki-seo-concierge' ), $s['rate_window'], __( '上の「回数」を数える時間の長さ（秒）。例：60秒のあいだに20回まで、という意味になります。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'max_question_len', __( '質問の最大文字数', 'kashiwazaki-seo-concierge' ), $s['max_question_len'], __( '1回の質問で受け付ける最大の文字数。極端に長い入力を防ぎます。', 'kashiwazaki-seo-concierge' ) );
				$this->field_textarea( 'blocklist', __( '禁止ワード（1行に1語）', 'kashiwazaki-seo-concierge' ), $s['blocklist'], __( 'この語を含む質問には回答しません。NGワードを1行ずつ書きます。', 'kashiwazaki-seo-concierge' ) );
				$this->field_select( 'pii_mode', __( '個人情報が含まれた時の動作', 'kashiwazaki-seo-concierge' ), $s['pii_mode'], array(
					'mask'  => __( '伏字にして送信（完全ではありません）', 'kashiwazaki-seo-concierge' ),
					'block' => __( '送信せず定型文で応答（機微な業種に推奨）', 'kashiwazaki-seo-concierge' ),
				), __( '電話番号やメール等の個人情報が質問に含まれた場合の扱い。伏字＝マスクして送信、送信せず＝AIに送らず定型応答を返します。', 'kashiwazaki-seo-concierge' ) );
				$this->field_number( 'log_retention_days', __( 'ログの保存日数', 'kashiwazaki-seo-concierge' ), $s['log_retention_days'], __( '質問ログを何日間保存するか。過ぎたものは自動で削除されます。保存日数とは別に行数の上限もあり、超えた分は古いものから削除されます。', 'kashiwazaki-seo-concierge' ) );
				$this->field_checkbox( 'consent_required', __( '送信前に同意を求める', 'kashiwazaki-seo-concierge' ), $s['consent_required'], __( '質問をAIに送る前に、訪問者の同意を必須にします。プライバシーを重視するサイト向けです。', 'kashiwazaki-seo-concierge' ) );
				echo '<tr><td colspan="2"><hr><strong>' . esc_html__( '🛡 スパム対策（IP・ブラウザの記録）', 'kashiwazaki-seo-concierge' ) . '</strong></td></tr>';
				$this->field_checkbox( 'log_ip', __( '訪問者のIPアドレスとブラウザを履歴に記録する', 'kashiwazaki-seo-concierge' ), ! empty( $s['log_ip'] ), __( 'スパム特定用にIPとブラウザを記録します。保存日数で自動削除。IPは個人情報のためプライバシーポリシー記載を推奨。', 'kashiwazaki-seo-concierge' ) );
				$this->field_checkbox( 'trust_cloudflare', __( 'Cloudflare 経由のサイト', 'kashiwazaki-seo-concierge' ), ! empty( $s['trust_cloudflare'] ), __( 'Cloudflare 経由のサイトでオン。本当の訪問者IPを記録でき、連投制限も本人単位で効きます。使っていなければオフのまま。', 'kashiwazaki-seo-concierge' ) );
				$this->field_textarea( 'trusted_proxies', __( '信頼するプロキシ（上級者向け・1行に1つ・CIDR可）', 'kashiwazaki-seo-concierge' ), $s['trusted_proxies'], __( 'Cloudflare 以外のプロキシ経由時、その送信元IP/CIDRを記入（例：10.0.0.0/8）。不明なら空欄でOK。', 'kashiwazaki-seo-concierge' ) );
				echo '</table>';
				// The request cap bounds the number of calls, not their cost: a
				// single call can be arbitrarily expensive. So the warning keys on
				// the money and token caps only — leaving those at 0 is unbounded
				// spend even with a request cap in place.
				if ( (float) $s['cost_limit_daily'] <= 0 && (float) $s['cost_limit_monthly'] <= 0
					&& (int) $s['token_limit_daily'] <= 0 && (int) $s['token_limit_monthly'] <= 0 ) {
					echo '<div class="notice notice-warning inline"><p>' . esc_html__( '課金上限がすべて 0（無制限）です。有料プロバイダ利用時は青天井課金のリスクがあります。USD 上限またはトークン上限の設定を推奨します。', 'kashiwazaki-seo-concierge' ) . '</p></div>';
				}
				echo '<p class="description">' . esc_html__( '質問は選択した AI プロバイダへ送信されます。PIIマスクは正規表現ベースの best-effort で完全ではありません。', 'kashiwazaki-seo-concierge' ) . '</p><table class="form-table" role="presentation">';
				break;
		}
		echo '</table>';
	}

	/**
	 * Render the analytics tab.
	 *
	 * @return void
	 */
	protected function render_analytics() {
		$analytics = new Ks_Concierge_Analytics();
		$popular   = $analytics->popular_questions( 10 );
		$gaps      = $analytics->content_gaps( 10 );

		// History controls (read-only navigation; the page itself is capability-gated).
		$per_page    = 20;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$scope       = isset( $_GET['log_scope'] ) ? sanitize_key( wp_unslash( $_GET['log_scope'] ) ) : 'all';
		if ( ! in_array( $scope, array( 'all', 'visitor', 'admin' ), true ) ) {
			$scope = 'all';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page        = isset( $_GET['log_page'] ) ? max( 1, (int) $_GET['log_page'] ) : 1;
		$total       = $analytics->count_logs( $scope );
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		if ( $page > $total_pages ) {
			$page = $total_pages;
		}
		$offset       = ( $page - 1 ) * $per_page;
		$logs         = $analytics->recent_logs( $per_page, $offset, $scope );
		$count_visitor = $analytics->count_logs( 'visitor' );
		$count_admin   = $analytics->count_logs( 'admin' );

		$scope_labels = array(
			'all'     => __( 'すべて', 'kashiwazaki-seo-concierge' ),
			'visitor' => __( '訪問者のみ', 'kashiwazaki-seo-concierge' ),
			'admin'   => __( '管理者テストのみ', 'kashiwazaki-seo-concierge' ),
		);
		?>
		<style>
			.ks-analytics .ks-cards{display:flex;gap:14px;flex-wrap:wrap;margin:6px 0 4px}
			.ks-analytics .ks-card{flex:1;min-width:160px;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 16px}
			.ks-analytics .ks-card b{display:block;font-size:24px;line-height:1.2}
			.ks-analytics .ks-card span{color:#646970;font-size:12px}
			.ks-analytics .ks-subnav{margin:14px 0 6px}
			.ks-analytics .ks-subnav a{display:inline-block;padding:5px 12px;margin-right:6px;border:1px solid #c3c4c7;border-radius:999px;text-decoration:none;color:#1d2327;background:#f6f7f7}
			.ks-analytics .ks-subnav a.active{background:#2271b1;border-color:#2271b1;color:#fff}
			.ks-analytics .ks-badge{display:inline-block;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:600;white-space:nowrap}
			.ks-analytics .ks-badge--visitor{background:#e6f4ea;color:#1e7e34}
			.ks-analytics .ks-badge--admin{background:#fff4e5;color:#b26a00}
			.ks-analytics .ks-badge--ok{background:#e6f4ea;color:#1e7e34}
			.ks-analytics .ks-badge--ng{background:#fde7e9;color:#b32d2e}
			.ks-analytics table.ks-history td{vertical-align:top}
			.ks-analytics .ks-q{font-weight:600}
			.ks-analytics .ks-a{color:#50575e;font-size:12px;margin-top:3px;max-width:520px}
			.ks-analytics .ks-urls{margin-top:5px;display:flex;flex-wrap:wrap;gap:4px 10px}
			.ks-analytics .ks-url{font-size:11px;color:#2271b1;text-decoration:none;background:#f0f6fc;border:1px solid #d2e4f3;border-radius:4px;padding:1px 7px}
			.ks-analytics .ks-url:hover{background:#e5f0fa}
			.ks-analytics .ks-url--clicked{background:#e6f4ea;border-color:#acdcb8;color:#1e7e34;font-weight:600}
			.ks-analytics .ks-time{white-space:nowrap;color:#646970;font-size:12px}
			.ks-analytics .ks-pager{margin:12px 0;display:flex;align-items:center;gap:10px}
			.ks-analytics .ks-history td form{margin:0}
			.ks-analytics .ks-delete{color:#b32d2e;text-decoration:none;cursor:pointer}
			.ks-analytics .ks-delete:hover{color:#8a2424;text-decoration:underline}
			.ks-analytics .ks-log-actions{margin-top:1em;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
			.ks-analytics .ks-clear-logs{color:#b32d2e;border-color:#b32d2e}
			.ks-analytics .ks-clear-logs:hover{background:#fde7e9;color:#8a2424;border-color:#8a2424}
		</style>
		<div class="ks-analytics">
			<div class="ks-cards">
				<div class="ks-card"><b><?php echo esc_html( number_format_i18n( $count_visitor ) ); ?></b><span><?php esc_html_e( '訪問者の質問（実データ）', 'kashiwazaki-seo-concierge' ); ?></span></div>
				<div class="ks-card"><b><?php echo esc_html( number_format_i18n( $count_admin ) ); ?></b><span><?php esc_html_e( '管理者テスト（ログイン中の質問）', 'kashiwazaki-seo-concierge' ); ?></span></div>
			</div>
			<p class="description"><?php esc_html_e( 'ログインした状態でチャットした質問は「管理者テスト」として別枠で集計し、下の集計（よく聞かれる質問・コンテンツギャップ）には含めません。', 'kashiwazaki-seo-concierge' ); ?></p>

			<h2><?php esc_html_e( 'よく聞かれる質問', 'kashiwazaki-seo-concierge' ); ?> <span class="description">（<?php esc_html_e( '訪問者のみ', 'kashiwazaki-seo-concierge' ); ?>）</span></h2>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( '質問', 'kashiwazaki-seo-concierge' ); ?></th><th style="width:80px"><?php esc_html_e( '件数', 'kashiwazaki-seo-concierge' ); ?></th></tr></thead><tbody>
			<?php if ( $popular ) : foreach ( $popular as $row ) : ?>
				<tr><td><?php echo esc_html( $row->question ); ?></td><td><?php echo (int) $row->cnt; ?></td></tr>
			<?php endforeach; else : ?>
				<tr><td colspan="2"><?php esc_html_e( 'データがありません。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
			<?php endif; ?>
			</tbody></table>

			<h2><?php esc_html_e( 'ヒットしなかった質問（コンテンツギャップ）', 'kashiwazaki-seo-concierge' ); ?> <span class="description">（<?php esc_html_e( '訪問者のみ', 'kashiwazaki-seo-concierge' ); ?>）</span></h2>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( '質問', 'kashiwazaki-seo-concierge' ); ?></th><th style="width:80px"><?php esc_html_e( '件数', 'kashiwazaki-seo-concierge' ); ?></th></tr></thead><tbody>
			<?php if ( $gaps ) : foreach ( $gaps as $row ) : ?>
				<tr><td><?php echo esc_html( $row->question ); ?></td><td><?php echo (int) $row->cnt; ?></td></tr>
			<?php endforeach; else : ?>
				<tr><td colspan="2"><?php esc_html_e( 'データがありません。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
			<?php endif; ?>
			</tbody></table>

			<h2><?php esc_html_e( '質問と回答の履歴', 'kashiwazaki-seo-concierge' ); ?></h2>
			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notice = isset( $_GET['ks_notice'] ) ? sanitize_key( wp_unslash( $_GET['ks_notice'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notice_count = isset( $_GET['ks_deleted'] ) ? absint( wp_unslash( $_GET['ks_deleted'] ) ) : 0;
			if ( 'deleted' === $notice || 'cleared' === $notice ) :
				?>
				<div class="notice notice-success inline"><p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of deleted rows. */
							_n( '履歴を %s 件削除しました。', '履歴を %s 件削除しました。', $notice_count, 'kashiwazaki-seo-concierge' ),
							number_format_i18n( $notice_count )
						)
					);
					?>
				</p></div>
			<?php endif; ?>
			<div class="ks-subnav">
				<?php foreach ( $scope_labels as $key => $label ) : ?>
					<a class="<?php echo $scope === $key ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'log_scope' => $key, 'log_page' => 1 ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</div>
			<table class="widefat striped ks-history">
				<thead><tr>
					<th style="width:130px"><?php esc_html_e( '日時', 'kashiwazaki-seo-concierge' ); ?></th>
					<th style="width:90px"><?php esc_html_e( '種別', 'kashiwazaki-seo-concierge' ); ?></th>
					<th><?php esc_html_e( '質問・回答・案内したURL', 'kashiwazaki-seo-concierge' ); ?></th>
					<th style="width:80px"><?php esc_html_e( '結果', 'kashiwazaki-seo-concierge' ); ?></th>
					<th style="width:70px"><?php esc_html_e( '操作', 'kashiwazaki-seo-concierge' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( $logs ) : foreach ( $logs as $row ) : ?>
					<tr>
						<td class="ks-time"><?php echo esc_html( get_date_from_gmt( $row->created_at, 'Y-m-d H:i' ) ); ?></td>
						<td>
							<?php if ( (int) $row->is_admin ) : ?>
								<span class="ks-badge ks-badge--admin"><?php esc_html_e( '管理者テスト', 'kashiwazaki-seo-concierge' ); ?></span>
							<?php else : ?>
								<span class="ks-badge ks-badge--visitor"><?php esc_html_e( '訪問者', 'kashiwazaki-seo-concierge' ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $row->ip ) ) : ?>
								<div class="ks-ip" style="font-size:11px;color:#555;margin-top:4px;word-break:break-all;"><?php echo esc_html( (string) $row->ip ); ?></div>
							<?php endif; ?>
							<?php if ( ! empty( $row->user_agent ) ) : ?>
								<div class="ks-ua" style="font-size:11px;color:#888;margin-top:2px;" title="<?php echo esc_attr( (string) $row->user_agent ); ?>"><?php echo esc_html( self::truncate( (string) $row->user_agent, 38 ) ); ?></div>
							<?php endif; ?>
						</td>
						<td>
							<div class="ks-q"><?php echo esc_html( $row->question ); ?></div>
							<?php if ( '' !== (string) $row->answer ) : ?>
								<div class="ks-a"><?php echo esc_html( self::truncate( (string) $row->answer, 160 ) ); ?></div>
							<?php endif; ?>
							<?php
							$urls    = json_decode( (string) $row->matched_urls, true );
							$clicked = (string) $row->clicked_url;
							if ( is_array( $urls ) && $urls ) :
								?>
								<div class="ks-urls">
									<?php
									foreach ( array_slice( $urls, 0, 5 ) as $u ) :
										if ( ! is_string( $u ) || '' === $u ) {
											continue;
										}
										// Normalize both sides through esc_url_raw (clicked_url was
										// stored that way) so the highlight is not missed on
										// trivial encoding/normalization differences.
										$is_clicked = ( '' !== $clicked && esc_url_raw( $u ) === $clicked );
										?>
										<a href="<?php echo esc_url( $u ); ?>" target="_blank" rel="noopener noreferrer" class="ks-url<?php echo $is_clicked ? ' ks-url--clicked' : ''; ?>"><?php echo esc_html( $this->short_url( $u ) ); ?><?php echo $is_clicked ? ' ✓' : ''; ?></a>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( (int) $row->answered ) : ?>
								<span class="ks-badge ks-badge--ok"><?php esc_html_e( '回答', 'kashiwazaki-seo-concierge' ); ?></span>
							<?php else : ?>
								<span class="ks-badge ks-badge--ng"><?php esc_html_e( '未ヒット', 'kashiwazaki-seo-concierge' ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ks-confirm="<?php esc_attr_e( 'この履歴を削除します。元に戻せません。よろしいですか？', 'kashiwazaki-seo-concierge' ); ?>">
								<?php wp_nonce_field( 'ks_concierge_delete_log' ); ?>
								<input type="hidden" name="action" value="ks_concierge_delete_log" />
								<input type="hidden" name="log_id" value="<?php echo (int) $row->id; ?>" />
								<input type="hidden" name="log_scope" value="<?php echo esc_attr( $scope ); ?>" />
								<button type="submit" class="button-link ks-delete"><?php esc_html_e( '削除', 'kashiwazaki-seo-concierge' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; else : ?>
					<tr><td colspan="5"><?php esc_html_e( 'まだ履歴がありません。', 'kashiwazaki-seo-concierge' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="ks-pager">
					<?php if ( $page > 1 ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( array( 'log_scope' => $scope, 'log_page' => $page - 1 ) ) ); ?>">&laquo; <?php esc_html_e( '前へ', 'kashiwazaki-seo-concierge' ); ?></a>
					<?php endif; ?>
					<span class="description"><?php
						/* translators: 1: current page, 2: total pages, 3: total rows. */
						echo esc_html( sprintf( __( '%1$d / %2$d ページ（全 %3$s 件）', 'kashiwazaki-seo-concierge' ), $page, $total_pages, number_format_i18n( $total ) ) );
					?></span>
					<?php if ( $page < $total_pages ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( array( 'log_scope' => $scope, 'log_page' => $page + 1 ) ) ); ?>"><?php esc_html_e( '次へ', 'kashiwazaki-seo-concierge' ); ?> &raquo;</a>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: total rows. */ __( '全 %s 件', 'kashiwazaki-seo-concierge' ), number_format_i18n( $total ) ) ); ?></p>
			<?php endif; ?>

			<div class="ks-log-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'ks_concierge_export_logs' ); ?>
					<input type="hidden" name="action" value="ks_concierge_export_logs" />
					<?php submit_button( __( 'すべてのログをCSVエクスポート', 'kashiwazaki-seo-concierge' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php
				// The clear button removes exactly what the current filter shows, so
				// "管理者テストのみ" + clear wipes the test rows and keeps real ones.
				$clear_labels = array(
					'all'     => __( '履歴をすべて削除', 'kashiwazaki-seo-concierge' ),
					'visitor' => __( '訪問者の履歴をすべて削除', 'kashiwazaki-seo-concierge' ),
					'admin'   => __( '管理者テストの履歴をすべて削除', 'kashiwazaki-seo-concierge' ),
				);
				$clear_confirms = array(
					'all'     => __( 'すべての履歴を削除します。元に戻せません。よろしいですか？', 'kashiwazaki-seo-concierge' ),
					'visitor' => __( '訪問者の履歴をすべて削除します。元に戻せません。よろしいですか？', 'kashiwazaki-seo-concierge' ),
					'admin'   => __( '管理者テストの履歴をすべて削除します。元に戻せません。よろしいですか？', 'kashiwazaki-seo-concierge' ),
				);
				if ( $total > 0 ) :
					?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ks-confirm="<?php echo esc_attr( $clear_confirms[ $scope ] ); ?>">
						<?php wp_nonce_field( 'ks_concierge_clear_logs' ); ?>
						<input type="hidden" name="action" value="ks_concierge_clear_logs" />
						<input type="hidden" name="log_scope" value="<?php echo esc_attr( $scope ); ?>" />
						<button type="submit" class="button ks-clear-logs">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: action label, 2: row count. */
									__( '%1$s（%2$s件）', 'kashiwazaki-seo-concierge' ),
									$clear_labels[ $scope ],
									number_format_i18n( $total )
								)
							);
							?>
						</button>
					</form>
				<?php endif; ?>
			</div>
			<p class="description"><?php
				/* translators: %d: retention days. */
				echo esc_html( sprintf( __( '履歴は「プライバシー・安全」で設定した保存日数（現在 %d 日）を過ぎると自動的に削除されます。古いものから消えるため、件数が無制限に増え続けることはありません。', 'kashiwazaki-seo-concierge' ), (int) Ks_Concierge_Settings::get( 'log_retention_days', 90 ) ) );
			?></p>
		</div>
		<?php
	}

	/**
	 * Shorten a string for display, with an ellipsis when it was cut.
	 *
	 * mb_strimwidth() is used when available but is not called directly: unlike
	 * mb_substr() and mb_strlen(), WordPress does not polyfill it, so on a build
	 * without mbstring the call is an undefined function — a fatal Error in
	 * PHP 8 that takes the whole screen down rather than degrading the text.
	 *
	 * @param string $text  Source text.
	 * @param int    $width Maximum display width.
	 * @return string
	 */
	protected static function truncate( $text, $width ) {
		$text = (string) $text;
		if ( function_exists( 'mb_strimwidth' ) ) {
			return mb_strimwidth( $text, 0, $width, '…' );
		}
		if ( function_exists( 'mb_substr' ) && function_exists( 'mb_strlen' ) ) {
			// Polyfilled by WordPress, so always available in practice.
			return ( mb_strlen( $text ) > $width ) ? mb_substr( $text, 0, max( 1, $width - 1 ) ) . '…' : $text;
		}
		return ( strlen( $text ) > $width ) ? substr( $text, 0, max( 1, $width - 1 ) ) . '…' : $text;
	}

	/**
	 * Shorten a URL for compact display in the history table: drop the scheme and
	 * host, show a decoded path (so Japanese slugs are readable), truncated.
	 *
	 * @param string $url Full URL.
	 * @return string
	 */
	protected function short_url( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $path || '/' === $path ) {
			$path = (string) wp_parse_url( $url, PHP_URL_HOST );
		} else {
			$path = rawurldecode( $path );
		}
		return self::truncate( $path, 48 );
	}

	/**
	 * Render the sandbox tab.
	 *
	 * @return void
	 */
	protected function render_sandbox() {
		?>
		<h2><?php esc_html_e( '品質テスト用サンドボックス', 'kashiwazaki-seo-concierge' ); ?></h2>
		<p class="description"><?php esc_html_e( '公開前に想定質問を入力して、回答・候補ページ・スコアを確認できます。', 'kashiwazaki-seo-concierge' ); ?></p>
		<p>
			<input type="text" id="ks-sandbox-q" class="regular-text" placeholder="<?php esc_attr_e( '質問を入力…', 'kashiwazaki-seo-concierge' ); ?>" />
			<button type="button" class="button button-primary" id="ks-sandbox-run"><?php esc_html_e( 'テスト実行', 'kashiwazaki-seo-concierge' ); ?></button>
		</p>
		<div id="ks-sandbox-result" class="ks-sandbox-result"></div>
		<?php
	}

	/**
	 * AJAX: the live model catalogue for a role, for the settings picker.
	 *
	 * @return void
	 */
	public function ajax_models() {
		check_ajax_referer( 'ks_concierge_models', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'kashiwazaki-seo-concierge' ) ), 403 );
		}
		$role     = ( isset( $_POST['role'] ) && 'embed' === sanitize_key( wp_unslash( $_POST['role'] ) ) ) ? 'embed' : 'chat';
		$refresh  = ! empty( $_POST['refresh'] );
		$raw_base = isset( $_POST['api_base'] ) ? trim( (string) wp_unslash( $_POST['api_base'] ) ) : '';
		$api_base = Ks_Concierge_Settings::sanitize_base_input( $raw_base ); // Same normalisation as on save (https for a bare host).
		// esc_url_raw() turns a scheme-less "host:port/path" into an empty string.
		// Refuse that outright: otherwise list_models() would take the blank for
		// "no base typed", fall back to the saved or default host, and the notice
		// that explains the fallback could never fire.
		if ( '' !== $raw_base && '' === $api_base ) {
			wp_send_json_error(
				array(
					'code'    => 'ks_concierge_bad_base',
					'message' => __( '接続先URLの形式が正しくありません。http:// または https:// で始まるURLを指定してください。', 'kashiwazaki-seo-concierge' ),
				)
			);
		}
		$override = array(
			'provider' => isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '',
			'api_base' => $api_base,
			// A key typed but not yet saved; used only for this request, never stored or echoed.
			'api_key'  => isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '',
		);
		$result = Ks_Concierge_OpenAI::list_models( $role, $refresh, $override );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				)
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Render a model-name row: a text input (any name can still be typed) plus a
	 * button that fetches the provider's current catalogue into a select. The
	 * script sends the provider, base URL and key currently on the form, so the
	 * list reflects a provider that is being set up but not saved yet.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Current value.
	 * @param string $role  embed|chat.
	 * @param string $help  Plain-language tooltip text.
	 * @return void
	 */
	protected function field_model( $name, $label, $value, $role, $help = '' ) {
		echo '<tr><th><label for="ks_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>' . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="ks-model-field" data-ks-model-role="' . esc_attr( $role ) . '">';
		echo '<input type="text" id="ks_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( $value ) . '" />';
		echo '<button type="button" class="button ks-model-fetch">' . esc_html__( 'モデル一覧を取得', 'kashiwazaki-seo-concierge' ) . '</button>';
		echo '<select class="ks-model-select" aria-label="' . esc_attr__( 'モデル一覧', 'kashiwazaki-seo-concierge' ) . '" hidden><option value="">' . esc_html__( '一覧から選ぶ…', 'kashiwazaki-seo-concierge' ) . '</option></select>';
		echo '<span class="ks-model-status description" aria-live="polite"></span>';
		echo '</div></td></tr>';
	}

	/**
	 * AJAX handler for the sandbox.
	 *
	 * @return void
	 */
	public function ajax_sandbox() {
		check_ajax_referer( 'ks_concierge_sandbox', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'kashiwazaki-seo-concierge' ) ), 403 );
		}
		$question = Ks_Concierge_Security::sanitize_question( (string) ( isset( $_POST['question'] ) ? wp_unslash( $_POST['question'] ) : '' ) );
		if ( '' === $question ) {
			wp_send_json_error( array( 'message' => __( '質問を入力してください。', 'kashiwazaki-seo-concierge' ) ) );
		}
		$query    = new Ks_Concierge_Query();
		$response = $query->answer( Ks_Concierge_Security::mask_pii( $question ), 'sandbox' );
		wp_send_json_success( $response );
	}

	/**
	 * Operator-facing advice for a recorded failure code.
	 *
	 * The advice used to be a single fixed sentence telling the operator to check
	 * the API key, printed for every failure regardless of cause. Following it for
	 * a payload error means rotating a key that was never the problem, while the
	 * real cause stays invisible, so each class of failure now gets the check that
	 * actually applies to it.
	 *
	 * @param string $code Recorded error code.
	 * @return string
	 */
	protected static function error_advice( $code ) {
		switch ( $code ) {
			case 'ks_concierge_no_key':
			case 'ks_concierge_http_401':
			case 'ks_concierge_http_403':
				return __( 'APIキーが、選んでいるサービスのものになっているか確認してください。成功すると、この表示は自動で消えます。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_hourly_limit':
				return __( '短時間にアクセスが集中したため、一時的に呼び出しを止めています。1時間以内に自動で回復します。設定を変える必要はありません。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_cost_limit':
				return __( '利用上限に達したため、これ以上の呼び出しを止めています。上限タブの金額・トークン・回数の設定を確認してください（翌日にリセットされます）。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_counter_unavailable':
				return __( 'プラグインのデータベーステーブルが見つからないか、書き込めません。管理画面を開き直すと自動で作り直しを試みます。それでも直らない場合はデータベースの権限（CREATE / INSERT）を確認してください。上限設定の問題ではありません。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_bad_base':
				return __( '接続先URLが設定されていないか、形式が正しくありません。AI設定タブの接続先URLを確認してください。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_embed_input_empty':
			case 'ks_concierge_encode_failed':
				return __( '送信する文章を組み立てられませんでした。インデックスタブで、記事以外のURL（画像など）が一覧に混ざっていないか確認してください。APIキーの問題ではありません。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_http_400':
			case 'ks_concierge_http_404':
			case 'ks_concierge_http_422':
				return __( '送信内容がサービス側に受け付けられませんでした。モデル名・次元数・接続先URLの組み合わせを確認してください。APIキーの問題ではありません。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_http_429':
				return __( '短時間に呼び出しすぎたため、サービス側で制限されています。しばらく待つと自動的に回復します。', 'kashiwazaki-seo-concierge' );
			case 'ks_concierge_embed_empty':
			case 'ks_concierge_parse':
			case 'ks_concierge_refusal':
				return __( 'サービスからの応答を解釈できませんでした。モデル名が正しいか、そのモデルがこの用途に対応しているかを確認してください。', 'kashiwazaki-seo-concierge' );
			default:
				return __( '接続先URL・モデル名・APIキーの組み合わせを確認してください。成功すると、この表示は自動で消えます。', 'kashiwazaki-seo-concierge' );
		}
	}

	/**
	 * Help icon with a hover/focus tooltip bubble explaining a field in plain
	 * language. Returns an empty string when no help text is given.
	 *
	 * @param string $text Plain-language explanation.
	 * @return string HTML.
	 */
	protected function help_icon( $text ) {
		if ( '' === trim( (string) $text ) ) {
			return '';
		}
		return ' <span class="ks-help" tabindex="0" role="note" aria-label="' . esc_attr( $text ) . '">'
			. '<span class="ks-help-mark" aria-hidden="true">?</span>'
			. '<span class="ks-help-bubble">' . esc_html( $text ) . '</span></span>';
	}

	/**
	 * Render a text input field row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $placeholder Placeholder / default hint.
	 * @param string $help  Plain-language tooltip text.
	 * @return void
	 */
	protected function field_text( $name, $label, $value, $placeholder = '', $help = '' ) {
		echo '<tr><th><label for="ks_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>' . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="text" id="ks_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '" />';
		// Rendered even without a default (hidden) so the provider dropdown's
		// change handler can show, hide or rewrite it without a reload.
		echo '<p class="description ks-default-hint" data-ks-default-for="' . esc_attr( $name ) . '"' . ( '' === $placeholder ? ' hidden' : '' ) . '>' . sprintf( /* translators: %s: default URL used when the field is left empty. */ esc_html__( '空欄のときの既定値: %s', 'kashiwazaki-seo-concierge' ), '<code>' . esc_html( $placeholder ) . '</code>' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Render an image picker field row: a URL input plus a button that opens the
	 * WordPress media library, with a live thumbnail preview.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Current image URL.
	 * @param string $help  Plain-language tooltip text.
	 * @return void
	 */
	protected function field_image( $name, $label, $value, $help = '' ) {
		$id = 'ks_' . $name;
		echo '<tr><th><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="ks-image-field" data-ks-image-field="1">';
		echo '<img class="ks-image-field__preview" src="' . esc_url( $value ) . '" alt="" style="' . ( '' === $value ? 'display:none;' : '' ) . '" />';
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="regular-text ks-image-field__url" value="' . esc_attr( $value ) . '" placeholder="https://…/icon.png" />';
		echo '<button type="button" class="button ks-image-field__select">' . esc_html__( 'メディアから選択', 'kashiwazaki-seo-concierge' ) . '</button>';
		echo '<button type="button" class="button-link ks-image-field__clear">' . esc_html__( '削除', 'kashiwazaki-seo-concierge' ) . '</button>';
		echo '<p class="description">' . esc_html__( '回答チャットの横に表示するアイコン画像。あなたの写真でもロボット画像でもOKです。空欄なら画像は表示されません。正方形の画像を推奨します。', 'kashiwazaki-seo-concierge' ) . '</p>';
		echo '</div></td></tr>';
	}

	/**
	 * Render a write-only password field row (value never echoed back).
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param bool   $is_set Whether a value is already stored.
	 * @param string $help  Plain-language tooltip text.
	 * @return void
	 */
	protected function field_password( $name, $label, $is_set, $help = '' ) {
		echo '<tr><th><label for="ks_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>' . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="password" id="ks_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="regular-text" autocomplete="new-password" placeholder="' . ( $is_set ? '********' : '' ) . '" /></td></tr>';
	}

	/**
	 * Render a number input field row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param mixed  $value Value.
	 * @param string $help  Plain-language tooltip text.
	 * @return void
	 */
	protected function field_number( $name, $label, $value, $help = '' ) {
		echo '<tr><th><label for="ks_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>' . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="number" step="any" id="ks_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" /></td></tr>';
	}

	/**
	 * Render a textarea field row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $help  Plain-language tooltip text.
	 * @return void
	 */
	protected function field_textarea( $name, $label, $value, $help = '' ) {
		echo '<tr><th><label for="ks_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>' . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<textarea id="ks_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text">' . esc_textarea( $value ) . '</textarea></td></tr>';
	}

	/**
	 * Render a checkbox field row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param bool   $value Value.
	 * @param string $help  Plain-language tooltip text.
	 * @return void
	 */
	protected function field_checkbox( $name, $label, $value, $help = '' ) {
		echo '<tr><th>' . esc_html( $label ) . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( (bool) $value, true, false ) . ' /> ' . esc_html__( '有効', 'kashiwazaki-seo-concierge' ) . '</label></td></tr>';
	}

	/**
	 * Render a select field row.
	 *
	 * @param string               $name    Field name.
	 * @param string               $label   Label.
	 * @param string               $value   Current value.
	 * @param array<string,string> $options Options.
	 * @param string                $help   Plain-language tooltip text.
	 * @return void
	 */
	protected function field_select( $name, $label, $value, $options, $help = '' ) {
		echo '<tr><th><label for="ks_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>' . $this->help_icon( $help ) . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<select id="ks_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $key => $text ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $value, $key, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></td></tr>';
	}
}
