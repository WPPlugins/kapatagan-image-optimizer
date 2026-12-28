<?php
/**
 * Backup housekeeping and "Restore all".
 *
 * - Delete backups after N days (owner's setting), in small batches from a daily task.
 *   Backups made in the last 24 hours are never deleted automatically.
 * - "Delete all backups now" (owner presses a button and confirms).
 * - "Restore all": puts every optimized image back, in batches, with Pause.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backups helper.
 */
class KIMO_Backups {

	const DAILY_HOOK   = 'kimo_daily';
	const EXPIRE_HOOK  = 'kimo_backups_expire';
	const RESTORE_HOOK = 'kimo_restore_all_step';
	const RESTORE_OPT  = 'kimo_restore_all';
	const SAFE_SECONDS = 86400; // Backups younger than this are never deleted automatically.

	/**
	 * Daily task: schedule the expiry run (if a setting asks for it).
	 */
	public static function daily() {
		KIMO_Store::daily_schema_check();
		KIMO_Optimizer::retry_cleanups();
		KIMO_Optimizer::sweep_stale();
		KIMO_Optimizer::daily_recheck();
		KIMO_Optimizer::check_protection(); // A protection result is never more than a day old.
		KIMO_Optimizer::move_backups_start(); // Pre-1.0.1 backups still in the old folder: keep moving them.
		KIMO_Delivery::cleanup_rewrite(); // Rules from before 1.0.4 that couldn't be removed yet: try again.
		if ( self::days() > 0 ) {
			self::expire_step();
		}
	}

	/**
	 * Days to keep backups (0 = forever).
	 *
	 * @return int
	 */
	public static function days() {
		return (int) KIMO_Plugin::settings()['backup_days'];
	}

	/**
	 * Optimized images that still have a backup, oldest first.
	 *
	 * @param int $before Only images optimized before this time.
	 * @param int $limit  How many.
	 * @return int[]
	 */
	private static function ids_with_backup( $before, $limit ) {
		global $wpdb;
		$table = esc_sql( KIMO_Store::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE status = 'done' AND backup_bytes > 0 AND optimized_at < %d ORDER BY optimized_at ASC LIMIT %d", $before, $limit ) ) );
	}

	/**
	 * How many images have a backup, and how big the backups are.
	 *
	 * @param int $before Only images optimized before this time (0 = all).
	 * @return array { images, bytes }
	 */
	public static function summary( $before = 0 ) {
		global $wpdb;
		$table  = esc_sql( KIMO_Store::table() );
		$before = $before > 0 ? (int) $before : PHP_INT_MAX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(backup_bytes) AS b FROM `{$table}` WHERE status = 'done' AND backup_bytes > 0 AND optimized_at < %d", $before ), ARRAY_A );
		return array(
			'images' => (int) ( $row ? $row['n'] : 0 ),
			'bytes'  => (int) ( $row ? $row['b'] : 0 ),
		);
	}

	/**
	 * Delete one image's backups. The image stays optimized; it just can't be restored any more.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int Bytes freed.
	 */
	public static function delete_for( $attachment_id ) {
		$r = KIMO_Optimizer::locked( (int) $attachment_id, array( 'freed' => 0, 'changed' => false, 'busy' => true ), array( __CLASS__, 'delete_for_locked' ) );
		return (int) $r['freed'];
	}

	/**
	 * Same as delete_for(), with details.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array { freed, changed, busy? }
	 */
	private static function delete_for_detail( $attachment_id ) {
		return KIMO_Optimizer::locked( (int) $attachment_id, array( 'freed' => 0, 'changed' => false, 'busy' => true ), array( __CLASS__, 'delete_for_locked' ) );
	}

	/**
	 * The work behind delete_for(). Runs under the shared image lock.
	 *
	 * Backup bytes are counted again from the backups still on disk afterwards, so a backup removed
	 * outside the plugin (FTP) no longer counts.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array { freed, changed }
	 */
	public static function delete_for_locked( $attachment_id ) {
		$none = array( 'freed' => 0, 'changed' => false );
		$row  = KIMO_Store::get( $attachment_id );
		if ( ! $row || empty( $row['files'] ) ) {
			return $none;
		}
		$records = json_decode( (string) $row['files'], true );
		if ( ! is_array( $records ) ) {
			return $none;
		}
		$dir = KIMO_Optimizer::backup_dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return $none; // Can't look at the backups: nothing is known about them, so nothing is changed.
		}
		$freed   = 0;
		$changed = false;
		$now     = time();
		foreach ( $records as $i => $rec ) {
			if ( empty( $rec['k'] ) ) {
				continue;
			}
			if ( false !== strpos( wp_normalize_path( $rec['f'] ), '..' ) ) {
				continue;
			}
			if ( ! KIMO_Optimizer::still_owner() ) {
				return $none; // Lost the image lock: save nothing. Deleted files are noticed next time.
			}
			$file = KIMO_Optimizer::backup_path( $rec['f'] ); // The backups folder, or the pre-1.0.1 folder until it is moved.
			if ( file_exists( $file ) ) {
				$size = (int) filesize( $file );
				wp_delete_file( $file );
				clearstatcache( true, $file );
				if ( file_exists( $file ) ) {
					continue; // The delete failed: keep the reference so it can be tried again.
				}
				$freed += $size;
			}
			$records[ $i ]['k'] = false;
			$records[ $i ]['x'] = $now;
			$changed            = true;
		}
		// Count what is really left on disk.
		$left = 0;
		foreach ( $records as $rec ) {
			$file = ! empty( $rec['k'] ) ? KIMO_Optimizer::backup_path( $rec['f'] ) : '';
			if ( '' !== $file && is_file( $file ) ) {
				$left += (int) filesize( $file );
			}
		}
		if ( $changed || $left !== (int) $row['backup_bytes'] ) {
			KIMO_Store::update_row(
				$attachment_id,
				array(
					'backup_bytes' => $left,
					'files'        => wp_json_encode( $records ),
				)
			);
		}
		return array( 'freed' => $freed, 'changed' => $changed );
	}

