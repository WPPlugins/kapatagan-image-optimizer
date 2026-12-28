<?php
/**
 * The plugin's own image table and running counters.
 *
 * Lesson from large libraries (~350k items): never count images by scanning
 * wp_posts / wp_postmeta on page load. We keep one narrow, indexed row per
 * image and running totals in an option, so screens only read cached numbers.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage layer.
 */
class KIMO_Store {

	const COUNTERS_OPTION = 'kimo_counters';

	/**
	 * Image types this plugin optimizes.
	 *
	 * @return string[]
	 */
	public static function source_mimes() {
		return array( 'image/jpeg', 'image/png' );
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kimo_images';
	}

	/**
	 * Create or update the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		// dbDelta needs two spaces after PRIMARY KEY and one field per line.
		$sql = "CREATE TABLE {$table} (
  attachment_id bigint(20) unsigned NOT NULL,
  mime varchar(50) NOT NULL DEFAULT '',
  width int(10) unsigned NOT NULL DEFAULT 0,
  height int(10) unsigned NOT NULL DEFAULT 0,
  orig_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'pending',
  webp_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  avif_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  engine varchar(20) NOT NULL DEFAULT '',
  note varchar(255) NOT NULL DEFAULT '',
  bytes_before bigint(20) unsigned NOT NULL DEFAULT 0,
  bytes_after bigint(20) unsigned NOT NULL DEFAULT 0,
  backup_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  files longtext NULL,
  optimized_at int(10) unsigned NOT NULL DEFAULT 0,
  updated_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (attachment_id),
  KEY status (status)
) {$charset};";

		dbDelta( $sql );

		// Never-serve list: one row per copy or backup path, so concurrent requests never overwrite each other.
		$stale = self::stale_table();
		dbDelta(
			"CREATE TABLE {$stale} (
  path_hash char(64) NOT NULL,
  path text NOT NULL,
  reason varchar(20) NOT NULL DEFAULT '',
  created int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (path_hash),
  KEY created (created)
) {$charset};"
		);
		// Both tables must really be there before anything is moved or the version recorded.
		if ( ! self::images_ok() || ! self::stale_ok() ) {
			return; // Old list and database version stay as they are; retried later (see maybe_upgrade()).
		}
		// 0.4.6 kept the list in an option. Move it over, and delete it only when every path is confirmed in the table.
		$old = get_option( 'kimo_stale' );
		if ( is_array( $old ) ) {
			foreach ( array_keys( $old ) as $path ) {
				if ( ! self::stale_add( (string) $path, 'undeletable' ) ) {
					return; // Keep the old list; until the move is complete, delivery checks both.
				}
			}
			delete_option( 'kimo_stale' );
		}
		delete_option( 'kimo_hold_paths' );    // 0.4.9-0.4.10 path list: replaced by the full check.
		delete_option( 'kimo_hold_overflow' );
		KIMO_Optimizer::move_backups_start(); // 1.0.1: backups move to a folder with an unguessable name.
		// 1.0.4: server rewrite rules were removed. Sites that used them switch to picture tags, and the
		// rules and pause file of earlier versions are removed (retried daily; the Overview warns if they stay).
		$settings = get_option( KIMO_Plugin::SETTINGS_OPTION );
		if ( is_array( $settings ) && isset( $settings['delivery'] ) && 'rewrite' === $settings['delivery'] ) {
			$settings['delivery'] = 'picture';
			update_option( KIMO_Plugin::SETTINGS_OPTION, $settings );
		}
		KIMO_Delivery::cleanup_rewrite();
		update_option( 'kimo_db_version', KIMO_DB_VERSION, false );
	}

	/**
	 * Can the images table be read?
	 *
	 * @return bool
	 */
	public static function images_ok() {
		global $wpdb;
		$table = esc_sql( self::table() );
		$prev  = $wpdb->suppress_errors( true );
		// Naming every column the plugin uses: a missing column makes the query fail.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$wpdb->get_var( "SELECT attachment_id, mime, width, height, orig_bytes, status, webp_bytes, avif_bytes, engine, note, bytes_before, bytes_after, backup_bytes, files, optimized_at, updated_at FROM `{$table}` LIMIT 1" );
		$ok = '' === (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		return $ok;
	}

	/**
	 * Can the never-serve table be read?
	 *
	 * @return bool
	 */
	public static function stale_ok() {
		global $wpdb;
		$table = esc_sql( self::stale_table() );
		$prev  = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$wpdb->get_var( "SELECT path_hash, path, reason, created FROM `{$table}` LIMIT 1" );
		$ok = '' === (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		return $ok;
	}

	/**
	 * Never-serve table name.
	 *
	 * @return string
	 */
	public static function stale_table() {
		global $wpdb;
		return $wpdb->prefix . 'kimo_stale';
	}

	/**
	 * Paths listed as never-serve in this request (loaded once), or null when the list is too long to load.
	 *
	 * @var array<string,bool>|null|false False until loaded.
	 */
	private static $stale_cache = false;

	/**
	 * When the list was last read (microtime), so long requests read it again.
	 *
	 * @var float
	 */
	private static $stale_read_at = 0.0;

	/**
	 * Paths confirmed as listed in this request. Never forgotten within the request.
	 *
	 * @var array<string,bool>
	 */
	private static $stale_pos = array();

	/**
	 * Add a path to the never-serve list. Atomic: a duplicate is ignored.
	 *
	 * @param string $path   Absolute path of a copy or backup.
	 * @param string $reason 'undeletable' (couldn't be removed) or 'orphan' (made by a run that lost its lock).
	 */
	public static function stale_add( $path, $reason ) {
		global $wpdb;
		$path  = wp_normalize_path( $path );
		$hash  = hash( 'sha256', $path );
		$table = esc_sql( self::stale_table() );
		self::$stale_pos[ $hash ] = true; // This request treats it as listed whatever happens below.
		$prev = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$table}` (path_hash, path, reason, created) VALUES (%s, %s, %s, %d)", $hash, $path, $reason, time() ) );
		// Confirm the row is there (a duplicate counts: it was already listed).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$there = '1' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM `{$table}` WHERE path_hash = %s", $hash ) );
		$wpdb->suppress_errors( $prev );
		return $there;
	}

	/**
	 * Take a path off the never-serve list.
	 *
	 * @param string $path Absolute path.
	 */
	public static function stale_remove( $path ) {
		global $wpdb;
		$hash = hash( 'sha256', wp_normalize_path( $path ) );
		$prev = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
		$done = false !== $wpdb->delete( self::stale_table(), array( 'path_hash' => $hash ), array( '%s' ) ) && '' === (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		if ( $done ) {
			unset( self::$stale_pos[ $hash ] );
			if ( is_array( self::$stale_cache ) ) {
				unset( self::$stale_cache[ $hash ] );
			}
		}
		return $done;
	}

	/**
	 * Take a path off the never-serve list only if it was listed for this reason (one atomic step).
	 *
	 * @param string $path   Absolute path.
	 * @param string $reason Reason it must have been listed for.
	 * @return bool True when the entry was removed.
	 */
	public static function stale_remove_if( $path, $reason ) {
		global $wpdb;
		$hash = hash( 'sha256', wp_normalize_path( $path ) );
		$prev = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
		$n    = $wpdb->delete( self::stale_table(), array( 'path_hash' => $hash, 'reason' => $reason ), array( '%s', '%s' ) );
		$done = 1 === (int) $n && '' === (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		if ( $done ) {
			unset( self::$stale_pos[ $hash ] );
			if ( is_array( self::$stale_cache ) ) {
				unset( self::$stale_cache[ $hash ] );
			}
		}
		return $done;
	}

	/**
	 * Is a path on the never-serve list? One query loads the whole list per request when it is short
	 * (the normal case: empty); a long list is checked path by path.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function stale_has( $path ) {
		global $wpdb;
		$norm = wp_normalize_path( $path );
		// Until the 0.4.6 list is fully moved into the table, it is checked too.
		$old = get_option( 'kimo_stale' );
		if ( is_array( $old ) && isset( $old[ $norm ] ) ) {
			return true;
		}
		$hash = hash( 'sha256', $norm );
		if ( isset( self::$stale_pos[ $hash ] ) ) {
			return true;
		}
		$table = esc_sql( self::stale_table() );
		$prev  = $wpdb->suppress_errors( true );
		if ( false !== self::$stale_cache && microtime( true ) - self::$stale_read_at > 5 ) {
			self::$stale_cache = false; // Older than 5 seconds: another request may have listed something since.
		}
		if ( false === self::$stale_cache ) {
			self::$stale_read_at = microtime( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			$rows = $wpdb->get_col( "SELECT path_hash FROM `{$table}` LIMIT 1001" );
			if ( '' !== (string) $wpdb->last_error ) {
				$wpdb->suppress_errors( $prev );
				return true; // The list can't be read (missing table, database error): never serve. Fail closed.
			}
			self::$stale_cache = count( (array) $rows ) > 1000 ? null : array_fill_keys( (array) $rows, true );
		}
		if ( is_array( self::$stale_cache ) ) {
			$wpdb->suppress_errors( $prev );
			if ( isset( self::$stale_cache[ $hash ] ) ) {
				self::$stale_pos[ $hash ] = true;
				return true;
			}
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$hit   = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM `{$table}` WHERE path_hash = %s", $hash ) );
		$error = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		if ( $hit ) {
			self::$stale_pos[ $hash ] = true;
		}
		return $error || (bool) $hit;
	}

	/**
	 * Forget this request's copy of the list (tests and long jobs that need a fresh read).
	 */
	public static function stale_reset_cache() {
		self::$stale_cache = false;
		self::$stale_pos   = array();
	}

	/**
	 * Oldest never-serve rows, for the daily sweep.
	 *
	 * @param int $older_than Only rows listed before this time.
	 * @param int $limit      How many.
	 * @return array[] { path, reason, created }
	 */
	public static function stale_rows( $older_than, $limit ) {
		global $wpdb;
		$table = esc_sql( self::stale_table() );
		$prev  = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT path, reason, created FROM `{$table}` WHERE created < %d ORDER BY created ASC LIMIT %d", $older_than, $limit ), ARRAY_A );
		$wpdb->suppress_errors( $prev );
		return $rows;
	}

	/**
	 * Image whose stored record names this relative file, if any.
	 *
	 * @param string $rel File path relative to uploads.
	 * @return int|null Attachment ID; 0 when the query worked and no image records the file; null when the query failed.
	 */
	public static function image_for_file( $rel ) {
		global $wpdb;
		$table  = esc_sql( self::table() );
		$needle = '"f":' . wp_json_encode( $rel );
		$prev   = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$id    = $wpdb->get_var( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE files LIKE %s LIMIT 1", '%' . $wpdb->esc_like( $needle ) . '%' ) );
		$error = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		if ( $error ) {
			return null;
		}
		return null === $id ? 0 : (int) $id;
	}

	/**
	 * Daily: check the tables and columns, whatever version is stored.
	 */
	public static function daily_schema_check() {
		// Independent of the stored version: if any table or column the plugin needs is missing, set it up again.
		if ( ! self::images_ok() || ! self::stale_ok() ) {
			delete_transient( 'kimo_upgrade_wait' );
			self::install();
		}
	}

	/**
	 * Run install() when the table version changed (plugin update).
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'kimo_db_version' ) !== KIMO_DB_VERSION && ! get_transient( 'kimo_upgrade_wait' ) ) {
			set_transient( 'kimo_upgrade_wait', 1, 10 * MINUTE_IN_SECONDS ); // A failing upgrade is retried, not run on every request.
			self::install();
		}
	}

	/**
	 * Default counter values.
	 *
	 * @return array
	 */
	private static function empty_counters() {
		return array(
			'total'       => 0,
			'pending'     => 0,
			'done'        => 0,
			'failed'      => 0,
			'skipped'     => 0,
			'missing'      => 0,
			'queued'       => 0,
			'orig_bytes'   => 0,
			'saved_bytes'  => 0,
			'copies_bytes' => 0,
			'backup_bytes' => 0,
			'done_before'  => 0,
			'files_added'  => 0,
			'served_bytes' => 0,
			'updated'     => 0,
		);
	}

	/**
	 * Current counters (cached totals; cheap to read).
	 *
	 * @return array
	 */
	public static function counters() {
		$saved = get_option( self::COUNTERS_OPTION, array() );
		return array_merge( self::empty_counters(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Save counters.
	 *
	 * @param array $counters Counters.
	 */
	private static function save_counters( $counters ) {
		foreach ( array( 'total', 'pending', 'done', 'failed', 'skipped', 'missing', 'queued', 'orig_bytes', 'saved_bytes', 'copies_bytes', 'backup_bytes', 'done_before', 'files_added', 'served_bytes' ) as $key ) {
			$counters[ $key ] = max( 0, (int) $counters[ $key ] );
		}
		$counters['updated'] = time();
		update_option( self::COUNTERS_OPTION, $counters, false );
	}

	/**
	 * Add new image rows. Rows that already exist are left alone.
	 *
	 * @param array $rows Each row: attachment_id, mime, width, height, orig_bytes, and
	 *                    optionally status ('pending' by default, or 'missing').
	 * @return int Number of rows actually added.
	 */
	public static function add_images( array $rows ) {
		global $wpdb;
		if ( empty( $rows ) ) {
			return 0;
		}

		$table     = esc_sql( self::table() );
		$values    = array();
		$now       = time();
		$by_status = array();
		$bytes     = 0;
		foreach ( $rows as $row ) {
			$status   = ( isset( $row['status'] ) && 'missing' === $row['status'] ) ? 'missing' : 'pending';
			$values[] = (int) $row['attachment_id'];
			$values[] = (string) $row['mime'];
			$values[] = (int) $row['width'];
			$values[] = (int) $row['height'];
			$values[] = (int) $row['orig_bytes'];
			$values[] = $status;
			$values[] = $now;
			$bytes   += (int) $row['orig_bytes'];
			$by_status[ $status ] = isset( $by_status[ $status ] ) ? $by_status[ $status ] + 1 : 1;
		}
		$placeholders = implode( ',', array_fill( 0, count( $rows ), '(%d,%s,%d,%d,%d,%s,%d)' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Own table; placeholders generated for each row just above.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$table}` (attachment_id, mime, width, height, orig_bytes, status, updated_at) VALUES {$placeholders}", $values ) );
		$added = (int) $wpdb->rows_affected;

		if ( $added === count( $rows ) ) {
			$counters                = self::counters();
			$counters['total']      += $added;
			$counters['orig_bytes'] += $bytes;
			foreach ( $by_status as $status => $n ) {
				$counters[ $status ] += $n;
			}
			self::save_counters( $counters );
		} elseif ( $added > 0 ) {
			// Some rows already existed (e.g. an upload raced the library check). Count exactly.
			self::recount();
		}
		return $added;
	}

	/**
	 * Library check found that some already-known images' files are missing, or back.
	 * Only images that haven't been optimized yet change (pending <-> missing).
	 *
	 * @param array $rows Each row: attachment_id, width, height, orig_bytes, status.
	 * @return int Rows changed.
	 */
	public static function refresh_file_status( array $rows ) {
		global $wpdb;
		$table   = esc_sql( self::table() );
		$changed = 0;
		$now     = time();
		foreach ( $rows as $row ) {
			$to   = ( 'missing' === $row['status'] ) ? 'missing' : 'pending';
			$from = ( 'missing' === $to ) ? 'pending' : 'missing';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, primary-key update.
			$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = %s, width = %d, height = %d, orig_bytes = %d, updated_at = %d WHERE attachment_id = %d AND status = %s", $to, (int) $row['width'], (int) $row['height'], (int) $row['orig_bytes'], $now, (int) $row['attachment_id'], $from ) );
			$changed += (int) $wpdb->rows_affected;
		}
		if ( $changed > 0 ) {
			self::recount();
		}
		return $changed;
	}

	/**
	 * Which of these images are already in our table, with their status.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array attachment_id => status.
	 */
	public static function known_statuses( array $ids ) {
		global $wpdb;
		if ( empty( $ids ) ) {
			return array();
		}
		$table = esc_sql( self::table() );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Own table; IN placeholders generated just above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, status FROM `{$table}` WHERE attachment_id IN ({$in})", $ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['attachment_id'] ] = $r['status'];
		}
		return $out;
	}

