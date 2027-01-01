<?php
/**
 * Activation: create custom tables, seed default options and schedule cron.
 *
 * @package Kashiwazaki_SEO_Concierge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ks_Concierge_Activator
 */
class Ks_Concierge_Activator {

	/**
	 * Run activation tasks.
	 *
	 * @return void
	 */
	public static function activate() {
		self::maybe_migrate();

		if ( false === get_option( Ks_Concierge_Settings::OPTION_KEY, false ) ) {
			Ks_Concierge_Settings::update( Ks_Concierge_Settings::defaults() );
		}

		$interval = (string) Ks_Concierge_Settings::get( 'reindex_interval', 'daily' );
		if ( ! wp_next_scheduled( Ks_Concierge_Cache::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, $interval ? $interval : 'daily', Ks_Concierge_Cache::CRON_HOOK );
		}
		if ( ! wp_next_scheduled( 'ks_concierge_prune_logs' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'ks_concierge_prune_logs' );
		}
	}

	/**
	 * Transient guarding schema repair attempts, and how long it holds.
	 *
	 * Without it, an install that cannot create its tables would run the whole
	 * migration on every front-end request for as long as that lasts.
	 */
	const REPAIR_KEY      = 'ks_concierge_schema_repair';
	const REPAIR_INTERVAL = 900;

	/**
	 * Run the schema migration when the stored DB version is behind.
	 *
	 * Hooked on plugins_loaded so it runs for every entry point (admin, REST and
	 * front-end) before new code reads the tables — normal plugin updates (auto
	 * update / zip overwrite) do not fire the activation hook. Idempotent and
	 * serialized with a short lock so concurrent requests do not race.
	 *
	 * @return void
	 */
	public static function maybe_migrate() {
		$current = ( self::db_version() === KS_CONCIERGE_DB_VERSION );

		// The recorded version says which migration steps have run. It is not
		// proof that the tables are there: a dbDelta that failed on one statement,
		// a table dropped by a migration tool, a restore from a partial dump all
		// leave the version current and a table missing, and nothing would ever
		// repair it because every entry point returns here.
		//
		// Those are two different questions and they are answered separately. The
		// version is still recorded once its steps have run, so a site that cannot
		// create tables does not re-run the whole migration on every request; the
		// missing schema is retried on its own timer instead. Repairing on every
		// page view would mean a full dbDelta, a join over the embeddings table
		// and a scan of every page, on every front-end request, for as long as the
		// condition lasts.
		if ( $current ) {
			if ( self::tables_present() ) {
				return;
			}
			if ( get_transient( self::REPAIR_KEY ) ) {
				// A repair was attempted recently; do not try again this request.
				return;
			}
			set_transient( self::REPAIR_KEY, 1, self::REPAIR_INTERVAL );
			self::run_ddl();
			return;
		}
		// Another request is migrating: wait (bounded) until the schema is current
		// so this request does not read the new schema before the columns exist.
		if ( get_transient( 'ks_concierge_migrating' ) ) {
			for ( $i = 0; $i < 50; $i++ ) {
				usleep( 100000 ); // 100ms x 50 = up to 5s.
				if ( self::db_version() === KS_CONCIERGE_DB_VERSION ) {
					return;
				}
			}
			// Timed out waiting: fall through and run the migration ourselves
			// (dbDelta and backfill are idempotent) rather than proceed on a
			// possibly-stale schema.
		}
		set_transient( 'ks_concierge_migrating', 1, MINUTE_IN_SECONDS );
		$from = (int) self::db_version(); // 0 on a fresh install.
		try {
			self::run_ddl();
			self::backfill_v2();
			self::migrate_api_keys();
			self::migrate_page_languages();
			if ( $from > 0 && $from < 10 ) {
				self::migrate_retired_chat_model();
				self::migrate_page_text();
			}
			// Recorded unconditionally: it tracks which migration steps have run,
			// and they have. Whether the tables actually exist is checked above on
			// every request and repaired on its own timer, so a failed dbDelta is
			// still retried without turning every page view into a migration.
			update_option( 'ks_concierge_dbversion', KS_CONCIERGE_DB_VERSION, false );
		} finally {
			delete_transient( 'ks_concierge_migrating' );
		}
	}

