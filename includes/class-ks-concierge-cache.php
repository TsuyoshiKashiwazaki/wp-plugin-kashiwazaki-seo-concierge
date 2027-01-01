<?php
/**
 * Index storage, incremental diff detection and the WP-Cron reindex job for
 * Kashiwazaki SEO Concierge.
 *
 * @package Kashiwazaki_SEO_Concierge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ks_Concierge_Cache
 */
class Ks_Concierge_Cache {

	const CRON_HOOK         = 'ks_concierge_reindex';
	const LOCK_KEY          = 'ks_concierge_reindex_lock';
	const BATCH_LIMIT       = 25;
	const STATE_KEY         = 'ks_concierge_reindex_state';

	/**
	 * Set when something asks for the drain to start over from the first page.
	 *
	 * The state option cannot simply be deleted from outside: run_reindex() reads
	 * and rewrites it under LOCK_KEY, so a delete issued while a run holds the
	 * lock is overwritten when that run finishes, and the restart is lost. The
	 * request is recorded instead and honoured by whichever run next holds the
	 * lock, which is the only place that can act on it safely.
	 */
	const RESTART_KEY       = 'ks_concierge_reindex_restart';

	/**
	 * How long a reindex lock is honoured before it is treated as abandoned.
	 *
	 * A run killed by a PHP timeout never reaches its release, so the lock must
	 * expire on its own or the drain stops for good.
	 */
	const LOCK_TIMEOUT      = 600;

	const MAX_DRAIN_BATCHES = 200;

	// Link-reachability check: how many URLs to probe per pass, the dedicated
	// drain cron hook / lock for the manual "check links now" sweep, and the
	// number of consecutive transient failures required before a reachable page
	// is demoted to 'unreachable' (one transient 5xx/timeout must not evict a
	// live page).
	const REACH_BATCH       = 15;
	const LINKCHECK_HOOK    = 'ks_concierge_check_links';
	const LINKCHECK_LOCK    = 'ks_concierge_check_links_lock';
	const LINKCHECK_RUN_KEY = 'ks_concierge_linkcheck_run';
	const PRIORITY_HOOK      = 'ks_concierge_recalc_priorities';
	const PRIORITY_STATE_KEY = 'ks_concierge_priority_state';
	const REACH_FAIL_LIMIT  = 2;

	/**
	 * How many consecutive embedding failures park a page.
	 *
	 * Without a ceiling a page that can never be embedded is re-selected by
	 * select_candidates() on every run for ever: the same URL is re-fetched, the
	 * same doomed API call is billed again, and the admin alert is re-stamped so
	 * it always looks like a fresh incident.
	 */
	const EMBED_FAIL_LIMIT  = 3;

	/**
	 * How many consecutive metadata-fetch failures mark a page broken.
	 *
	 * Matches REACH_FAIL_LIMIT: one timeout or 5xx must not evict a live page,
	 * because 'broken' deletes its (paid) vector via set_status_by_url().
	 */
	const META_FAIL_LIMIT   = 2;

	/**
	 * How long a page parked by EMBED_FAIL_LIMIT waits before being retried.
	 *
	 * Parking must not be permanent: the cause is often a setting (a wrong model
	 * or dimension count) or a page that will get its metadata later, and both are
	 * fixed without anyone knowing to clear a flag. A week is long enough that a
	 * systematic failure costs one attempt per page per week instead of one a day.
	 */
	const EMBED_RETRY_AFTER = WEEK_IN_SECONDS;

	/**
	 * Whether every configured source returned results in the last collection.
	 *
	 * @var bool
	 */
	protected $sources_ok = false;