	/**
	 * Remove an image row (attachment deleted).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function remove_image( $attachment_id ) {
		global $wpdb;
		$table = esc_sql( self::table() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, orig_bytes, webp_bytes, avif_bytes, bytes_before, bytes_after, backup_bytes FROM `{$table}` WHERE attachment_id = %d", $attachment_id ), ARRAY_A );
		if ( ! $row ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
		$deleted = $wpdb->delete( self::table(), array( 'attachment_id' => (int) $attachment_id ), array( '%d' ) );
		if ( ! $deleted ) {
			return;
		}

		$c                         = self::contribution( $row );
		$counters                  = self::counters();
		$counters['total']        -= 1;
		if ( isset( $counters[ $row['status'] ] ) ) {
			$counters[ $row['status'] ] -= 1;
		}
		$counters['orig_bytes']   -= $c['orig'];
		$counters['saved_bytes']  -= $c['saved'];
		$counters['copies_bytes'] -= $c['copies'];
		$counters['backup_bytes'] -= $c['backup'];
		$counters['done_before']  -= $c['before'];
		$counters['files_added']  -= $c['files'];
		$counters['served_bytes'] -= $c['served'];
		self::save_counters( $counters );
	}

	/**
	 * Fill in size details once WordPress has generated the image's metadata.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $width         Width in pixels.
	 * @param int $height        Height in pixels.
	 * @param int $bytes         File size in bytes.
	 */
	public static function update_details( $attachment_id, $width, $height, $bytes ) {
		global $wpdb;
		$table = esc_sql( self::table() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT orig_bytes FROM `{$table}` WHERE attachment_id = %d", $attachment_id ) );
		if ( null === $old ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
		$wpdb->update(
			self::table(),
			array(
				'width'      => (int) $width,
				'height'     => (int) $height,
				'orig_bytes' => (int) $bytes,
				'updated_at' => time(),
			),
			array( 'attachment_id' => (int) $attachment_id ),
			array( '%d', '%d', '%d', '%d' ),
			array( '%d' )
		);

		$delta = (int) $bytes - (int) $old;
		if ( 0 !== $delta ) {
			$counters                = self::counters();
			$counters['orig_bytes'] += $delta;
			self::save_counters( $counters );
		}
	}

	/**
	 * One image row.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|null
	 */
	public static function get( $attachment_id ) {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, primary-key lookup.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE attachment_id = %d", $attachment_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Numbers one row contributes to the counters.
	 *
	 * @param array|null $row Row.
	 * @return array
	 */
	private static function contribution( $row ) {
		if ( ! $row ) {
			return array( 'status' => '', 'saved' => 0, 'copies' => 0, 'backup' => 0, 'orig' => 0, 'before' => 0, 'files' => 0, 'served' => 0 );
		}
		$before = (int) $row['bytes_before'];
		$after  = (int) $row['bytes_after'];
		return array(
			'status' => (string) $row['status'],
			'saved'  => $before > $after ? $before - $after : 0,
			'copies' => (int) $row['webp_bytes'] + (int) $row['avif_bytes'],
			'backup' => (int) $row['backup_bytes'],
			'orig'   => (int) $row['orig_bytes'],
			'before' => 'done' === $row['status'] ? $before : 0,
			'files'  => self::files_added_by( isset( $row['files'] ) ? $row['files'] : '' ),
			'served' => 'done' === $row['status'] ? self::served_by( isset( $row['files'] ) ? $row['files'] : '' ) : 0,
		);
	}

	/**
	 * What a modern browser downloads for an image's files: per file the smallest of
	 * AVIF, WebP and the (optimized) original.
	 *
	 * @param string $json The row's files column.
	 * @return int Bytes.
	 */
	public static function served_by( $json ) {
		$records = json_decode( (string) $json, true );
		if ( ! is_array( $records ) ) {
			return 0;
		}
		$sum = 0;
		foreach ( $records as $r ) {
			$best = (int) $r['a'];
			foreach ( array( 'w', 'v' ) as $k ) {
				if ( ! empty( $r[ $k ] ) && (int) $r[ $k ] < $best ) {
					$best = (int) $r[ $k ];
				}
			}
			$sum += $best;
		}
		return $sum;
	}

	/**
	 * How many new files an image's records added (WebP and AVIF copies, backups).
	 *
	 * @param string $json The row's files column.
	 * @return int
	 */
	public static function files_added_by( $json ) {
		$records = json_decode( (string) $json, true );
		if ( ! is_array( $records ) ) {
			return 0;
		}
		$n = 0;
		foreach ( $records as $r ) {
			$n += ( empty( $r['w'] ) ? 0 : 1 ) + ( empty( $r['v'] ) ? 0 : 1 ) + ( empty( $r['k'] ) ? 0 : 1 );
		}
		return $n;
	}

	/**
	 * Change one image's row and keep the counters right.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $fields        Columns to set (status, bytes_before, bytes_after, webp_bytes,
	 *                             avif_bytes, backup_bytes, files, engine, note, optimized_at, orig_bytes).
	 * @return bool
	 */
	public static function update_row( $attachment_id, array $fields ) {
		global $wpdb;
		$old = self::get( $attachment_id );
		if ( ! $old ) {
			return false;
		}
		$allowed = array(
			'status'       => '%s',
			'bytes_before' => '%d',
			'bytes_after'  => '%d',
			'webp_bytes'   => '%d',
			'avif_bytes'   => '%d',
			'backup_bytes' => '%d',
			'files'        => '%s',
			'engine'       => '%s',
			'note'         => '%s',
			'optimized_at' => '%d',
			'orig_bytes'   => '%d',
			'width'        => '%d',
			'height'       => '%d',
		);
		$data    = array();
		$formats = array();
		foreach ( $fields as $key => $value ) {
			if ( isset( $allowed[ $key ] ) ) {
				$data[ $key ] = ( '%d' === $allowed[ $key ] ) ? (int) $value : (string) $value;
				$formats[]    = $allowed[ $key ];
			}
		}
		if ( isset( $data['note'] ) ) {
			$data['note'] = substr( $data['note'], 0, 250 );
		}
		$data['updated_at'] = time();
		$formats[]          = '%d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
		$ok = false !== $wpdb->update( self::table(), $data, array( 'attachment_id' => (int) $attachment_id ), $formats, array( '%d' ) );
		if ( ! $ok ) {
			return false;
		}

		$a        = self::contribution( $old );
		$b        = self::contribution( array_merge( $old, $data ) );
		$counters = self::counters();
		if ( $a['status'] !== $b['status'] ) {
			if ( isset( $counters[ $a['status'] ] ) ) {
				$counters[ $a['status'] ] -= 1;
			}
			if ( isset( $counters[ $b['status'] ] ) ) {
				$counters[ $b['status'] ] += 1;
			}
		}
		$counters['saved_bytes']  += $b['saved'] - $a['saved'];
		$counters['copies_bytes'] += $b['copies'] - $a['copies'];
		$counters['backup_bytes'] += $b['backup'] - $a['backup'];
		$counters['orig_bytes']   += $b['orig'] - $a['orig'];
		$counters['done_before']  += $b['before'] - $a['before'];
		$counters['files_added']  += $b['files'] - $a['files'];
		$counters['served_bytes'] += $b['served'] - $a['served'];
		self::save_counters( $counters );
		return true;
	}

	/**
	 * Images whose note contains a text (newest first).
	 *
	 * @param string $fragment Part of a note code.
	 * @param int    $limit    How many.
	 * @return int[]
	 */
	public static function ids_with_note( $fragment, $limit ) {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE note LIKE %s ORDER BY attachment_id DESC LIMIT %d", '%' . $wpdb->esc_like( $fragment ) . '%', $limit ) ) );
	}

	/**
	 * Next library images to optimize in bulk (newest first).
	 *
	 * @param int $limit How many.
	 * @return int[]
	 */
	public static function pending_ids( $limit ) {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, indexed status (+ primary key order).
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE status = 'pending' ORDER BY attachment_id DESC LIMIT %d", $limit ) ) );
	}

	/**
	 * Images skipped for lack of disk space go back in line (when space is available again).
	 *
	 * @return int Rows changed.
	 */
	public static function requeue_low_space() {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$n = (int) $wpdb->query( "UPDATE `{$table}` SET status = 'pending', note = '' WHERE status = 'skipped' AND note = 'low-space'" );
		if ( $n > 0 ) {
			self::recount();
		}
		return $n;
	}

	/**
	 * Next images waiting in the upload queue (newest first).
	 *
	 * @param int $limit How many.
	 * @return int[]
	 */
	public static function queued_ids( $limit ) {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, indexed status.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM `{$table}` WHERE status = 'queued' ORDER BY attachment_id DESC LIMIT %d", $limit ) ) );
	}

	/**
	 * Count everything again from our own table (cheap: narrow table, indexed status).
	 *
	 * @return array New counters.
	 */
	public static function recount() {
		global $wpdb;
		$table = esc_sql( self::table() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table, no user input.
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n, SUM(orig_bytes) AS bytes, SUM(CASE WHEN bytes_before > bytes_after THEN bytes_before - bytes_after ELSE 0 END) AS saved, SUM(webp_bytes + avif_bytes) AS copies, SUM(backup_bytes) AS backups, SUM(CASE WHEN status = 'done' THEN bytes_before ELSE 0 END) AS done_before FROM `{$table}` GROUP BY status", ARRAY_A );

		$counters = self::empty_counters();
		foreach ( (array) $rows as $row ) {
			$n                  = (int) $row['n'];
			$counters['total'] += $n;
			if ( isset( $counters[ $row['status'] ] ) ) {
				$counters[ $row['status'] ] = $n;
			}
			$counters['orig_bytes']   += (int) $row['bytes'];
			$counters['saved_bytes']  += (int) $row['saved'];
			$counters['copies_bytes'] += (int) $row['copies'];
			$counters['backup_bytes'] += (int) $row['backups'];
			$counters['done_before']  += (int) $row['done_before'];
		}
		// New files: read the records in slices (only optimized images have them).
		$last = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
			$slice = $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, status, files FROM `{$table}` WHERE attachment_id > %d AND files IS NOT NULL AND files <> '' ORDER BY attachment_id ASC LIMIT 2000", $last ), ARRAY_A );
			foreach ( (array) $slice as $row ) {
				$last                     = (int) $row['attachment_id'];
				$counters['files_added'] += self::files_added_by( $row['files'] );
				if ( 'done' === $row['status'] ) {
					$counters['served_bytes'] += self::served_by( $row['files'] );
				}
			}
		} while ( count( (array) $slice ) === 2000 );
		self::save_counters( $counters );
		return self::counters();
	}

	/**
	 * Delete the table (uninstall with "delete everything").
	 */
	public static function drop() {
		global $wpdb;
		$table = esc_sql( self::table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removing our own table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		$stale = esc_sql( self::stale_table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removing our own table.
		$wpdb->query( "DROP TABLE IF EXISTS `{$stale}`" );
	}
}