	/**
	 * Re-derive the language of every indexed page (v7).
	 *
	 * Detection previously treated any two-letter path segment as a language, so
	 * rows can hold values like 'ai' or 'qa' that the current rules reject. Those
	 * stale values still filter pages out of results, and nothing would refresh
	 * them until each page happened to be rediscovered.
	 *
	 * @return void
	 */
	protected static function migrate_page_languages() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT id, url, lang FROM {$table} WHERE lang <> ''" );
		if ( ! $rows ) {
			return;
		}
		$changed = false;
		foreach ( $rows as $row ) {
			$lang = (string) Ks_Concierge_Cache::detect_lang( (string) $row->url );
			if ( $lang === (string) $row->lang ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $table, array( 'lang' => $lang ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
			$changed = true;
		}
		if ( $changed ) {
			Ks_Concierge_Embeddings::flush_matrix_cache();
		}
	}

	/**
	 * Move each role's single stored API key into the per-provider map (v6).
	 *
	 * Earlier versions kept one key per role regardless of the selected provider,
	 * so changing the provider left the previous provider's key in place and every
	 * call failed with 401 — visible only as the visitor-facing fallback. The key
	 * on file belongs to the provider recorded right now, before any later switch,
	 * which is why the attribution has to happen here and once. The old field is
	 * then emptied so it can never be re-attributed to a different provider.
	 *
	 * @return void
	 */
	protected static function migrate_api_keys() {
		$stored = get_option( Ks_Concierge_Settings::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			return;
		}
		$changed = false;
		foreach ( array( 'embed', 'chat' ) as $role ) {
			$legacy_field = $role . '_api_key_cipher';
			$legacy       = isset( $stored[ $legacy_field ] ) ? (string) $stored[ $legacy_field ] : '';
			if ( '' === $legacy ) {
				continue;
			}
			$map_field = $role . '_api_key_ciphers';
			$map       = ( isset( $stored[ $map_field ] ) && is_array( $stored[ $map_field ] ) ) ? $stored[ $map_field ] : array();
			$provider  = isset( $stored[ $role . '_provider' ] ) ? (string) $stored[ $role . '_provider' ] : 'openai';
			if ( ! in_array( $provider, Ks_Concierge_Settings::PROVIDERS, true ) ) {
				$provider = 'openai';
			}
			if ( empty( $map[ $provider ] ) ) {
				$map[ $provider ] = $legacy;
			}
			$stored[ $map_field ]    = $map;
			$stored[ $legacy_field ] = '';
			$changed                 = true;
		}
		if ( $changed ) {
			update_option( Ks_Concierge_Settings::OPTION_KEY, $stored, false );
			Ks_Concierge_Settings::flush_cache();
		}
	}

	/**
	 * Replace a saved answer-AI model that OpenAI is shutting down (v10).
	 *
	 * From the shutdown date every call with the old name fails, and the visitor
	 * sees "no page found" for every question. Only an OpenAI model reached at
	 * OpenAI's own address is touched: a relay or another service may go on
	 * offering a model of the same name. The settings screen reports the change.
	 *
	 * @return void
	 */
	protected static function migrate_retired_chat_model() {
		$stored = get_option( Ks_Concierge_Settings::OPTION_KEY, array() );
		if ( ! is_array( $stored ) || empty( $stored['chat_model'] ) ) {
			return;
		}
		$from     = (string) $stored['chat_model'];
		$provider = isset( $stored['chat_provider'] ) ? (string) $stored['chat_provider'] : 'openai';
		$base     = isset( $stored['chat_api_base'] ) ? trim( (string) $stored['chat_api_base'] ) : '';
		$host     = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		if ( 'openai' !== $provider || ! in_array( $from, Ks_Concierge_Settings::RETIRED_OPENAI_CHAT_MODELS, true ) ) {
			return;
		}
		if ( '' !== $base && ! preg_match( '/(^|\.)openai\.com$/', $host ) ) {
			return;
		}
		$stored['chat_model'] = Ks_Concierge_Settings::DEFAULT_CHAT_MODEL;
		update_option( Ks_Concierge_Settings::OPTION_KEY, $stored, false );
		Ks_Concierge_Settings::flush_cache();
		update_option(
			Ks_Concierge_Settings::MODEL_REPLACED_KEY,
			array(
				'from' => $from,
				'to'   => Ks_Concierge_Settings::DEFAULT_CHAT_MODEL,
			),
			false
		);
	}

	/**
	 * Have every indexed page read again (v10).
	 *
	 * The stored text of pages indexed by an earlier version is mostly the title,
	 * the site name and the menu, and a page is otherwise only read again when its
	 * modification date moves. Pages described by llms.txt get their hash back
	 * from the next discovery, which runs first, so they are not fetched; a page
	 * whose text turns out the same is not embedded again.
	 *
	 * @return void
	 */
	protected static function migrate_page_text() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$marked = (int) $wpdb->query( "UPDATE {$table} SET content_hash = '' WHERE content_hash <> ''" );
		if ( $marked <= 0 ) {
			return;
		}
		update_option( Ks_Concierge_Cache::RESTART_KEY, 1, false );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Ks_Concierge_Cache::CRON_HOOK );
	}

	/**
	 * Whether every table this plugin owns exists.
	 *
	 * @return bool
	 */
	protected static function tables_present() {
		global $wpdb;
		// Columns the current version depends on. A dbDelta where the CREATE
		// succeeded and one ALTER did not leaves every table present and the
		// install broken, so existence alone is not the question being asked.
		$required_columns = array(
			'pages'    => array( 'embed_failures', 'embed_failed_at', 'meta_failures' ),
			'counters' => array( 'counter_key', 'counter_value' ),
		);
		$expected = array( 'pages', 'embeddings', 'logs', 'cache', 'usage', 'counters' );
		$prefix   = $wpdb->prefix . 'ks_concierge_';
		$like     = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		$found = is_array( $found ) ? array_map( 'strtolower', $found ) : array();
		foreach ( $expected as $suffix ) {
			// Compared case-insensitively: with lower_case_table_names set, the
			// server reports names folded to lower case, and a prefix containing
			// capitals would never match — leaving the plugin convinced its tables
			// are missing for ever.
			if ( ! in_array( strtolower( $prefix . $suffix ), $found, true ) ) {
				return false;
			}
		}
		foreach ( $required_columns as $suffix => $columns ) {
			$table = $prefix . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$have = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
			$have = is_array( $have ) ? array_map( 'strtolower', $have ) : array();
			foreach ( $columns as $column ) {
				if ( ! in_array( strtolower( $column ), $have, true ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Read the stored DB version directly (bypassing the options cache) so the
	 * migration poll sees another request's update promptly.
	 *
	 * @return string
	 */
	protected static function db_version() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'ks_concierge_dbversion' ) );
		return null === $val ? '' : (string) $val;
	}

	/**
	 * Backward-compatible alias for the table creator (used by older callers).
	 *
	 * @return void
	 */
	public static function create_tables() {
		self::maybe_migrate();
	}

	/**
	 * Backfill v2 columns after the DDL has added them.
	 *
	 * - embed_sig: computed per row from the row's own model/dims plus the
	 *   current embed provider/base, so rows matching the current configuration
	 *   stay searchable and rows from a different model/dims are excluded (same
	 *   visible set as the legacy model+dims filter). No empty window on upgrade.
	 * - content_hash: copied from the matching pages row so the first reindex
	 *   after upgrade does not re-embed unchanged pages.
	 *
	 * @return void
	 */
	protected static function backfill_v2() {
		global $wpdb;
		$emb   = $wpdb->prefix . 'ks_concierge_embeddings';
		$pages = $wpdb->prefix . 'ks_concierge_pages';

		$provider = Ks_Concierge_Settings::get_provider( 'embed' );
		$base     = Ks_Concierge_Settings::get_api_base( 'embed' );

		// embed_sig = substr(sha1(provider|base|model|dims),0,16), computed in SQL
		// with the same formula as Ks_Concierge_Embeddings::current_embed_sig().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$emb} SET embed_sig = SUBSTRING( SHA1( CONCAT( %s, '|', %s, '|', model, '|', dims ) ), 1, 16 ) WHERE embed_sig IS NULL OR embed_sig = ''",
				$provider,
				$base
			)
		);

		// content_hash <- pages.content_hash for rows that have none yet.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$emb} e JOIN {$pages} p ON e.page_id = p.id SET e.content_hash = p.content_hash WHERE ( e.content_hash IS NULL OR e.content_hash = '' ) AND p.content_hash IS NOT NULL"
		);
	}

	/**
	 * Create or update the custom tables via dbDelta. Adds new columns on
	 * existing installs (dbDelta performs ALTER ... ADD COLUMN).
	 *
	 * @return void
	 */
	protected static function run_ddl() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$prefix          = $wpdb->prefix . 'ks_concierge_';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = array();

		$sql[] = "CREATE TABLE {$prefix}pages (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url varchar(2048) NOT NULL,
  url_hash char(64) NOT NULL,
  title text NULL,
  summary longtext NULL,
  content_hash char(64) NULL,
  lastmod datetime NULL,
  source varchar(16) NOT NULL DEFAULT 'sitemap',
  status varchar(16) NOT NULL DEFAULT 'active',
  priority int(11) NOT NULL DEFAULT 0,
  lang varchar(10) NULL,
  http_status smallint(5) unsigned NULL,
  http_checked_at datetime NULL,
  consecutive_failures int(10) unsigned NOT NULL DEFAULT 0,
  embed_failures int(10) unsigned NOT NULL DEFAULT 0,
  embed_failed_at datetime NULL,
  meta_failures int(10) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY status (status),
  KEY lang (lang),
  KEY http_checked_at (http_checked_at),
  KEY updated_at (updated_at)
) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}embeddings (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  page_id bigint(20) unsigned NOT NULL,
  vector mediumblob NOT NULL,
  model varchar(64) NOT NULL,
  dims smallint(5) unsigned NOT NULL,
  embed_sig varchar(16) NULL,
  content_hash char(64) NULL,
  created_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY page_id (page_id),
  KEY model_dims (model, dims),
  KEY embed_sig (embed_sig)
) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}logs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  question text NULL,
  answer text NULL,
  matched_urls longtext NULL,
  top_score float NULL,
  clicked_url varchar(2048) NULL,
  lang varchar(10) NULL,
  answered tinyint(1) NOT NULL DEFAULT 0,
  is_admin tinyint(1) NOT NULL DEFAULT 0,
  session_hash char(64) NULL,
  ip varchar(45) NULL,
  user_agent varchar(512) NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY is_admin (is_admin)
) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}cache (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  q_norm_hash char(64) NOT NULL,
  question_norm text NULL,
  answer_json longtext NULL,
  created_at datetime NULL,
  expires_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY q_norm_hash (q_norm_hash),
  KEY expires_at (expires_at)
) {$charset_collate};";

		// Reservation counters for the call-count caps.
		//
		// Deliberately without an AUTO_INCREMENT column. The reservation reads its
		// number back through mysqli_insert_id(), and on a table that has one, the
		// row's generated id overwrites the value LAST_INSERT_ID(expr) set whenever
		// the statement actually inserts — so the first call of each period would
		// receive the table's next id instead of 1.
		$sql[] = "CREATE TABLE {$prefix}counters (
  counter_key varchar(64) NOT NULL,
  counter_value bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NULL,
  PRIMARY KEY  (counter_key)
) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}usage (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL,
  embed_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
  chat_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
  requests bigint(20) unsigned NOT NULL DEFAULT 0,
  est_cost_usd decimal(10,4) NOT NULL DEFAULT 0.0000,
  cost_embed_nano bigint(20) NOT NULL DEFAULT 0,
  cost_chat_nano bigint(20) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY day (day)
) {$charset_collate};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
	}
}