	/**
	 * Delete expired backups for a while, then come back later if more are left.
	 *
	 * @return array { deleted, freed, more }
	 */
	public static function expire_step() {
		$days = self::days();
		if ( $days < 1 ) {
			return array( 'deleted' => 0, 'freed' => 0, 'more' => false );
		}
		$cutoff = time() - max( self::SAFE_SECONDS, $days * DAY_IN_SECONDS );
		return self::delete_batch( $cutoff, self::EXPIRE_HOOK );
	}

	/**
	 * "Delete all backups now": one step (the screen calls this repeatedly).
	 *
	 * @return array { deleted, freed, more }
	 */
	public static function delete_all_step() {
		return self::delete_batch( PHP_INT_MAX, '' );
	}

	/**
	 * Delete backups of images optimized before a time, within a few seconds.
	 *
	 * @param int    $cutoff Time.
	 * @param string $again  Cron hook to schedule if more are left ('' = none).
	 * @return array { deleted, freed, more }
	 */
	private static function delete_batch( $cutoff, $again ) {
		$deadline = microtime( true ) + 8;
		$deleted  = 0;
		$freed    = 0;
		$tried    = array(); // Busy, or a backup that couldn't be deleted: not picked again in this batch.
		do {
			$ids = array_values( array_diff( self::ids_with_backup( $cutoff, 50 + count( $tried ) ), $tried ) );
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				$r      = self::delete_for_detail( $id );
				$freed += (int) $r['freed'];
				if ( ! empty( $r['changed'] ) ) {
					++$deleted;
				}
				$row = KIMO_Store::get( $id );
				if ( ! empty( $r['busy'] ) || ( $row && (int) $row['backup_bytes'] > 0 ) ) {
					$tried[] = $id;
				}
			}
		} while ( $ids && microtime( true ) < $deadline );
		// More to do only if images not tried in this batch are left; tried ones get another chance later.
		$more = (bool) array_diff( self::ids_with_backup( $cutoff, count( $tried ) + 1 ), $tried );
		if ( '' !== $again && ( $more || $tried ) && ! wp_next_scheduled( $again ) ) {
			wp_schedule_single_event( time() + ( $more ? 60 : HOUR_IN_SECONDS ), $again );
		}
		if ( $freed > 0 ) {
			KIMO_Space::clear_alert(); // Space was freed; let work continue.
		}
		return array(
			'deleted' => $deleted,
			'freed'   => $freed,
			'more'    => $more,
		);
	}

	/* ------------------------------------------------------------------ *
	 * Restore all
	 * ------------------------------------------------------------------ */

	/**
	 * Restore-all state.
	 *
	 * @return array { status: idle|running|paused|done, restored, kept, started }
	 */
	public static function restore_state() {
		$saved = get_option( self::RESTORE_OPT, array() );
		return array_merge(
			array(
				'status'   => 'idle',
				'restored' => 0,
				'kept'     => 0,
				'started'  => 0,
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Optimized images left to restore.
	 *
	 * @return int
	 */
	public static function restore_remaining() {
		global $wpdb;
		$state = self::restore_state();
		if ( ! in_array( $state['status'], array( 'running', 'paused' ), true ) || empty( $state['cursor'] ) ) {
			return (int) KIMO_Store::counters()['done'];
		}
		$table = esc_sql( KIMO_Store::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE status = 'done' AND attachment_id < %d", (int) $state['cursor'] ) );
	}

	/**
	 * Start or resume "Restore all". Pauses optimizing so nothing is redone meanwhile.
	 */
	public static function restore_start() {
		$state = self::restore_state();
		if ( 'paused' !== $state['status'] ) {
			global $wpdb;
			$table = esc_sql( KIMO_Store::table() );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			$max   = (int) $wpdb->get_var( "SELECT MAX(attachment_id) FROM `{$table}` WHERE status = 'done'" );
			// Images are taken from the highest ID down. The cursor is the next ID to go below; images
			// optimized after the start (higher IDs) are not part of this run.
			$state = array(
				'status'   => 'running',
				'restored' => 0,
				'kept'     => 0,
				'started'  => time(),
				'cursor'   => $max + 1,
			);
		}
		$state['status'] = 'running';
		update_option( self::RESTORE_OPT, $state, false );
		if ( 'running' === KIMO_Bulk::state()['status'] ) {
			KIMO_Bulk::pause( 'user' );
		}
		if ( ! wp_next_scheduled( self::RESTORE_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::RESTORE_HOOK );
		}
	}

	/**
	 * Pause "Restore all".
	 */
	public static function restore_pause() {
		$state           = self::restore_state();
		$state['status'] = 'paused';
		update_option( self::RESTORE_OPT, $state, false );
		wp_clear_scheduled_hook( self::RESTORE_HOOK );
	}

	/**
	 * One step of "Restore all".
	 *
	 * @param int $max_seconds Time budget.
	 * @return array State.
	 */
	public static function restore_step( $max_seconds = 8 ) {
		$state = self::restore_state();
		if ( 'running' !== $state['status'] ) {
			return $state;
		}
		if ( ! KIMO_Lock::acquire( KIMO_Optimizer::LOCK, 300 ) ) {
			return $state;
		}
		global $wpdb;
		$table    = esc_sql( KIMO_Store::table() );
		$deadline = microtime( true ) + max( 2, (int) $max_seconds );
		$cursor   = isset( $state['cursor'] ) ? (int) $state['cursor'] : PHP_INT_MAX;
		do {
			KIMO_Lock::renew( KIMO_Optimizer::LOCK, 300 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE status = 'done' AND attachment_id < %d ORDER BY attachment_id DESC LIMIT 1", $cursor ) );
			if ( ! $id ) {
				$state['status'] = 'done';
				break;
			}
			$r = KIMO_Optimizer::restore( $id );
			if ( ! empty( $r['busy'] ) ) {
				break; // Another operation holds this image. The cursor stays, so the next step tries it again.
			}
			if ( ! empty( $r['ok'] ) ) {
				++$state['restored'];
			} else {
				++$state['kept']; // Its status and backup are unchanged: the image stays optimized.
			}
			$cursor          = $id;
			$state['cursor'] = $cursor;
			// Paused from the screen meanwhile?
			wp_cache_delete( self::RESTORE_OPT, 'options' );
			$live = get_option( self::RESTORE_OPT );
			if ( is_array( $live ) && 'running' !== $live['status'] ) {
				$state['status'] = $live['status'];
				break;
			}
		} while ( microtime( true ) < $deadline );
		update_option( self::RESTORE_OPT, $state, false );
		KIMO_Lock::release( KIMO_Optimizer::LOCK );
		if ( 'running' === $state['status'] && ! wp_next_scheduled( self::RESTORE_HOOK ) ) {
			wp_schedule_single_event( time() + 20, self::RESTORE_HOOK );
		}
		return $state;
	}

	/**
	 * WP-Cron callback for "Restore all".
	 */
	public static function cron_restore() {
		self::restore_step( 15 );
	}
}