	/**
	 * Register cron and admin-post hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::CRON_HOOK, array( $this, 'run_reindex' ) );
		add_action( self::LINKCHECK_HOOK, array( $this, 'run_link_check' ) );
		add_action( self::PRIORITY_HOOK, array( $this, 'run_priority_recalc' ) );
		add_action( 'admin_post_ks_concierge_reindex_now', array( $this, 'handle_manual_reindex' ) );
		add_action( 'admin_post_ks_concierge_check_links_now', array( $this, 'handle_check_links_now' ) );
		add_filter( 'cron_schedules', array( $this, 'add_schedules' ) );
	}

	/**
	 * Add custom cron schedules.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public function add_schedules( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'kashiwazaki-seo-concierge' ),
			);
		}
		return $schedules;
	}

	/**
	 * Clear every parked embedding failure.
	 *
	 * Parking holds a page back for EMBED_RETRY_AFTER so one unusable page is not
	 * re-billed on every run. That is right for a page-specific cause and wrong
	 * for a site-wide one: when the operator fixes the model or the dimension
	 * count, every page is parked and the corrected setting would appear to do
	 * nothing for a week. Both deliberate "try again now" actions — saving new
	 * embedding settings and pressing rebuild — release the whole set.
	 *
	 * @return int Rows released.
	 */
	public function clear_embed_parking() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$released = (int) $wpdb->query( "UPDATE {$table} SET embed_failures = 0, embed_failed_at = NULL WHERE embed_failures > 0" );
		Ks_Concierge_OpenAI::clear_page_embed_failure();
		return $released;
	}

	/**
	 * Handle the "reindex now" admin-post action.
	 *
	 * @return void
	 */
	public function handle_manual_reindex() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kashiwazaki-seo-concierge' ) );
		}
		check_admin_referer( 'ks_concierge_reindex_now' );
		// An explicit rebuild means "try everything again", including pages parked
		// by earlier failures — otherwise the button silently skips exactly the
		// pages the operator pressed it for.
		$this->clear_embed_parking();
		// Releasing the parking is not enough on its own: a drain session left
		// active carries an id cursor, and select_candidates() only looks past it,
		// so every released page below the cursor would wait for the next
		// scheduled run. Ask for a restart rather than deleting the state here —
		// a delete issued while a scheduled run holds the lock is undone when that
		// run writes its state back, and the button would silently do nothing.
		update_option( self::RESTART_KEY, 1, false );
		// Rebuilding discards answers bound to pages that changed. Pressing the
		// button asks for more than that — "answer from scratch" — and it must hold
		// even when the rebuild finds nothing new.
		$this->flush_answer_cache();
		$this->run_reindex();
		// If a concurrent run held the lock, run_reindex() returned without doing
		// anything and the request is still pending. Queue a run to consume it as
		// soon as the lock clears, instead of leaving it for the next schedule.
		//
		// Scheduled without a wp_next_scheduled() guard: the recurring event for
		// this hook is always registered, so such a guard is always false and the
		// follow-up would never be queued — the same mistake this plugin already
		// documents at the embedding-settings branch.
		if ( get_option( self::RESTART_KEY ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'kashiwazaki-seo-concierge', 'tab' => 'index', 'reindexed' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Handle the "check links now" admin-post action: queue a full reachability
	 * sweep. Every active/unreachable page is flagged pending (http_checked_at
	 * NULL), one batch is probed inline for immediate feedback, and the rest are
	 * drained by chained cron so the request never blocks on hundreds of HTTP
	 * round-trips (avoids PHP max_execution_time).
	 *
	 * @return void
	 */
	public function handle_check_links_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kashiwazaki-seo-concierge' ) );
		}
		check_admin_referer( 'ks_concierge_check_links_now' );
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$table} SET http_checked_at = NULL WHERE status IN ( 'active', 'unreachable' )" );
		update_option( self::LINKCHECK_RUN_KEY, time(), false );
		$this->run_link_check();
		wp_safe_redirect( add_query_arg( array( 'page' => 'kashiwazaki-seo-concierge', 'tab' => 'index', 'linkcheck' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Drain one batch of the queued reachability sweep and chain the next batch
	 * via cron until no pending (http_checked_at NULL) pages remain. Lock-guarded
	 * so cron and the inline kick do not collide.
	 *
	 * @return void
	 */
	public function run_link_check() {
		if ( ! Ks_Concierge_Settings::get( 'reachability_check', true ) ) {
			delete_option( self::LINKCHECK_RUN_KEY );
			return;
		}
		// Same atomic claim as the reindex lock: the previous check-then-set let a
		// scheduled sweep and a manual one probe every URL twice.
		if ( ! self::acquire_lock( self::LINKCHECK_LOCK ) ) {
			return;
		}
		try {
			$this->reachability_pass( self::REACH_BATCH, 'http_checked_at IS NULL' );
			global $wpdb;
			$table = $wpdb->prefix . 'ks_concierge_pages';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$remaining = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IN ( 'active', 'unreachable' ) AND http_checked_at IS NULL" );
			if ( $remaining > 0 ) {
				wp_schedule_single_event( time(), self::LINKCHECK_HOOK );
			} else {
				delete_option( self::LINKCHECK_RUN_KEY );
			}
		} finally {
			self::release_lock( self::LINKCHECK_LOCK );
		}
	}

	/**
	 * Value of each lock this process currently owns, keyed by lock option name.
	 *
	 * Release must be conditional on the exact value written at acquisition:
	 * without it, a run that reclaimed an expired lock would be released by the
	 * very process whose lock had expired, handing the lock to a third caller
	 * while the owner is still working.
	 *
	 * @var array<string,string>
	 */
	protected static $held_locks = array();


	/**
	 * Set once this request has lost a lease it was holding.
	 *
	 * Clearing the held-lock entry alone is not enough: with nothing held, the
	 * guard would read as "not part of a drain" and every later write in the same
	 * request would be allowed through — exactly the writes the guard exists to
	 * stop. The loss is therefore sticky for the rest of the request.
	 *
	 * @var bool
	 */
	protected static $lease_lost = false;

	/**
	 * Take a lock, or report that another run already holds it.
	 *
	 * Checking with get_transient() and then setting it is two separate steps, so
	 * a scheduled run and a manual one can both read "free" and proceed together:
	 * they would process the same candidates, send and pay for the same embedding
	 * calls twice, and overwrite each other's cursor.
	 *
	 * Both paths below are single statements whose outcome the database decides:
	 * INSERT IGNORE claims a free lock, and the unique index on option_name lets
	 * exactly one caller win; an expired lock is taken over by an UPDATE whose
	 * WHERE clause carries the expiry test itself, so nothing can slip between
	 * deciding it is expired and taking it.
	 *
	 * Every timestamp is produced and compared by the database. PHP's time()
	 * belongs to whichever web head runs the request, and a site behind several of
	 * them can have clocks minutes apart: one host would read a lock taken seconds
	 * ago as long expired and take it over while its owner is still working. The
	 * database is the one clock they already share.
	 *
	 * @param string $key Lock option name.
	 * @return bool Whether the lock was taken.
	 */
	protected static function acquire_lock( $key ) {
		global $wpdb;
		$token = wp_generate_password( 20, false, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$taken = (int) $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload )
				 VALUES ( %s, CONCAT( UNIX_TIMESTAMP(), '|', %s ), 'no' )",
				$key,
				$token
			)
		);
		if ( $taken > 0 ) {
			return self::remember_lock( $key, $token );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$won = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options}
				 SET option_value = CONCAT( UNIX_TIMESTAMP(), '|', %s )
				 WHERE option_name = %s
				   AND CAST( SUBSTRING_INDEX( option_value, '|', 1 ) AS UNSIGNED ) < ( UNIX_TIMESTAMP() - %d )",
				$token,
				$key,
				self::LOCK_TIMEOUT
			)
		);
		if ( $won > 0 ) {
			return self::remember_lock( $key, $token );
		}
		return false;
	}

	/**
	 * Read back and record the value just written for a lock.
	 *
	 * The stored value carries the database's clock, so it is read back rather
	 * than reconstructed here; renew and release both match on it exactly.
	 *
	 * The read-back is a separate statement from the write, so between the two the
	 * process can stall long enough for the lease to expire and another run to
	 * take the row. Recording whatever is there would then make this process
	 * believe it owns the other one's lock, and both would run as owner until the
	 * next heartbeat. Only a row still carrying the token this call generated is
	 * accepted as ours.
	 *
	 * @param string $key   Lock option name.
	 * @param string $token Token written by the caller.
	 * @return bool Whether the lock is confirmed held by this process.
	 */
	protected static function remember_lock( $key, $token ) {
		global $wpdb;
		self::forget_option_cache( $key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		if ( null === $stored ) {
			return false;
		}
		$stored = (string) $stored;
		if ( (string) substr( (string) strstr( $stored, '|' ), 1 ) !== (string) $token ) {
			// Someone else's value: the lease was taken over between the write and
			// this read. Claim nothing.
			unset( self::$held_locks[ $key ] );
			self::$lease_lost = true;
			return false;
		}
		self::$held_locks[ $key ] = $stored;
		self::$lease_lost         = false;
		return true;
	}

	/**
	 * Release a lock taken with acquire_lock().
	 *
	 * Conditional on the value written at acquisition, so a run whose lock has
	 * already been taken over cannot delete the new owner's lock on its way out.
	 *
	 * @param string $key Lock option name.
	 * @return void
	 */
	protected static function release_lock( $key ) {
		global $wpdb;
		if ( ! isset( self::$held_locks[ $key ] ) ) {
			return;
		}
		$mine = self::$held_locks[ $key ];
		unset( self::$held_locks[ $key ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $mine ) );
		self::forget_option_cache( $key );
	}

	/**
	 * Extend the lease on a lock this process holds.
	 *
	 * The lock is a lease, not a permanent claim: it has to expire on its own or a
	 * run killed by a PHP timeout would block the drain for good. But a batch can
	 * legitimately outlive the lease — twenty-five pages, each able to spend
	 * fifteen seconds fetching and thirty on the embedding call, exceed ten
	 * minutes without anything being wrong — and once the lease lapses another run
	 * takes the lock over and works the same rows in parallel, paying for the same
	 * calls twice. So the lease is renewed as the batch progresses, and a renewal
	 * that fails means the lock is gone and the caller must stop.
	 *
	 * There is deliberately no "renewed recently, skip the query" shortcut: that
	 * would judge the lease from this host's clock, which is the assumption the
	 * database timestamps exist to remove.
	 *
	 * @param string $key Lock option name.
	 * @return bool Whether the lock is still held after the attempt.
	 */
	protected static function renew_lock( $key ) {
		global $wpdb;
		if ( self::$lease_lost || ! isset( self::$held_locks[ $key ] ) ) {
			return false;
		}
		$mine  = self::$held_locks[ $key ];
		$token = wp_generate_password( 20, false, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$renewed = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options}
				 SET option_value = CONCAT( UNIX_TIMESTAMP(), '|', %s )
				 WHERE option_name = %s AND option_value = %s",
				$token,
				$key,
				$mine
			)
		);
		if ( $renewed > 0 ) {
			return self::remember_lock( $key, $token );
		}
		// The row no longer carries our value: another run has taken the lease.
		// Forget it so the finally block cannot delete the new owner's lock, and
		// remember the loss so nothing else in this request writes shared state.
		unset( self::$held_locks[ $key ] );
		self::$lease_lost = true;
		return false;
	}

	/**
	 * Whether this process may still write shared drain state.
	 *
	 * Guarding each caller separately kept missing paths: the metadata fetch, the
	 * reconcile sweep and the reachability probes each run long enough to outlive
	 * a lease, and each then wrote rows, deleted vectors or purged cached answers.
	 * The check belongs with the write instead, so a new call site cannot forget
	 * it.
	 *
	 * A process holding no lock is not part of a drain (an admin action, an
	 * exclude-rule re-apply) and is free to proceed; one that held a lock and lost
	 * it must not touch anything the new owner is now responsible for.
	 *
	 * @return bool
	 */
	protected static function lease_ok() {
		if ( self::$lease_lost ) {
			return false;
		}
		foreach ( array( self::LOCK_KEY, self::LINKCHECK_LOCK ) as $key ) {
			if ( isset( self::$held_locks[ $key ] ) && ! self::renew_lock( $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Drop an option from the object cache after writing it with raw SQL.
	 *
	 * The lock is written straight to the table so the write is atomic, which
	 * leaves any cached copy (including the "this option does not exist" list)
	 * stale for the rest of the request.
	 *
	 * @param string $key Option name.
	 * @return void
	 */
	protected static function forget_option_cache( $key ) {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		// 'alloptions' is deliberately not touched. The lock row is written with
		// autoload 'no', so it can never be in that bundle — and this runs on every
		// lease renewal, which happens several times per page of a drain. Flushing
		// the autoloaded-options cache that often would make every later
		// get_option() in the request reload the whole set from the database.
	}

	/**
	 * Run one reindex batch. A reindex is a drain session: discovery (parse the
	 * sources into the pages table) runs once at session start, then the
	 * embedding phase processes one batch of pages that need (re)embedding and
	 * chains the next batch until the backlog is drained. Lock-guarded so cron
	 * and manual triggers do not collide, with try/finally lock release.
	 *
	 * @return array{processed:int,broken:int,skipped:int}
	 */
	public function run_reindex() {
		$stats = array(
			'processed' => 0,
			'broken'    => 0,
			'skipped'   => 0,
		);
		if ( ! self::acquire_lock( self::LOCK_KEY ) ) {
			return $stats;
		}

		try {
			// The embedding phase depends on the embed-role breaker; when it is
			// open we pause without wiping (the current-sig rows keep serving).
			if ( Ks_Concierge_OpenAI::is_breaker_open( 'embed' ) ) {
				return $stats;
			}

			// Honour a pending restart request now that the lock is held: this is
			// the only point at which discarding the session cannot be undone by a
			// concurrent run writing its own state back.
			if ( get_option( self::RESTART_KEY ) ) {
				delete_option( self::RESTART_KEY );
				delete_option( self::STATE_KEY );
			}

			$state = get_option( self::STATE_KEY, array() );
			if ( ! is_array( $state ) || empty( $state['active'] ) ) {
				// Start a new drain session: discovery runs exactly once here.
				$this->discovery();
				// discovery() returns early when it loses the lease, so the session
				// it was preparing is incomplete — recording it as active would let
				// the next run resume a half-built queue and skip discovery.
				if ( ! self::renew_lock( self::LOCK_KEY ) ) {
					return $stats;
				}
				$state = array(
					'active'     => true,
					'cursor_id'  => 0,
					'depth'      => 0,
					'started_at' => time(),
				);
				update_option( self::STATE_KEY, $state, false );
			}

			$model        = (string) Ks_Concierge_Settings::get( 'embeddings_model', 'text-embedding-3-small' );
			$dims         = (int) Ks_Concierge_Settings::get( 'embeddings_dims', 1536 );
			$cursor       = (int) $state['cursor_id'];
			$candidates   = $this->select_candidates( $cursor, self::BATCH_LIMIT );
			$rows_selected = count( $candidates );

			$parser = new Ks_Concierge_Parser();
			foreach ( $candidates as $page ) {
				$cursor = max( $cursor, (int) $page->id );

				// Keep the lease alive across a long batch, and stop at once if it
				// has already been taken over: continuing would mean two runs
				// embedding the same pages and paying for both.
				if ( ! self::renew_lock( self::LOCK_KEY ) ) {
					break;
				}

				// Per-page breaker check: stop the batch cleanly if the budget is
				// exhausted mid-run (resume on the next scheduled run).
				if ( Ks_Concierge_OpenAI::is_breaker_open( 'embed' ) ) {
					break;
				}

				$url     = (string) $page->url;
				$title   = (string) $page->title;
				$summary = (string) $page->summary;

				// An empty content hash means "read this page again": it is new, its
				// source reports a later modification date, or the way its text is
				// extracted has changed. The previous text stays in place until then,
				// so the page keeps being found and described in the meantime.
				$has_text = ( '' !== $title && '' !== $summary );
				if ( ! $has_text || '' === (string) $page->content_hash ) {
					$meta = $parser->fetch_page_meta( $url );
					if ( null === $meta ) {
						if ( $parser->last_meta_not_html ) {
							// Reachable, but not a page: an image or PDF listed in the
							// source. It is not broken and never will be embeddable, so
							// park it with an explanation instead of retrying it and
							// instead of deleting anything.
							$this->record_embed_failure(
								(int) $page->id,
								$url,
								__( 'このURLはページではなくファイル（画像やPDFなど）でした。記事以外のURLが一覧に含まれています。', 'kashiwazaki-seo-concierge' ),
								true
							);
							$stats['skipped']++;
							continue;
						}
						// A timeout, a DNS blip or a 502 looks identical here to a
						// genuinely dead URL, and 'broken' deletes the page's paid
						// vector, so demote only after repeated failures — the same
						// policy the reachability sweep already applies.
						$fails = (int) $this->bump_failure( (int) $page->id, 'meta_failures' );
						if ( $fails >= self::META_FAIL_LIMIT && $has_text ) {
							// The page is already indexed and only the re-read failed.
							// Keep what is there; whether the page still exists is for
							// the reachability check to decide.
							$this->upsert_page( $url, $title, $summary, hash( 'sha256', $title . '|' . $summary ), $page->lastmod );
							$this->reset_failure( (int) $page->id, 'meta_failures' );
							$stats['skipped']++;
						} elseif ( $fails >= self::META_FAIL_LIMIT ) {
							$this->upsert_broken( $url );
							$stats['broken']++;
						} else {
							$stats['skipped']++;
						}
						continue;
					}
					$this->reset_failure( (int) $page->id, 'meta_failures' );
					$title   = '' === $meta['title'] ? $title : $meta['title'];
					$summary = '' === $meta['summary'] ? $summary : $meta['summary'];
				}

				$embed_input = trim( $title . "\n" . $summary );
				if ( '' === $embed_input ) {
					// Nothing to embed. Sending this would be refused by the provider
					// with "input cannot be an empty string" after the request had
					// already been billed and counted, and — because no vector is
					// stored — the same page would be picked again on every later
					// run. Park it instead of paying for the refusal.
					$this->record_embed_failure(
						(int) $page->id,
						$url,
						__( '対象ページからタイトルも説明文も取得できませんでした（記事ではないURLの可能性があります）。', 'kashiwazaki-seo-concierge' )
					);
					$stats['skipped']++;
					continue;
				}

				$content_hash = hash( 'sha256', $title . '|' . $summary );
				$page_id      = $this->upsert_page( $url, $title, $summary, $content_hash, $page->lastmod );
				if ( ! $page_id ) {
					continue;
				}
				if ( $content_hash === (string) $page->embedded_hash ) {
					// Read again and found unchanged: the stored vector was made from
					// exactly this text, so there is nothing to pay for.
					$stats['skipped']++;
					continue;
				}

				$result = Ks_Concierge_OpenAI::embed( array( $embed_input ) );
				// A single embedding call can outlast the lease on its own: the HTTP
				// timeout is filterable and the request is attempted twice. Re-check
				// before writing anything, so a run whose lock was taken over while
				// it waited does not record a vector or a failure against rows the
				// new owner is already working on.
				if ( ! self::renew_lock( self::LOCK_KEY ) ) {
					break;
				}
				if ( is_wp_error( $result ) || empty( $result['vectors'][0] ) ) {
					if ( Ks_Concierge_OpenAI::is_site_wide_failure( $result ) ) {
						// Nothing to do with this page: the key, the cap or the
						// counter table is the problem, and every remaining page in
						// the batch would fail the same way. Recording it here would
						// give good URLs failure strikes, park them for a week and
						// name them on the settings screen as the thing to exclude.
						// The provider-level error is already recorded by request().
						break;
					}
					$this->record_embed_failure(
						$page_id,
						$url,
						is_wp_error( $result ) ? $result->get_error_message() : __( 'ベクトルが返りませんでした。', 'kashiwazaki-seo-concierge' )
					);
					$stats['skipped']++;
					continue;
				}
				if ( ! Ks_Concierge_Embeddings::store( $page_id, $result['vectors'][0], $model, $dims, $content_hash ) ) {
					// The call succeeded and was billed, but the vector could not be
					// stored — normally because the returned size does not match the
					// configured dimensions. Without this branch the page would be
					// counted as processed, re-selected for ever, and re-billed on
					// every run, with nothing on screen to say search is empty.
					$returned = count( $result['vectors'][0] );
					// store() refuses for two different reasons, and naming the wrong
					// one sends the operator after the wrong setting: a zero-length or
					// non-finite vector normalises to null even when its size is
					// correct, which would otherwise be reported as "configured 1536 /
					// returned 1536".
					$store_reason = ( $returned !== $dims )
						? sprintf(
							/* translators: 1: configured dimension count, 2: returned dimension count. */
							__( '返ってきたベクトルの次元数が設定と一致しません（設定 %1$d / 実際 %2$d）。モデル名と次元数の組み合わせを確認してください。', 'kashiwazaki-seo-concierge' ),
							$dims,
							$returned
						)
						: __( '返ってきたベクトルを保存できませんでした（値が正規化できない内容でした）。モデルの応答を確認してください。', 'kashiwazaki-seo-concierge' );
					$this->record_embed_failure( $page_id, $url, $store_reason );
					$stats['skipped']++;
					continue;
				}
				$this->reset_failure( $page_id, 'embed_failures' );
				Ks_Concierge_OpenAI::clear_page_embed_failure( $url );
				$stats['processed']++;
			}

			// Advance the cursor past every selected row (success or not) so a
			// failing page does not stall the drain; it retries on the next pass.
			$state['cursor_id'] = $cursor;
			$state['depth']     = (int) $state['depth'] + 1;

			Ks_Concierge_Embeddings::flush_matrix_cache();
			update_option( 'ks_concierge_last_reindex', time(), false );

			// Every write below is shared state (the drain cursor, the chained
			// event). A run that has lost its lease is no longer the authority on
			// any of it: writing here would roll the new owner's cursor back to
			// this run's stale value and re-queue work it is already doing.
			if ( ! self::renew_lock( self::LOCK_KEY ) ) {
				return $stats;
			}

			if ( 0 === $rows_selected || $state['depth'] >= self::MAX_DRAIN_BATCHES ) {
				// Backlog drained (or depth cap reached: hand back to regular cron).
				// Run the periodic link-reachability sweep only here — when the
				// embedding drain is idle — so a long initial drain (which chains
				// many back-to-back batches) does not fire a storm of HTTP probes;
				// in steady state each cron tick probes one small least-recently-
				// checked batch, catching pages that 404 after indexing.
				if ( Ks_Concierge_Settings::get( 'reachability_check', true ) ) {
					$this->reachability_pass( self::REACH_BATCH );
					Ks_Concierge_Embeddings::flush_matrix_cache();
				}
				// The sweep above spends the whole batch waiting on HTTP, so the
				// lease can be gone by now even though it was held a moment ago.
				// Marking the session inactive here would stop the new owner's
				// chain of batches.
				if ( ! self::lease_ok() ) {
					return $stats;
				}
				$state['active'] = false;
				update_option( self::STATE_KEY, $state, false );
			} else {
				if ( ! self::lease_ok() ) {
					return $stats;
				}
				update_option( self::STATE_KEY, $state, false );
				wp_schedule_single_event( time(), self::CRON_HOOK );
			}
		} finally {
			self::release_lock( self::LOCK_KEY );
		}

		return $stats;
	}

	/**
	 * Discovery phase: parse the sources into the pages table (run once per drain
	 * session). Cheap relative to embedding — no per-page metadata HTTP here.
	 *
	 * @return void
	 */
	protected function discovery() {
		global $wpdb;
		$parser  = new Ks_Concierge_Parser();
		$entries = $this->collect_entries( $parser );

		// collect_entries() above may have spent minutes fetching sources. Confirm
		// the lease before the destructive step: reconcile_removed() demotes pages
		// and deletes their vectors, which must never run from a run that has
		// already been superseded.
		if ( ! self::renew_lock( self::LOCK_KEY ) ) {
			return;
		}
		if ( ! empty( $entries ) && $this->sources_ok ) {
			$this->reconcile_removed( wp_list_pluck( $entries, 'url' ) );
		}

		foreach ( $entries as $entry ) {
			// Discovery is the other half of the run that can outlast the lease:
			// collect_entries() fetches every child sitemap sequentially, and this
			// loop then writes a row per entry. Renew as it goes, and stop the
			// moment the lease is gone so two runs never reconcile in parallel.
			if ( ! self::renew_lock( self::LOCK_KEY ) ) {
				return;
			}
			$url = $entry['url'];
			if ( $this->is_excluded( $url ) ) {
				$this->set_status_by_url( $url, 'excluded' );
				continue;
			}
			$title   = isset( $entry['title'] ) ? (string) $entry['title'] : '';
			$summary = isset( $entry['summary'] ) ? (string) $entry['summary'] : '';
			$lastmod = isset( $entry['lastmod'] ) ? $entry['lastmod'] : null;
			$existing = $this->get_page_by_url( $url );

			if ( '' !== $title && '' !== $summary ) {
				// llms.txt provides the content directly: store it with its hash.
				$this->upsert_page( $url, $title, $summary, hash( 'sha256', $title . '|' . $summary ), $lastmod );
				continue;
			}

			// Sitemap-only URL: upsert position/lastmod, keep existing meta/hash.
			if ( $existing ) {
				$changed = ( null !== $lastmod && ! empty( $existing->lastmod ) && $lastmod > $existing->lastmod );
				// Preserve a reachability demotion (see upsert_page): a page marked
				// 'unreachable' stays so until a successful probe restores it.
				$new_status = ( 'unreachable' === (string) $existing->status ) ? 'unreachable' : 'active';
				// Reviving a page must clear its metadata-failure tally too: carried
				// over, a revived page would be one blip away from the limit and get
				// demoted again on the next single timeout — losing the grace period
				// this counter exists to provide.
				if ( 'active' === $new_status && 'active' !== (string) $existing->status ) {
					$this->reset_failure( (int) $existing->id, 'meta_failures' );
				}
				$data = array(
					'lastmod'    => $lastmod,
					'status'     => $new_status,
					'priority'   => $this->priority_for( $url ),
					// Recomputed like priority. Detection rules can change, and
					// a row keeping a value from the old rules would stay
					// filtered out of results that should include it.
					'lang'       => self::detect_lang( $url ),
					'updated_at' => current_time( 'mysql', true ),
				);
				if ( $changed ) {
					// Have the embedding phase read the page again, without dropping
					// the existing text or vector from search. Clearing the vector's
					// hash instead, as before, paid for a new vector of the old text:
					// the page itself was never fetched a second time.
					$data['content_hash'] = '';
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update( $wpdb->prefix . 'ks_concierge_pages', $data, array( 'id' => $existing->id ) );
				if ( $changed ) {
					// Answers that recommended this page were written from its old
					// title and summary, so they no longer describe it.
					$this->purge_answer_cache_for_url( $url );
				}
				continue;
			}
			// New sitemap-only page: metadata fetched later in the embedding phase.
			$this->upsert_page( $url, '', '', '', $lastmod );
		}
	}

	/**
	 * Increment a per-page failure counter and return the new value.
	 *
	 * @param int    $page_id Page id.
	 * @param string $column  'embed_failures' or 'meta_failures'.
	 * @return int New counter value (0 when the page id is unusable).
	 */
	protected function bump_failure( $page_id, $column ) {
		global $wpdb;
		if ( ! self::lease_ok() ) {
			return 0;
		}

		$page_id = (int) $page_id;
		// Whitelisted, never interpolated from caller input beyond this check.
		if ( ! in_array( $column, array( 'embed_failures', 'meta_failures' ), true ) || $page_id <= 0 ) {
			return 0;
		}
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = {$column} + 1 WHERE id = %d", $page_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE id = %d", $page_id ) );
	}

	/**
	 * Clear a per-page failure counter after a success.
	 *
	 * @param int    $page_id Page id.
	 * @param string $column  'embed_failures' or 'meta_failures'.
	 * @return void
	 */
	protected function reset_failure( $page_id, $column ) {
		global $wpdb;
		if ( ! self::lease_ok() ) {
			return;
		}

		$page_id = (int) $page_id;
		if ( ! in_array( $column, array( 'embed_failures', 'meta_failures' ), true ) || $page_id <= 0 ) {
			return;
		}
		$table = $wpdb->prefix . 'ks_concierge_pages';
		$data  = array( $column => 0 );
		if ( 'embed_failures' === $column ) {
			$data['embed_failed_at'] = null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $table, $data, array( 'id' => $page_id ) );
	}

	/**
	 * Record an embedding failure against a page and surface the reason once the
	 * page is parked.
	 *
	 * The counter is what stops the permanent retry loop; the recorded message is
	 * what lets the operator see WHICH page is failing and why, instead of only a
	 * provider error with no context.
	 *
	 * @param int    $page_id    Page id.
	 * @param string $url        Page URL (for the operator-facing message).
	 * @param string $reason     Failure reason.
	 * @param bool   $definitive Whether the cause cannot change on a retry (the URL
	 *                           is a file, not a page). Such a failure is reported
	 *                           immediately instead of after EMBED_FAIL_LIMIT.
	 *                           No call to this method demotes a page to 'broken';
	 *                           that is the metadata-failure path's decision.
	 * @return void
	 */
	protected function record_embed_failure( $page_id, $url, $reason, $definitive = false ) {
		global $wpdb;
		if ( ! self::lease_ok() ) {
			return;
		}

		$fails = $this->bump_failure( (int) $page_id, 'embed_failures' );
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $table, array( 'embed_failed_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $page_id ) );
		// A definitive cause (the URL is a file, not a page) will not resolve by
		// retrying, so it is reported at once rather than after three rounds.
		if ( $definitive || $fails >= self::EMBED_FAIL_LIMIT ) {
			Ks_Concierge_OpenAI::record_page_embed_failure( (string) $url, (string) $reason );
		}
	}

	/**
	 * Select the next batch of active pages needing (re)embedding for the current
	 * embedding signature, using an id cursor (no source re-fetch per batch).
	 *
	 * Pages parked by repeated embedding failures are held back until the retry
	 * window elapses, so one unusable page cannot be re-billed on every run.
	 *
	 * @param int $cursor Last processed page id.
	 * @param int $limit  Batch size.
	 * @return object[]
	 */
	protected function select_candidates( $cursor, $limit ) {
		global $wpdb;
		$pages = $wpdb->prefix . 'ks_concierge_pages';
		$emb   = $wpdb->prefix . 'ks_concierge_embeddings';
		$sig   = Ks_Concierge_Embeddings::current_embed_sig();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.*, e.content_hash AS embedded_hash FROM {$pages} p
				 LEFT JOIN {$emb} e ON e.page_id = p.id AND e.embed_sig = %s
				 WHERE p.status = 'active' AND p.id > %d
				 AND ( e.id IS NULL OR e.content_hash IS NULL OR e.content_hash <> p.content_hash )
				 AND ( p.embed_failures < %d OR p.embed_failed_at IS NULL OR p.embed_failed_at < %s )
				 ORDER BY p.id ASC
				 LIMIT %d",
				$sig,
				(int) $cursor,
				self::EMBED_FAIL_LIMIT,
				gmdate( 'Y-m-d H:i:s', time() - self::EMBED_RETRY_AFTER ),
				(int) $limit
			)
		);
	}

	/**
	 * Mark active pages that are absent from the current source URL set as broken
	 * and remove their embeddings.
	 *
	 * @param string[] $current_urls URLs present in the current source.
	 * @return void
	 */
	protected function reconcile_removed( array $current_urls ) {
		global $wpdb;
		$hashes = array();
		foreach ( $current_urls as $url ) {
			$hashes[] = hash( 'sha256', $url );
		}
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return;
		}
		$pages        = $wpdb->prefix . 'ks_concierge_pages';
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$pages} WHERE status = 'active' AND url_hash NOT IN ({$placeholders})", $hashes ) );
		$ids = array_map( 'intval', (array) $ids );
		if ( empty( $ids ) ) {
			return;
		}
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			// The number of removed pages is unbounded and each chunk demotes rows,
			// deletes their vectors and purges cached answers. Stop the moment the
			// lease is gone rather than keep destroying state the new owner now
			// owns; the remaining chunks are picked up by the next discovery.
			if ( ! self::lease_ok() ) {
				return;
			}
			$ph = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// Capture URLs before the status change so cached answers that point at
			// these now-removed pages can be purged (same cache-integrity guarantee
			// as set_status_by_url; this bulk path bypasses that helper).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$urls = $wpdb->get_col( $wpdb->prepare( "SELECT url FROM {$pages} WHERE id IN ({$ph})", $chunk ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$pages} SET status = 'broken' WHERE id IN ({$ph})", $chunk ) );
			Ks_Concierge_Embeddings::delete_for_pages( $chunk );
			foreach ( (array) $urls as $removed_url ) {
				$this->purge_answer_cache_for_url( (string) $removed_url );
			}
		}
	}

	/**
	 * Gather candidate entries from llms.txt (preferred) and/or sitemap.xml.
	 *
	 * @param Ks_Concierge_Parser $parser Parser instance.
	 * @return array<int,array<string,mixed>>
	 */
	protected function collect_entries( $parser ) {
		$entries     = array();
		$llms_url    = (string) Ks_Concierge_Settings::get( 'llms_txt_url', '' );
		$llms_on     = (bool) Ks_Concierge_Settings::get( 'llms_txt_enabled', true );
		$sitemap_url = (string) Ks_Concierge_Settings::get( 'sitemap_url', '' );
		$sources_ok  = true;

		if ( $llms_on && '' !== $llms_url ) {
			$llms = $parser->parse_llms_txt( $llms_url );
			// A truncated llms.txt still parses cleanly from its surviving prefix,
			// so "not empty" is not enough to call the list authoritative. Treating
			// a partial list as complete would let reconcile_removed() mark every
			// URL past the cut as broken and delete its paid vector.
			if ( empty( $llms ) || $parser->fetch_truncated ) {
				$sources_ok = false;
			}
			foreach ( $llms as $e ) {
				$entries[ $e['url'] ] = array(
					'url'     => $e['url'],
					'title'   => $e['title'],
					'summary' => $e['summary'],
					'lastmod' => null,
				);
			}
		}

		if ( '' !== $sitemap_url ) {
			$sitemap = $parser->parse_sitemap( $sitemap_url );
			if ( empty( $sitemap ) || $parser->sitemap_incomplete || $parser->fetch_truncated ) {
				$sources_ok = false;
			}
			foreach ( $sitemap as $e ) {
				if ( isset( $entries[ $e['url'] ] ) ) {
					if ( null !== $e['lastmod'] ) {
						$entries[ $e['url'] ]['lastmod'] = $e['lastmod'];
					}
					continue;
				}
				$entries[ $e['url'] ] = array(
					'url'     => $e['url'],
					'title'   => '',
					'summary' => '',
					'lastmod' => $e['lastmod'],
				);
			}
		}

		$this->sources_ok = $sources_ok;
		return array_values( $entries );
	}

	/**
	 * Check a URL against the exclude rules (one pattern per line, substring).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	protected function is_excluded( $url ) {
		$raw = (string) Ks_Concierge_Settings::get( 'exclude_rules', '' );
		if ( '' === trim( $raw ) ) {
			return false;
		}
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && false !== strpos( $url, $line ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Re-apply the current exclude rules to already-indexed pages and refresh the
	 * search index. Toggles pages between 'active' and 'excluded' based on the
	 * rules (never touching 'broken' pages), then flushes the matrix cache so the
	 * change is reflected immediately without a full reindex. Vectors are kept, so
	 * removing a rule re-includes its pages without re-embedding.
	 *
	 * @return int Number of pages whose status changed.
	 */
	public function apply_exclude_rules() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = $wpdb->get_results( "SELECT url, status FROM {$table} WHERE status IN ( 'active', 'excluded' )" );
		$changed = 0;
		foreach ( (array) $rows as $row ) {
			$should = $this->is_excluded( $row->url );
			if ( $should && 'excluded' !== $row->status ) {
				$this->set_status_by_url( $row->url, 'excluded' );
				$changed++;
			} elseif ( ! $should && 'excluded' === $row->status ) {
				$this->set_status_by_url( $row->url, 'active' );
				$changed++;
			}
		}
		if ( $changed > 0 ) {
			Ks_Concierge_Embeddings::mark_index_changed();
		}
		return $changed;
	}

	/**
	 * Compute the priority bump for a URL from the priority rules.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	protected function priority_for( $url ) {
		$raw = (string) Ks_Concierge_Settings::get( 'priority_rules', '' );
		if ( '' === trim( $raw ) ) {
			return 0;
		}
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && false !== strpos( $url, $line ) ) {
				return 10;
			}
		}
		return 0;
	}

	/**
	 * Re-apply the priority rules in batches, chaining until every page is done.
	 *
	 * A dedicated job rather than a piggyback on the reindex: the reindex only
	 * recomputes priority as a side effect of discovery, which it skips entirely
	 * when a drain session is already active. The setting would then appear to
	 * have been saved while nothing changed.
	 *
	 * @return void
	 */
	public function run_priority_recalc() {
		$state  = get_option( self::PRIORITY_STATE_KEY, array() );
		$offset = ( is_array( $state ) && isset( $state['offset'] ) ) ? (int) $state['offset'] : 0;
		$batch  = 500;

		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, priority FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", $batch, $offset ) );
		if ( ! $rows ) {
			delete_option( self::PRIORITY_STATE_KEY );
			// Ordering and cached answers both depend on priority, so both are
			// invalidated once — at the end, not per batch.
			Ks_Concierge_Embeddings::flush_matrix_cache();
			$this->flush_answer_cache();
			return;
		}
		foreach ( $rows as $row ) {
			$priority = $this->priority_for( (string) $row->url );
			if ( (int) $row->priority === $priority ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $table, array( 'priority' => $priority ), array( 'id' => (int) $row->id ), array( '%d' ), array( '%d' ) );
		}
		update_option( self::PRIORITY_STATE_KEY, array( 'offset' => $offset + count( $rows ) ), false );
		wp_schedule_single_event( time(), self::PRIORITY_HOOK );
	}

	/**
	 * Count indexed pages.
	 *
	 * @return int
	 */
	public static function page_count() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Re-apply the priority rules to every indexed page.
	 *
	 * Priority is otherwise only computed while a page is being indexed, so
	 * editing the rules had no effect until each page happened to be reindexed —
	 * the setting appeared to do nothing. Called when the rules change.
	 *
	 * @return int Rows whose priority changed.
	 */
	public function recalculate_priorities( $limit = 0 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		$limit = (int) $limit;
		if ( $limit > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, priority FROM {$table} LIMIT %d", $limit ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( "SELECT id, url, priority FROM {$table}" );
		}
		if ( ! $rows ) {
			return 0;
		}
		$changed = 0;
		foreach ( $rows as $row ) {
			$priority = $this->priority_for( (string) $row->url );
			if ( (int) $row->priority === $priority ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $table, array( 'priority' => $priority ), array( 'id' => (int) $row->id ), array( '%d' ), array( '%d' ) );
			$changed++;
		}
		if ( $changed > 0 ) {
			// The matrix carries priority for tie-breaking, and cached answers were
			// produced under the old ordering.
			Ks_Concierge_Embeddings::flush_matrix_cache();
			$this->flush_answer_cache();
		}
		return $changed;
	}

	/**
	 * Get a page row by URL.
	 *
	 * @param string $url URL.
	 * @return object|null
	 */
	public function get_page_by_url( $url ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE url_hash = %s", hash( 'sha256', $url ) ) );
	}

	/**
	 * Insert or update a page row, marking it active.
	 *
	 * @param string      $url          URL.
	 * @param string      $title        Title.
	 * @param string      $summary      Summary.
	 * @param string      $content_hash Content hash.
	 * @param string|null $lastmod      Lastmod datetime.
	 * @return int Page id (0 on failure).
	 */
	protected function upsert_page( $url, $title, $summary, $content_hash, $lastmod ) {
		global $wpdb;
		if ( ! self::lease_ok() ) {
			return 0;
		}

		$table    = $wpdb->prefix . 'ks_concierge_pages';
		$url_hash = hash( 'sha256', $url );
		$source   = Ks_Concierge_Settings::get( 'llms_txt_enabled', true ) && '' !== (string) Ks_Concierge_Settings::get( 'llms_txt_url', '' ) ? 'llms_txt' : 'sitemap';
		$data     = array(
			'url'          => $url,
			'url_hash'     => $url_hash,
			'title'        => $title,
			'summary'      => $summary,
			'content_hash' => $content_hash,
			'lastmod'      => $lastmod,
			'source'       => $source,
			'status'       => 'active',
			'priority'     => $this->priority_for( $url ),
			'lang'         => self::detect_lang( $url ),
			'updated_at'   => current_time( 'mysql', true ),
		);
		$existing = $this->get_page_by_url( $url );
		if ( $existing ) {
			// Preserve a link-reachability demotion: discovery / re-embed must not
			// blindly re-activate a page the link check marked 'unreachable'. Only a
			// successful reachability probe (reachability_pass) restores it to active.
			if ( 'unreachable' === (string) $existing->status ) {
				$data['status'] = 'unreachable';
			}
			// New content is a new chance: a page parked for repeated embedding
			// failures must not stay parked once the thing that failed has changed.
			// Without this the retry window is the only way back, so a page that
			// gains a title tomorrow stays out of search for a week.
			if ( '' !== (string) $content_hash && (string) $existing->content_hash !== (string) $content_hash ) {
				$data['embed_failures']  = 0;
				$data['embed_failed_at'] = null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $table, $data, array( 'id' => $existing->id ) );
			return (int) $existing->id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $table, $data );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Mark a URL as broken (excluded from guidance).
	 *
	 * @param string $url URL.
	 * @return void
	 */
	protected function upsert_broken( $url ) {
		if ( ! self::lease_ok() ) {
			return;
		}
		$existing = $this->get_page_by_url( $url );
		if ( $existing ) {
			$this->set_status_by_url( $url, 'broken' );
			return;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$table,
			array(
				'url'        => $url,
				'url_hash'   => hash( 'sha256', $url ),
				'status'     => 'broken',
				'source'     => 'sitemap',
				'updated_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Delete expired answer-cache rows, and cap the table.
	 *
	 * The rows carry an expiry and the reader honours it, but nothing ever removed
	 * them: the daily sweep covered the logs and the rate-limit rows only, so every
	 * distinct question left a row (with its full answer) in the table for good. A
	 * public endpoint feeds it, so it grows without any bound the caps introduced
	 * elsewhere can apply — they limit AI calls, and an expired row costs nothing
	 * to keep making.
	 *
	 * @return int Rows removed.
	 */
	public static function prune_answer_cache() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_cache';
		$now   = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$removed = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at IS NOT NULL AND expires_at < %s", $now ) );

		// A ceiling as well as an expiry: a burst of distinct questions can fill
		// the table inside one TTL window, and answers are stored whole.
		$max = (int) apply_filters( 'ks_concierge_max_cache_rows', 20000 );
		if ( $max > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			if ( $count > $max ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY id ASC LIMIT %d", $count - $max ) );
			}
		}
		return $removed;
	}

	/**
	 * Set a page status by URL and clean up embeddings when no longer needed.
	 *
	 * Embeddings are deleted for permanently-gone statuses (e.g. 'broken'), but
	 * KEPT for the reversible non-search statuses 'excluded' and 'unreachable':
	 * search already filters to status='active', so such a page simply drops out
	 * of results with its vector intact, and restoring it (status back to
	 * 'active') makes it searchable again immediately with no paid re-embed.
	 *
	 * Any move away from 'active' also purges cached answers that reference the
	 * URL, so a stale cached answer cannot keep surfacing a now-removed page.
	 *
	 * @param string $url    URL.
	 * @param string $status New status.
	 * @return void
	 */
	protected function set_status_by_url( $url, $status ) {
		global $wpdb;
		if ( ! self::lease_ok() ) {
			return;
		}

		$table = $wpdb->prefix . 'ks_concierge_pages';
		$page  = $this->get_page_by_url( $url );
		if ( ! $page ) {
			return;
		}
		$prev = (string) $page->status;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $table, array( 'status' => $status ), array( 'id' => $page->id ) );
		if ( ! in_array( $status, array( 'active', 'excluded', 'unreachable' ), true ) ) {
			Ks_Concierge_Embeddings::delete_for_pages( array( (int) $page->id ) );
		}
		// Purge cached answers referencing this URL when it leaves the active set
		// (only on an actual transition, to avoid redundant work).
		if ( 'active' !== $status && $prev !== $status ) {
			$this->purge_answer_cache_for_url( $url );
		}
	}

	/**
	 * Whether a URL exists in the page index.
	 *
	 * Used to validate click reports: only a URL this plugin actually indexed —
	 * and therefore could have recommended — may be recorded.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function url_is_indexed( $url ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE url = %s LIMIT 1", (string) $url ) );
	}

	/**
	 * Drop every cached answer.
	 *
	 * Used when a setting changes that affects how answers are produced or
	 * ordered: the stored answers were generated under the old configuration and
	 * would otherwise keep being served for up to a day, making the change look
	 * like it had no effect.
	 *
	 * @return void
	 */
	public function flush_answer_cache() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_cache';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$table}" );
	}

	/**
	 * Delete cached answers (wp_ks_concierge_cache) whose stored answer JSON
	 * references the given URL. Matches the JSON-escaped form of the URL (forward
	 * slashes are stored as "\/") so the LIKE hits the real bytes in the column.
	 *
	 * @param string $url URL.
	 * @return void
	 */
	protected function purge_answer_cache_for_url( $url ) {
		global $wpdb;
		if ( ! self::lease_ok() ) {
			return;
		}
		$table = $wpdb->prefix . 'ks_concierge_cache';
		// Match the URL exactly as it appears inside answer_json: wp_json_encode
		// yields the quoted, slash-escaped JSON string value ("https:\/\/..."),
		// which is the precise byte sequence stored. Keeping the surrounding
		// quotes makes the LIKE an exact value match, so a URL that is a prefix of
		// a longer URL does not over-match and purge unrelated cache rows.
		$needle = (string) wp_json_encode( (string) $url );
		if ( '' === $needle || '""' === $needle ) {
			return;
		}
		$like = '%' . $wpdb->esc_like( $needle ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE answer_json LIKE %s", $like ) );
	}

	/**
	 * Probe a URL's reachability. HEAD first (cheap), falling back to a ranged GET
	 * when HEAD is unsupported (405/501) or yields no code. Redirects are followed
	 * so the final landing status is judged.
	 *
	 * @param string $url URL.
	 * @return int HTTP status code, or 0 on a network error / timeout.
	 */
	protected function check_url_reachable( $url ) {
		$args = array(
			'timeout'     => 5,
			'redirection' => 5,
			'sslverify'   => true,
			'user-agent'  => 'KashiwazakiSEOConcierge/' . ( defined( 'KS_CONCIERGE_VERSION' ) ? KS_CONCIERGE_VERSION : '1.0' ) . '; ' . home_url( '/' ),
		);

		// wp_safe_remote_* (not the plain variants): indexed URLs can originate
		// from an external llms.txt, and this probe follows redirects. Without
		// the safe wrappers a crafted entry — or a redirect to one — would make
		// the site report whether an internal address answers.
		$args['reject_unsafe_urls'] = true;

		$resp = wp_safe_remote_head( $url, $args );
		$code = is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );

		// HEAD unsupported or inconclusive: retry once with a tiny ranged GET.
		if ( 0 === $code || 405 === $code || 501 === $code ) {
			$args['headers'] = array( 'Range' => 'bytes=0-0' );
			$resp            = wp_safe_remote_get( $url, $args );
			$code            = is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );
		}

		return $code;
	}

	/**
	 * Probe a batch of the least-recently-checked active/unreachable pages and
	 * apply the reachability policy:
	 *
	 * - 2xx/3xx (final landing) -> reachable: reset the failure counter and
	 *   restore 'active' (no re-embed needed, the vector was kept).
	 * - 404/410 -> gone for good: mark 'unreachable' immediately.
	 * - 5xx / 429 / 403 / timeout / connection error -> transient: increment the
	 *   consecutive-failure counter; only demote to 'unreachable' once it reaches
	 *   REACH_FAIL_LIMIT, so a single blip does not evict a live page.
	 *
	 * @param int   $limit     Max pages to probe.
	 * @param array $where_sql Optional extra WHERE fragment (already-safe SQL).
	 * @return int Number of pages probed.
	 */
	protected function reachability_pass( $limit, $where_sql = '' ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		$extra = '' !== $where_sql ? ' AND ' . $where_sql : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, url, status, consecutive_failures FROM {$table}
				 WHERE status IN ( 'active', 'unreachable' ){$extra}
				 ORDER BY ( http_checked_at IS NOT NULL ), http_checked_at ASC, id ASC
				 LIMIT %d",
				(int) $limit
			)
		);
		if ( empty( $rows ) ) {
			return 0;
		}

		$now     = current_time( 'mysql', true );
		$changed = false;
		// Only the scheduled sweep holds the link-check lock; the reindex drain
		// calls this helper while holding its own. Renew whichever is actually
		// held so a long batch of HTTP probes does not outlive its lease.
		$lease   = isset( self::$held_locks[ self::LINKCHECK_LOCK ] ) ? self::LINKCHECK_LOCK : self::LOCK_KEY;
		foreach ( $rows as $row ) {
			if ( isset( self::$held_locks[ $lease ] ) && ! self::renew_lock( $lease ) ) {
				// The lease was taken over: another run is probing these same URLs.
				break;
			}
			$code = $this->check_url_reachable( (string) $row->url );
			// The probe itself can outlast the lease (its timeout is filterable),
			// so re-check before recording the result: the row below is written
			// directly rather than through a guarded helper.
			if ( ! self::lease_ok() ) {
				break;
			}
			$reachable = ( $code >= 200 && $code < 400 );
			$gone      = ( 404 === $code || 410 === $code );
			$fails     = (int) $row->consecutive_failures;

			if ( $reachable ) {
				$new_status = 'active';
				$fails      = 0;
			} elseif ( $gone ) {
				$new_status = 'unreachable';
				$fails++;
			} else {
				// Transient failure: count it, demote only at the threshold.
				$fails++;
				$new_status = ( $fails >= self::REACH_FAIL_LIMIT ) ? 'unreachable' : (string) $row->status;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$table,
				array(
					'http_status'          => ( $code > 0 ) ? $code : null,
					'http_checked_at'      => $now,
					'consecutive_failures' => $fails,
				),
				array( 'id' => (int) $row->id )
			);

			if ( $new_status !== (string) $row->status ) {
				$this->set_status_by_url( (string) $row->url, $new_status );
				$changed = true;
			}
		}

		if ( $changed ) {
			Ks_Concierge_Embeddings::mark_index_changed();
		}
		return count( $rows );
	}

	/**
	 * Best-effort language detection from a URL path segment.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function detect_lang( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		// Only the first path segment, and only when it is a real language
		// subtag. Matching any two letters anywhere made /ai/, /it/, /qa/ and
		// /pr/ read as languages, and search then filtered those pages out of
		// every answer whose question was detected as another language.
		if ( ! preg_match( '#^/([a-z]{2})(?:-[a-z]{2})?(/|$)#i', $path, $m ) ) {
			return '';
		}
		$code = strtolower( $m[1] );
		return in_array( $code, self::language_subtags(), true ) ? $code : '';
	}

	/**
	 * ISO 639-1 subtags accepted as a language path segment.
	 *
	 * @return string[]
	 */
	protected static function language_subtags() {
		// Deliberately conservative. A wrong hit is harmful — the page is filtered
		// out of results for questions detected as another language — while a miss
		// is harmless, since an empty value simply skips language filtering. Codes
		// that double as common English path segments ('it', 'id', 'no', 'fa',
		// 'ta') are therefore left out by default: on a Japanese site /it/ is far
		// more likely to be the IT category than Italian. Sites that really serve
		// those languages can add them through the filter.
		$codes = array(
			'ja', 'en', 'zh', 'ko', 'fr', 'de', 'es', 'pt', 'ru', 'ar', 'hi',
			'th', 'vi', 'ms', 'nl', 'pl', 'tr', 'sv', 'da', 'fi', 'cs',
			'el', 'he', 'hu', 'ro', 'uk', 'bn',
		);
		/**
		 * Filter the language subtags recognised in a URL path.
		 *
		 * Add codes such as 'it' or 'id' here when the site actually serves those
		 * languages from a matching directory.
		 *
		 * @param string[] $codes ISO 639-1 codes.
		 */
		return (array) apply_filters( 'ks_concierge_language_subtags', $codes );
	}

	/**
	 * Fetch active pages by id for result hydration.
	 *
	 * @param int[] $ids Page ids.
	 * @return array<int,object> Keyed by id.
	 */
	public function get_pages_by_ids( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$table        = $wpdb->prefix . 'ks_concierge_pages';
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ({$placeholders})", $ids ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->id ] = $row;
		}
		return $out;
	}

	/**
	 * Get up to N popular/active pages as a fallback suggestion source.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,object>
	 */
	public function get_fallback_pages( $limit = 3 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// Only surface admin-curated pages (priority > 0) as "you might also like"
		// suggestions on a no-match fallback. Without this filter the query falls
		// back to updated_at order and shows whichever pages were reindexed most
		// recently — typically irrelevant to an off-topic question. When no
		// priority pages are configured this returns an empty set, so the fallback
		// message is shown alone (no misleading suggestions).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'active' AND priority > 0 ORDER BY priority DESC, updated_at DESC LIMIT %d", (int) $limit ) );
	}

	/**
	 * Restore every page demoted to 'unreachable' back to 'active'. Called when the
	 * reachability check is turned off: without the periodic probe nothing would
	 * ever recover those pages, so they must re-enter search immediately. Vectors
	 * were kept, so this needs no re-embed.
	 *
	 * @return int Rows restored.
	 */
	public function restore_unreachable() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$restored = (int) $wpdb->query( "UPDATE {$table} SET status = 'active', consecutive_failures = 0 WHERE status = 'unreachable'" );
		if ( $restored > 0 ) {
			Ks_Concierge_Embeddings::mark_index_changed();
		}
		return $restored;
	}

	/**
	 * Count indexed pages by status for the admin index breakdown.
	 *
	 * @return array{active:int,excluded:int,unreachable:int,broken:int,total:int}
	 */
	public function status_counts() {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		$out   = array( 'active' => 0, 'excluded' => 0, 'unreachable' => 0, 'broken' => 0, 'total' => 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$table} GROUP BY status", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$count           = (int) $row['c'];
			$out['total']   += $count;
			$status          = (string) $row['status'];
			if ( isset( $out[ $status ] ) ) {
				$out[ $status ] = $count;
			}
		}
		return $out;
	}

	/**
	 * List pages that are not in search because the link is unavailable: both
	 * 'unreachable' (404/error reachability failures, with an HTTP status) and
	 * 'broken' (removed from the source sitemap/llms.txt, http_status NULL). The
	 * row's status is returned so the admin table can distinguish the two.
	 *
	 * @param int $limit Max rows (newest-checked first).
	 * @return object[]
	 */
	public function get_unavailable_pages( $limit = 50 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'ks_concierge_pages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Order by recency: broken pages have no http_checked_at, so fall back to
		// updated_at (when they were marked broken) instead of sinking them all to
		// the bottom past the row limit.
		return $wpdb->get_results( $wpdb->prepare( "SELECT url, http_status, http_checked_at, status FROM {$table} WHERE status IN ( 'unreachable', 'broken' ) ORDER BY COALESCE( http_checked_at, updated_at ) DESC, id DESC LIMIT %d", (int) $limit ) );
	}
}
