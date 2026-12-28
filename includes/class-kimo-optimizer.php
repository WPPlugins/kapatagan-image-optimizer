<?php
/**
 * Optimizes one image: backs up the originals, makes WebP/AVIF copies next to
 * them, then re-saves the JPEG/PNG smaller under the same file name, so every
 * existing link keeps working. Also restores images from their backups.
 *
 * Safety rules:
 * - the backup is written (and checked) before an original is overwritten;
 * - new files are written to a temporary name, then renamed into place;
 * - a re-saved file only replaces the original if it is clearly smaller;
 * - copies made by other plugins are never overwritten;
 * - free disk space and memory are checked before writing.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optimizer.
 */
class KIMO_Optimizer {

	const QUEUE_HOOK  = 'kimo_optimize_queue';
	const LOCK        = 'optimize';
	const LARGE_PX    = 1000; // "Large" for AVIF-on-large-images-only mode.
	const BIG_PX      = 25000000; // Above this many pixels, copies come from a smaller working copy.
	const WORK_PX     = 2560; // Longest side of that working copy.
	const STALL_LIMIT = 2; // Times an image may stop the work before it is marked failed.
	const LOCK_SECS   = 120; // A lock with no renewal is taken over after this long.
	const RUN_PREFIX  = 'kimo_run_'; // Per-image run record; present only while a run is unfinished.
	const CLEANUP_OPT = 'kimo_cleanup'; // Images whose files could not be removed yet (retried daily).
	const RECHECK_OPT = 'kimo_recheck'; // Images whose replacement check is still owed (retried daily).
	const RECHECK_HOOK = 'kimo_recheck_image';
	const FRESHEN_HOOK = 'kimo_freshen';
	const FRESHEN_OPT  = 'kimo_freshen';
	const REVERIFY_HOOK = 'kimo_reverify';
	const REVERIFY_OPT  = 'kimo_reverify';
	const RECONCILE_HOOK = 'kimo_reconcile';
	const RECONCILE_OPT  = 'kimo_reconcile';
	const MOVE_HOOK      = 'kimo_backup_move';
	const MOVE_OPT       = 'kimo_backup_move';
	const FOLDER_OPT     = 'kimo_backup_folder';

	/**
	 * Seconds this request may still run (PHP time limit), used to size the image lock.
	 *
	 * @var int
	 */
	private static $run_limit = 0;

	/**
	 * Image whose lock this request holds (for lease renewal during long steps).
	 *
	 * @var int
	 */
	private static $active_id = 0;

	/* ------------------------------------------------------------------ *
	 * Paths
	 * ------------------------------------------------------------------ */

