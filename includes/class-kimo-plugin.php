<?php
/**
 * Bootstrap: settings, activation, and media library hooks.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin class.
 */
class KIMO_Plugin {

	const SETTINGS_OPTION = 'kimo_settings';

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'plugins_loaded', array( 'KIMO_Store', 'maybe_upgrade' ) );
		add_action( 'init', array( __CLASS__, 'maybe_after_update' ) );
		add_action( KIMO_Inventory::CRON_HOOK, array( 'KIMO_Inventory', 'cron_step' ) );
		add_action( KIMO_Optimizer::QUEUE_HOOK, array( 'KIMO_Optimizer', 'cron_queue' ) );
		add_action( KIMO_Bulk::CRON_HOOK, array( 'KIMO_Bulk', 'cron_step' ) );
		add_action( KIMO_Backups::DAILY_HOOK, array( 'KIMO_Backups', 'daily' ) );
		add_action( KIMO_Backups::EXPIRE_HOOK, array( 'KIMO_Backups', 'expire_step' ) );
		add_action( KIMO_Backups::RESTORE_HOOK, array( 'KIMO_Backups', 'cron_restore' ) );
		add_action( KIMO_Optimizer::RECHECK_HOOK, array( 'KIMO_Optimizer', 'cron_recheck' ), 10, 2 );
		add_action( KIMO_Optimizer::FRESHEN_HOOK, array( 'KIMO_Optimizer', 'freshen_step' ) );
		add_action( 'admin_post_kimo_check_protection', array( 'KIMO_Admin', 'post_check_protection' ) );
		add_action( KIMO_Optimizer::REVERIFY_HOOK, array( 'KIMO_Optimizer', 'reverify_step' ) );
		add_action( KIMO_Optimizer::RECONCILE_HOOK, array( 'KIMO_Optimizer', 'reconcile_step' ) );
		add_action( KIMO_Optimizer::MOVE_HOOK, array( 'KIMO_Optimizer', 'move_backups_step' ) );
		add_action( 'admin_post_kimo_reverify', array( 'KIMO_Admin', 'post_reverify' ) );
		add_action( 'admin_post_kimo_resume_serving', array( 'KIMO_Admin', 'post_resume_serving' ) );
		add_action( 'init', array( 'KIMO_Delivery', 'init' ) );
		add_action( 'init', array( __CLASS__, 'ensure_daily' ) );
		add_action( 'update_option_' . self::SETTINGS_OPTION, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		add_filter( 'image_editor_output_format', array( __CLASS__, 'output_format' ) );

		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ) );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_metadata' ), 20, 3 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( KIMO_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );

		if ( is_admin() && class_exists( 'KIMO_Admin' ) ) {
			KIMO_Admin::init();
			KIMO_Media::init();
		}
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$defaults = array(
			'profile'             => 'auto',
			'optimize_uploads'    => true,
			'backups'             => true,
			'avif'                => 'auto',
			'webp_uploads'        => false,
			'ignore_others'       => false,
			'bulk_hours'          => 'any',
			'bulk_from'           => 1,
			'bulk_to'             => 6,
			'space_budget_gb'     => 0,
			'files_budget'        => 0,
			'space_email'         => true,
			'delivery'            => 'picture',
			'backup_days'         => 0,
			'delete_on_uninstall' => false,
		);
		$saved    = get_option( self::SETTINGS_OPTION, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Activation: create the table, check the server, start the library check.
	 * The library check only reads; it changes nothing in the media library.
	 */
	public static function activate() {
		$fresh = ( false === get_option( 'kimo_inventory' ) );
		KIMO_Store::install();
		add_option( self::SETTINGS_OPTION, self::settings(), '', false );
		if ( $fresh ) {
			update_option( 'kimo_version', KIMO_VERSION, false );
		}
		KIMO_Environment::refresh();

		$state = KIMO_Inventory::state();
		if ( 'idle' === $state['status'] ) {
			KIMO_Inventory::start();
		} elseif ( 'running' === $state['status'] ) {
			KIMO_Inventory::schedule( 5 );
		}
	}

	/**
	 * After a plugin update: check the server and the library again, so new checks
	 * (like missing files in 0.1.1) cover images found by the older version.
	 * Read-only, so it's safe to run without asking.
	 */
	public static function maybe_after_update() {
		$seen = get_option( 'kimo_version' );
		if ( KIMO_VERSION === $seen ) {
			return;
		}
		update_option( 'kimo_version', KIMO_VERSION, false );
		if ( false === $seen && false === get_option( 'kimo_inventory' ) ) {
			return; // Nothing from an older version to re-check.
		}
		// 0.1.0 didn't record its version, so "no version but a library check exists" means an update.
		KIMO_Store::recount(); // Fills totals added in newer versions (e.g. done_before in 0.3).
		KIMO_Optimizer::freshen_start(); // 0.4.5: copies must be newer than their originals to be served.
		KIMO_Environment::refresh();
		$state = KIMO_Inventory::state();
		if ( 'running' !== $state['status'] ) {
			KIMO_Inventory::start();
		}
	}

	/**
	 * Deactivation: stop background work. Data stays.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( KIMO_Inventory::CRON_HOOK );
		wp_clear_scheduled_hook( KIMO_Optimizer::QUEUE_HOOK );
		wp_clear_scheduled_hook( KIMO_Bulk::CRON_HOOK );
		wp_clear_scheduled_hook( KIMO_Backups::DAILY_HOOK );
		wp_clear_scheduled_hook( KIMO_Backups::EXPIRE_HOOK );
		wp_clear_scheduled_hook( KIMO_Backups::RESTORE_HOOK );
		wp_unschedule_hook( KIMO_Optimizer::RECHECK_HOOK );
		wp_clear_scheduled_hook( KIMO_Optimizer::FRESHEN_HOOK );
		wp_clear_scheduled_hook( KIMO_Optimizer::REVERIFY_HOOK );
		wp_clear_scheduled_hook( KIMO_Optimizer::RECONCILE_HOOK );
		wp_clear_scheduled_hook( KIMO_Optimizer::MOVE_HOOK );
		KIMO_Delivery::cleanup_rewrite(); // Never leave rules from earlier versions behind.
		delete_option( 'kimo_lock_' . KIMO_Inventory::LOCK );
		delete_option( 'kimo_lock_' . KIMO_Optimizer::LOCK );
	}

	/**
	 * Keep the daily housekeeping task scheduled.
	 */
	public static function ensure_daily() {
		if ( ! wp_next_scheduled( KIMO_Backups::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', KIMO_Backups::DAILY_HOOK );
		}
	}

	/**
	 * Settings saved: re-check the backups folder, and apply a new backup rule soon.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public static function on_settings_saved( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		KIMO_Optimizer::check_protection(); // Re-check the backups folder against the new settings.
		KIMO_Delivery::cleanup_rewrite(); // Rules from before 1.0.4: removed whenever settings are saved, too.
		$days_old = isset( $old['backup_days'] ) ? (int) $old['backup_days'] : 0;
		$days_new = isset( $new['backup_days'] ) ? (int) $new['backup_days'] : 0;
		if ( $days_new > 0 && $days_new !== $days_old && ! wp_next_scheduled( KIMO_Backups::EXPIRE_HOOK ) ) {
			wp_schedule_single_event( time() + 60, KIMO_Backups::EXPIRE_HOOK );
		}
	}

	/**
	 * Other image optimizers that are active.
	 *
	 * @return string[] Names.
	 */
	public static function other_optimizers() {
		$known  = array(
			'robin-image-optimizer/'      => 'Robin Image Optimizer',
			'ewww-image-optimizer/'       => 'EWWW Image Optimizer',
			'wp-smushit/'                 => 'Smush',
			'imagify/'                    => 'Imagify',
			'shortpixel-image-optimiser/' => 'ShortPixel',
			'webp-converter-for-media/'   => 'Converter for Media',
			'webp-express/'               => 'WebP Express',
			'optimole-wp/'                => 'Optimole',
			'webp-uploads/'               => 'Modern Image Formats',
			'tiny-compress-images/'       => 'TinyPNG',
		);
		$active = (array) get_option( 'active_plugins', array() );
		$found  = array();
		foreach ( $active as $plugin ) {
			foreach ( $known as $prefix => $name ) {
				if ( 0 === strpos( (string) $plugin, $prefix ) ) {
					$found[] = $name;
				}
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * "Save new uploads as WebP": WordPress's own output-format setting.
	 * Only new uploads are affected, so no existing link can break.
	 *
	 * @param array $formats Mime type map.
	 * @return array
	 */
	public static function output_format( $formats ) {
		$settings = self::settings();
		if ( ! empty( $settings['webp_uploads'] ) && ! KIMO_Optimizer::on_standby() && wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
			$formats['image/jpeg'] = 'image/webp';
		}
		return $formats;
	}

	/**
	 * Is this an image type we optimize?
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private static function is_source_image( $attachment_id ) {
		return in_array( get_post_mime_type( $attachment_id ), KIMO_Store::source_mimes(), true );
	}

	/**
	 * New upload: add it to our table right away.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_add_attachment( $attachment_id ) {
		if ( ! self::is_source_image( $attachment_id ) ) {
			return;
		}
		KIMO_Store::add_images(
			array(
				array(
					'attachment_id' => (int) $attachment_id,
					'mime'          => (string) get_post_mime_type( $attachment_id ),
					'width'         => 0,
					'height'        => 0,
					'orig_bytes'    => 0,
				),
			)
		);
	}

	/**
	 * WordPress finished making the image sizes: record width, height and file size.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array Unchanged metadata.
	 */
	public static function on_metadata( $metadata, $attachment_id, $context = 'create' ) {
		if ( is_array( $metadata ) && self::is_source_image( $attachment_id ) ) {
			$check = 'none';
			if ( 'update' === $context ) {
				// The file was replaced or its sizes rebuilt: nothing optimized for the old file may be served.
				$check = KIMO_Optimizer::check_replaced( (int) $attachment_id );
				if ( 'busy' === $check ) {
					KIMO_Optimizer::schedule_recheck( (int) $attachment_id ); // Being optimized right now: check in a minute.
				}
			}
			$bytes = isset( $metadata['filesize'] ) ? (int) $metadata['filesize'] : 0;
			if ( ! $bytes ) {
				$file  = get_attached_file( $attachment_id );
				$bytes = ( $file && is_file( $file ) ) ? (int) filesize( $file ) : 0;
			}
			KIMO_Store::update_details(
				$attachment_id,
				isset( $metadata['width'] ) ? (int) $metadata['width'] : 0,
				isset( $metadata['height'] ) ? (int) $metadata['height'] : 0,
				$bytes
			);
			if ( 'update' === $context ) {
				// replaced: queue the new original. failed: keep the old references, retry daily, don't optimize.
				// busy: rechecked in a minute. partial, legacy, none: the image keeps its status.
				KIMO_Optimizer::after_check( (int) $attachment_id, $check );
				return $metadata;
			}
			$settings = self::settings();
			if ( ! empty( $settings['optimize_uploads'] ) && ! KIMO_Optimizer::on_standby() ) {
				KIMO_Optimizer::queue( $attachment_id );
			}
		}
		return $metadata;
	}

	/**
	 * Image deleted from the media library.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_delete_attachment( $attachment_id ) {
		$id = (int) $attachment_id;
		if ( KIMO_Optimizer::delete_files_for( $id ) ) {
			KIMO_Store::remove_image( $id );
		} else {
			// Busy, or a file couldn't be removed: keep the row and retry it daily.
			KIMO_Optimizer::defer_cleanup( $id );
		}
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . KIMO_SLUG . '-settings' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'kapatagan-image-optimizer' ) . '</a>' );
		return $links;
	}

	/**
	 * Help and coffee links on the Plugins screen.
	 *
	 * @param array  $links Links.
	 * @param string $file  Plugin file.
	 * @return array
	 */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( KIMO_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( 'https://kapatagan.dev/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Help & support', 'kapatagan-image-optimizer' ) . '</a>';
			$links[] = '<a href="' . esc_url( 'https://buymeacoffee.com/pinoygaming' ) . '" target="_blank" rel="noopener">' . esc_html__( '☕ Buy me a coffee', 'kapatagan-image-optimizer' ) . '</a>';
		}
		return $links;
	}
}
