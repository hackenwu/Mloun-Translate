<?php
/**
 * Server-side machine-translation queue.
 *
 * The admin UI starts a job (language + context) and then only polls status.
 * Each REST poll and each WP-Cron tick runs batches until a time budget is
 * spent. The pending rows themselves are the real queue, so closing the
 * browser never loses work — cron, or the next status poll, picks the job
 * back up where it stopped.
 *
 * Job lifecycle: running → done | failed | paused_quota.
 *  - failed:      three provider errors, or two ticks with zero progress
 *                 (the junk-string guard). Rows stay in Untranslated.
 *  - paused_quota: the daily quota is used up; a daily cron retries and the
 *                 job resumes automatically once quota is available again.
 *
 * @package Mloun_Translate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Jobs
 */
class MLOUNTR_Jobs {

	/**
	 * Jobs table name without prefix.
	 *
	 * @var string
	 */
	const TABLE = 'mlountr_jobs';

	/**
	 * DB schema version.
	 *
	 * @var string
	 */
	const DBV = '1';

	/**
	 * Single-event cron hook that keeps a running job alive without a browser.
	 *
	 * @var string
	 */
	const CRON = 'mlountr_job_tick';

	/**
	 * Daily hook that retries quota-paused jobs.
	 *
	 * @var string
	 */
	const CRON_QUOTA = 'mlountr_jobs_quota_retry';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_tick' ) );
		add_action( self::CRON_QUOTA, array( __CLASS__, 'quota_retry' ) );
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create the table once per schema version.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'mlountr_jobs_dbv' ) === self::DBV ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$sql = 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			lang varchar(10) NOT NULL DEFAULT '',
			context varchar(60) NOT NULL DEFAULT '',
			status varchar(16) NOT NULL DEFAULT 'running',
			total int(11) NOT NULL DEFAULT 0,
			attempts tinyint(4) NOT NULL DEFAULT 0,
			message varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY lang_status (lang, status)
		) " . $wpdb->get_charset_collate() . ';';
		dbDelta( $sql );
		update_option( 'mlountr_jobs_dbv', self::DBV, false );
	}

	/**
	 * Create a job — or return the existing active one for the same scope.
	 * Resuming a quota-paused job is how it gets retried by hand too.
	 *
	 * @param string $lang Language code.
	 * @param string $ctx  Context scope, '' = all content.
	 * @return array Job row.
	 */
	public static function start( $lang, $ctx ) {
		global $wpdb;
		$t   = self::table();
		$job = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix; all values go through prepare().
			$wpdb->prepare( "SELECT * FROM {$t} WHERE lang = %s AND context = %s AND status IN ('running','paused_quota') ORDER BY id DESC LIMIT 1", $lang, $ctx ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix.
			ARRAY_A
		);
		if ( $job ) {
			if ( 'paused_quota' === $job['status'] ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$t,
					array( 'status' => 'running', 'attempts' => 0, 'message' => '', 'updated_at' => current_time( 'mysql' ) ),
					array( 'id' => (int) $job['id'] )
				);
				$job['status'] = 'running';
			}
			return $job;
		}

		$total = (int) MLOUNTR_Store::pending_count( $lang, 0, $ctx );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t,
			array(
				'lang'       => $lang,
				'context'    => $ctx,
				'status'     => $total > 0 ? 'running' : 'done',
				'total'      => $total,
				'attempts'   => 0,
				'message'    => '',
				'created_at' => current_time( 'mysql' ),
				'updated_at' => current_time( 'mysql' ),
			)
		);
		$id  = (int) $wpdb->insert_id;
		$job = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix; all values go through prepare().
			$wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix.
			ARRAY_A
		);
		return is_array( $job ) ? $job : array( 'id' => $id, 'lang' => $lang, 'context' => $ctx, 'status' => 'done', 'total' => $total, 'attempts' => 0, 'message' => '' );
	}

	/**
	 * Latest job for a scope, any status (the UI needs done ones too).
	 *
	 * @param string $lang Language code.
	 * @param string $ctx  Context scope.
	 * @return array|null
	 */
	public static function latest( $lang, $ctx ) {
		global $wpdb;
		$t   = self::table();
		$job = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix; all values go through prepare().
			$wpdb->prepare( "SELECT * FROM {$t} WHERE lang = %s AND context = %s ORDER BY id DESC LIMIT 1", $lang, $ctx ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix.
			ARRAY_A
		);
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Run batches until the time budget is spent or the queue stops moving.
	 *
	 * @param array $job         Job row.
	 * @param int   $time_budget Seconds.
	 * @param int   $batch       Strings per batch.
	 * @return array Snapshot.
	 */
	public static function tick( $job, $time_budget = 12, $batch = 20 ) {
		global $wpdb;
		$t        = self::table();
		$start    = microtime( true );
		$done_now = 0;
		$error    = '';

		while ( ( microtime( true ) - $start ) < $time_budget ) {
			$res = MLOUNTR_REST::run_pending_batch( $job['lang'], $job['context'], $batch );
			if ( is_wp_error( $res ) ) {
				$error = $res->get_error_message();
				break;
			}
			$done_now += (int) $res['translated'];
			if ( $res['remaining'] <= 0 || ! empty( $res['stuck'] ) ) {
				break;
			}
		}

		$remaining = (int) MLOUNTR_Store::pending_count( $job['lang'], 0, $job['context'] );
		$attempts  = (int) $job['attempts'];
		$status    = 'running';
		$message   = '';

		if ( '' !== $error ) {
			if ( false !== stripos( $error, 'quota' ) ) {
				$status  = 'paused_quota';
				$message = substr( $error, 0, 250 );
				self::ensure_quota_cron();
			} else {
				++$attempts;
				if ( $attempts >= 3 ) {
					$status  = 'failed';
					$message = substr( $error, 0, 250 );
				}
			}
		} elseif ( $remaining <= 0 ) {
			$status = 'done';
		} elseif ( 0 === $done_now ) {
			// A whole tick without progress: the rows on top cannot be saved
			// (junk guards). Continuing would just re-call the provider.
			++$attempts;
			if ( $attempts >= 2 ) {
				$status  = 'failed';
				$message = 'No progress: the pending strings cannot be saved automatically. They stay under Untranslated for manual handling.';
			}
		} else {
			$attempts = 0;
		}

		$job['status']   = $status;
		$job['attempts'] = $attempts;
		$job['message']  = $message;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t,
			array(
				'status'     => $status,
				'attempts'   => $attempts,
				'message'    => $message,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => (int) $job['id'] )
		);

		if ( 'running' === $status && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + 120, self::CRON );
		}

		return self::snapshot( $job );
	}

	/**
	 * Status snapshot for the UI.
	 *
	 * @param array $job Job row.
	 * @return array
	 */
	public static function snapshot( $job ) {
		$remaining = (int) MLOUNTR_Store::pending_count( $job['lang'], 0, $job['context'] );
		$done      = max( 0, (int) $job['total'] - $remaining );
		return array(
			'id'        => (int) $job['id'],
			'lang'      => $job['lang'],
			'context'   => $job['context'],
			'status'    => $job['status'],
			'total'     => (int) $job['total'],
			'done'      => $done,
			'remaining' => $remaining,
			'attempts'  => (int) $job['attempts'],
			'message'   => (string) $job['message'],
		);
	}

	/**
	 * Cron fallback: keep running jobs alive when no browser is polling.
	 * Ticks only jobs nobody else touched recently.
	 *
	 * @return void
	 */
	public static function cron_tick() {
		global $wpdb;
		$t      = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - 90 ); // Same wall-clock basis as current_time-stored updated_at.
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix; all values go through prepare().
			$wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'running' AND updated_at < %s ORDER BY updated_at ASC LIMIT 3", $cutoff ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix.
		);
		foreach ( (array) $rows as $r ) {
			self::tick( (array) $r, 15, 20 );
		}
	}

	/**
	 * Once a day, give quota-paused jobs another chance (quota resets daily
	 * or the user may have raised the limit).
	 *
	 * @return void
	 */
	public static function quota_retry() {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'paused_quota' ORDER BY updated_at ASC LIMIT 3" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own queue table from $wpdb->prefix; no external parameters.
		foreach ( (array) $rows as $r ) {
			$job            = (array) $r;
			$job['status']  = 'running';
			$job['attempts'] = 0;
			self::tick( $job, 8, 20 );
		}
	}

	/**
	 * Schedule the daily quota retry once.
	 *
	 * @return void
	 */
	private static function ensure_quota_cron() {
		if ( ! wp_next_scheduled( self::CRON_QUOTA ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_QUOTA );
		}
	}
}
