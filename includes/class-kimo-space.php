<?php
/**
 * Disk space watch.
 *
 * Checks free space before the plugin writes anything, and remembers when space
 * ran low so the plugin's screens (and one email) can tell the owner.
 *
 * Three limits can apply:
 * - The disk itself (what PHP reports). On shared hosting this is usually the
 *   whole server's disk (e.g. 2.1 TB), not what the account may use.
 * - The hosting account's quota (space and number of files), read from cPanel
 *   or the `quota` command when the host allows it.
 * - The owner's own limits in Settings (space and number of files the plugin may add).
 *
 * A write refused because the disk or quota is full is caught too, and pauses work.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Disk space helper.
 */
class KIMO_Space {

	const ALERT_OPTION = 'kimo_space_alert';
	const QUOTA_OPTION = 'kimo_quota';
	const QUOTA_TTL    = 900; // Re-read the hosting quota every 15 minutes at most.

	/**
	 * Uploads folder.
	 *
	 * @return string
	 */
	private static function uploads_dir() {
		$up = wp_upload_dir( null, false );
		return (string) $up['basedir'];
	}

	/* ------------------------------------------------------------------ *
	 * Disk
	 * ------------------------------------------------------------------ */

	/**
	 * Free bytes on the disk itself, or null if the host hides it.
	 *
	 * @return int|null
	 */
	public static function disk_free() {
		if ( ! KIMO_Environment::fn_enabled( 'disk_free_space' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts block this; handled below.
		$free = @disk_free_space( self::uploads_dir() );
		return ( false === $free || $free < 0 ) ? null : (int) $free;
	}

	/**
	 * Total bytes on the disk itself, or null.
	 *
	 * @return int|null
	 */
	public static function disk_total() {
		if ( ! KIMO_Environment::fn_enabled( 'disk_total_space' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts block this; handled below.
		$total = @disk_total_space( self::uploads_dir() );
		return ( false === $total || $total <= 0 ) ? null : (int) $total;
	}

	/* ------------------------------------------------------------------ *
	 * Hosting quota
	 * ------------------------------------------------------------------ */

	/**
	 * Net bytes and files the plugin has added (copies + backups − space saved).
	 *
	 * @return array { bytes, files }
	 */
	private static function plugin_net() {
		$c = KIMO_Store::counters();
		return array(
			'bytes' => (int) $c['copies_bytes'] + (int) $c['backup_bytes'] - (int) $c['saved_bytes'],
			'files' => (int) $c['files_added'],
		);
	}

	/**
	 * The hosting account's quota, as last read, or null when there is none we can see.
	 *
	 * @param bool $refresh Read it again now.
	 * @return array|null { limit, used, files_limit, files_used, source, at, net_bytes, net_files }
	 */
	public static function quota( $refresh = false ) {
		$saved = get_option( self::QUOTA_OPTION );
		if ( ! $refresh && is_array( $saved ) && time() - (int) $saved['at'] < self::QUOTA_TTL ) {
			return $saved['limit'] > 0 || $saved['files_limit'] > 0 ? $saved : null;
		}
		$q = self::read_quota();
		if ( ! $q ) {
			$q = array(
				'limit'       => 0,
				'used'        => 0,
				'files_limit' => 0,
				'files_used'  => 0,
				'source'      => '',
			);
		}
		$net             = self::plugin_net();
		$q['at']         = time();
		$q['net_bytes']  = $net['bytes'];
		$q['net_files']  = $net['files'];
		update_option( self::QUOTA_OPTION, $q, false );
		return $q['limit'] > 0 || $q['files_limit'] > 0 ? $q : null;
	}

	/**
	 * The account's quota, when supplied through the kimo_quota filter.
	 *
	 * @return array|null { limit, used, files_limit, files_used, source } in bytes and files.
	 */
	private static function read_quota() {
		/**
		 * Supply the hosting quota yourself (e.g. from a host's own API), as an array with
		 * limit, used (bytes), files_limit, files_used. Null: no quota known; free disk space
		 * and the Space limit setting still apply.
		 *
		 * @param array|null $quota Quota.
		 */
		$pre = apply_filters( 'kimo_quota', null );
		if ( is_array( $pre ) ) {
			return array(
				'limit'       => isset( $pre['limit'] ) ? (int) $pre['limit'] : 0,
				'used'        => isset( $pre['used'] ) ? (int) $pre['used'] : 0,
				'files_limit' => isset( $pre['files_limit'] ) ? (int) $pre['files_limit'] : 0,
				'files_used'  => isset( $pre['files_used'] ) ? (int) $pre['files_used'] : 0,
				'source'      => 'filter',
			);
		}
		return null; // The plugin runs no programs to ask the host; the Space limit setting covers plan limits.
	}

	/**
	 * Free bytes in the hosting quota now (last reading, adjusted by what the plugin did since).
	 *
	 * @return int|null
	 */
	public static function quota_free() {
		$q = self::quota();
		if ( ! $q || $q['limit'] <= 0 ) {
			return null;
		}
		$net = self::plugin_net();
		return (int) ( $q['limit'] - $q['used'] - ( $net['bytes'] - (int) $q['net_bytes'] ) );
	}

	/**
	 * Files that can still be added under the hosting quota, or null.
	 *
	 * @return int|null
	 */
	public static function quota_files_free() {
		$q = self::quota();
		if ( ! $q || $q['files_limit'] <= 0 ) {
			return null;
		}
		$net = self::plugin_net();
		return (int) ( $q['files_limit'] - $q['files_used'] - ( $net['files'] - (int) $q['net_files'] ) );
	}

	/**
	 * Does this look like shared or cPanel hosting, where the disk figure isn't the account's?
	 *
	 * @return bool
	 */
	public static function looks_shared() {
		$env = KIMO_Environment::get();
		if ( in_array( 'cpanel', (array) $env['signals'], true ) || in_array( 'cloudlinux', (array) $env['signals'], true ) ) {
			return true;
		}
		return in_array( $env['hosting'], array( 'shared', 'busy-shared', 'overloaded' ), true );
	}

	/* ------------------------------------------------------------------ *
	 * What the rest of the plugin uses
	 * ------------------------------------------------------------------ */

	/**
	 * Free bytes the plugin can count on: the smaller of the disk and the hosting quota.
	 *
	 * @return int|null
	 */
	public static function free() {
		$disk  = self::disk_free();
		$quota = self::quota_free();
		if ( null === $quota ) {
			return $disk;
		}
		return null === $disk ? $quota : min( $disk, $quota );
	}

	/**
	 * Size of the space we measure against: the hosting quota if there is one, else the disk.
	 *
	 * @return int|null
	 */
	public static function total() {
		$q = self::quota();
		return ( $q && $q['limit'] > 0 ) ? (int) $q['limit'] : self::disk_total();
	}

	/**
	 * Space to always keep free.
	 * With a hosting quota: the larger of 256 MB or 5% of the quota.
	 * Otherwise: the larger of 2 GB or 5% of the disk.
	 *
	 * @return int Bytes.
	 */
	public static function margin() {
		$q = self::quota();
		if ( $q && $q['limit'] > 0 ) {
			$margin = max( 256 * 1048576, (int) ( $q['limit'] * 0.05 ) );
		} else {
			$total  = self::disk_total();
			$margin = 2 * 1073741824;
			if ( $total ) {
				$margin = max( $margin, (int) ( $total * 0.05 ) );
			}
		}
		/**
		 * Bytes of free space the plugin always leaves untouched.
		 *
		 * @param int $margin Bytes.
		 */
		return (int) apply_filters( 'kimo_space_margin', $margin );
	}

	/**
	 * Files to always leave available under a hosting file limit: the larger of 1,000 or 2%.
	 *
	 * @param int $limit File limit.
	 * @return int
	 */
	private static function files_margin( $limit ) {
		return max( 1000, (int) ( $limit * 0.02 ) );
	}

	/**
	 * Space the owner allows the plugin to use (copies + backups), in bytes; 0 = no limit.
	 *
	 * @return int
	 */
	public static function budget() {
		$gb = (float) KIMO_Plugin::settings()['space_budget_gb'];
		return $gb > 0 ? (int) ( $gb * 1073741824 ) : 0;
	}

	/**
	 * Number of new files the owner allows the plugin to add; 0 = no limit.
	 *
	 * @return int
	 */
	public static function files_budget() {
		return (int) KIMO_Plugin::settings()['files_budget'];
	}

	/**
	 * Space the plugin uses now (copies + backups), from its own counters.
	 *
	 * @return int
	 */
	public static function used() {
		$c = KIMO_Store::counters();
		return (int) $c['copies_bytes'] + (int) $c['backup_bytes'];
	}

	/**
	 * New files the plugin has added (copies + backups).
	 *
	 * @return int
	 */
	public static function files_used() {
		return (int) KIMO_Store::counters()['files_added'];
	}

	/**
	 * Is there room to write about this many bytes and files?
	 *
	 * @param int $bytes Bytes about to be written.
	 * @param int $files New files about to be made.
	 * @return bool
	 */
	public static function has_room( $bytes, $files = 0 ) {
		$bytes  = (int) $bytes;
		$files  = (int) $files;
		$budget = self::budget();
		if ( $budget > 0 && self::used() + $bytes > $budget ) {
			self::raise_alert( self::free(), 'budget' );
			return false;
		}
		$fbudget = self::files_budget();
		if ( $fbudget > 0 && self::files_used() + $files > $fbudget ) {
			self::raise_alert( self::free(), 'files' );
			return false;
		}
		$ffree = self::quota_files_free();
		if ( null !== $ffree && $ffree - $files < self::files_margin( (int) self::quota()['files_limit'] ) ) {
			self::raise_alert( self::free(), 'files' );
			return false;
		}
		$free = self::free();
		if ( null === $free || $free - $bytes >= self::margin() ) {
			self::clear_alert();
			return true; // Unknown free space: rely on catching failed writes.
		}
		self::raise_alert( $free, null !== self::quota_free() && self::quota_free() === $free ? 'quota' : 'low-space' );
		return false;
	}

	/**
	 * Did the last failed write fail because the disk or the quota is full?
	 * Also re-reads the quota so the next check sees the real numbers.
	 *
	 * @return bool
	 */
	public static function write_failed_for_space() {
		$saved   = get_option( self::QUOTA_OPTION );
		$refresh = ! is_array( $saved ) || time() - (int) $saved['at'] > 60; // At most once a minute.
		$err     = error_get_last();
		$msg = is_array( $err ) && isset( $err['message'] ) ? (string) $err['message'] : '';
		if ( preg_match( '/quota|no space left|disk full|errno=(28|122)\b/i', $msg ) ) {
			self::quota( $refresh );
			return true;
		}
		// No message (some image libraries fail silently): check the numbers again.
		self::quota( $refresh );
		$free = self::free();
		return null !== $free && $free < self::margin();
	}

	/**
	 * Note that a write was refused for lack of space.
	 */
	public static function raise_write_alert() {
		self::raise_alert( self::free(), 'refused' );
	}

	/* ------------------------------------------------------------------ *
	 * Alert + email
	 * ------------------------------------------------------------------ */

	/**
	 * Remember that space ran low (shown on the plugin's screens) and email the
	 * site admin once per event. No new email until space recovers and runs low again.
	 *
	 * @param int|null $free   Free bytes when it happened.
	 * @param string   $reason 'low-space', 'quota', 'refused', 'budget' or 'files'.
	 */
	public static function raise_alert( $free, $reason = 'low-space' ) {
		if ( get_option( self::ALERT_OPTION ) ) {
			return;
		}
		update_option(
			self::ALERT_OPTION,
			array(
				'time'   => time(),
				'free'   => null === $free ? null : (int) $free,
				'reason' => $reason,
			),
			false
		);
		if ( ! empty( KIMO_Plugin::settings()['space_email'] ) ) {
			self::send_email( $free, $reason );
		}
	}

	/**
	 * Plain words for why work paused.
	 *
	 * @param string   $reason Reason.
	 * @param int|null $free   Free bytes.
	 * @return string
	 */
	public static function reason_text( $reason, $free = null ) {
		switch ( $reason ) {
			case 'budget':
				/* translators: %s: size, e.g. 20 GB */
				return sprintf( __( 'Kapatagan Image Optimizer reached the space limit you set (%s) for its WebP/AVIF copies and backups, so it paused.', 'kapatagan-image-optimizer' ), size_format( self::budget() ) );
			case 'files':
				return __( 'Kapatagan Image Optimizer paused because it is close to the number of files your hosting plan (or your own limit in Settings) allows.', 'kapatagan-image-optimizer' );
			case 'refused':
				return __( 'Kapatagan Image Optimizer paused because your server refused to save a file: the disk or your hosting plan\'s space or file limit is full. The image it was working on was left unchanged.', 'kapatagan-image-optimizer' );
			case 'quota':
				return null === $free
					? __( 'Kapatagan Image Optimizer paused because your hosting plan\'s disk space is almost used up.', 'kapatagan-image-optimizer' )
					/* translators: %s: free space, e.g. 450 MB */
					: sprintf( __( 'Kapatagan Image Optimizer paused because your hosting plan\'s disk space is almost used up (%s left).', 'kapatagan-image-optimizer' ), size_format( max( 0, $free ), 1 ) );
			default:
				return null === $free
					? __( 'Kapatagan Image Optimizer paused because your server is running out of disk space.', 'kapatagan-image-optimizer' )
					/* translators: %s: free space, e.g. 1.8 GB */
					: sprintf( __( 'Kapatagan Image Optimizer paused because your server is running out of disk space (%s free).', 'kapatagan-image-optimizer' ), size_format( max( 0, $free ), 1 ) );
		}
	}

	/**
	 * The one email to the site admin.
	 *
	 * @param int|null $free   Free bytes.
	 * @param string   $reason Reason.
	 */
	private static function send_email( $free, $reason ) {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Image optimizing paused: disk space', 'kapatagan-image-optimizer' ), $site );
		$body    = self::reason_text( $reason, $free ) . "\n\n"
			. __( 'No image was changed without room to spare. To continue: free up space, raise your hosting plan\'s limit or the limit in Settings, delete old backups, or turn off backups in Settings. Then press Resume.', 'kapatagan-image-optimizer' ) . "\n\n"
			. admin_url( 'admin.php?page=' . KIMO_SLUG . '-bulk' ) . "\n\n"
			. __( 'You get this email once each time space runs low.', 'kapatagan-image-optimizer' );
		wp_mail( get_option( 'admin_email' ), $subject, $body );
	}

	/**
	 * Space recovered.
	 */
	public static function clear_alert() {
		if ( get_option( self::ALERT_OPTION ) ) {
			delete_option( self::ALERT_OPTION );
		}
	}

	/**
	 * Current alert, if any.
	 *
	 * @return array|null
	 */
	public static function alert() {
		$alert = get_option( self::ALERT_OPTION );
		return is_array( $alert ) ? $alert : null;
	}
}
