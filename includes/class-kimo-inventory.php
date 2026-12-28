<?php
/**
 * Library check: takes stock of every JPEG and PNG in the media library, in small
 * steps, and records each one in our own table.
 *
 * Built for very large libraries (~350k items on a 120-second, 256 MB host):
 * - walks wp_posts by ID ranges on the primary key (ID > a AND ID <= b), so each
 *   step reads a bounded slice and never scans the whole table at once;
 * - reads only the two meta keys it needs, straight from postmeta by post_id
 *   (indexed), without filling the object cache with hundreds of thousands of entries;
 * - remembers where it stopped, so it resumes after timeouts or errors;
 * - runs from WP-Cron in the background, and faster while the Overview screen is open.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Library check.
 */
class KIMO_Inventory {

	const OPTION    = 'kimo_inventory';
	const CRON_HOOK = 'kimo_inventory_batch';
	const LOCK      = 'inventory';

	/**
	 * Current state.
	 *
	 * @return array
	 */
	public static function state() {
		$defaults = array(
			'status'        => 'idle', // idle | running | done.
			'last_id'       => 0,
			'max_id'        => 0,
			'found'         => 0,
			'started'       => 0,
			'finished'      => 0,
			'last_run'      => 0,
			'last_cron_run' => 0,
			'steps'         => 0,
		);
		$saved    = get_option( self::OPTION, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Save state.
	 *
	 * @param array $state State.
	 */
	private static function save( $state ) {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Highest post ID right now (primary key lookup; instant).
	 *
	 * @return int
	 */
	private static function max_post_id() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MAX on the primary key; must be fresh.
		return (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
	}

	/**
	 * Has the whole library been checked at least once? (A re-check after an update doesn't count against this.)
	 *
	 * @return bool
	 */
	public static function checked_once() {
		return 'done' === self::state()['status'] || (bool) get_option( 'kimo_inventory_once' ) || (int) KIMO_Store::counters()['done'] > 0;
	}

	/**
	 * Start (or restart) the library check from the beginning.
	 */
	public static function start() {
		$state             = self::state();
		$state['status']   = 'running';
		$state['last_id']  = 0;
		$state['max_id']   = self::max_post_id();
		$state['found']    = 0;
		$state['started']  = time();
		$state['finished'] = 0;
		$state['steps']    = 0;
		self::save( $state );
		self::schedule( 5 );
	}

	/**
	 * Schedule the next background step.
	 *
	 * @param int $delay Seconds from now.
	 */
	public static function schedule( $delay ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + max( 1, (int) $delay ), self::CRON_HOOK );
		}
	}

	/**
	 * WP-Cron callback.
	 */
	public static function cron_step() {
		self::run_step( 'cron' );
	}

	/**
	 * Do one step of work, within a small time budget.
	 *
	 * @param string $source 'cron' or 'screen'.
	 * @return array State after the step.
	 */
	public static function run_step( $source ) {
		global $wpdb;

		$state = self::state();
		if ( 'cron' === $source ) {
			$state['last_cron_run'] = time();
			self::save( $state );
		}
		if ( 'running' !== $state['status'] ) {
			return $state;
		}
		if ( ! KIMO_Lock::acquire( self::LOCK, 120 ) ) {
			return $state; // Another step is already running.
		}

		$profile = KIMO_Profile::active();
		$pace    = KIMO_Profile::pace( $profile );
		/**
		 * How many post IDs one slice of the library check covers.
		 *
		 * @param int    $window  Slice size.
		 * @param string $profile Active profile.
		 */
		$window = max( 1, (int) apply_filters( 'kimo_inventory_window', (int) $pace['inventory_window'], $profile ) );

		// Time budget: a small share of the request's time limit.
		$limit  = (int) ini_get( 'max_execution_time' );
		$budget = array(
			'gentle'   => 2,
			'standard' => 5,
			'turbo'    => 10,
		);
		$budget = isset( $budget[ $profile ] ) ? $budget[ $profile ] : 5;
		if ( $limit > 0 ) {
			$budget = min( $budget, max( 1, (int) floor( $limit * 0.25 ) ) );
		}
		$deadline = microtime( true ) + $budget;

		$mimes        = KIMO_Store::source_mimes();
		$uploads      = wp_upload_dir( null, false );
		$basedir      = trailingslashit( $uploads['basedir'] );
		$posts_table  = $wpdb->posts;
		$meta_table   = $wpdb->postmeta;

		do {
			$from = (int) $state['last_id'];
			$to   = $from + $window;

			$range = $wpdb->prepare( 'ID > %d AND ID <= %d', $from, $to );
			$in   = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Bounded primary-key range prepared just above; IN placeholders generated just above.
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_mime_type FROM {$posts_table} WHERE {$range} AND post_type = 'attachment' AND post_mime_type IN ({$in})", $mimes ), ARRAY_A );

			if ( $found ) {
				$ids  = array_map( 'intval', wp_list_pluck( $found, 'ID' ) );
				$mime = array();
				foreach ( $found as $row ) {
					$mime[ (int) $row['ID'] ] = $row['post_mime_type'];
				}

				$in_ids = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Indexed post_id lookup; skips the object cache on purpose for very large libraries.
				$meta = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$meta_table} WHERE post_id IN ({$in_ids}) AND meta_key IN ('_wp_attached_file', '_wp_attachment_metadata')", $ids ), ARRAY_A );

				$by_id = array();
				foreach ( (array) $meta as $m ) {
					$by_id[ (int) $m['post_id'] ][ $m['meta_key'] ] = $m['meta_value'];
				}

				$rows = array();
				foreach ( $ids as $id ) {
					$file  = isset( $by_id[ $id ]['_wp_attached_file'] ) ? (string) $by_id[ $id ]['_wp_attached_file'] : '';
					$data  = isset( $by_id[ $id ]['_wp_attachment_metadata'] ) ? maybe_unserialize( $by_id[ $id ]['_wp_attachment_metadata'] ) : array();
					$data  = is_array( $data ) ? $data : array();
					// Check the file is really there; the size in the metadata can outlive a deleted file.
					$path   = ( '' !== $file && false === strpos( $file, '..' ) ) ? $basedir . ltrim( $file, '/' ) : '';
					$exists = '' !== $path && is_file( $path );
					$bytes  = 0;
					if ( $exists ) {
						$bytes = isset( $data['filesize'] ) ? (int) $data['filesize'] : 0;
						if ( ! $bytes ) {
							$bytes = (int) filesize( $path );
						}
					}
					$rows[] = array(
						'attachment_id' => $id,
						'mime'          => $mime[ $id ],
						'width'         => isset( $data['width'] ) ? (int) $data['width'] : 0,
						'height'        => isset( $data['height'] ) ? (int) $data['height'] : 0,
						'orig_bytes'    => $bytes,
						'status'        => $exists ? 'pending' : 'missing',
					);
				}

				// New images are added; known ones only get their file status refreshed.
				$known    = KIMO_Store::known_statuses( $ids );
				$new_rows = array();
				$recheck  = array();
				foreach ( $rows as $row ) {
					if ( ! isset( $known[ $row['attachment_id'] ] ) ) {
						$new_rows[] = $row;
					} elseif ( in_array( $known[ $row['attachment_id'] ], array( 'pending', 'missing' ), true ) && $known[ $row['attachment_id'] ] !== $row['status'] ) {
						$recheck[] = $row;
					}
				}
				foreach ( array_chunk( $new_rows, 200 ) as $chunk ) {
					KIMO_Store::add_images( $chunk );
				}
				if ( $recheck ) {
					KIMO_Store::refresh_file_status( $recheck );
				}
				$state['found'] += count( $rows );
			}

			$state['last_id'] = $to;
			++$state['steps'];

			if ( $state['last_id'] >= $state['max_id'] ) {
				$state['status']   = 'done';
				$state['finished'] = time();
				update_option( 'kimo_inventory_once', 1, false ); // The library has been fully checked at least once.
				KIMO_Store::recount();
				break;
			}
		} while ( microtime( true ) < $deadline );

		$state['last_run'] = time();
		self::save( $state );
		KIMO_Lock::release( self::LOCK );

		if ( 'running' === $state['status'] ) {
			self::schedule( $pace['cron_delay'] );
		}
		return $state;
	}

	/**
	 * Is the background (WP-Cron) side working? Used to tell the user to keep
	 * the screen open when it isn't (e.g. a firewall blocks the site calling itself).
	 *
	 * @return string 'ok', 'waiting' or 'stuck'.
	 */
	public static function background_health() {
		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return 'ok';
		}
		$pace  = KIMO_Profile::pace( KIMO_Profile::active() );
		$grace = (int) $pace['cron_delay'] * 3 + 180;
		$since = time() - (int) $state['started'];
		if ( $state['last_cron_run'] && ( time() - (int) $state['last_cron_run'] ) < $grace ) {
			return 'ok';
		}
		return ( $since < $grace ) ? 'waiting' : 'stuck';
	}

	/**
	 * Progress from 0 to 100.
	 *
	 * @param array $state State.
	 * @return int
	 */
	public static function percent( $state ) {
		if ( 'done' === $state['status'] ) {
			return 100;
		}
		if ( empty( $state['max_id'] ) ) {
			return 0;
		}
		return (int) min( 99, floor( 100 * $state['last_id'] / $state['max_id'] ) );
	}
}