	/**
	 * Uploads folder with a trailing slash.
	 *
	 * @return string
	 */
	private static function basedir() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] );
	}

	/**
	 * Backups folder (created and protected on first use).
	 *
	 * @return string Folder path with trailing slash, or '' on failure.
	 */
	public static function backup_dir() {
		$dir = self::backup_dir_raw();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		// The parent folder gets a guard file too, so a server that lists folders can't show the backups folder's name.
		$parent = self::basedir() . 'kapatagan-image-optimizer/';
		if ( ! file_exists( $parent . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Guard file in our own folder.
			file_put_contents( $parent . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Guard file in our own folder.
			file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Blocks web access to backups.
			file_put_contents( $dir . '.htaccess', "Require all denied\n" );
		}
		$prot = self::protection();
		if ( ! $prot['checked'] || 'old-check' === $prot['why'] ) {
			self::check_protection();
		}
		return $dir;
	}

	/**
	 * Check whether the backups folder can be read from the web.
	 *
	 * Two test files are written: a control file in the uploads folder (which must be readable) and a
	 * probe in the backups folder. Only when the control file is reachable does the probe's answer mean
	 * anything: then the probe's token coming back means public, and a refusal or "not found" means the
	 * server blocks the folder. Anything else is unknown. The result is saved with the time of the check.
	 *
	 * @return string 'public', 'blocked' or 'unknown'.
	 */
	public static function check_protection() {
		$dir   = self::backup_dir_raw();
		$state = 'unknown';
		$why   = 'no-folder';
		if ( '' !== $dir && is_dir( $dir ) ) {
			$up      = wp_upload_dir( null, false );
			$base    = trailingslashit( $up['basedir'] );
			$baseurl = trailingslashit( $up['baseurl'] );
			$args    = array(
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => true,
				'user-agent'  => 'Mozilla/5.0 (KapataganImageOptimizer protection check)',
			);
			$c_name  = 'kimo-control-' . wp_generate_password( 16, false ) . '.txt';
			$c_token = wp_generate_password( 24, false );
			$p_name  = 'probe-' . wp_generate_password( 16, false ) . '.txt';
			$p_token = wp_generate_password( 24, false );
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary test files, deleted below.
			$c_ok = (bool) file_put_contents( $base . $c_name, $c_token ) && is_file( $base . $c_name );
			$p_ok = (bool) file_put_contents( $dir . $p_name, $p_token ) && is_file( $dir . $p_name );
			// phpcs:enable
			if ( ! $c_ok || ! $p_ok ) {
				$why = 'cannot-write';
			} else {
				$control = wp_safe_remote_get( $baseurl . $c_name, $args );
				$c_code  = is_wp_error( $control ) ? 0 : (int) wp_remote_retrieve_response_code( $control );
				if ( 200 !== $c_code || false === strpos( (string) wp_remote_retrieve_body( $control ), $c_token ) ) {
					// The uploads address doesn't lead to this folder (CDN, proxy, loopback blocked):
					// a probe answer would prove nothing.
					$why = 'no-control';
				} else {
					$probe = wp_safe_remote_get( $baseurl . 'kapatagan-image-optimizer/' . self::backup_folder() . '/' . $p_name, $args );
					$code  = is_wp_error( $probe ) ? 0 : (int) wp_remote_retrieve_response_code( $probe );
					if ( 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $probe ), $p_token ) ) {
						$state = 'public';
						$why   = '';
					} elseif ( in_array( $code, array( 401, 403, 404, 410 ), true ) ) {
						$state = 'blocked';
						$why   = '';
					} else {
						$why = 'no-answer';
					}
				}
			}
			self::remove_verified( $base . $c_name );
			self::remove_verified( $dir . $p_name );
		}
		update_option(
			'kimo_protection',
			array(
				'state'   => $state,
				'why'     => $why,
				'checked' => time(),
			),
			false
		);
		return $state;
	}

	/**
	 * Saved protection result. Results saved before 0.4.5 ('private' from a probe alone) count as unknown.
	 *
	 * @return array { state, why, checked }
	 */
	public static function protection() {
		$p = get_option( 'kimo_protection', array() );
		$p = is_array( $p ) ? $p : array();
		$p = array_merge( array( 'state' => 'unknown', 'why' => '', 'checked' => 0 ), $p );
		if ( ! in_array( $p['state'], array( 'public', 'blocked', 'unknown' ), true ) ) {
			$p['state'] = 'unknown';
			$p['why']   = 'old-check';
		}
		return $p;
	}

	/**
	 * Backups folder path without any side effects.
	 *
	 * @return string
	 */
	private static function backup_dir_raw() {
		return self::basedir() . 'kapatagan-image-optimizer/' . self::backup_folder() . '/';
	}

	/**
	 * Name of the backups folder: "backups-" and 20 random letters and digits, made once and saved,
	 * so backup addresses can't be guessed from an image's address.
	 *
	 * @return string
	 */
	public static function backup_folder() {
		$name = (string) get_option( self::FOLDER_OPT, '' );
		if ( preg_match( '/^backups-[a-z0-9]{20}$/', $name ) ) {
			return $name;
		}
		$new = 'backups-' . strtolower( wp_generate_password( 20, false ) );
		if ( '' === $name ) {
			add_option( self::FOLDER_OPT, $new, '', true ); // Two requests at once: only the first name is kept.
		} else {
			update_option( self::FOLDER_OPT, $new, true ); // Not a valid name: replaced.
		}
		$name = (string) get_option( self::FOLDER_OPT, '' );
		return preg_match( '/^backups-[a-z0-9]{20}$/', $name ) ? $name : $new;
	}

	/**
	 * Backups folder used before 1.0.1 (predictable name). Its backups are moved to the new folder, one
	 * image at a time under that image's lock; until then they are still found here.
	 *
	 * @return string
	 */
	private static function legacy_backup_dir() {
		return self::basedir() . 'kapatagan-image-optimizer/backups/';
	}

	/**
	 * Where the backup of a file is: the backups folder, or the pre-1.0.1 folder while it is still there.
	 *
	 * @param string $rel File path relative to uploads.
	 * @return string Path (the backups folder's path when there is no backup yet).
	 */
	public static function backup_path( $rel ) {
		$rel = ltrim( (string) $rel, '/' );
		$new = self::backup_dir_raw() . $rel;
		if ( is_file( $new ) ) {
			return $new;
		}
		$old = self::legacy_backup_dir() . $rel;
		return is_file( $old ) ? $old : $new;
	}

	/**
	 * Move one file's pre-1.0.1 backup into the backups folder. Call under the image's lock.
	 *
	 * @param string $rel File path relative to uploads.
	 * @return bool True when no backup is left in the old folder.
	 */
	private static function move_legacy_backup( $rel ) {
		$rel = ltrim( (string) $rel, '/' );
		if ( '' === $rel || false !== strpos( wp_normalize_path( $rel ), '..' ) ) {
			return false;
		}
		$old = self::legacy_backup_dir() . $rel;
		if ( ! is_file( $old ) ) {
			return true;
		}
		$new = self::backup_dir_raw() . $rel;
		if ( file_exists( $new ) ) {
			// Both exist. Same file: the old one isn't needed. Different: keep both, the record's fingerprint decides on Restore.
			if ( hash_equals( (string) hash_file( 'sha256', $new ), (string) hash_file( 'sha256', $old ) ) ) {
				return self::remove_verified( $old );
			}
			return false;
		}
		if ( '' === self::backup_dir() || ( ! is_dir( dirname( $new ) ) && ! wp_mkdir_p( dirname( $new ) ) ) ) {
			return false;
		}
		if ( ! self::heartbeat() ) {
			return false;
		}
		$size = (int) filesize( $old );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Moves the backup in one step, so it always exists in one of the two folders (WP_Filesystem::move() would delete an existing destination first). The result is checked below.
		if ( ! @rename( $old, $new ) ) {
			return false;
		}
		clearstatcache( true, $old );
		clearstatcache( true, $new );
		return is_file( $new ) && (int) filesize( $new ) === $size && ! file_exists( $old );
	}

	/**
	 * Start moving pre-1.0.1 backups to the backups folder, when the old folder exists. Safe to call often.
	 */
	public static function move_backups_start() {
		if ( ! is_dir( self::legacy_backup_dir() ) ) {
			delete_option( self::MOVE_OPT );
			return;
		}
		if ( ! is_array( get_option( self::MOVE_OPT ) ) ) {
			update_option( self::MOVE_OPT, array( 'cursor' => PHP_INT_MAX, 'moved' => 0, 'started' => time() ), false );
		}
		if ( ! wp_next_scheduled( self::MOVE_HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::MOVE_HOOK );
		}
	}

	/**
	 * WP-Cron: move the backups of a batch of images, each under its image lock.
	 */
	public static function move_backups_step() {
		global $wpdb;
		$state = get_option( self::MOVE_OPT );
		if ( ! is_array( $state ) ) {
			return;
		}
		$table    = esc_sql( KIMO_Store::table() );
		$deadline = microtime( true ) + 10;
		$cursor   = (int) $state['cursor'];
		while ( microtime( true ) < $deadline ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE attachment_id < %d AND files LIKE %s ORDER BY attachment_id DESC LIMIT 20", $cursor, '%' . $wpdb->esc_like( '"k":true' ) . '%' ) );
			if ( null === $ids || ! empty( $wpdb->last_error ) ) {
				break; // Database error: try again next run, from the same place.
			}
			if ( ! $ids ) {
				self::move_backups_finish();
				return;
			}
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline ) {
					break 2;
				}
				$n = self::with_image( (int) $id, -1, array( __CLASS__, 'move_backups_one' ) );
				if ( -1 === $n ) {
					break 2; // Busy: try this image again next run.
				}
				$state['moved'] += (int) $n;
				$cursor          = (int) $id;
			}
		}
		$state['cursor'] = $cursor;
		update_option( self::MOVE_OPT, $state, false );
		wp_schedule_single_event( time() + 30, self::MOVE_HOOK );
	}

	/**
	 * Move one image's pre-1.0.1 backups. Runs under the image lock.
	 *
	 * @param int $id Attachment ID.
	 * @return int Backups moved.
	 */
	private static function move_backups_one( $id ) {
		$row = KIMO_Store::get( $id );
		$n   = 0;
		foreach ( (array) json_decode( (string) ( $row['files'] ?? '' ), true ) as $rec ) {
			if ( empty( $rec['k'] ) || empty( $rec['f'] ) || ! is_file( self::legacy_backup_dir() . ltrim( $rec['f'], '/' ) ) ) {
				continue;
			}
			if ( ! self::heartbeat() ) {
				return $n;
			}
			if ( self::move_legacy_backup( $rec['f'] ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Move one file from the old backups folder to the backups folder (rename only; identical duplicates removed).
	 * A file on the never-serve list stays listed under its new path, so the daily sweep still handles it.
	 *
	 * @param string $file Path in the old folder.
	 * @param string $rel  Path relative to the old folder.
	 * @return bool True when it is no longer in the old folder.
	 */
	private static function move_unrecorded( $file, $rel ) {
		if ( '' === $rel || false !== strpos( $rel, '..' ) || '' === self::backup_dir() ) {
			return false;
		}
		$new = self::backup_dir_raw() . $rel;
		if ( file_exists( $new ) ) {
			return hash_equals( (string) hash_file( 'sha256', $new ), (string) hash_file( 'sha256', $file ) ) && self::remove_verified( $file );
		}
		if ( ! is_dir( dirname( $new ) ) && ! wp_mkdir_p( dirname( $new ) ) ) {
			return false;
		}
		$listed = KIMO_Delivery::is_stale_listed( $file );
		if ( $listed && ! KIMO_Store::stale_add( $new, 'orphan' ) ) {
			return false; // Can't list the new path: leave it where the sweep can find it.
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Moves the file in one step (WP_Filesystem::move() would delete an existing destination first). The result is checked below.
		if ( ! @rename( $file, $new ) ) {
			return false;
		}
		if ( $listed ) {
			KIMO_Store::stale_remove( $file );
		}
		clearstatcache( true, $file );
		return ! file_exists( $file );
	}

	/**
	 * move_unrecorded() under an image's lock.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $file Path in the old folder.
	 * @param string $rel  Path relative to the old folder.
	 * @return bool
	 */
	private static function move_unrecorded_locked( $id, $file, $rel ) {
		return self::heartbeat() && self::move_unrecorded( $file, $rel );
	}

	/**
	 * Every image was visited. Files still in the old folder that no image records (left by earlier runs)
	 * are moved too, never deleted: they may be someone's only copy. Then the old folder is removed when
	 * only its guard files are left. Anything that couldn't be moved keeps the folder (and its protection),
	 * and the daily task starts another pass later.
	 */
	private static function move_backups_finish() {
		delete_option( self::MOVE_OPT );
		$old = self::legacy_backup_dir();
		if ( ! is_dir( $old ) ) {
			return;
		}
		$root  = untrailingslashit( wp_normalize_path( $old ) );
		$files = array();
		$dirs  = array();
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $old, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				$dirs[] = $item->getPathname();
				continue;
			}
			if ( wp_normalize_path( $item->getPath() ) === $root && in_array( $item->getFilename(), array( 'index.php', '.htaccess' ), true ) ) {
				continue;
			}
			$files[] = wp_normalize_path( $item->getPathname() );
		}
		$left = 0;
		foreach ( $files as $file ) {
			$rel = ltrim( substr( $file, strlen( $root ) ), '/' );
			$id  = is_link( $file ) ? null : KIMO_Store::image_for_file( $rel );
			if ( null === $id ) {
				++$left; // A link, or the lookup failed: leave it. Tried again on the next pass.
			} elseif ( $id > 0 ) {
				// An image records this file: move it under that image's lock, like every recorded backup.
				if ( true !== self::with_image( $id, false, array( __CLASS__, 'move_unrecorded_locked' ), $file, $rel ) ) {
					++$left;
				}
			} elseif ( ! self::move_unrecorded( $file, $rel ) ) {
				++$left;
			}
		}
		if ( $left ) {
			return; // Something is still there: keep the folder and its protection.
		}
		foreach ( $dirs as $d ) {
			@rmdir( $d ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folders in our own backups folder.
		}
		self::remove_verified( $old . 'index.php' );
		self::remove_verified( $old . '.htaccess' );
		@rmdir( $old ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Our own, now empty, old backups folder.
	}

	/**
	 * Is this path safely inside the uploads folder?
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function inside_uploads( $path ) {
		$base = wp_normalize_path( self::basedir() );
		$path = wp_normalize_path( $path );
		return 0 === strpos( $path, $base ) && false === strpos( $path, '..' );
	}

	/* ------------------------------------------------------------------ *
	 * Queue (new uploads)
	 * ------------------------------------------------------------------ */

	/**
	 * Put a new upload in the queue.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function queue( $attachment_id ) {
		$row = KIMO_Store::get( $attachment_id );
		if ( $row && false !== strpos( (string) $row['note'], 'cleanup-failed' ) ) {
			return; // Old copies or backups of a replaced file are still there: they must go first (daily retry).
		}
		if ( $row && in_array( $row['status'], array( 'pending', 'failed', 'skipped' ), true ) ) {
			// Keep the reason for a re-queued replaced file, so the Media Library can explain it.
			$note = 'replaced-since-optimized' === $row['note'] ? $row['note'] : '';
			KIMO_Store::update_row( $attachment_id, array( 'status' => 'queued', 'note' => $note ) );
		}
		if ( ! wp_next_scheduled( self::QUEUE_HOOK ) ) {
			wp_schedule_single_event( time() + 15, self::QUEUE_HOOK );
		}
	}

	/**
	 * WP-Cron callback.
	 */
	public static function cron_queue() {
		self::process_queue();
	}

	/**
	 * Optimize queued images within a small time budget.
	 *
	 * @return int Images handled.
	 */
	public static function process_queue() {
		if ( ! KIMO_Lock::acquire( self::LOCK, self::LOCK_SECS ) ) {
			return 0;
		}
		$profile  = KIMO_Profile::active();
		$budgets  = array(
			'gentle'   => 5,
			'standard' => 15,
			'turbo'    => 30,
		);
		$budget   = isset( $budgets[ $profile ] ) ? $budgets[ $profile ] : 15;
		$limit    = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 ) {
			$budget = min( $budget, max( 5, (int) floor( $limit * 0.25 ) ) );
		}
		$deadline = microtime( true ) + $budget;
		$done     = 0;

		do {
			KIMO_Lock::renew( self::LOCK, self::LOCK_SECS );
			$ids = KIMO_Store::queued_ids( 1 );
			if ( ! $ids ) {
				break;
			}
			$row = self::optimize( $ids[0] );
			if ( isset( $row['note'] ) && 'busy' === $row['note'] ) {
				break; // Another operation holds this image; try again later.
			}
			++$done;
		} while ( microtime( true ) < $deadline );

		KIMO_Lock::release( self::LOCK );

		if ( KIMO_Store::queued_ids( 1 ) && ! wp_next_scheduled( self::QUEUE_HOOK ) ) {
			$pace = KIMO_Profile::pace( $profile );
			wp_schedule_single_event( time() + (int) $pace['cron_delay'], self::QUEUE_HOOK );
		}
		return $done;
	}

	/* ------------------------------------------------------------------ *
	 * Optimize one image
	 * ------------------------------------------------------------------ */

	/**
	 * The files of an attachment that we optimize: the file WordPress serves
	 * (e.g. the "-scaled" copy) and every generated size. The untouched
	 * "original_image" WordPress keeps for very large uploads is left alone.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $meta          Attachment metadata.
	 * @return string[] Absolute paths.
	 */
	private static function files_of( $attachment_id, $meta ) {
		$main = get_attached_file( $attachment_id );
		if ( ! $main ) {
			return array();
		}
		$dir   = trailingslashit( dirname( $main ) );
		$files = array( $main );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) && ( empty( $size['mime-type'] ) || in_array( $size['mime-type'], KIMO_Store::source_mimes(), true ) ) ) {
					$files[] = $dir . wp_basename( $size['file'] );
				}
			}
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * Optimize one image and record the result.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Row after the work.
	 */
	public static function optimize( $attachment_id ) {
		// The lock comes first, so a request that finds the image busy never counts as a stopped run.
		return self::with_image( (int) $attachment_id, array( 'status' => 'busy', 'note' => 'busy' ), array( __CLASS__, 'optimize_locked' ) );
	}

	/**
	 * Run an image operation under the image lock. One image is never changed by two requests at once
	 * (optimize, bulk, restore, replacement check, delete, refresh). The lock lasts longer than this
	 * request can run, and the operation renews it (heartbeat) before each step that changes a file.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param mixed    $busy          Returned when the image is busy.
	 * @param callable $fn            Work; receives the attachment ID and any extra arguments.
	 * @param mixed    ...$args       Extra arguments.
	 * @return mixed
	 */
	private static function with_image( $attachment_id, $busy, $fn, ...$args ) {
		if ( self::$active_id === $attachment_id ) {
			return $fn( $attachment_id, ...$args ); // Already ours (nested call).
		}
		self::read_clock();
		if ( ! KIMO_Lock::acquire( 'image-' . $attachment_id, self::lease_secs() ) ) {
			return $busy;
		}
		$prev            = self::$active_id;
		self::$active_id = $attachment_id;
		try {
			return $fn( $attachment_id, ...$args );
		} finally {
			self::$active_id = $prev;
			KIMO_Lock::release( 'image-' . $attachment_id );
		}
	}

	/**
	 * Public entry to the shared image lock (used by backup deletion).
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param mixed    $busy          Returned when busy.
	 * @param callable $fn            Work.
	 * @param mixed    ...$args       Extra arguments.
	 * @return mixed
	 */
	public static function locked( $attachment_id, $busy, $fn, ...$args ) {
		return self::with_image( (int) $attachment_id, $busy, $fn, ...$args );
	}

	/**
	 * Renew the current image lock. False when it was lost: stop changing files.
	 *
	 * @return bool
	 */
	public static function still_owner() {
		return self::heartbeat();
	}

	/**
	 * Read this request's time limit, without changing it (used to size the image lock).
	 */
	private static function read_clock() {
		self::$run_limit = (int) ini_get( 'max_execution_time' );
	}

	/**
	 * Give this request a known time limit, only for the heavy work: optimizing or restoring an image.
	 * The image lock is renewed right after, so it lasts longer than the new limit.
	 */
	private static function start_clock() {
		if ( KIMO_Environment::fn_enabled( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Only where the host allows it: one large image must not be cut off halfway through being written.
			set_time_limit( 120 );
			self::$run_limit = 120;
		} else {
			self::$run_limit = (int) ini_get( 'max_execution_time' );
		}
	}

	/**
	 * Lock length for the image: longer than this request can still run, so a live request is never taken over.
	 * A request PHP stops leaves a lock that expires shortly after.
	 *
	 * @return int Seconds.
	 */
	private static function lease_secs() {
		$limit = self::$run_limit > 0 ? self::$run_limit : 900; // No limit (CLI, some cron runners): 15 minutes.
		return max( self::LOCK_SECS, $limit + 30 );
	}

	/**
	 * Renew the image lock. False when this request no longer owns it: the caller must stop changing files.
	 *
	 * @return bool
	 */
	private static function heartbeat() {
		if ( ! self::$active_id ) {
			return true; // Not inside an image run (e.g. tests calling helpers).
		}
		return KIMO_Lock::renew( 'image-' . self::$active_id, self::lease_secs() );
	}

	/**
	 * Called by KIMO_Codec while a command-line encoder runs.
	 *
	 * @return bool False when the lock was lost and the encoder should be stopped.
	 */
	public static function tick() {
		return self::heartbeat();
	}

	/**
	 * Run one optimization under the image lock. A run record is left behind only while a run is
	 * unfinished; finding one when we hold the lock means the previous run stopped early.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Row after the work.
	 */
	private static function optimize_locked( $attachment_id ) {
		$row = KIMO_Store::get( $attachment_id );
		if ( $row && false !== strpos( (string) $row['note'], 'cleanup-failed' ) ) {
			// Files of a replaced original are still there. Remove them before optimizing the new file.
			if ( 'failed' === self::check_replaced_locked( $attachment_id ) ) {
				return KIMO_Store::get( $attachment_id );
			}
			$row = KIMO_Store::get( $attachment_id );
		}
		if ( $row && 'done' !== $row['status'] ) {
			$run   = get_option( self::RUN_PREFIX . $attachment_id, array() );
			$stops = ( is_array( $run ) && isset( $run['stops'] ) ) ? (int) $run['stops'] + 1 : 0;
			if ( $stops >= self::STALL_LIMIT ) {
				delete_option( self::RUN_PREFIX . $attachment_id );
				KIMO_Store::update_row( $attachment_id, array( 'status' => 'failed', 'note' => 'stopped-server-twice' ) );
				return KIMO_Store::get( $attachment_id );
			}
			update_option( self::RUN_PREFIX . $attachment_id, array( 'stops' => $stops, 'started' => time() ), false );
		}
		$result = self::optimize_inner( $attachment_id );
		delete_option( self::RUN_PREFIX . $attachment_id );
		return $result;
	}

	/**
	 * The work behind optimize().
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|null Stored row.
	 */
	private static function optimize_inner( $attachment_id ) {
		$row           = KIMO_Store::get( $attachment_id );
		if ( ! $row ) {
			KIMO_Plugin::on_add_attachment( $attachment_id );
			$row = KIMO_Store::get( $attachment_id );
			if ( ! $row ) {
				return array( 'status' => 'failed', 'note' => 'not-an-image' );
			}
		}
		if ( 'done' === $row['status'] ) {
			return $row; // Never re-save an image twice; restore it first.
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			KIMO_Store::update_row( $attachment_id, array( 'status' => 'failed', 'note' => 'no-metadata' ) );
			return KIMO_Store::get( $attachment_id );
		}
		$files = self::files_of( $attachment_id, $meta );
		$files = array_filter( $files, array( __CLASS__, 'inside_uploads' ) );
		$total = 0;
		foreach ( $files as $f ) {
			$total += is_file( $f ) ? (int) filesize( $f ) : 0;
		}
		if ( ! $files || ! is_file( get_attached_file( $attachment_id ) ) ) {
			KIMO_Store::update_row( $attachment_id, array( 'status' => 'missing', 'note' => 'file-missing' ) );
			return KIMO_Store::get( $attachment_id );
		}

		$settings = KIMO_Plugin::settings();
		$backups  = ! empty( $settings['backups'] );
		// Worst case: one backup of everything plus copies about as big as the originals,
		// and per file a WebP copy, maybe an AVIF copy, and a backup.
		$new_files = count( $files ) * ( 2 + ( $backups ? 1 : 0 ) );
		if ( ! KIMO_Space::has_room( ( $backups ? $total : 0 ) + $total, $new_files ) ) {
			KIMO_Store::update_row( $attachment_id, array( 'status' => 'skipped', 'note' => 'low-space' ) );
			return KIMO_Store::get( $attachment_id );
		}
		if ( $backups && '' === self::backup_dir() ) {
			KIMO_Store::update_row( $attachment_id, array( 'status' => 'failed', 'note' => 'no-backup-folder' ) );
			return KIMO_Store::get( $attachment_id );
		}

		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		self::start_clock();
		if ( ! self::heartbeat() ) {
			return array( 'status' => 'busy', 'note' => 'lock-lost' );
		}

		$quality  = KIMO_Quality::get();
		$engines  = KIMO_Quality::engines();
		$mode     = KIMO_Quality::avif_mode();
		$min_save = 10; // Percent: re-save only when clearly smaller.
		$records  = array();
		$notes    = array();
		$out_of_space = false;
		$changed      = false;
		$list_down    = false;
		$sum      = array(
			'before' => 0,
			'after'  => 0,
			'webp'   => 0,
			'avif'   => 0,
			'backup' => 0,
		);

		foreach ( $files as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			if ( ! self::heartbeat() ) {
				return array( 'status' => 'busy', 'note' => 'lock-lost' ); // Another request owns the image now.
			}
			$rec = self::optimize_file( $path, $engines, $quality, $mode, $backups, $min_save );
			if ( isset( $rec['error'] ) && 'lock-lost' === $rec['error'] ) {
				return array( 'status' => 'busy', 'note' => 'lock-lost' );
			}
			if ( isset( $rec['error'] ) && 'list-unavailable' === $rec['error'] ) {
				$list_down = true; // The never-serve list can't be changed: stop here, this file is untouched.
				$notes[]   = 'list-unavailable';
				break;
			}
			if ( isset( $rec['error'] ) && 'changed-while-optimizing' === $rec['error'] ) {
				// WordPress or another plugin replaced this file during the run. Its record is dropped; the
				// replacement check runs once the lock is free.
				$changed = true;
				$notes[] = 'changed-while-optimizing';
				break;
			}
			if ( isset( $rec['error'] ) && 'no-space' === $rec['error'] ) {
				// The disk or the hosting quota is full. Stop here; originals are untouched.
				$out_of_space = true;
				if ( $rec['w'] || $rec['v'] || $rec['k'] || $rec['a'] !== $rec['b'] ) {
					$records[] = $rec; // Keep what this file already got (copies, backup).
					$sum['before'] += $rec['b'];
					$sum['after']  += $rec['a'];
					$sum['webp']   += $rec['w'];
					$sum['avif']   += $rec['v'];
					$sum['backup'] += $rec['k'] ? $rec['b'] : 0;
				}
				break;
			}
			if ( isset( $rec['error'] ) ) {
				$notes[] = $rec['error'];
				if ( 'backup-failed' === $rec['error'] ) {
					break; // Never overwrite without a backup when backups are on.
				}
			}
			$records[]      = $rec;
			$sum['before'] += $rec['b'];
			$sum['after']  += $rec['a'];
			$sum['webp']   += $rec['w'];
			$sum['avif']   += $rec['v'];
			$sum['backup'] += $rec['k'] ? $rec['b'] : 0;
		}

		if ( ! self::heartbeat() ) {
			return array( 'status' => 'busy', 'note' => 'lock-lost' );
		}
		self::update_meta_sizes( $attachment_id, $meta, $records );

		if ( $changed ) {
			self::schedule_recheck( $attachment_id );
		}
		if ( $list_down && ! $records ) {
			// Nothing was changed. Skipped (not pending, so the bulk run doesn't pick it again at once);
			// the daily job puts it back in line once the list works.
			KIMO_Store::update_row( $attachment_id, array( 'status' => 'skipped', 'note' => 'list-unavailable' ) );
			return KIMO_Store::get( $attachment_id );
		}

		if ( $out_of_space ) {
			KIMO_Space::raise_write_alert();
			if ( ! $records ) {
				// Nothing was written: try this image again when there is room.
				KIMO_Store::update_row( $attachment_id, array( 'status' => 'skipped', 'note' => 'low-space' ) );
				return KIMO_Store::get( $attachment_id );
			}
			// Some sizes were done: keep them (they can be restored), note the rest were left as they were.
			$notes[] = 'no-space-partial';
		}

		$failed = in_array( 'backup-failed', $notes, true ) || ( $records && 0 === $sum['webp'] + $sum['avif'] && $sum['after'] >= $sum['before'] && in_array( 'encode-failed', $notes, true ) );
		$used   = array_unique( array_filter( array( $engines['jpeg'], $engines['webp'], 'off' !== $mode ? $engines['avif'] : '' ) ) );

		KIMO_Store::update_row(
			$attachment_id,
			array(
				'status'       => $failed ? 'failed' : ( $changed && ! $records ? 'pending' : 'done' ),
				'bytes_before' => $sum['before'],
				'bytes_after'  => $sum['after'],
				'webp_bytes'   => $sum['webp'],
				'avif_bytes'   => $sum['avif'],
				'backup_bytes' => $sum['backup'],
				'files'        => wp_json_encode( $records ),
				'engine'       => implode( '+', $used ),
				'note'         => implode( ',', array_unique( $notes ) ),
				'optimized_at' => time(),
			)
		);
		return KIMO_Store::get( $attachment_id );
	}

	/**
	 * Optimize one file of an image.
	 *
	 * Before every step that changes a file (keeping a copy, replacing the original, removing the backup)
	 * the image lock is renewed and the original is checked against its fingerprint. If the lock was lost,
	 * the work stops and only this run's temporary files are removed. If the original changed (replaced by
	 * WordPress or another plugin meanwhile), the work stops and everything this run made is removed.
	 *
	 * @param string $path     File path.
	 * @param array  $engines  Engines per format.
	 * @param array  $quality  Quality settings.
	 * @param string $mode     AVIF mode.
	 * @param bool   $backups  Keep a backup of the original.
	 * @param int    $min_save Minimum saving in percent to replace the original.
	 * @return array Record: f (relative path), b (bytes before), a (after), w (WebP bytes), v (AVIF bytes),
	 *               k (backed up), h (fingerprint before), o (fingerprint after); error on failure.
	 */
	private static function optimize_file( $path, $engines, $quality, $mode, $backups, $min_save ) {
		$rel    = ltrim( substr( wp_normalize_path( $path ), strlen( wp_normalize_path( self::basedir() ) ) ), '/' );
		$before = (int) filesize( $path );
		$rec    = array(
			'f' => $rel,
			'b' => $before,
			'a' => $before,
			'w' => 0,
			'v' => 0,
			'k' => false,
		);
		$info   = getimagesize( $path );
		if ( ! $info || ! in_array( $info['mime'], KIMO_Store::source_mimes(), true ) ) {
			$rec['error'] = 'not-jpeg-or-png';
			return $rec;
		}
		$w        = (int) $info[0];
		$h        = (int) $info[1];
		$rec['h'] = (string) hash_file( 'sha256', $path ); // Fingerprint of the original.

		// Memory guard: decoding needs about 5 bytes per pixel, plus room to work.
		$limit = KIMO_Environment::memory_limit_bytes();
		if ( $limit > 0 && ( memory_get_usage( true ) + $w * $h * 10 + 32 * 1048576 ) > $limit ) {
			$rec['error'] = 'too-big-for-memory';
			return $rec;
		}

		// A copy path still on the never-serve list must be cleared before a new copy may be made there.
		// Done before anything else, so a failure here changes nothing.
		foreach ( array( 'webp', 'avif' ) as $fmt ) {
			$listed = $path . '.' . $fmt;
			if ( ! KIMO_Store::stale_has( $listed ) ) {
				continue;
			}
			if ( file_exists( $listed ) && ! self::remove_verified( $listed ) ) {
				continue; // Can't remove it: it stays listed and is never served; it is not replaced (see below).
			}
			if ( ! KIMO_Store::stale_remove( $listed ) ) {
				$rec['error'] = 'list-unavailable'; // The entry can't be cleared: try this image again later.
				return $rec;
			}
		}

		self::move_legacy_backup( $rel ); // Under this image's lock: a pre-1.0.1 backup moves to the backups folder first.
		$backup_file = self::backup_path( $rel );
		$made        = array(); // Copies this run promoted.
		$temps       = array(); // Temporary files of this run.
		$made_backup = false;   // The backup was written by this run.
		$loaded      = array();

		// Is it still safe to change files? '' when yes, else the reason to stop.
		$check = function () use ( $path, &$rec ) {
			if ( ! self::heartbeat() ) {
				return 'lock-lost';
			}
			clearstatcache( true, $path );
			if ( ! is_file( $path ) || ! hash_equals( $rec['h'], (string) hash_file( 'sha256', $path ) ) ) {
				return 'changed-while-optimizing';
			}
			return '';
		};
		// Stop: always remove this run's temporary files. When the original changed, also remove what
		// this run made for it. When the lock was lost, touch nothing else: another request owns the image.
		$stop = function ( $why ) use ( &$rec, &$made, &$temps, &$made_backup, &$loaded, $backup_file ) {
			foreach ( $loaded as $img ) {
				KIMO_Codec::free( $img );
			}
			$loaded = array();
			foreach ( $temps as $t ) {
				self::remove_verified( $t );
			}
			if ( 'changed-while-optimizing' === $why ) {
				foreach ( $made as $m ) {
					if ( ! self::remove_verified( $m ) ) {
						KIMO_Delivery::never_serve( $m, 'undeletable' );
					}
				}
				if ( $made_backup && ! self::remove_verified( $backup_file ) ) {
					KIMO_Store::stale_add( $backup_file, 'undeletable' );
				}
			} elseif ( 'lock-lost' === $why ) {
				// Another request owns the image now: don't delete anything it may be using. List what this
				// run made, so it is never served unrecorded. The owner's run remakes or adopts these files;
				// the daily sweep removes any that nothing refers to.
				foreach ( $made as $m ) {
					KIMO_Delivery::never_serve( $m, 'orphan' );
				}
				if ( $made_backup ) {
					KIMO_Store::stale_add( $backup_file, 'orphan' );
				}
			}
			$rec['error'] = $why;
			return $rec;
		};

		// 1. Backup first.
		if ( $backups ) {
			if ( file_exists( $backup_file ) ) {
				// An older backup is only trusted when it is the same file as now.
				if ( ! hash_equals( (string) hash_file( 'sha256', $backup_file ), $rec['h'] ) ) {
					$rec['error'] = 'backup-conflict';
					return $rec;
				}
				KIMO_Store::stale_remove( $backup_file ); // Same file as now: this run adopts it (it is recorded below).
			} else {
				wp_mkdir_p( dirname( $backup_file ) );
				if ( '' === self::backup_dir() ) {
					$rec['error'] = 'backup-failed';
					return $rec;
				}
				error_clear_last();
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed write is handled below.
				$copied = @copy( $path, $backup_file );
				if ( ! $copied || ! hash_equals( (string) hash_file( 'sha256', $backup_file ), $rec['h'] ) ) {
					$space = KIMO_Space::write_failed_for_space();
					if ( ! self::remove_verified( $backup_file ) ) {
						KIMO_Store::stale_add( $backup_file, 'orphan' ); // A partial backup we can't remove: the sweep retries.
					}
					clearstatcache( true, $path );
					if ( $copied && ! hash_equals( $rec['h'], (string) hash_file( 'sha256', $path ) ) ) {
						$rec['error'] = 'changed-while-optimizing'; // The original changed while it was copied.
						return $rec;
					}
					$rec['error'] = $space ? 'no-space' : 'backup-failed';
					return $rec;
				}
				$made_backup = true;
			}
			$rec['k'] = true;
		}

		// Very large photos: copies are made from a smaller working copy, so the encoders never
		// hold the full-size image. Decoding the full size still happens in GD (KIMO_Codec::downscale).
		$src  = $path;
		$work = '';
		$ext  = 'image/png' === $info['mime'] ? 'png' : 'jpg';
		if ( $w * $h > self::BIG_PX ) {
			$work    = $path . '.kimo-' . wp_generate_password( 8, false ) . '.work.' . $ext;
			$temps[] = $work;
			if ( ! KIMO_Codec::downscale( $path, $work, self::WORK_PX ) ) {
				$stop( 'work-copy-failed' );
				if ( $made_backup && self::remove_verified( $backup_file ) ) {
					$rec['k'] = false;
				}
				return $rec;
			}
			$src = $work;
		}

		$get    = function ( $engine ) use ( &$loaded, &$src ) {
			if ( ! in_array( $engine, array( 'gd', 'imagick' ), true ) ) {
				return null;
			}
			if ( ! array_key_exists( $engine, $loaded ) ) {
				$loaded[ $engine ] = KIMO_Codec::load( $engine, $src );
			}
			return $loaded[ $engine ];
		};
		$errors = array();
		$fresh  = array(); // Copies that are current for this original (made now, or already there and newer).

		// 2. Copies, made from the untouched original.
		$want = array();
		if ( $engines['webp'] ) {
			$want['webp'] = (int) $quality['webp'];
		}
		if ( $engines['avif'] && ( 'all' === $mode || ( 'large' === $mode && max( $w, $h ) >= self::LARGE_PX ) ) ) {
			$want['avif'] = (int) $quality['avif'];
		}
		foreach ( $want as $format => $q ) {
			$out = $path . '.' . $format;
			if ( file_exists( $out ) ) {
				if ( KIMO_Delivery::is_fresh( $path, $format ) ) {
					$fresh[] = $out;
				}
				continue; // Made by another plugin (or earlier): never overwrite.
			}
			if ( ! self::heartbeat() ) {
				return $stop( 'lock-lost' );
			}
			$tmp     = $out . '.kimo-' . wp_generate_password( 8, false ) . '.tmp';
			$temps[] = $tmp;
			error_clear_last();
			$ok = KIMO_Codec::encode( $engines[ $format ], $get( $engines[ $format ] ), $src, $format, $q, $tmp );
			clearstatcache( true, $tmp );
			if ( $ok && file_exists( $tmp ) && filesize( $tmp ) > 0 && filesize( $tmp ) < $before ) {
				$why = $check();
				if ( '' !== $why ) {
					return $stop( $why );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Swaps the new copy in one step, so visitors never get a half-written file. WP_Filesystem::move() deletes the old file first.
				if ( rename( $tmp, $out ) && file_exists( $out ) && filesize( $out ) > 0 ) {
					$rec[ 'webp' === $format ? 'w' : 'v' ] = (int) filesize( $out );
					$made[]  = $out;
					$fresh[] = $out;
					KIMO_Store::stale_remove( $out ); // A new, recorded copy: no older entry may mark it (checked below).
					KIMO_Delivery::mark_fresh( $out, $path );
				} else {
					$errors[] = 'rename-failed';
					self::remove_verified( $tmp );
				}
			} else {
				$empty = ! $ok || ! file_exists( $tmp ) || 0 === (int) filesize( $tmp );
				self::remove_verified( $tmp );
				if ( $empty && KIMO_Space::write_failed_for_space() ) {
					$errors = array( 'no-space' );
					break;
				}
				if ( ! $ok ) {
					$errors[] = 'encode-failed';
				}
			}
		}

		// 3. Re-save the original smaller, same name and format.
		// Very large or rotated photos keep their original file: only the copies above are made.
		$format  = ( 'image/png' === $info['mime'] ) ? 'png' : 'jpeg';
		$upright = ( 1 === KIMO_Codec::orientation( $path ) );
		$engine  = ( in_array( 'no-space', $errors, true ) || '' !== $work || ! $upright ) ? '' : $engines['jpeg'];
		if ( $engine ) {
			if ( ! self::heartbeat() ) {
				return $stop( 'lock-lost' );
			}
			$src_was = $src;
			$src     = $path; // The re-save always reads the original itself.
			if ( $src_was !== $path ) {
				foreach ( $loaded as $img ) {
					KIMO_Codec::free( $img );
				}
				$loaded = array();
			}
			$tmp     = $path . '.kimo-' . wp_generate_password( 8, false ) . '.tmp';
			$temps[] = $tmp;
			error_clear_last();
			$ok = KIMO_Codec::encode( $engine, $get( $engine ), $path, $format, (int) $quality['jpeg'], $tmp );
			clearstatcache( true, $tmp );
			if ( ( ! $ok || ! file_exists( $tmp ) || 0 === (int) filesize( $tmp ) ) && KIMO_Space::write_failed_for_space() ) {
				self::remove_verified( $tmp );
				$errors = array( 'no-space' );
				$ok     = false;
				$engine = '';
			}
			if ( $ok && file_exists( $tmp ) ) {
				$size = (int) filesize( $tmp );
				$keep = $size > 0 && $size <= $before * ( 1 - $min_save / 100 ) && getimagesize( $tmp );
				if ( $keep && ( $rec['k'] || ! $backups ) ) {
					$why = $check();
					if ( '' !== $why ) {
						return $stop( $why );
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replaces the original in one step. WP_Filesystem::move() deletes the original first, so a failed move would lose it.
					if ( rename( $tmp, $path ) ) {
						$rec['a'] = $size;
						// The original is newer now: mark its copies as current again, so delivery keeps serving them.
						foreach ( $fresh as $copy ) {
							KIMO_Delivery::mark_fresh( $copy, $path );
						}
					}
				}
				self::remove_verified( $tmp );
			} elseif ( $engine ) {
				$errors[] = 'encode-failed';
				self::remove_verified( $tmp );
			}
		}

		foreach ( $loaded as $img ) {
			KIMO_Codec::free( $img );
		}
		foreach ( $temps as $t ) {
			self::remove_verified( $t );
		}
		clearstatcache( true, $path );
		$rec['o'] = (string) hash_file( 'sha256', $path ); // Fingerprint after optimizing.

		// If nothing changed in place, the backup isn't needed (only when this request still owns the image).
		if ( $rec['k'] && $rec['a'] === $before && self::heartbeat() ) {
			$rec['k'] = ! self::remove_verified( $backup_file );
		}
		if ( $errors ) {
			$rec['error'] = $errors[0];
		}
		return $rec;
	}

	/**
	 * Keep WordPress's stored file sizes in step with the files on disk.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $meta          Metadata.
	 * @param array $records       File records (relative path + bytes after).
	 */
	private static function update_meta_sizes( $attachment_id, $meta, $records ) {
		$changed = false;
		$by_name = array();
		foreach ( $records as $rec ) {
			$by_name[ wp_basename( $rec['f'] ) ] = (int) $rec['a'];
		}
		$main = wp_basename( get_attached_file( $attachment_id ) );
		if ( isset( $by_name[ $main ] ) && isset( $meta['filesize'] ) && (int) $meta['filesize'] !== $by_name[ $main ] ) {
			$meta['filesize'] = $by_name[ $main ];
			$changed          = true;
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $key => $size ) {
				$name = isset( $size['file'] ) ? wp_basename( $size['file'] ) : '';
				if ( isset( $by_name[ $name ] ) && isset( $size['filesize'] ) && (int) $size['filesize'] !== $by_name[ $name ] ) {
					$meta['sizes'][ $key ]['filesize'] = $by_name[ $name ];
					$changed                           = true;
				}
			}
		}
		if ( $changed ) {
			wp_update_attachment_metadata( $attachment_id, $meta );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Restore and clean up
	 * ------------------------------------------------------------------ */

	/**
	 * Put an image back the way it was: originals from the backup, copies removed.
	 *
	 * Images optimized by 0.4.2 or earlier have no fingerprints, so nothing can prove they are unchanged.
	 * They are only restored when $force is true (the owner confirmed it in Media Library).
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $force         Restore records that have no fingerprints.
	 * @return array { ok, restored, missing_backups, kept, legacy, busy? }
	 */
	public static function restore( $attachment_id, $force = false ) {
		$busy = array( 'ok' => false, 'restored' => 0, 'missing_backups' => 0, 'kept' => 0, 'legacy' => 0, 'busy' => true );
		return self::with_image( (int) $attachment_id, $busy, array( __CLASS__, 'restore_locked' ), (bool) $force );
	}

	/**
	 * Delete one file and check that it is gone.
	 *
	 * @param string $file Path.
	 * @return bool True when the file is gone (or was never there).
	 */
	private static function remove_verified( $file ) {
		if ( '' === $file || ! file_exists( $file ) ) {
			return true;
		}
		wp_delete_file( $file );
		clearstatcache( true, $file );
		return ! file_exists( $file );
	}

	/**
	 * Remove the WebP and AVIF copies this plugin made for one file. Copies made by other plugins are left alone.
	 *
	 * @param string $path Original file path.
	 * @param array  $rec  File record; its w and v values are cleared for each copy that is gone.
	 * @return bool True when every copy we made is gone.
	 */
	private static function remove_copies( $path, array &$rec ) {
		$ok = true;
		foreach ( array( 'webp' => 'w', 'avif' => 'v' ) as $format => $key ) {
			if ( empty( $rec[ $key ] ) ) {
				continue;
			}
			if ( self::remove_verified( $path . '.' . $format ) ) {
				$rec[ $key ] = 0;
				KIMO_Delivery::set_stale( $path . '.' . $format, false );
			} else {
				$ok = false;
				KIMO_Delivery::set_stale( $path . '.' . $format, true ); // Can't delete it: never serve it.
			}
		}
		return $ok;
	}

	/**
	 * Totals of a list of file records, for the image row.
	 *
	 * @param array $records File records.
	 * @return array { before, after, webp, avif, backup }
	 */
	private static function totals( array $records ) {
		$t = array( 'before' => 0, 'after' => 0, 'webp' => 0, 'avif' => 0, 'backup' => 0 );
		foreach ( $records as $r ) {
			$t['before'] += (int) $r['b'];
			$t['after']  += (int) $r['a'];
			$t['webp']   += (int) ( $r['w'] ?? 0 );
			$t['avif']   += (int) ( $r['v'] ?? 0 );
			$bk           = self::backup_path( $r['f'] );
			if ( ! empty( $r['k'] ) && is_file( $bk ) ) {
				$t['backup'] += (int) filesize( $bk );
			}
		}
		return $t;
	}

	/**
	 * Restore stopped because the lock was lost. Files already put back keep their new state; their records
	 * still say "optimized", so a later restore sees they changed and leaves them alone.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $restored      Files put back so far.
	 * @return array
	 */
	private static function restore_lost( $attachment_id, $restored ) {
		return array( 'ok' => false, 'restored' => $restored, 'missing_backups' => 0, 'kept' => 0, 'legacy' => 0, 'busy' => true );
	}

	/**
	 * The work behind restore(). Runs under the per-image lock.
	 *
	 * A backup reference is only dropped after its file has been put back and checked.
	 * Files that changed since they were optimized, or whose backup doesn't match, are kept as they are.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $force         Restore records without fingerprints too.
	 * @return array { ok, restored, missing_backups, kept, legacy }
	 */
	private static function restore_locked( $attachment_id, $force ) {
		$row = KIMO_Store::get( $attachment_id );
		if ( ! $row || empty( $row['files'] ) ) {
			return array( 'ok' => false, 'restored' => 0, 'missing_backups' => 0, 'kept' => 0, 'legacy' => 0 );
		}
		self::start_clock();
		if ( ! self::heartbeat() ) {
			return self::restore_lost( $attachment_id, 0 );
		}
		$records  = json_decode( $row['files'], true );
		$base     = self::basedir();
		$restored = 0;
		$missing  = 0;
		$kept     = 0;
		$legacy   = 0;
		$back     = array();
		foreach ( (array) $records as $rec ) {
			$back_rec   = $rec;
			$path       = $base . $rec['f'];
			if ( ! self::inside_uploads( $path ) ) {
				continue;
			}
			$backup     = self::backup_path( $rec['f'] );
			$has_backup = ! empty( $rec['k'] ) && is_file( $backup );
			$compressed = (int) $rec['a'] !== (int) $rec['b'];
			$verified   = ! empty( $rec['h'] ) && ! empty( $rec['o'] );

			if ( ! $verified && ! $force ) {
				// Saved before fingerprints existed: nothing proves the file is still ours.
				if ( $compressed || $has_backup ) {
					++$legacy;
				} elseif ( ! self::remove_copies( $path, $back_rec ) ) {
					++$kept;
				}
				$back[] = $back_rec;
				continue;
			}

			// Replaced or regenerated since it was optimized: never overwrite it.
			if ( $verified && is_file( $path ) && ! hash_equals( (string) $rec['o'], (string) hash_file( 'sha256', $path ) ) ) {
				++$kept;
				$back[] = $back_rec;
				continue;
			}

			if ( $compressed && $has_backup ) {
				// The backup must still be the original we saved.
				if ( ! empty( $rec['h'] ) && ! hash_equals( (string) $rec['h'], (string) hash_file( 'sha256', $backup ) ) ) {
					++$kept;
					$back[] = $back_rec;
					continue;
				}
				$tmp    = $path . '.kimo-' . wp_generate_password( 8, false ) . '.tmp';
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed copy is handled below.
				$copied = @copy( $backup, $tmp );
				clearstatcache( true, $tmp );
				$good   = $copied && is_file( $tmp ) && (int) filesize( $tmp ) === (int) $rec['b']
					&& ( empty( $rec['h'] ) || hash_equals( (string) $rec['h'], (string) hash_file( 'sha256', $tmp ) ) );
				if ( ! self::heartbeat() ) {
					self::remove_verified( $tmp );
					return self::restore_lost( $attachment_id, $restored );
				}
				// Last check: the file must still be the optimized one we recorded.
				clearstatcache( true, $path );
				if ( $verified && is_file( $path ) && ! hash_equals( (string) $rec['o'], (string) hash_file( 'sha256', $path ) ) ) {
					self::remove_verified( $tmp );
					++$kept;
					$back[] = $back_rec;
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Puts the original back in one step. WP_Filesystem::move() deletes the current file first, so a failed move would lose it.
				if ( ! $good || ! rename( $tmp, $path ) ) {
					self::remove_verified( $tmp );
					++$kept; // Still optimized, copies and backup kept: can be retried.
					$back[] = $back_rec;
					continue;
				}
				// The original is back. Its fingerprint is now the one on disk.
				$back_rec['a'] = (int) $rec['b'];
				$back_rec['o'] = (string) hash_file( 'sha256', $path );
				if ( ! self::remove_copies( $path, $back_rec ) ) {
					++$kept; // Original is back, but a copy couldn't be removed: keep it referenced so it can be retried.
					$back[] = $back_rec;
					continue;
				}
				// Copies go only after the original is back. The backup goes once it is verified gone.
				$back_rec['k'] = ! self::remove_verified( $backup );
				++$restored;
			} else {
				if ( ! self::remove_copies( $path, $back_rec ) ) {
					++$kept;
					$back[] = $back_rec;
					continue;
				}
				if ( $compressed ) {
					++$missing; // No backup (turned off, or deleted after N days): stays compressed.
				} elseif ( $has_backup ) {
					$back_rec['k'] = ! self::remove_verified( $backup ); // Unchanged in place, so the backup isn't needed.
				}
			}
			$back[] = $back_rec;
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) ) {
			self::update_meta_sizes( $attachment_id, $meta, $back );
		}

		if ( $kept > 0 || $legacy > 0 ) {
			// Some originals stay optimized. Their references are kept so they can be restored later.
			$t     = self::totals( $back );
			$notes = array();
			if ( $kept > 0 ) {
				$notes[] = 'restore-incomplete';
			}
			if ( $legacy > 0 ) {
				$notes[] = 'legacy-unverified';
			}
			KIMO_Store::update_row(
				$attachment_id,
				array(
					'status'       => 'done',
					'bytes_before' => $t['before'],
					'bytes_after'  => $t['after'],
					'webp_bytes'   => $t['webp'],
					'avif_bytes'   => $t['avif'],
					'backup_bytes' => $t['backup'],
					'files'        => wp_json_encode( $back ),
					'note'         => implode( ',', $notes ),
				)
			);
			return array( 'ok' => false, 'restored' => $restored, 'missing_backups' => $missing, 'kept' => $kept, 'legacy' => $legacy );
		}

		if ( $missing > 0 && 0 === $restored ) {
			// Nothing could be put back: only the copies were removed. Don't queue it again.
			KIMO_Store::update_row(
				$attachment_id,
				array(
					'status'       => 'skipped',
					'bytes_before' => 0,
					'bytes_after'  => 0,
					'webp_bytes'   => 0,
					'avif_bytes'   => 0,
					'backup_bytes' => 0,
					'files'        => '',
					'engine'       => '',
					'note'         => 'copies-removed',
					'optimized_at' => 0,
				)
			);
			return array( 'ok' => false, 'restored' => 0, 'missing_backups' => $missing, 'kept' => 0, 'legacy' => 0 );
		}

		KIMO_Store::update_row(
			$attachment_id,
			array(
				'status'       => 'pending',
				'bytes_before' => 0,
				'bytes_after'  => 0,
				'webp_bytes'   => 0,
				'avif_bytes'   => 0,
				'backup_bytes' => 0,
				'files'        => '',
				'engine'       => '',
				'note'         => $missing ? 'restored-without-backup' : 'restored',
				'optimized_at' => 0,
			)
		);
		return array( 'ok' => 0 === $missing, 'restored' => $restored, 'missing_backups' => $missing, 'kept' => 0, 'legacy' => 0 );
	}

	/**
	 * WordPress regenerated an image's files (replaced file, or sizes rebuilt). Check what we optimized
	 * against what is on disk now, and remove anything that no longer belongs to it.
	 *
	 * - Original replaced: the old copies and backups are removed (as WordPress removes a replaced file),
	 *   and the image goes back in the queue as a new original.
	 * - A size regenerated: its copies and backup are removed and it is no longer tracked.
	 * - Saved before fingerprints: its copies are removed, since they can't be verified.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string 'replaced' | 'failed' | 'partial' | 'legacy' | 'none' | 'busy'
	 */
	public static function check_replaced( $attachment_id ) {
		return self::with_image( (int) $attachment_id, 'busy', array( __CLASS__, 'check_replaced_locked' ) );
	}

	/**
	 * The work behind check_replaced(). Runs under the per-image lock.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	private static function check_replaced_locked( $attachment_id ) {
		$row = KIMO_Store::get( $attachment_id );
		if ( ! $row || empty( $row['files'] ) ) {
			return 'none';
		}
		$base     = self::basedir();
		$main_rel = ltrim( (string) substr( wp_normalize_path( (string) get_attached_file( $attachment_id ) ), strlen( wp_normalize_path( $base ) ) ), '/' );
		$records  = (array) json_decode( $row['files'], true );

		$keep         = array();
		$main_seen    = false;
		$main_changed = false;
		$dropped      = 0;
		$legacy       = 0;
		$cleanup_fail = false;
		foreach ( $records as $rec ) {
			if ( ! self::heartbeat() ) {
				return 'busy'; // Lost the lock: nothing more is changed; the check runs again later.
			}
			$is_main = ( $rec['f'] === $main_rel );
			$main_seen = $main_seen || $is_main;
			$path    = self::basedir() . $rec['f'];
			if ( empty( $rec['o'] ) ) {
				++$legacy;
				if ( ! self::remove_copies( $path, $rec ) ) {
					$cleanup_fail = true;
				}
				$keep[] = $rec;
				continue;
			}
			$now = is_file( $path ) ? (string) hash_file( 'sha256', $path ) : '';
			if ( hash_equals( (string) $rec['o'], $now ) ) {
				$keep[] = $rec;
				continue;
			}
			if ( $is_main ) {
				$main_changed = true;
				continue;
			}
			// A size WordPress regenerated: forget it, once its copies and backup are verified gone.
			$gone = self::remove_copies( $path, $rec );
			if ( $gone && ! empty( $rec['k'] ) ) {
				$gone = self::remove_verified( self::backup_path( $rec['f'] ) );
			}
			if ( $gone ) {
				++$dropped;
			} else {
				$cleanup_fail = true;
				$keep[]       = $rec; // Kept with its references, so the next try can remove them.
			}
		}

		if ( ! $main_seen ) {
			$main_changed = true;
		}
		if ( $main_changed ) {
			if ( ! self::heartbeat() ) {
				return 'busy';
			}
			return self::reset_replaced( $attachment_id, $records );
		}
		if ( ! $dropped && ! $legacy && ! $cleanup_fail ) {
			return 'none';
		}
		$t     = self::totals( $keep );
		$notes = array();
		if ( $cleanup_fail ) {
			$notes[] = 'size-cleanup-failed';
		}
		if ( $dropped ) {
			$notes[] = 'sizes-regenerated';
		}
		if ( $legacy ) {
			$notes[] = 'legacy-unverified';
		}
		KIMO_Store::update_row(
			$attachment_id,
			array(
				'bytes_before' => $t['before'],
				'bytes_after'  => $t['after'],
				'webp_bytes'   => $t['webp'],
				'avif_bytes'   => $t['avif'],
				'backup_bytes' => $t['backup'],
				'files'        => wp_json_encode( $keep ),
				'note'         => implode( ',', $notes ),
			)
		);
		if ( $cleanup_fail ) {
			return 'failed';
		}
		return $dropped ? 'partial' : 'legacy';
	}

	/**
	 * Check an image again in a minute (its lock was busy when WordPress changed it).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $attempt       Try number.
	 */
	public static function schedule_recheck( $attachment_id, $attempt = 1 ) {
		$args = array( (int) $attachment_id, (int) $attempt );
		if ( ! wp_next_scheduled( self::RECHECK_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 60, self::RECHECK_HOOK, $args );
		}
	}

	/**
	 * WP-Cron: the delayed replacement check.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $attempt       Try number.
	 */
	public static function cron_recheck( $attachment_id, $attempt = 1 ) {
		$result = self::check_replaced( (int) $attachment_id );
		if ( 'busy' === $result ) {
			if ( $attempt < 10 ) {
				self::schedule_recheck( $attachment_id, $attempt + 1 );
			} else {
				self::owe_recheck( $attachment_id );
			}
			return;
		}
		self::after_check( (int) $attachment_id, $result );
	}

	/**
	 * Remember an image whose replacement check could not run yet; the daily job tries again.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function owe_recheck( $attachment_id ) {
		$list = (array) get_option( self::RECHECK_OPT, array() );
		if ( ! in_array( (int) $attachment_id, $list, true ) ) {
			$list[] = (int) $attachment_id;
			update_option( self::RECHECK_OPT, $list, false );
		}
	}

	/**
	 * What to do after a replacement check.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $result        check_replaced() result.
	 */
	public static function after_check( $attachment_id, $result ) {
		if ( 'replaced' === $result ) {
			$settings = KIMO_Plugin::settings();
			if ( ! empty( $settings['optimize_uploads'] ) && ! self::on_standby() ) {
				self::queue( $attachment_id );
			}
		} elseif ( 'failed' === $result || 'busy' === $result ) {
			self::owe_recheck( $attachment_id );
		}
	}

	/**
	 * Daily: go through the never-serve list. Files that are gone come off; listed copies and unrecorded
	 * backups are deleted; a backup an image records again (adopted) stays and comes off the list.
	 */
	public static function sweep_stale() {
		$base    = wp_normalize_path( self::basedir() );
		$backups = wp_normalize_path( self::backup_dir_raw() );
		$legacy  = wp_normalize_path( self::legacy_backup_dir() );
		// A day's grace: a run that listed a file may still be finishing, and its image's owner may adopt it.
		foreach ( KIMO_Store::stale_rows( time() - DAY_IN_SECONDS, 200 ) as $row ) {
			$path = wp_normalize_path( (string) $row['path'] );
			if ( 0 !== strpos( $path, $base ) || false !== strpos( $path, '..' ) ) {
				KIMO_Store::stale_remove( $path ); // Not ours to touch.
				continue;
			}
			if ( ! file_exists( $path ) ) {
				KIMO_Store::stale_remove( $path );
				continue;
			}
			// Which image does it belong to? A backup is named after the original; a copy adds .webp/.avif.
			if ( 0 === strpos( $path, $backups ) ) {
				$rel  = substr( $path, strlen( $backups ) );
				$kind = 'k';
			} elseif ( 0 === strpos( $path, $legacy ) ) {
				$rel  = substr( $path, strlen( $legacy ) );
				$kind = 'k';
			} else {
				$rel  = preg_replace( '/\.(webp|avif)$/', '', substr( $path, strlen( $base ) ) );
				$kind = '.webp' === substr( $path, -5 ) ? 'w' : 'v';
			}
			$id = KIMO_Store::image_for_file( $rel );
			if ( null === $id ) {
				continue; // The lookup failed: nothing is known, so nothing is deleted. Tried again tomorrow.
			}
			if ( $id > 0 ) {
				self::with_image( $id, null, array( __CLASS__, 'sweep_one' ), $path, $rel, $kind );
			} elseif ( self::remove_verified( $path ) ) {
				KIMO_Store::stale_remove( $path ); // The lookup worked and no image records it.
			}
		}
	}

	/**
	 * Sweep one listed file of an image. Runs under the image lock.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $path Listed file.
	 * @param string $rel  Original file, relative to uploads.
	 * @param string $kind k (backup), w (WebP copy) or v (AVIF copy).
	 */
	private static function sweep_one( $id, $path, $rel, $kind ) {
		$row = KIMO_Store::get( $id );
		foreach ( (array) json_decode( (string) ( $row['files'] ?? '' ), true ) as $rec ) {
			if ( $rec['f'] === $rel && ! empty( $rec[ $kind ] ) && 'k' === $kind ) {
				KIMO_Store::stale_remove( $path ); // A recorded backup: keep the file, it is tracked.
				return;
			}
		}
		// A copy listed as never-serve, or a backup nothing records: remove it.
		if ( ! self::heartbeat() || ! self::remove_verified( $path ) ) {
			return;
		}
		KIMO_Store::stale_remove( $path );
		if ( 'k' === $kind || ! $row || empty( $row['files'] ) ) {
			return;
		}
		// A copy the image record still counts: set it to 0 and recount the totals.
		$records = (array) json_decode( (string) $row['files'], true );
		$changed = false;
		foreach ( $records as $i => $rec ) {
			if ( $rec['f'] === $rel && ! empty( $rec[ $kind ] ) ) {
				$records[ $i ][ $kind ] = 0;
				$changed                = true;
			}
		}
		if ( $changed && self::heartbeat() ) {
			$t = self::totals( $records );
			KIMO_Store::update_row(
				$id,
				array(
					'webp_bytes' => $t['webp'],
					'avif_bytes' => $t['avif'],
					'files'      => wp_json_encode( $records ),
				)
			);
		}
	}

	/**
	 * Daily: run the replacement checks still owed, and retry failed cleanups of replaced files.
	 */
	public static function daily_recheck() {
		if ( KIMO_Store::stale_ok() ) {
			foreach ( KIMO_Store::ids_with_note( 'list-unavailable', 200 ) as $id ) {
				$row = KIMO_Store::get( $id );
				if ( $row && 'skipped' === $row['status'] ) {
					KIMO_Store::update_row( $id, array( 'status' => 'pending', 'note' => '' ) );
				}
			}
		}
		KIMO_Delivery::try_resume(); // While serving is paused, the full check is started (or kept going).
		$ids  = array_map( 'intval', (array) get_option( self::RECHECK_OPT, array() ) );
		$ids  = array_unique( array_merge( $ids, KIMO_Store::ids_with_note( 'cleanup-failed', 100 ) ) );
		$left = array();
		foreach ( $ids as $id ) {
			$result = self::check_replaced( $id );
			if ( in_array( $result, array( 'busy', 'failed' ), true ) ) {
				$left[] = $id;
				continue;
			}
			self::after_check( $id, $result );
		}
		update_option( self::RECHECK_OPT, $left, false );
	}

	/**
	 * The original file was replaced: remove everything kept for the old one and queue the new one.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $records       File records of the optimized image.
	 * @return string 'replaced' or 'failed'.
	 */
	private static function reset_replaced( $attachment_id, array $records ) {
		$base = self::basedir();
		$ok   = true;
		foreach ( $records as $rec ) {
			$path = $base . $rec['f'];
			if ( ! self::inside_uploads( $path ) ) {
				continue;
			}
			if ( ! self::remove_copies( $path, $rec ) ) {
				$ok = false;
			}
			if ( ! empty( $rec['k'] ) && ! self::remove_verified( self::backup_path( $rec['f'] ) ) ) {
				$ok = false;
			}
		}
		if ( ! $ok ) {
			// Something could not be removed: keep the references so a later update can retry.
			KIMO_Store::update_row( $attachment_id, array( 'status' => 'failed', 'note' => 'replaced-cleanup-failed' ) );
			return 'failed';
		}
		KIMO_Store::update_row(
			$attachment_id,
			array(
				'status'       => 'pending',
				'bytes_before' => 0,
				'bytes_after'  => 0,
				'webp_bytes'   => 0,
				'avif_bytes'   => 0,
				'backup_bytes' => 0,
				'files'        => '',
				'engine'       => '',
				'note'         => 'replaced-since-optimized',
				'optimized_at' => 0,
			)
		);
		return 'replaced';
	}

	/**
	 * The image was deleted from the media library: remove our copies and backups too.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool True when everything we made is verified gone. False when busy or something is left.
	 */
	public static function delete_files_for( $attachment_id ) {
		return self::with_image( (int) $attachment_id, false, array( __CLASS__, 'delete_files_locked' ) );
	}

	/**
	 * Work behind delete_files_for(). Runs under the per-image lock.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private static function delete_files_locked( $attachment_id ) {
		$row = KIMO_Store::get( $attachment_id );
		if ( ! $row || empty( $row['files'] ) ) {
			return true;
		}
		$base = self::basedir();
		$all  = true;
		foreach ( (array) json_decode( $row['files'], true ) as $rec ) {
			$path = $base . $rec['f'];
			if ( ! self::inside_uploads( $path ) ) {
				continue;
			}
			if ( ! self::remove_copies( $path, $rec ) ) {
				$all = false;
			}
			if ( ! empty( $rec['k'] ) && ! self::remove_verified( self::backup_path( $rec['f'] ) ) ) {
				$all = false;
			}
		}
		return $all;
	}

	/**
	 * Remember an attachment whose files could not be removed yet, so the daily job retries it.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function defer_cleanup( $attachment_id ) {
		$list = (array) get_option( self::CLEANUP_OPT, array() );
		if ( ! in_array( (int) $attachment_id, $list, true ) ) {
			$list[] = (int) $attachment_id;
			update_option( self::CLEANUP_OPT, $list, false );
		}
	}

	/**
	 * Daily: retry the cleanups that were deferred. An image's row is removed only once its files are gone.
	 */
	public static function retry_cleanups() {
		$list = (array) get_option( self::CLEANUP_OPT, array() );
		if ( ! $list ) {
			return;
		}
		$left = array();
		foreach ( $list as $id ) {
			if ( self::delete_files_for( (int) $id ) ) {
				KIMO_Store::remove_image( (int) $id );
			} else {
				$left[] = (int) $id;
			}
		}
		update_option( self::CLEANUP_OPT, $left, false );
	}

	/**
	 * After updating to 0.4.5: delivery only serves copies newer than their originals. Copies this plugin
	 * made before 0.4.5 can be older than the re-saved original, so they are refreshed here, in batches.
	 * A copy is refreshed only when its original's fingerprint matches the record. Records from before
	 * fingerprints are not refreshed: their originals serve as JPEG/PNG until the owner re-verifies them.
	 */
	public static function freshen_start() {
		update_option( self::FRESHEN_OPT, array( 'cursor' => PHP_INT_MAX, 'touched' => 0 ), false );
		if ( ! wp_next_scheduled( self::FRESHEN_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::FRESHEN_HOOK );
		}
	}

	/**
	 * WP-Cron: one batch of the refresh.
	 */
	public static function freshen_step() {
		self::walk_done( self::FRESHEN_OPT, self::FRESHEN_HOOK, 'freshen_one' );
	}

	/**
	 * Owner action "Re-verify older images": the owner confirms that images optimized before fingerprints
	 * (0.4.2 and earlier) were not replaced since. Their current files are fingerprinted and their copies
	 * marked current, so delivery serves them again. Restore still treats them as unverified: the
	 * fingerprint of the true original is unknown.
	 */
	public static function reverify_start() {
		update_option( self::REVERIFY_OPT, array( 'cursor' => PHP_INT_MAX, 'touched' => 0, 'started' => time() ), false );
		if ( ! wp_next_scheduled( self::REVERIFY_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::REVERIFY_HOOK );
		}
	}

	/**
	 * WP-Cron: one batch of the re-verify.
	 */
	public static function reverify_step() {
		self::walk_done( self::REVERIFY_OPT, self::REVERIFY_HOOK, 'reverify_one' );
	}

	/**
	 * Optimized images that have no fingerprints (optimized by 0.4.2 or earlier).
	 *
	 * @return int
	 */
	public static function legacy_count() {
		global $wpdb;
		$table = esc_sql( KIMO_Store::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE status = 'done' AND files <> '' AND files NOT LIKE %s", '%' . $wpdb->esc_like( '"o":"' ) . '%' ) );
	}

	/**
	 * Walk the optimized images from the highest ID down, a batch per cron run, each under its image lock.
	 *
	 * @param string $opt    State option.
	 * @param string $hook   Cron hook of the next batch.
	 * @param string $method Per-image method; returns the number of copies marked current.
	 */
	private static function walk_done( $opt, $hook, $method ) {
		global $wpdb;
		$state = get_option( $opt );
		if ( ! is_array( $state ) ) {
			return;
		}
		$table    = esc_sql( KIMO_Store::table() );
		$deadline = microtime( true ) + 10;
		$cursor   = (int) $state['cursor'];
		$stopped  = false;
		while ( ! $stopped && microtime( true ) < $deadline ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE status = 'done' AND attachment_id < %d ORDER BY attachment_id DESC LIMIT 20", $cursor ) );
			if ( ! $ids ) {
				delete_option( $opt );
				return;
			}
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline ) {
					$stopped = true; // Out of time: the next run starts here.
					break;
				}
				$id = (int) $id;
				$n  = self::with_image( $id, -1, array( __CLASS__, $method ) );
				if ( -1 === $n ) {
					$stopped = true; // Busy: the cursor stays, so the next run tries this image again.
					break;
				}
				$state['touched'] += (int) $n;
				$cursor            = $id;
			}
		}
		$state['cursor'] = $cursor;
		update_option( $opt, $state, false );
		wp_schedule_single_event( time() + 30, $hook );
	}

	/**
	 * Refresh one image's copies when its files match their fingerprints. Runs under the image lock.
	 *
	 * @param int $id Attachment ID.
	 * @return int Copies marked current.
	 */
	private static function freshen_one( $id ) {
		$row  = KIMO_Store::get( $id );
		$base = self::basedir();
		$n    = 0;
		foreach ( (array) json_decode( (string) ( $row['files'] ?? '' ), true ) as $rec ) {
			$path = $base . $rec['f'];
			if ( ! self::inside_uploads( $path ) || ! is_file( $path ) ) {
				continue;
			}
			// Only a matching fingerprint proves the copy was made for this file. Records from before
			// fingerprints are left alone until the owner re-verifies them.
			if ( empty( $rec['o'] ) || ! hash_equals( (string) $rec['o'], (string) hash_file( 'sha256', $path ) ) ) {
				continue;
			}
			if ( ! self::heartbeat() ) {
				return $n;
			}
			$n += self::mark_copies_fresh( $path, $rec );
		}
		return $n;
	}

	/**
	 * Fingerprint one older image's current files, as confirmed by the owner. Runs under the image lock.
	 *
	 * @param int $id Attachment ID.
	 * @return int Copies marked current.
	 */
	private static function reverify_one( $id ) {
		$row = KIMO_Store::get( $id );
		if ( ! $row || empty( $row['files'] ) ) {
			return 0;
		}
		$records = (array) json_decode( (string) $row['files'], true );
		$base    = self::basedir();
		$n       = 0;
		$done    = array(); // Indexes fingerprinted in this pass.
		// 1. Fingerprints. Nothing on disk changes in this phase.
		foreach ( $records as $i => $rec ) {
			if ( ! empty( $rec['o'] ) ) {
				continue;
			}
			if ( ! self::heartbeat() ) {
				return 0; // Lost the image lock: stop, save nothing.
			}
			$path = $base . $rec['f'];
			if ( ! self::inside_uploads( $path ) || ! is_file( $path ) ) {
				continue;
			}
			$records[ $i ]['o']  = (string) hash_file( 'sha256', $path );
			$records[ $i ]['ov'] = time(); // Fingerprint taken on the owner's word, not at optimizing time.
			$done[]              = $i;
		}
		// 2. Save them, only while still the owner (hashing a large file can take a while).
		if ( ! $done || ! self::heartbeat() ) {
			return 0;
		}
		KIMO_Store::update_row( $id, array( 'files' => wp_json_encode( $records ) ) );
		// 3. Mark the copies current, checking ownership before each file.
		foreach ( $done as $i ) {
			if ( ! self::heartbeat() ) {
				return $n;
			}
			$n += self::mark_copies_fresh( $base . $records[ $i ]['f'], $records[ $i ], true );
		}
		return $n;
	}

	/**
	 * Full check of the uploads folder. It runs while serving is paused (a copy could not be protected).
	 * It walks every folder under uploads (the plugin's own folder excepted), in small timed batches, and
	 * looks at every .webp/.avif next to a JPEG/PNG, whether or not the image is in the Media Library.
	 * A copy stays servable only when its image record lists it and the original's fingerprint matches.
	 * Copies of images optimized before fingerprints are dated as old (re-verifying brings them back).
	 * Any other copy is blocked: listed as never-serve; failing that, dated as old; failing that, deleted.
	 * Serving resumes only when the whole folder was checked, nothing is left unprotected, and no new
	 * pause happened while the check ran.
	 */
	public static function reconcile_start() {
		if ( is_array( get_option( self::RECONCILE_OPT ) ) || ! KIMO_Delivery::on_hold() ) {
			return; // Already running, or nothing to resume.
		}
		update_option(
			self::RECONCILE_OPT,
			array(
				'token'     => (string) get_option( 'kimo_delivery_hold' ), // The pause this check may clear.
				'dirs'      => array( '' ),
				'dir'       => null,
				'pos'       => 0,
				'checked'   => 0,
				'protected' => 0,
				'left'      => 0,
				'started'   => time(),
			),
			false
		);
		if ( ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::RECONCILE_HOOK );
		}
	}

	/**
	 * Is the full check running?
	 *
	 * @return array|null State, or null.
	 */
	public static function reconcile_state() {
		$s = get_option( self::RECONCILE_OPT );
		return is_array( $s ) ? $s : null;
	}

	/**
	 * WP-Cron: one batch of the full check.
	 */
	public static function reconcile_step() {
		$state = self::reconcile_state();
		if ( ! $state ) {
			return;
		}
		$base     = trailingslashit( wp_normalize_path( self::basedir() ) );
		$deadline = microtime( true ) + 10;
		$stop     = false;
		while ( ! $stop && microtime( true ) < $deadline ) {
			if ( null === $state['dir'] ) {
				if ( ! $state['dirs'] ) {
					self::reconcile_finish( $state );
					return;
				}
				$state['dir'] = array_pop( $state['dirs'] );
				$state['pos'] = 0;
			}
			$dir     = $base . ( '' === $state['dir'] ? '' : trailingslashit( $state['dir'] ) );
			$entries = is_dir( $dir ) ? scandir( $dir ) : array();
			if ( false === $entries ) {
				$state['left'] += 1; // A folder that can't be read can't be checked.
				$entries        = array();
			}
			$count = count( $entries );
			while ( $state['pos'] < $count ) {
				if ( microtime( true ) >= $deadline ) {
					$stop = true;
					break;
				}
				$name = $entries[ $state['pos'] ];
				$rel  = ( '' === $state['dir'] ? '' : trailingslashit( $state['dir'] ) ) . $name;
				if ( '.' === $name || '..' === $name ) {
					++$state['pos'];
					continue;
				}
				if ( is_dir( $base . $rel ) && ! is_link( $base . $rel ) ) {
					if ( 'kapatagan-image-optimizer' !== $rel ) {
						$state['dirs'][] = $rel; // The plugin's own folder (backups, work files) is never served.
					}
					++$state['pos'];
					continue;
				}
				if ( preg_match( '/\.(jpe?g|png)\.(webp|avif)$/i', $name ) ) {
					$result = self::reconcile_copy( $base . $rel );
					if ( 'retry' === $result ) {
						$stop = true; // Busy image or database problem: this file is checked again next time.
						break;
					}
					++$state['checked'];
					if ( 'blocked' === $result ) {
						++$state['protected'];
					} elseif ( 'left' === $result ) {
						++$state['left'];
					}
				}
				++$state['pos'];
			}
			if ( ! $stop ) {
				$state['dir'] = null; // Folder done.
			}
		}
		update_option( self::RECONCILE_OPT, $state, false );
		wp_schedule_single_event( time() + 30, self::RECONCILE_HOOK );
	}

	/**
	 * Check one copy.
	 *
	 * @param string $copy Copy path.
	 * @return string 'ok' (may be served), 'blocked', 'left' (could not be blocked), 'retry'.
	 */
	private static function reconcile_copy( $copy ) {
		$orig = substr( $copy, 0, -5 ); // Both .webp and .avif are five characters.
		if ( ! is_file( $orig ) ) {
			return 'ok'; // No original next to it: delivery never serves a copy without its original.
		}
		$rel  = ltrim( substr( wp_normalize_path( $orig ), strlen( wp_normalize_path( self::basedir() ) ) ), '/' );
		$kind = '.webp' === strtolower( substr( $copy, -5 ) ) ? 'w' : 'v';
		$id   = KIMO_Store::image_for_file( $rel );
		if ( null === $id ) {
			return 'retry'; // The lookup failed: nothing is decided.
		}
		if ( 0 === $id ) {
			return self::block_copy( $copy, false ); // No image records it (FTP upload, deleted attachment, other plugin).
		}
		$r = self::with_image( $id, 'retry', array( __CLASS__, 'reconcile_copy_locked' ), $copy, $orig, $rel, $kind );
		return is_string( $r ) ? $r : 'retry';
	}

	/**
	 * Check one recorded copy. Runs under the image lock.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $copy Copy path.
	 * @param string $orig Original path.
	 * @param string $rel  Original, relative to uploads.
	 * @param string $kind w or v.
	 * @return string
	 */
	private static function reconcile_copy_locked( $id, $copy, $orig, $rel, $kind ) {
		$row = KIMO_Store::get( $id );
		foreach ( (array) json_decode( (string) ( $row['files'] ?? '' ), true ) as $rec ) {
			if ( $rec['f'] !== $rel || empty( $rec[ $kind ] ) ) {
				continue;
			}
			if ( empty( $rec['o'] ) ) {
				return self::block_copy( $copy, true ); // Older, unverified record: blocked until the owner re-verifies.
			}
			if ( hash_equals( (string) $rec['o'], (string) hash_file( 'sha256', $orig ) ) ) {
				return 'ok';
			}
			break;
		}
		if ( ! self::heartbeat() ) {
			return 'retry';
		}
		return self::block_copy( $copy, false );
	}

	/**
	 * Stop a copy from being served, as gently as possible.
	 *
	 * @param string $copy   Copy path.
	 * @param bool   $legacy Copy of an older, unverified record: dated as old first, so re-verifying can restore it.
	 * @return string 'blocked' or 'left'.
	 */
	private static function block_copy( $copy, $legacy ) {
		$date_old = function () use ( $copy ) {
			KIMO_Delivery::set_time( $copy, 1 ); // Checked below.
			clearstatcache( true, $copy );
			return 1 === (int) filemtime( $copy );
		};
		if ( $legacy ) {
			if ( $date_old() || KIMO_Store::stale_add( $copy, 'unverified' ) || self::remove_verified( $copy ) ) {
				return 'blocked';
			}
			return 'left';
		}
		if ( KIMO_Store::stale_add( $copy, 'reconcile' ) || $date_old() || self::remove_verified( $copy ) ) {
			return 'blocked';
		}
		return 'left';
	}

	/**
	 * End of the full check. Serving resumes only when nothing is left unprotected and the pause is the
	 * same one the check started for (a new pause during the check needs another check).
	 *
	 * @param array $state Check state.
	 */
	private static function reconcile_finish( $state ) {
		global $wpdb;
		delete_option( self::RECONCILE_OPT );
		$cleared = false;
		if ( 0 === (int) $state['left'] && KIMO_Store::stale_ok() && '' !== (string) $state['token'] ) {
			// Delete the pause only if it still holds the value seen at the start: one atomic step.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$cleared = 1 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = 'kimo_delivery_hold' AND option_value = %s", (string) $state['token'] ) );
			wp_cache_delete( 'kimo_delivery_hold', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		update_option(
			'kimo_reconcile_last',
			array(
				'finished'  => time(),
				'checked'   => (int) $state['checked'],
				'protected' => (int) $state['protected'],
				'left'      => (int) $state['left'],
				'resumed'   => $cleared,
			),
			false
		);
		if ( ! $cleared && 0 === (int) $state['left'] && KIMO_Delivery::on_hold() ) {
			self::reconcile_start(); // A newer pause happened during this check: check again now, not tomorrow.
		}
	}

	/**
	 * Mark the copies this plugin made for one file as current.
	 *
	 * @param string $path            Original path.
	 * @param array  $rec             File record.
	 * @param bool   $owner_confirmed Called from the owner's re-verify.
	 * @return int Copies marked.
	 */
	private static function mark_copies_fresh( $path, $rec, $owner_confirmed = false ) {
		$n = 0;
		foreach ( array( 'webp' => 'w', 'avif' => 'v' ) as $format => $key ) {
			$copy = $path . '.' . $format;
			if ( empty( $rec[ $key ] ) || ! is_file( $copy ) ) {
				continue;
			}
			if ( KIMO_Delivery::is_stale_listed( $copy ) ) {
				// Only the owner's re-verify may lift a block, and only one the full check set for an older,
				// unverified record ('unverified'). The date is updated first, while still the owner.
				if ( ! $owner_confirmed || ! self::heartbeat() ) {
					continue;
				}
				KIMO_Delivery::mark_fresh( $copy, $path );
				clearstatcache( true, $copy );
				if ( filemtime( $copy ) > filemtime( $path ) && self::heartbeat() && KIMO_Store::stale_remove_if( $copy, 'unverified' ) ) {
					++$n;
				}
				continue;
			}
			if ( ! KIMO_Delivery::is_fresh( $path, $format ) ) {
				KIMO_Delivery::mark_fresh( $copy, $path );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Another image optimizer is active and we haven't been told to work anyway.
	 *
	 * @return bool
	 */
	public static function on_standby() {
		$settings = KIMO_Plugin::settings();
		return ! empty( KIMO_Plugin::other_optimizers() ) && empty( $settings['ignore_others'] );
	}
}
