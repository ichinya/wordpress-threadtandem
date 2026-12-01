<?php
/** Durable jobs and compare-and-swap leases. */
defined( 'ABSPATH' ) || exit;

// Queue claims and leases require uncached, atomic SQL; WordPress has no queue API.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
final class ThreadTandem_Queue {
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'threadtandem_jobs';
	}

	public static function activate( $network_wide = false ) {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Activate ThreadTandem separately on each site, rather than network-wide.', 'threadtandem-sync-for-telegram' ) );
		}
		self::install();
		if ( get_option( 'threadtandem_schema_version' ) !== THREADTANDEM_SCHEMA_VERSION ) {
			wp_die( esc_html__( 'ThreadTandem could not create its database tables.', 'threadtandem-sync-for-telegram' ) );
		}
	}

	public static function hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'threadtandem_tick', array( __CLASS__, 'run' ) );
		if ( ! wp_next_scheduled( 'threadtandem_tick' ) ) {
			wp_schedule_event( time() + 60, 'threadtandem_minute', 'threadtandem_tick' );
		}
	}

	public static function schedules( $schedules ) {
		$schedules['threadtandem_minute'] = array(
			'interval' => 60,
			'display'  => __( 'ThreadTandem: every minute', 'threadtandem-sync-for-telegram' ),
		);
		return $schedules;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_key varchar(191) NOT NULL,
            kind varchar(20) NOT NULL,
            payload longtext NOT NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts int unsigned NOT NULL DEFAULT 0,
            available_at datetime NOT NULL,
            locked_at datetime DEFAULT NULL,
            lock_token varchar(64) NOT NULL DEFAULT '',
            last_error text NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY job_key (job_key),
            KEY ready (status,available_at)
        ) ENGINE=InnoDB $collate;"
		);
		ThreadTandem_Messages::install();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table
			&& $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( ThreadTandem_Messages::table() ) ) ) === ThreadTandem_Messages::table() ) {
			update_option( 'threadtandem_schema_version', THREADTANDEM_SCHEMA_VERSION, false );
		}
		ThreadTandem_Settings::secret();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'threadtandem_tick' );
	}

	/** A single mutable job serializes each local entity, including concurrent edits. */
	private static function local( $kind, $id, $connection = null ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		return false !== $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (job_key,kind,payload,available_at,updated_at,last_error)
             VALUES (%s,%s,%s,%s,%s,'')
             ON DUPLICATE KEY UPDATE payload=VALUES(payload),revision=revision+1,
                attempts=IF(status IN ('running','uncertain'),attempts,0),
                status=IF(status IN ('running','uncertain'),status,'pending'),
                available_at=VALUES(available_at),updated_at=VALUES(updated_at)",
				self::table(),
				$kind . ':' . (int) $id,
				$kind,
				wp_json_encode(
					array(
						$kind . '_id' => (int) $id,
						'connection'  => $connection ?? ThreadTandem_Settings::fingerprint(),
					)
				),
				$now,
				$now
			)
		);
	}

	public static function post( $post_id, $connection = null ) {
		return self::local( 'post', $post_id, $connection );
	}

	public static function post_statuses( $ids ) {
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$keys = array_map( static function ( $id ) { return 'post:' . (int) $id; }, $ids );
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IN list contains placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT job_key, status FROM %i WHERE job_key IN ($placeholders)", array_merge( array( self::table() ), $keys ) ), ARRAY_A );
		return array_column( $rows ?: array(), 'status', 'job_key' );
	}

	public static function comment( $comment_id ) {
		return self::local( 'comment', $comment_id );
	}

	public static function bulk( $preview ) {
		global $wpdb;
		$payload = array( 'after' => 0, 'after_date' => '0000-00-00 00:00:00', 'order' => 'date_asc', 'through' => $preview['through'], 'connection' => $preview['connection'], 'user_id' => $preview['user_id'] );
		$now = gmdate( 'Y-m-d H:i:s' );
		return false !== $wpdb->query( $wpdb->prepare( "INSERT INTO %i (job_key,kind,payload,available_at,updated_at,last_error) VALUES (%s,'bulk',%s,%s,%s,'') ON DUPLICATE KEY UPDATE id=id", self::table(), 'bulk:' . $preview['request'], wp_json_encode( $payload ), $now, $now ) );
	}

	/** A duplicate preserves its durable receipt, without hiding other SQL errors. */
	public static function event( $update ) {
		global $wpdb;
		$connection = ThreadTandem_Settings::connection();
		if ( ! $connection ) {
			return false;
		}
		$key = 'update:' . $connection['bot_id'] . ':' . $update['update_id'];
		$now = gmdate( 'Y-m-d H:i:s' );
		return false !== $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (job_key,kind,payload,available_at,updated_at,last_error)
             VALUES (%s,'update',%s,%s,%s,'') ON DUPLICATE KEY UPDATE id=id",
				self::table(),
				$key,
				wp_json_encode(
					array(
						'update'     => $update,
						'connection' => ThreadTandem_Settings::fingerprint(),
					)
				),
				$now,
				$now
			)
		);
	}

	public static function run() {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status=IF(kind IN ('update','bulk'),'pending','uncertain'),lock_token='',
                last_error=%s,updated_at=%s WHERE status='running' AND locked_at<%s",
				self::table(),
				__( 'The worker stopped. Check Telegram before retrying an outgoing operation.', 'threadtandem-sync-for-telegram' ),
				$now,
				gmdate( 'Y-m-d H:i:s', time() - 300 )
			)
		);
		$started = microtime( true );
		for ( $i = 0; $i < 3 && microtime( true ) - $started < 35; $i++ ) {
			// Only the oldest new announcement may be claimed, including while it is delayed
			// or owned by another worker. Edits, ineligible posts and incoming events can proceed.
			$job = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT j.* FROM %i AS j LEFT JOIN %i AS current_post ON j.kind='post' AND current_post.ID=CAST(SUBSTRING(j.job_key,6) AS UNSIGNED)
					 WHERE j.status='pending' AND j.available_at<=%s
					 AND (j.kind<>'post' OR current_post.ID IS NULL OR current_post.post_type<>'post'
					 OR current_post.post_status<>'publish' OR current_post.post_password<>''
					 OR EXISTS (SELECT 1 FROM %i AS current_meta WHERE current_meta.post_id=current_post.ID
					 AND ((current_meta.meta_key='_threadtandem_disabled' AND current_meta.meta_value='1')
					 OR (current_meta.meta_key='_threadtandem_publication' AND current_meta.meta_value NOT IN ('','a:0:{}'))))
					 OR j.id=(
					 SELECT q.id FROM %i AS q INNER JOIN %i AS p ON p.ID=CAST(SUBSTRING(q.job_key,6) AS UNSIGNED)
					 WHERE q.kind='post' AND q.status IN ('pending','running','failed','uncertain')
					 AND p.post_type='post' AND p.post_status='publish' AND p.post_password=''
					 AND NOT EXISTS (SELECT 1 FROM %i AS pm WHERE pm.post_id=p.ID
					 AND ((pm.meta_key='_threadtandem_disabled' AND pm.meta_value='1')
					 OR (pm.meta_key='_threadtandem_publication' AND pm.meta_value NOT IN ('','a:0:{}'))))
					 ORDER BY p.post_date ASC,p.ID ASC,q.id ASC LIMIT 1))
					 ORDER BY j.id LIMIT 1",
					self::table(),
					$wpdb->posts,
					gmdate( 'Y-m-d H:i:s' ),
					$wpdb->postmeta,
					self::table(),
					$wpdb->posts,
					$wpdb->postmeta
				)
			);
			if ( ! $job ) {
				break;
			}
			$token   = wp_generate_password( 32, false, false );
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status='running',locked_at=%s,lock_token=%s,attempts=attempts+1
                 WHERE id=%d AND status='pending' AND revision=%d",
					self::table(),
					gmdate( 'Y-m-d H:i:s' ),
					$token,
					$job->id,
					$job->revision
				)
			);
			if ( $claimed !== 1 ) {
				continue;
			}
			$payload = json_decode( $job->payload, true );
			try {
				if ( ! is_array( $payload ) ) {
					$result = new WP_Error( 'threadtandem_payload', __( 'Invalid job data.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'failed' ) );
				} elseif ( $job->kind === 'post' ) {
					$result = ThreadTandem_Publisher::publish( $payload );
				} elseif ( $job->kind === 'comment' ) {
					$result = ThreadTandem_Comments::publish( $payload );
				} elseif ( $job->kind === 'update' ) {
					$result = ThreadTandem_Webhook::process( $payload );
				} elseif ( $job->kind === 'bulk' ) {
					$result = ThreadTandem_Bulk::process( $job, $token, $payload );
				} else {
					$result = new WP_Error( 'threadtandem_kind', __( 'Unknown job type.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'failed' ) );
				}
			} catch ( Throwable $error ) {
				$wpdb->query( 'ROLLBACK' );
				$result = new WP_Error(
					'threadtandem_exception',
					__( 'The worker encountered an error. Check diagnostics.', 'threadtandem-sync-for-telegram' ),
					array(
						'state' => in_array( $job->kind, array( 'update', 'bulk' ), true ) ? 'failed' : 'uncertain',
					)
				);
			}
			self::finish( $job, $token, $result );
		}
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE kind='update' AND status IN ('done','failed') AND updated_at<%s",
				self::table(),
				gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
			)
		);
	}

	private static function finish( $job, $token, $result ) {
		global $wpdb;
		$state = 'done';
		$error = '';
		$delay = 0;
		if ( $job->kind === 'bulk' && $result === 'continue' ) { $state = 'pending'; $delay = 1; }
		if ( is_wp_error( $result ) ) {
			$data  = $result->get_error_data();
			$state = $data['state'] ?? 'failed';
			$state = in_array( $state, array( 'pending', 'failed', 'uncertain' ), true ) ? $state : 'failed';
			$error = $result->get_error_message();
			$delay = max( 5, (int) ( $data['delay'] ?? min( 3600, 30 * pow( 2, min( 7, (int) $job->attempts ) ) ) ) );
			if ( $state === 'pending' && (int) $job->attempts >= 7 ) {
				$state = 'failed';
			}
		}
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status=IF(revision<>%d AND %s<>'uncertain','pending',%s),
                last_error=%s,available_at=%s,updated_at=%s,lock_token='',locked_at=NULL,
                payload=IF(kind IN ('update','bulk') AND %s='done','{}',payload)
             WHERE id=%d AND status='running' AND lock_token=%s",
				self::table(),
				$job->revision,
				$state,
				$state,
				$error,
				gmdate( 'Y-m-d H:i:s', time() + $delay ),
				gmdate( 'Y-m-d H:i:s' ),
				$state,
				$job->id,
				$token
			)
		);
	}

	public static function recent() {
		return self::diagnostics()['jobs'];
	}

	public static function diagnostic_status( $status ) {
		return is_string( $status ) && in_array( $status, array( 'all', 'attention', 'pending', 'running', 'done', 'failed', 'uncertain' ), true ) ? $status : 'all';
	}

	/** Read-only, bounded history; successful events cannot hide jobs needing attention. */
	public static function diagnostics( $status = 'all', $page = 1 ) {
		global $wpdb;
		$status = self::diagnostic_status( $status );
		$where = $status === 'attention' ? "WHERE status IN ('failed','uncertain')" : '';
		if ( ! in_array( $status, array( 'all', 'attention' ), true ) ) {
			$where = $wpdb->prepare( 'WHERE status=%s', $status );
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i $where", self::table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static SQL or prepared allowlisted status.
		$pages = max( 1, (int) ceil( $total / 20 ) );
		$page = min( $pages, max( 1, (int) $page ) );
		$jobs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,job_key,kind,status,attempts,last_error,updated_at FROM %i $where ORDER BY CASE status WHEN 'failed' THEN 0 WHEN 'uncertain' THEN 1 WHEN 'running' THEN 2 WHEN 'pending' THEN 3 ELSE 4 END,updated_at DESC,id DESC LIMIT 20 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Static SQL or prepared allowlisted status.
				self::table(), ( $page - 1 ) * 20
			)
		);
		return array( 'jobs' => $jobs, 'total' => $total, 'pages' => $pages, 'page' => $page, 'status' => $status );
	}

	public static function counts() {
		global $wpdb;
		$counts = array_fill_keys( array( 'pending', 'running', 'done', 'failed', 'uncertain' ), 0 );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT status,COUNT(*) AS total FROM %i GROUP BY status', self::table() ) );
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row->status ] ) ) {
				$counts[ $row->status ] = (int) $row->total;
			}
		}
		return $counts;
	}

	public static function retry( $id, $acknowledged ) {
		global $wpdb;
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status='pending',attempts=0,last_error='',available_at=%s,updated_at=%s
             WHERE id=%d AND (status='failed' OR (status='uncertain' AND %d=1))",
				self::table(),
				gmdate( 'Y-m-d H:i:s' ),
				gmdate( 'Y-m-d H:i:s' ),
				$id,
				(int) $acknowledged
			)
		);
	}
}
