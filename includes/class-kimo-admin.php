<?php
/**
 * Admin screens: Overview, Settings, Your server.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class KIMO_Admin {

	const CAP = 'manage_options';

	/**
	 * Hook up the admin side.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'wp_ajax_kimo_inventory_step', array( __CLASS__, 'ajax_inventory_step' ) );
		add_action( 'wp_ajax_kimo_inventory_restart', array( __CLASS__, 'ajax_inventory_restart' ) );
		add_action( 'wp_ajax_kimo_bench_start', array( __CLASS__, 'ajax_bench_start' ) );
		add_action( 'wp_ajax_kimo_bench_test', array( __CLASS__, 'ajax_bench_test' ) );
		add_action( 'wp_ajax_kimo_bench_finish', array( __CLASS__, 'ajax_bench_finish' ) );
		add_action( 'wp_ajax_kimo_cal_step', array( __CLASS__, 'ajax_cal_step' ) );
		add_action( 'wp_ajax_kimo_cal_finish', array( __CLASS__, 'ajax_cal_finish' ) );
		add_action( 'wp_ajax_kimo_queue_step', array( __CLASS__, 'ajax_queue_step' ) );
		add_action( 'wp_ajax_kimo_bulk_start', array( __CLASS__, 'ajax_bulk_start' ) );
		add_action( 'wp_ajax_kimo_bulk_pause', array( __CLASS__, 'ajax_bulk_pause' ) );
		add_action( 'wp_ajax_kimo_bulk_step', array( __CLASS__, 'ajax_bulk_step' ) );
		add_action( 'wp_ajax_kimo_bulk_skip', array( __CLASS__, 'ajax_bulk_skip' ) );
		add_action( 'wp_ajax_kimo_backups_delete', array( __CLASS__, 'ajax_backups_delete' ) );
		add_action( 'wp_ajax_kimo_restore_all', array( __CLASS__, 'ajax_restore_all' ) );
		add_action( 'wp_ajax_kimo_check_page', array( __CLASS__, 'ajax_check_page' ) );

		add_action( 'admin_post_kimo_env_refresh', array( __CLASS__, 'post_env_refresh' ) );
		add_action( 'admin_post_kimo_recount', array( __CLASS__, 'post_recount' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Menu, settings, assets
	 * ------------------------------------------------------------------ */

	/**
	 * Top-level menu: Overview, Settings, Your server.
	 */
	public static function menu() {
		add_menu_page(
			__( 'Kapatagan Image Optimizer', 'kapatagan-image-optimizer' ),
			__( 'Image Optimizer', 'kapatagan-image-optimizer' ),
			self::CAP,
			KIMO_SLUG,
			array( __CLASS__, 'screen_overview' ),
			'dashicons-format-image',
			81
		);
		add_submenu_page( KIMO_SLUG, __( 'Overview', 'kapatagan-image-optimizer' ), __( 'Overview', 'kapatagan-image-optimizer' ), self::CAP, KIMO_SLUG, array( __CLASS__, 'screen_overview' ) );
		add_submenu_page( KIMO_SLUG, __( 'Settings', 'kapatagan-image-optimizer' ), __( 'Settings', 'kapatagan-image-optimizer' ), self::CAP, KIMO_SLUG . '-settings', array( __CLASS__, 'screen_settings' ) );
		add_submenu_page( KIMO_SLUG, __( 'Optimize library', 'kapatagan-image-optimizer' ), __( 'Optimize library', 'kapatagan-image-optimizer' ), self::CAP, KIMO_SLUG . '-bulk', array( __CLASS__, 'screen_bulk' ) );
		add_submenu_page( KIMO_SLUG, __( 'Your server', 'kapatagan-image-optimizer' ), __( 'Your server', 'kapatagan-image-optimizer' ), self::CAP, KIMO_SLUG . '-server', array( __CLASS__, 'screen_server' ) );
	}

	/**
	 * Register the settings option.
	 */
	public static function register_settings() {
		register_setting(
			'kimo_settings_group',
			KIMO_Plugin::SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => KIMO_Plugin::settings(),
			)
		);
	}

	/**
	 * Clean settings input.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$input   = is_array( $input ) ? $input : array();
		$profile = isset( $input['profile'] ) ? sanitize_key( $input['profile'] ) : 'auto';
		if ( ! in_array( $profile, array_merge( array( 'auto' ), KIMO_Profile::ids() ), true ) ) {
			$profile = 'auto';
		}
		$avif = isset( $input['avif'] ) ? sanitize_key( $input['avif'] ) : 'auto';
		if ( ! in_array( $avif, array( 'auto', 'all', 'large', 'off' ), true ) ) {
			$avif = 'auto';
		}
		$hours  = ( isset( $input['bulk_hours'] ) && 'custom' === $input['bulk_hours'] ) ? 'custom' : 'any';
		$from   = isset( $input['bulk_from'] ) ? min( 23, max( 0, absint( $input['bulk_from'] ) ) ) : 1;
		$to     = isset( $input['bulk_to'] ) ? min( 23, max( 0, absint( $input['bulk_to'] ) ) ) : 6;
		$budget = isset( $input['space_budget_gb'] ) ? round( min( 100000, max( 0, (float) $input['space_budget_gb'] ) ), 1 ) : 0;
		return array(
			'profile'             => $profile,
			'optimize_uploads'    => ! empty( $input['optimize_uploads'] ),
			'backups'             => ! empty( $input['backups'] ),
			'avif'                => $avif,
			'webp_uploads'        => ! empty( $input['webp_uploads'] ),
			'ignore_others'       => ! empty( $input['ignore_others'] ),
			'bulk_hours'          => $hours,
			'bulk_from'           => $from,
			'bulk_to'             => $to,
			'space_budget_gb'     => $budget,
			'files_budget'        => isset( $input['files_budget'] ) ? min( 100000000, absint( $input['files_budget'] ) ) : 0,
			'space_email'         => ! empty( $input['space_email'] ),
			'delivery'            => ( isset( $input['delivery'] ) && 'off' === $input['delivery'] ) ? 'off' : 'picture',
			'backup_days'         => isset( $input['backup_days'] ) ? min( 3650, absint( $input['backup_days'] ) ) : 0,
			'delete_on_uninstall' => ! empty( $input['delete_on_uninstall'] ),
		);
	}

	/**
	 * Is this one of our screens?
	 *
	 * @param string $hook Admin page hook.
	 * @return bool
	 */
	private static function is_our_screen( $hook ) {
		return false !== strpos( (string) $hook, KIMO_SLUG );
	}

	/**
	 * Load CSS and JS on our screens only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( $hook ) {
		if ( ! self::is_our_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'kimo-admin', KIMO_URL . 'assets/admin.css', array(), KIMO_VERSION );
		wp_enqueue_script( 'kimo-admin', KIMO_URL . 'assets/admin.js', array(), KIMO_VERSION, true );

		$env   = KIMO_Environment::get();
		$state = KIMO_Inventory::state();
		$pace  = KIMO_Profile::pace( KIMO_Profile::active() );

		wp_localize_script(
			'kimo-admin',
			'kimoData',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'kimo_admin' ),
				'running'   => 'running' === $state['status'],
				'pauseMs'   => (int) $pace['pause_ms'],
				'tests'     => KIMO_Benchmark::tests( $env ),
				'calSteps'  => KIMO_Quality::steps(),
				'queued'    => (int) KIMO_Store::counters()['queued'] > 0,
				'bulk'      => KIMO_Bulk::state()['status'],
				'engines'   => self::engine_labels(),
				'i18n'      => array(
					'checking'     => __( 'Checking your media library…', 'kapatagan-image-optimizer' ),
					/* translators: %s: number of images */
					'foundSoFar'   => __( '%s images found so far.', 'kapatagan-image-optimizer' ),
					'done'         => __( 'Done. Your library check is complete.', 'kapatagan-image-optimizer' ),
					'retrying'     => __( 'Your server needed a break. Trying again in a moment…', 'kapatagan-image-optimizer' ),
					'testing'      => __( 'Testing', 'kapatagan-image-optimizer' ),
					'testDone'     => __( 'Speed test finished. Updating the page…', 'kapatagan-image-optimizer' ),
					'testFailed'   => __( 'The speed test stopped early. Reload the page and try again.', 'kapatagan-image-optimizer' ),
					'restart'      => __( 'Check your whole library again? Images already found are kept.', 'kapatagan-image-optimizer' ),
					'seconds'      => __( 's', 'kapatagan-image-optimizer' ),
					'smaller'      => __( 'smaller', 'kapatagan-image-optimizer' ),
					'failed'       => __( 'Didn\'t work on this server', 'kapatagan-image-optimizer' ),
					'tuning'       => __( 'Tuning picture quality for', 'kapatagan-image-optimizer' ),
					'queueWorking' => __( 'Optimizing new uploads…', 'kapatagan-image-optimizer' ),
					'queueDone'    => __( 'New uploads are optimized.', 'kapatagan-image-optimizer' ),
					'resume'       => __( 'Resume', 'kapatagan-image-optimizer' ),
					'resumeRestore'   => __( 'Resume restoring', 'kapatagan-image-optimizer' ),
					'deletingBackups' => __( 'Deleting backups… images done:', 'kapatagan-image-optimizer' ),
					'backupsDeleted'  => __( 'All backups deleted.', 'kapatagan-image-optimizer' ),
					'checking2'       => __( 'Loading the page…', 'kapatagan-image-optimizer' ),
					'checkFailed'     => __( 'The check didn\'t work. Try again, or open the page yourself.', 'kapatagan-image-optimizer' ),
					'bulkDone'     => __( 'All done. Every image in your library has been looked at.', 'kapatagan-image-optimizer' ),
					'bulkWorking'  => __( 'Working…', 'kapatagan-image-optimizer' ),
					'backupsOff'   => __( 'Without backups, optimized originals can\'t be put back. Turn backups off?', 'kapatagan-image-optimizer' ),
				),
			)
		);
	}

	/**
	 * Friendly engine names.
	 *
	 * @return array
	 */
	private static function engine_labels() {
		return array(
			'gd'      => 'GD',
			'imagick' => 'Imagick',
		);
	}

	/* ------------------------------------------------------------------ *
	 * AJAX and form handlers
	 * ------------------------------------------------------------------ */

	/**
	 * Common permission and nonce check for AJAX.
	 */
	private static function ajax_guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You don\'t have permission to do this.', 'kapatagan-image-optimizer' ) ), 403 );
		}
		check_ajax_referer( 'kimo_admin', 'nonce' );
	}

	/**
	 * Summary sent back to the Overview screen.
	 *
	 * @return array
	 */
	private static function inventory_payload() {
		$state    = KIMO_Inventory::state();
		$counters = KIMO_Store::counters();
		return array(
			'status'  => $state['status'],
			'percent' => KIMO_Inventory::percent( $state ),
			'found'   => number_format_i18n( (int) $counters['total'] ),
			'pending' => number_format_i18n( (int) $counters['pending'] + (int) $counters['queued'] ),
			'done'    => number_format_i18n( (int) $counters['done'] ),
			'missing' => number_format_i18n( (int) $counters['missing'] ),
			'health'  => KIMO_Inventory::background_health(),
		);
	}

	/**
	 * One step of the library check, while the Overview screen is open.
	 */
	public static function ajax_inventory_step() {
		self::ajax_guard();
		KIMO_Inventory::run_step( 'screen' );
		wp_send_json_success( self::inventory_payload() );
	}

	/**
	 * Start the library check again.
	 */
	public static function ajax_inventory_restart() {
		self::ajax_guard();
		KIMO_Inventory::start();
		wp_send_json_success( self::inventory_payload() );
	}

	/**
	 * Start a speed test.
	 */
	public static function ajax_bench_start() {
		self::ajax_guard();
		KIMO_Benchmark::start();
		wp_send_json_success( array( 'tests' => KIMO_Benchmark::tests( KIMO_Environment::get() ) ) );
	}

	/**
	 * Run one speed test.
	 */
	public static function ajax_bench_test() {
		self::ajax_guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_guard().
		$engine = isset( $_POST['engine'] ) ? sanitize_key( wp_unslash( $_POST['engine'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_guard().
		$format = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : '';
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			wp_send_json_error( array( 'message' => 'bad-format' ), 400 );
		}
		wp_send_json_success( KIMO_Benchmark::run_test( $engine, $format ) );
	}

	/**
	 * Finish the speed test.
	 */
	public static function ajax_bench_finish() {
		self::ajax_guard();
		KIMO_Benchmark::finish();
		wp_send_json_success();
	}

	/**
	 * One picture-quality calibration step.
	 */
	public static function ajax_cal_step() {
		self::ajax_guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_guard().
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		if ( 'webp' === $step ) {
			delete_option( KIMO_Quality::RUN_OPTION );
		}
		wp_send_json_success( KIMO_Quality::run_step( $step ) );
	}

	/**
	 * Save the calibration.
	 */
	public static function ajax_cal_finish() {
		self::ajax_guard();
		KIMO_Quality::finish();
		wp_send_json_success();
	}

	/**
	 * Optimize queued uploads while the Overview is open.
	 */
	public static function ajax_queue_step() {
		self::ajax_guard();
		KIMO_Optimizer::process_queue();
		$c = KIMO_Store::counters();
		wp_send_json_success(
			array(
				'queued' => (int) $c['queued'],
				'done'   => number_format_i18n( (int) $c['done'] ),
				'saved'  => size_format( (int) $c['saved_bytes'], 1 ) ? size_format( (int) $c['saved_bytes'], 1 ) : '0 MB',
			)
		);
	}

	/**
	 * Bulk progress for the screen.
	 *
	 * @return array
	 */
	private static function bulk_payload() {
		$state = KIMO_Bulk::state();
		$c     = KIMO_Store::counters();
		$est   = KIMO_Bulk::estimate();
		return array(
			'status'    => $state['status'],
			'reason'    => $state['reason'],
			'waiting'   => $state['waiting'],
			'percent'   => KIMO_Bulk::percent(),
			'line'      => self::bulk_line( $state, $est ),
			'current'   => 'running' === $state['status'] ? self::current_line() : '',
			'eta'       => 'running' === $state['status'] ? self::eta_text( $est ) : '',
			'done'      => number_format_i18n( (int) $c['done'] ),
			'remaining' => number_format_i18n( (int) $est['remaining'] ),
			'saved'     => (int) $c['saved_bytes'] > 0 ? size_format( (int) $c['saved_bytes'], 1 ) : '0 MB',
			'delayMs'   => 1000 * max( 1, (int) $state['backoff'] ) * ( 'busy' === $state['waiting'] ? 30 : 1 ),
		);
	}

	/**
	 * Start or resume the bulk run.
	 */
	public static function ajax_bulk_start() {
		self::ajax_guard();
		KIMO_Bulk::start();
		wp_send_json_success( self::bulk_payload() );
	}

	/**
	 * Pause the bulk run.
	 */
	public static function ajax_bulk_pause() {
		self::ajax_guard();
		KIMO_Bulk::pause( 'user' );
		wp_send_json_success( self::bulk_payload() );
	}

	/**
	 * Skip the image being worked on.
	 */
	public static function ajax_bulk_skip() {
		self::ajax_guard();
		KIMO_Bulk::skip_current();
		wp_send_json_success( self::bulk_payload() );
	}

	/**
	 * Which image is being worked on, in plain words. Empty when nothing is in progress.
	 *
	 * @return string
	 */
	private static function current_line() {
		$cur = KIMO_Bulk::current();
		if ( ! $cur ) {
			return '';
		}
		$size = $cur['width'] && $cur['height'] ? sprintf( ' (%s × %s px)', number_format_i18n( $cur['width'] ), number_format_i18n( $cur['height'] ) ) : '';
		/* translators: 1: file name, 2: pixel size, possibly empty */
		$line = sprintf( __( 'Working on %1$s%2$s.', 'kapatagan-image-optimizer' ), $cur['name'], $size );
		if ( ( time() - $cur['started'] ) > 60 ) {
			$line .= ' ' . __( 'This one is taking a long time. If it doesn\'t move, skip it.', 'kapatagan-image-optimizer' );
		}
		return $line;
	}

	/**
	 * One bulk step while the screen is open.
	 */
	public static function ajax_bulk_step() {
		self::ajax_guard();
		KIMO_Bulk::step( 4 );
		wp_send_json_success( self::bulk_payload() );
	}

	/**
	 * "Check now and resume" (admin-post). Starts the full check (see KIMO_Optimizer::reconcile_start()).
	 */
	public static function post_resume_serving() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You don\'t have permission to do this.', 'kapatagan-image-optimizer' ), 403 );
		}
		check_admin_referer( 'kimo_resume_serving' );
		KIMO_Delivery::try_resume(); // Starts the full check; serving resumes when it finds nothing unprotected.
		wp_safe_redirect( admin_url( 'admin.php?page=' . KIMO_SLUG . '#kimo-check' ) );
		exit;
	}

	/**
	 * "Re-verify older images" (admin-post). The owner confirmed in the browser.
	 */
	public static function post_reverify() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You don\'t have permission to do this.', 'kapatagan-image-optimizer' ), 403 );
		}
		check_admin_referer( 'kimo_reverify' );
		KIMO_Optimizer::reverify_start();
		wp_safe_redirect( admin_url( 'admin.php?page=' . KIMO_SLUG . '#kimo-check' ) );
		exit;
	}

	/**
	 * "Check again" for the backups folder protection (admin-post).
	 */
	public static function post_check_protection() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You don\'t have permission to do this.', 'kapatagan-image-optimizer' ), 403 );
		}
		check_admin_referer( 'kimo_check_protection' );
		KIMO_Optimizer::check_protection();
		wp_safe_redirect( admin_url( 'admin.php?page=' . KIMO_SLUG . '-settings' ) );
		exit;
	}

	/**
	 * "Delete all backups now": one step.
	 */
	public static function ajax_backups_delete() {
		self::ajax_guard();
		$r = KIMO_Backups::delete_all_step();
		$c = KIMO_Store::counters();
		wp_send_json_success(
			array(
				'more'    => $r['more'],
				'deleted' => (int) $r['deleted'],
				'left'    => (int) $c['backup_bytes'] > 0 ? size_format( (int) $c['backup_bytes'], 1 ) : '0 MB',
			)
		);
	}

	/**
	 * "Restore all": start | pause | cancel | step.
	 */
	public static function ajax_restore_all() {
		self::ajax_guard();
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : 'step'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in ajax_guard().
		if ( 'start' === $do ) {
			KIMO_Backups::restore_start();
		} elseif ( 'pause' === $do ) {
			KIMO_Backups::restore_pause();
		} elseif ( 'cancel' === $do ) {
			delete_option( KIMO_Backups::RESTORE_OPT );
			wp_clear_scheduled_hook( KIMO_Backups::RESTORE_HOOK );
		} else {
			KIMO_Backups::restore_step( 4 );
		}
		wp_send_json_success( self::restore_payload() );
	}

	/**
	 * Restore-all progress for the screen.
	 *
	 * @return array
	 */
	private static function restore_payload() {
		$st   = KIMO_Backups::restore_state();
		$left = KIMO_Backups::restore_remaining();
		switch ( $st['status'] ) {
			case 'running':
				/* translators: %s: number of images */
				$line = sprintf( _n( 'Restoring. %s image to go.', 'Restoring. %s images to go.', $left, 'kapatagan-image-optimizer' ), number_format_i18n( $left ) );
				break;
			case 'paused':
				/* translators: %s: number of images */
				$line = sprintf( _n( 'Paused. %s image to go.', 'Paused. %s images to go.', $left, 'kapatagan-image-optimizer' ), number_format_i18n( $left ) );
				break;
			case 'done':
				/* translators: 1: images restored, 2: images that had no backup */
				$line = sprintf( __( 'Done. %1$s images put back as they were; %2$s had no backup, so only their copies were removed.', 'kapatagan-image-optimizer' ), number_format_i18n( (int) $st['restored'] ), number_format_i18n( (int) $st['kept'] ) );
				break;
			default:
				$line = '';
		}
		return array(
			'status' => $st['status'],
			'line'   => $line,
			'left'   => $left,
		);
	}

	/**
	 * Page check.
	 */
	public static function ajax_check_page() {
		self::ajax_guard();
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in ajax_guard().
		$r   = KIMO_Delivery::check_page( $url );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		$t     = $r['totals'];
		$lines = array();
		if ( 0 === $t['count'] ) {
			$lines[] = __( 'No images from your media library were found on that page.', 'kapatagan-image-optimizer' );
			$d       = isset( $r['diag'] ) ? $r['diag'] : array();
			if ( $d ) {
				/* translators: 1: HTTP status, 2: size of the HTML received, 3: number of uploads URLs found, 4: number of picture tags found */
				$lines[] = sprintf( __( 'What the check received: status %1$s, %2$s of HTML, %3$s links to the uploads folder, %4$s picture tags.', 'kapatagan-image-optimizer' ), (int) $d['status'], size_format( (int) $d['bytes'], 1 ), number_format_i18n( (int) $d['uploads_refs'] ), number_format_i18n( (int) $d['picture_tags'] ) );
				/* translators: %s: page title */
				$lines[] = '' !== $d['title'] ? sprintf( __( 'Page title: "%s".', 'kapatagan-image-optimizer' ), $d['title'] ) : __( 'The page has no title tag.', 'kapatagan-image-optimizer' );
				if ( $d['challenge'] || '' !== $d['cf_mitigated'] ) {
					$lines[] = __( 'The response looks like a firewall or bot challenge (Cloudflare or similar), not the page.', 'kapatagan-image-optimizer' );
				}
				if ( '' !== $d['cache'] ) {
					/* translators: %s: cache header value */
					$lines[] = sprintf( __( 'Cache header: %s.', 'kapatagan-image-optimizer' ), $d['cache'] );
				}
				if ( '' !== $d['server'] ) {
					/* translators: %s: server header value */
					$lines[] = sprintf( __( 'Server: %s.', 'kapatagan-image-optimizer' ), $d['server'] );
				}
			}
		} else {
			/* translators: 1: number of images, 2: AVIF count, 3: WebP count, 4: JPEG/PNG count */
			$lines[] = sprintf( __( '%1$s images from your media library: %2$s served as AVIF, %3$s as WebP, %4$s as JPEG/PNG.', 'kapatagan-image-optimizer' ), number_format_i18n( $t['count'] ), number_format_i18n( $t['avif'] ), number_format_i18n( $t['webp'] ), number_format_i18n( $t['plain'] ) );
			if ( $t['before'] > 0 ) {
				/* translators: 1: size before, 2: size now, 3: percent */
				$lines[] = sprintf( __( 'Image weight for a modern browser: %1$s before, %2$s now (%3$s%% less).', 'kapatagan-image-optimizer' ), size_format( $t['before'], 1 ), size_format( $t['now'], 1 ), number_format_i18n( round( 100 - 100 * $t['now'] / $t['before'] ) ) );
			}
			if ( $t['plain'] > 0 ) {
				$lines[] = __( 'Images served as JPEG/PNG have no copy yet (not optimized yet, or the copy wasn\'t smaller).', 'kapatagan-image-optimizer' );
			}
		}
		wp_send_json_success( array( 'lines' => $lines ) );
	}

	/**
	 * Plain words for a duration.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function duration( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		if ( $seconds < 90 ) {
			return __( 'about a minute', 'kapatagan-image-optimizer' );
		}
		if ( $seconds < 5400 ) {
			/* translators: %d: minutes */
			return sprintf( _n( 'about %d minute', 'about %d minutes', (int) round( $seconds / 60 ), 'kapatagan-image-optimizer' ), (int) round( $seconds / 60 ) );
		}
		if ( $seconds < 172800 ) {
			/* translators: %d: hours */
			return sprintf( _n( 'about %d hour', 'about %d hours', (int) round( $seconds / 3600 ), 'kapatagan-image-optimizer' ), (int) round( $seconds / 3600 ) );
		}
		/* translators: %d: days */
		return sprintf( _n( 'about %d day', 'about %d days', (int) round( $seconds / 86400 ), 'kapatagan-image-optimizer' ), (int) round( $seconds / 86400 ) );
	}

	/**
	 * Time left, in words.
	 *
	 * @param array $est Estimate.
	 * @return string
	 */
	private static function eta_text( $est ) {
		if ( $est['remaining'] < 1 ) {
			return '';
		}
		/* translators: 1: time with this screen open, 2: time in the background */
		return sprintf( __( 'Time left: %1$s with this screen open, or %2$s in the background.', 'kapatagan-image-optimizer' ), self::duration( $est['seconds'] ), self::duration( $est['background_seconds'] ) )
			. ( $est['measured'] ? '' : ' ' . __( '(First guess. It gets more exact after a few images.)', 'kapatagan-image-optimizer' ) );
	}

	/**
	 * A number of GB without a needless ".0".
	 *
	 * @param float $gb GB.
	 * @return string
	 */
	private static function gb( $gb ) {
		return floor( $gb ) === (float) $gb ? number_format_i18n( $gb ) : number_format_i18n( $gb, 1 );
	}

	/**
	 * List items about free space and files: hosting plan if known, else the disk, with an honest note.
	 *
	 * @param bool $hint Add the shared-hosting note under the disk figure.
	 */
	private static function space_facts( $hint = true ) {
		$q    = KIMO_Space::quota();
		$disk = KIMO_Space::disk_free();
		$size = function ( $bytes ) {
			return $bytes > 0 ? size_format( (int) $bytes, 1 ) : '0 MB';
		};
		if ( $q && $q['limit'] > 0 ) {
			$left = KIMO_Space::quota_free();
			echo '<li><strong>' . esc_html__( 'Your hosting plan:', 'kapatagan-image-optimizer' ) . '</strong> ';
			/* translators: 1: free, 2: plan limit */
			echo esc_html( sprintf( __( '%1$s free of %2$s', 'kapatagan-image-optimizer' ), $size( max( 0, $left ) ), size_format( $q['limit'] ) ) ) . '</li>';
		} elseif ( null === $disk ) {
			echo '<li><strong>' . esc_html__( 'Free space:', 'kapatagan-image-optimizer' ) . '</strong> ' . esc_html__( 'Your host doesn\'t show this. The plugin stops safely if the disk fills up.', 'kapatagan-image-optimizer' ) . '</li>';
		} else {
			echo '<li><strong>' . esc_html__( 'Free on the server\'s disk:', 'kapatagan-image-optimizer' ) . '</strong> ' . esc_html( $size( $disk ) );
			if ( $hint && KIMO_Space::looks_shared() ) {
				echo '<br><span class="kimo-warn">' . esc_html__( 'This is the whole server\'s disk. Your hosting plan probably allows much less, and the plugin can\'t see that limit here. Set a space limit in Settings so it stays within your plan.', 'kapatagan-image-optimizer' ) . '</span>';
			}
			echo '</li>';
		}
		if ( $q && $q['files_limit'] > 0 ) {
			$ffree = KIMO_Space::quota_files_free();
			echo '<li><strong>' . esc_html__( 'Files your plan allows:', 'kapatagan-image-optimizer' ) . '</strong> ';
			/* translators: 1: files still available, 2: limit */
			echo esc_html( sprintf( __( '%1$s more of %2$s', 'kapatagan-image-optimizer' ), number_format_i18n( max( 0, (int) $ffree ) ), number_format_i18n( (int) $q['files_limit'] ) ) ) . '</li>';
		}
		$budget = KIMO_Space::budget();
		if ( $budget > 0 ) {
			echo '<li><strong>' . esc_html__( 'Your space limit for the plugin:', 'kapatagan-image-optimizer' ) . '</strong> ';
			/* translators: 1: used, 2: limit */
			echo esc_html( sprintf( __( '%1$s of %2$s used', 'kapatagan-image-optimizer' ), $size( KIMO_Space::used() ), $size( $budget ) ) ) . '</li>';
		}
		$fbudget = KIMO_Space::files_budget();
		if ( $fbudget > 0 ) {
			echo '<li><strong>' . esc_html__( 'Your file limit for the plugin:', 'kapatagan-image-optimizer' ) . '</strong> ';
			/* translators: 1: used, 2: limit */
			echo esc_html( sprintf( __( '%1$s of %2$s new files', 'kapatagan-image-optimizer' ), number_format_i18n( KIMO_Space::files_used() ), number_format_i18n( $fbudget ) ) ) . '</li>';
		}
	}

	/**
	 * One line about where the bulk run stands.
	 *
	 * @param array $state Bulk state.
	 * @param array $est   Estimate.
	 * @return string
	 */
	private static function bulk_line( $state, $est ) {
		switch ( $state['status'] ) {
			case 'running':
				if ( 'hours' === $state['waiting'] ) {
					return __( 'Waiting for your chosen hours. It continues by itself.', 'kapatagan-image-optimizer' );
				}
				if ( 'busy' === $state['waiting'] ) {
					return __( 'Your server is busier than usual, so the plugin is taking a break. It continues by itself.', 'kapatagan-image-optimizer' );
				}
				/* translators: %s: number of images */
				return sprintf( _n( 'Working. %s image to go.', 'Working. %s images to go.', $est['remaining'], 'kapatagan-image-optimizer' ), number_format_i18n( $est['remaining'] ) );
			case 'paused':
				if ( $est['remaining'] < 1 ) {
					return __( 'All done. Every image in your library has been looked at.', 'kapatagan-image-optimizer' );
				}
				if ( 'budget' === $state['reason'] ) {
					return __( 'Paused: the space limit you set is reached. Raise it in Settings, then press Resume.', 'kapatagan-image-optimizer' );
				}
				if ( 'files' === $state['reason'] ) {
					return __( 'Paused: close to the number of files your hosting plan or your own limit allows. Raise the limit, then press Resume.', 'kapatagan-image-optimizer' );
				}
				if ( 'refused' === $state['reason'] ) {
					return __( 'Paused: your server refused to save a file, so the disk or your hosting plan is full. Free up space or raise the plan\'s limit, then press Resume.', 'kapatagan-image-optimizer' );
				}
				if ( 'quota' === $state['reason'] ) {
					return __( 'Paused: your hosting plan\'s disk space is almost used up. Free up space or raise the plan\'s limit, then press Resume.', 'kapatagan-image-optimizer' );
				}
				if ( 'low-space' === $state['reason'] ) {
					return __( 'Paused: your server is running low on disk space. Free up space, then press Resume.', 'kapatagan-image-optimizer' );
				}
				/* translators: %s: number of images */
				return sprintf( _n( 'Paused. %s image to go.', 'Paused. %s images to go.', $est['remaining'], 'kapatagan-image-optimizer' ), number_format_i18n( $est['remaining'] ) );
			case 'done':
				return __( 'All done. Every image in your library has been looked at.', 'kapatagan-image-optimizer' );
			default:
				/* translators: %s: number of images */
				return $est['remaining'] > 0 ? sprintf( _n( '%s image is ready to be optimized.', '%s images are ready to be optimized.', $est['remaining'], 'kapatagan-image-optimizer' ), number_format_i18n( $est['remaining'] ) ) : __( 'Nothing to optimize yet.', 'kapatagan-image-optimizer' );
		}
	}

	/**
	 * "Check again" on the Your server screen.
	 */
	public static function post_env_refresh() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You don\'t have permission to do this.', 'kapatagan-image-optimizer' ) );
		}
		check_admin_referer( 'kimo_env_refresh' );
		KIMO_Environment::refresh();
		wp_safe_redirect( admin_url( 'admin.php?page=' . KIMO_SLUG . '-server&kimo_msg=checked' ) );
		exit;
	}

	/**
	 * "Update counts" on the Overview screen.
	 */
	public static function post_recount() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You don\'t have permission to do this.', 'kapatagan-image-optimizer' ) );
		}
		check_admin_referer( 'kimo_recount' );
		KIMO_Store::recount();
		wp_safe_redirect( admin_url( 'admin.php?page=' . KIMO_SLUG . '&kimo_msg=counted' ) );
		exit;
	}

	/* ------------------------------------------------------------------ *
	 * Shared bits
	 * ------------------------------------------------------------------ */

	/**
	 * Short success message after a redirect.
	 */
	private static function message() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$msg = isset( $_GET['kimo_msg'] ) ? sanitize_key( wp_unslash( $_GET['kimo_msg'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( isset( $_GET['settings-updated'] ) ) {
			$msg = 'saved';
		}
		$texts = array(
			'saved'   => __( 'Settings saved.', 'kapatagan-image-optimizer' ),
			'checked' => __( 'Checked again.', 'kapatagan-image-optimizer' ),
			'counted' => __( 'Counts updated.', 'kapatagan-image-optimizer' ),
		);
		if ( isset( $texts[ $msg ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $texts[ $msg ] ) . '</p></div>';
		}
	}

	/**
	 * Page header.
	 *
	 * @param string $title Screen name.
	 * @param string $lead  One sentence about the screen.
	 */
	private static function header( $title, $lead ) {
		echo '<div class="wrap kimo-wrap">';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		echo '<p class="kimo-lead">' . esc_html( $lead ) . '</p>';
		self::message();
	}

	/**
	 * Support card (Overview and Settings only).
	 */
	private static function support_card() {
		?>
		<div class="kimo-card kimo-support">
			<h2><?php esc_html_e( 'Enjoying Kapatagan Image Optimizer?', 'kapatagan-image-optimizer' ); ?></h2>
			<p><?php esc_html_e( 'It\'s free, with no paid version and no ads. If it helps your site, you can buy us a coffee. It keeps the updates coming!', 'kapatagan-image-optimizer' ); ?></p>
			<p>
				<?php esc_html_e( 'Need help or found a problem?', 'kapatagan-image-optimizer' ); ?>
				<a href="<?php echo esc_url( 'https://kapatagan.dev/' ); ?>" target="_blank" rel="noopener">kapatagan.dev</a>
				&middot;
				<a href="<?php echo esc_url( 'mailto:support@kapatagan.dev' ); ?>">support@kapatagan.dev</a>
			</p>
			<p><a class="kimo-coffee" href="<?php echo esc_url( 'https://buymeacoffee.com/pinoygaming' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( '☕ Buy me a coffee', 'kapatagan-image-optimizer' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Profile pill.
	 *
	 * @param string $id Profile id.
	 * @return string HTML.
	 */
	private static function profile_pill( $id ) {
		return '<span class="kimo-pill kimo-pill-' . esc_attr( $id ) . '">' . esc_html( KIMO_Profile::label( $id ) ) . '</span>';
	}

	/**
	 * "Yes, with GD and Imagick" style text for a format.
	 *
	 * @param array  $env    Environment.
	 * @param string $format 'webp' or 'avif'.
	 * @return string
	 */
	private static function format_support_text( $env, $format ) {
		$labels  = self::engine_labels();
		$engines = array();
		if ( ! empty( $env[ 'gd_' . $format ] ) ) {
			$engines[] = $labels['gd'];
		}
		if ( ! empty( $env[ 'imagick_' . $format ] ) ) {
			$engines[] = $labels['imagick'];
		}
		if ( ! $engines ) {
			return __( 'No, not on this server', 'kapatagan-image-optimizer' );
		}
		/* translators: %s: list of engine names, e.g. "GD, Imagick" */
		return sprintf( __( 'Yes, with %s', 'kapatagan-image-optimizer' ), implode( ', ', $engines ) );
	}

	/**
	 * Hosting type in plain words.
	 *
	 * @param string $type Hosting type id.
	 * @return array Label and explanation.
	 */
	private static function hosting_text( $type ) {
		$texts = array(
			'overloaded'  => array( __( 'Very busy server', 'kapatagan-image-optimizer' ), __( 'Your server was already working hard before we started. We\'ll go gently so your visitors don\'t notice.', 'kapatagan-image-optimizer' ) ),
			'shared'      => array( __( 'Shared hosting', 'kapatagan-image-optimizer' ), __( 'Your site shares a server with other sites, with set limits for each one.', 'kapatagan-image-optimizer' ) ),
			'busy-shared' => array( __( 'Big shared server', 'kapatagan-image-optimizer' ), __( 'A powerful machine that is shared with other work, so we keep a steady pace.', 'kapatagan-image-optimizer' ) ),
			'own-server'  => array( __( 'Your own server (or a quiet one)', 'kapatagan-image-optimizer' ), __( 'Looks like a VPS or a server with room to spare.', 'kapatagan-image-optimizer' ) ),
			'own-server-busy' => array( __( 'Your own server (VPS), fairly busy', 'kapatagan-image-optimizer' ), __( 'Looks like a VPS that is already busy with your site\'s own traffic, so we keep a steady pace.', 'kapatagan-image-optimizer' ) ),
			'unknown'     => array( __( 'Not sure', 'kapatagan-image-optimizer' ), __( 'Your host hides some details. That\'s fine: the speed test tells us what we need.', 'kapatagan-image-optimizer' ) ),
		);
		return isset( $texts[ $type ] ) ? $texts[ $type ] : $texts['unknown'];
	}

	/* ------------------------------------------------------------------ *
	 * Overview
	 * ------------------------------------------------------------------ */

	/**
	 * Overview screen.
	 */
	public static function screen_overview() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$counters = KIMO_Store::counters();
		$state    = KIMO_Inventory::state();
		$env      = KIMO_Environment::get();
		$bench    = KIMO_Benchmark::get();
		$profile  = KIMO_Profile::active();
		$others   = KIMO_Plugin::other_optimizers();
		$health   = KIMO_Inventory::background_health();
		$settings = KIMO_Plugin::settings();
		$standby  = KIMO_Optimizer::on_standby();
		$alert    = KIMO_Space::alert();
		$free     = KIMO_Space::free();
		$size     = function ( $bytes ) {
			return $bytes > 0 ? size_format( (int) $bytes, 1 ) : '0 MB';
		};

		self::header( __( 'Overview', 'kapatagan-image-optimizer' ), __( 'How your images are doing, and what the plugin has found so far.', 'kapatagan-image-optimizer' ) );

		if ( $alert ) :
			?>
			<div class="kimo-callout kimo-callout-warn">
				<p><strong><?php echo esc_html( KIMO_Space::reason_text( isset( $alert['reason'] ) ? $alert['reason'] : 'low-space', $alert['free'] ) ); ?></strong>
				<?php esc_html_e( 'Free up space, raise the limit, or turn off backups in Settings. Nothing was changed on images that were skipped.', 'kapatagan-image-optimizer' ); ?>
				</p>
			</div>
			<?php
		endif;

		if ( $standby ) :
			?>
			<div class="kimo-callout kimo-callout-warn">
				<p><strong>
				<?php
				/* translators: %s: plugin names, e.g. "Robin Image Optimizer" */
				echo esc_html( sprintf( __( '%s is also active, so optimizing new uploads is on standby.', 'kapatagan-image-optimizer' ), implode( ', ', $others ) ) );
				?>
				</strong>
				<?php esc_html_e( 'Two optimizers working on the same image would compress it twice. You can still try single images with "Optimize now" in the Media Library. When you\'re ready to switch, turn the other plugin off.', 'kapatagan-image-optimizer' ); ?></p>
			</div>
			<?php
		elseif ( empty( $settings['optimize_uploads'] ) ) :
			?>
			<div class="kimo-callout kimo-callout-info">
				<p><?php esc_html_e( 'Optimizing new uploads is turned off in Settings. You can still use "Optimize now" in the Media Library, or Optimize library.', 'kapatagan-image-optimizer' ); ?></p>
			</div>
			<?php
		endif;
		?>

		<div class="kimo-tiles">
			<div class="kimo-tile"><span class="kimo-tile-num" data-kimo="found"><?php echo esc_html( number_format_i18n( (int) $counters['total'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'Images found', 'kapatagan-image-optimizer' ); ?></span></div>
			<div class="kimo-tile"><span class="kimo-tile-num" data-kimo="pending"><?php echo esc_html( number_format_i18n( (int) $counters['pending'] + (int) $counters['queued'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'Waiting to be optimized', 'kapatagan-image-optimizer' ); ?></span></div>
			<div class="kimo-tile"><span class="kimo-tile-num" data-kimo="done"><?php echo esc_html( number_format_i18n( (int) $counters['done'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'Optimized', 'kapatagan-image-optimizer' ); ?></span></div>
			<div class="kimo-tile kimo-tile-good"><span class="kimo-tile-num" data-kimo="saved"><?php echo esc_html( $size( $counters['saved_bytes'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'Disk space saved', 'kapatagan-image-optimizer' ); ?></span></div>
			<?php if ( (int) $counters['missing'] > 0 ) : ?>
				<div class="kimo-tile kimo-tile-warn"><span class="kimo-tile-num" data-kimo="missing"><?php echo esc_html( number_format_i18n( (int) $counters['missing'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'Missing files', 'kapatagan-image-optimizer' ); ?></span></div>
			<?php endif; ?>
		</div>
		<?php if ( (int) $counters['missing'] > 0 ) : ?>
			<p class="kimo-help kimo-missing-note"><?php esc_html_e( 'Missing files: images listed in your media library whose file is no longer on the server (for example, deleted to save space). They are skipped. Posts that still show them will have a broken image.', 'kapatagan-image-optimizer' ); ?></p>
		<?php endif; ?>

		<?php if ( (int) $counters['done'] > 0 ) : ?>
			<div class="kimo-card">
				<h2><?php esc_html_e( 'Savings', 'kapatagan-image-optimizer' ); ?></h2>
				<?php
				$was    = (int) $counters['done_before'];
				$after  = $was - (int) $counters['saved_bytes'];
				$served = (int) $counters['served_bytes'];
				$pct    = function ( $a, $b ) {
					return $b > 0 ? number_format_i18n( round( 100 - 100 * $a / $b ) ) : '0';
				};
				?>
				<ul class="kimo-facts">
					<li><strong><?php esc_html_e( 'Optimized images, before:', 'kapatagan-image-optimizer' ); ?></strong> <?php echo esc_html( $size( $was ) ); ?></li>
					<li><strong><?php esc_html_e( 'Same images now (same JPEG/PNG files):', 'kapatagan-image-optimizer' ); ?></strong>
					<?php
					/* translators: 1: size, 2: percent */
					echo esc_html( sprintf( __( '%1$s (%2$s%% smaller)', 'kapatagan-image-optimizer' ), $size( $after ), $pct( $after, $was ) ) );
					?>
					</li>
					<li><strong><?php esc_html_e( 'What a modern browser downloads:', 'kapatagan-image-optimizer' ); ?></strong>
					<?php
					if ( 'off' === KIMO_Delivery::mode() ) {
						esc_html_e( 'Serving WebP/AVIF is off in Settings, so visitors get the JPEG/PNG files above.', 'kapatagan-image-optimizer' );
					} else {
						/* translators: 1: size, 2: percent */
						echo esc_html( sprintf( __( '%1$s with WebP/AVIF (%2$s%% less)', 'kapatagan-image-optimizer' ), $size( $served ), $pct( $served, $was ) ) );
					}
					?>
					</li>
				</ul>
				<p class="kimo-help"><?php esc_html_e( 'Counts every size of each image. The WebP/AVIF copies and any backups take extra disk space; see Disk space below.', 'kapatagan-image-optimizer' ); ?></p>
			</div>

			<div class="kimo-card" id="kimo-check">
				<h2><?php esc_html_e( 'Serving to visitors', 'kapatagan-image-optimizer' ); ?></h2>
				<p>
				<?php
				$modes = array(
					'picture' => __( 'On, with picture tags.', 'kapatagan-image-optimizer' ),
					'off'     => __( 'Off. Visitors get the JPEG/PNG files.', 'kapatagan-image-optimizer' ),
				);
				echo esc_html( $modes[ KIMO_Delivery::mode() ] );
				?>
				</p>
				<?php if ( KIMO_Delivery::rules_present() ) : ?>
					<div class="kimo-callout kimo-callout-warn"><p><?php esc_html_e( 'Server rewrite rules from an earlier version of this plugin are still in uploads/.htaccess, and the plugin couldn\'t remove them (the file isn\'t writable). They may send WebP/AVIF copies the plugin can\'t check. Remove the lines between "# BEGIN Kapatagan Image Optimizer" and "# END Kapatagan Image Optimizer" in that file, or make it writable; the plugin tries again daily.', 'kapatagan-image-optimizer' ); ?></p></div>
				<?php endif; ?>
				<?php
				if ( KIMO_Delivery::on_hold() ) :
					?>
					<p class="kimo-help kimo-warn"><?php esc_html_e( 'Serving WebP/AVIF copies is paused: a copy that must not be served could not be removed or blocked (database or file permission problem). Visitors get the JPEG/PNG. Serving resumes after a full check of the uploads folder finds nothing unprotected. The check runs in the background and starts daily on its own.', 'kapatagan-image-optimizer' ); ?></p>
					<?php
					$rec_state = KIMO_Optimizer::reconcile_state();
					$rec_last  = get_option( 'kimo_reconcile_last' );
					if ( $rec_state ) :
						?>
						<p class="kimo-help">
							<?php
							/* translators: %s: number of WebP/AVIF copies checked so far */
							echo esc_html( sprintf( __( 'Checking the uploads folder: %s copies checked so far.', 'kapatagan-image-optimizer' ), number_format_i18n( (int) $rec_state['checked'] ) ) );
							?>
						</p>
					<?php else : ?>
						<?php if ( is_array( $rec_last ) && (int) $rec_last['left'] > 0 ) : ?>
							<p class="kimo-help kimo-warn">
								<?php
								/* translators: %s: number of copies */
								echo esc_html( sprintf( __( 'The last check found %s copies (or folders) that could not be checked, blocked or removed. Check file permissions in your uploads folder, then run the check again.', 'kapatagan-image-optimizer' ), number_format_i18n( (int) $rec_last['left'] ) ) );
								?>
							</p>
						<?php endif; ?>
						<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kimo_resume_serving' ), 'kimo_resume_serving' ) ); ?>"><?php esc_html_e( 'Check now and resume', 'kapatagan-image-optimizer' ); ?></a></p>
					<?php endif; ?>
					<?php
				endif;
				if ( 'off' !== KIMO_Delivery::mode() && ! KIMO_Store::stale_ok() ) :
					?>
					<p class="kimo-help kimo-warn"><?php esc_html_e( 'The plugin can\'t read its list of copies that must not be served (database table missing or not readable). To stay safe, no WebP/AVIF copies are served until it can. Deactivating and reactivating the plugin creates the table again; if this stays, ask your host about database permissions.', 'kapatagan-image-optimizer' ); ?></p>
					<?php
				endif;
				$legacy_n   = KIMO_Optimizer::legacy_count();
				$reverifying = is_array( get_option( KIMO_Optimizer::REVERIFY_OPT ) );
				if ( $reverifying ) :
					?>
					<p class="kimo-help"><?php esc_html_e( 'Re-verifying older images in the background. Their WebP/AVIF copies are served again as each one is done.', 'kapatagan-image-optimizer' ); ?></p>
				<?php elseif ( $legacy_n > 0 ) : ?>
					<p class="kimo-help kimo-warn">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of images */
								_n( '%s image was optimized by an earlier version, before fingerprints were kept. Its WebP/AVIF copies are not served, because the plugin can\'t prove they still match the file.', '%s images were optimized by an earlier version, before fingerprints were kept. Their WebP/AVIF copies are not served, because the plugin can\'t prove they still match the files.', $legacy_n, 'kapatagan-image-optimizer' ),
								number_format_i18n( $legacy_n )
							)
						);
						?>
					</p>
					<p class="kimo-help"><?php esc_html_e( 'If you have not replaced these image files since they were optimized, re-verify them: the plugin records their current files and serves their copies again. Restoring them will still ask for confirmation.', 'kapatagan-image-optimizer' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kimo_reverify' ), 'kimo_reverify' ) ); ?>" onclick="return window.confirm( <?php echo esc_attr( wp_json_encode( __( 'Only continue if these image files were not replaced since they were optimized. A replaced file would be served with an old WebP/AVIF copy. Re-verify now?', 'kapatagan-image-optimizer' ) ) ); ?> );"><?php esc_html_e( 'Re-verify older images', 'kapatagan-image-optimizer' ); ?></a></p>
				<?php endif; ?>
				<div class="kimo-field">
					<label for="kimo-check-url"><?php esc_html_e( 'Check a page', 'kapatagan-image-optimizer' ); ?></label>
					<input type="url" id="kimo-check-url" class="regular-text" value="<?php echo esc_attr( home_url( '/' ) ); ?>">
					<button type="button" class="button" data-kimo-check="1"><?php esc_html_e( 'Check', 'kapatagan-image-optimizer' ); ?></button>
					<p class="kimo-help"><?php esc_html_e( 'Paste the address of a post. Shows which images visitors get as AVIF, WebP or JPEG/PNG, and how much lighter they are.', 'kapatagan-image-optimizer' ); ?></p>
					<div data-kimo="check-out" class="kimo-check-out"></div>
				</div>
			</div>
		<?php endif; ?>

		<?php if ( (int) $counters['queued'] > 0 ) : ?>
			<div class="kimo-card" id="kimo-queue">
				<h2><?php esc_html_e( 'New uploads', 'kapatagan-image-optimizer' ); ?></h2>
				<p data-kimo="queue-line">
				<?php
				/* translators: %s: number of images */
				echo esc_html( sprintf( _n( '%s new upload is waiting to be optimized. It happens in the background, and faster while this screen is open.', '%s new uploads are waiting to be optimized. It happens in the background, and faster while this screen is open.', (int) $counters['queued'], 'kapatagan-image-optimizer' ), number_format_i18n( (int) $counters['queued'] ) ) );
				?>
				</p>
			</div>
		<?php endif; ?>

		<?php
		$bulk = KIMO_Bulk::state();
		if ( KIMO_Inventory::checked_once() ) :
			$bulk_est = KIMO_Bulk::estimate();
			?>
			<div class="kimo-card">
				<h2><?php esc_html_e( 'Optimize library', 'kapatagan-image-optimizer' ); ?></h2>
				<p><?php echo esc_html( self::bulk_line( $bulk, $bulk_est ) ); ?></p>
				<?php if ( in_array( $bulk['status'], array( 'running', 'paused' ), true ) ) : ?>
					<div class="kimo-progress"><span class="kimo-progress-bar" style="width:<?php echo esc_attr( KIMO_Bulk::percent() ); ?>%"></span></div>
				<?php endif; ?>
				<?php if ( 'done' !== $bulk['status'] && $bulk_est['remaining'] > 0 ) : ?>
					<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . KIMO_SLUG . '-bulk' ) ); ?>"><?php esc_html_e( 'Open Optimize library', 'kapatagan-image-optimizer' ); ?></a></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<div class="kimo-card" id="kimo-inventory" data-status="<?php echo esc_attr( $state['status'] ); ?>">
			<h2><?php esc_html_e( 'Library check', 'kapatagan-image-optimizer' ); ?></h2>
			<p class="kimo-intro"><?php esc_html_e( 'Finds every JPEG and PNG in your media library, a little at a time, so your site stays fast. It only reads; it changes nothing.', 'kapatagan-image-optimizer' ); ?></p>

			<?php if ( 'idle' === $state['status'] ) : ?>
				<p><button type="button" class="button button-primary" data-kimo-action="restart"><?php esc_html_e( 'Start library check', 'kapatagan-image-optimizer' ); ?></button></p>
			<?php else : ?>
				<div class="kimo-progress"><div class="kimo-progress-bar" style="width:<?php echo (int) KIMO_Inventory::percent( $state ); ?>%"></div></div>
				<p class="kimo-status-line" data-kimo="status-line">
					<?php
					if ( 'done' === $state['status'] ) {
						/* translators: 1: number of images, 2: date */
						echo esc_html( sprintf( __( 'Done. Found %1$s images (checked %2$s).', 'kapatagan-image-optimizer' ), number_format_i18n( (int) $counters['total'] ), wp_date( get_option( 'date_format' ), (int) $state['finished'] ) ) );
					} else {
						echo esc_html__( 'Checking your media library…', 'kapatagan-image-optimizer' ) . ' ';
						/* translators: %s: number of images */
						echo esc_html( sprintf( __( '%s images found so far.', 'kapatagan-image-optimizer' ), number_format_i18n( (int) $counters['total'] ) ) );
					}
					?>
				</p>
				<?php if ( 'running' === $state['status'] ) : ?>
					<p class="kimo-help" data-kimo="health-ok" <?php echo 'stuck' === $health ? 'hidden' : ''; ?>><?php esc_html_e( 'This keeps going in the background, even if you close this screen. It goes faster while this screen is open.', 'kapatagan-image-optimizer' ); ?></p>
					<div class="kimo-callout kimo-callout-warn" data-kimo="health-stuck" <?php echo 'stuck' === $health ? '' : 'hidden'; ?>>
						<p><strong><?php esc_html_e( 'Background work isn\'t running on its own.', 'kapatagan-image-optimizer' ); ?></strong>
						<?php esc_html_e( 'This often happens when a firewall (for example a "challenge all visitors" mode) blocks your site from calling itself. The check still works: keep this screen open and it continues from here.', 'kapatagan-image-optimizer' ); ?></p>
					</div>
				<?php else : ?>
					<p class="kimo-actions">
						<button type="button" class="button" data-kimo-action="restart" data-kimo-confirm="1"><?php esc_html_e( 'Check again', 'kapatagan-image-optimizer' ); ?></button>
						<a class="kimo-link" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kimo_recount' ), 'kimo_recount' ) ); ?>"><?php esc_html_e( 'Update counts', 'kapatagan-image-optimizer' ); ?></a>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>

		<div class="kimo-card">
			<h2><?php esc_html_e( 'Disk space', 'kapatagan-image-optimizer' ); ?></h2>
			<p class="kimo-intro"><?php esc_html_e( 'The plugin checks free space before it writes anything, and pauses before your disk gets full.', 'kapatagan-image-optimizer' ); ?></p>
			<ul class="kimo-facts">
				<?php self::space_facts(); ?>
				<li><strong><?php esc_html_e( 'WebP/AVIF copies:', 'kapatagan-image-optimizer' ); ?></strong> <?php echo esc_html( $size( $counters['copies_bytes'] ) ); ?></li>
				<li><strong><?php esc_html_e( 'Backups of originals:', 'kapatagan-image-optimizer' ); ?></strong> <span data-kimo="backups-left"><?php echo esc_html( $size( $counters['backup_bytes'] ) ); ?></span> <?php echo empty( $settings['backups'] ) ? '<span class="kimo-help">' . esc_html__( '(backups are off)', 'kapatagan-image-optimizer' ) . '</span>' : ''; ?>
				<?php
				if ( (int) $settings['backup_days'] > 0 ) {
					/* translators: %d: days */
					echo '<span class="kimo-help">' . esc_html( sprintf( _n( '(deleted after %d day)', '(deleted after %d days)', (int) $settings['backup_days'], 'kapatagan-image-optimizer' ), (int) $settings['backup_days'] ) ) . '</span>';
				}
				?>
				</li>
			</ul>
			<?php if ( (int) $counters['backup_bytes'] > 0 ) : ?>
				<p class="kimo-actions">
					<?php
					$bsum = KIMO_Backups::summary();
					/* translators: 1: size, 2: number of images */
					$confirm = sprintf( __( 'Delete all backups (%1$s, %2$s images)? The images stay optimized, but they can no longer be restored to their originals. This can\'t be undone.', 'kapatagan-image-optimizer' ), $size( $bsum['bytes'] ), number_format_i18n( $bsum['images'] ) );
					?>
					<button type="button" class="button" data-kimo-delete-backups="1" data-confirm="<?php echo esc_attr( $confirm ); ?>"><?php esc_html_e( 'Delete all backups now', 'kapatagan-image-optimizer' ); ?></button>
					<span class="kimo-help" data-kimo="backups-status"></span>
				</p>
			<?php endif; ?>
		</div>

		<div class="kimo-card">
			<h2><?php esc_html_e( 'Your server', 'kapatagan-image-optimizer' ); ?></h2>
			<p class="kimo-intro"><?php esc_html_e( 'The plugin works with whatever your server already has. No upgrade needed.', 'kapatagan-image-optimizer' ); ?></p>
			<ul class="kimo-facts">
				<li><strong><?php esc_html_e( 'Pace:', 'kapatagan-image-optimizer' ); ?></strong> <?php echo self::profile_pill( $profile ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in profile_pill(). ?> <?php echo esc_html( KIMO_Profile::describe( $profile ) ); ?></li>
				<li><strong><?php esc_html_e( 'Makes:', 'kapatagan-image-optimizer' ); ?></strong> <?php echo esc_html( KIMO_Quality::mode_label( KIMO_Quality::avif_mode() ) ); ?></li>
			</ul>
			<p>
				<?php if ( ! $bench || ! KIMO_Quality::get()['calibrated'] ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . KIMO_SLUG . '-server#speed-test' ) ); ?>"><?php esc_html_e( 'Run the speed test', 'kapatagan-image-optimizer' ); ?></a>
					<span class="kimo-help"><?php esc_html_e( 'Takes about a minute. It also tunes picture quality for your server.', 'kapatagan-image-optimizer' ); ?></span>
				<?php else : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . KIMO_SLUG . '-server' ) ); ?>"><?php esc_html_e( 'See the details', 'kapatagan-image-optimizer' ); ?></a>
				<?php endif; ?>
			</p>
		</div>

		<?php
		self::support_card();
		echo '</div>';
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * A switch field.
	 *
	 * @param string $key     Setting key.
	 * @param bool   $checked Current value.
	 * @param string $label   Label (says what happens).
	 * @param string $help    One help line.
	 * @param string $extra   Extra attributes (static strings only).
	 * @param bool   $badge   Show the "Recommended" badge.
	 */
	private static function switch_field( $key, $checked, $label, $help, $extra = '', $badge = false ) {
		$name = KIMO_Plugin::SETTINGS_OPTION . '[' . $key . ']';
		?>
		<div class="kimo-field kimo-switch-field">
			<label class="kimo-switch">
				<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $checked ); ?> <?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute strings from this file only. ?> />
				<span class="kimo-switch-ui" aria-hidden="true"></span>
				<span class="kimo-switch-label"><?php echo esc_html( $label ); ?></span>
			</label>
			<?php if ( $badge ) : ?>
				<span class="kimo-badge"><?php esc_html_e( 'Recommended', 'kapatagan-image-optimizer' ); ?></span>
			<?php endif; ?>
			<p class="kimo-help"><?php echo esc_html( $help ); ?></p>
		</div>
		<?php
	}

	/**
	 * Settings screen.
	 */
	public static function screen_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$settings = KIMO_Plugin::settings();
		$auto     = KIMO_Profile::compute( KIMO_Environment::get(), KIMO_Benchmark::get() );
		$quality  = KIMO_Quality::get();
		$name     = KIMO_Plugin::SETTINGS_OPTION;
		$others   = KIMO_Plugin::other_optimizers();
		$has_avif = '' !== KIMO_Quality::engines()['avif'];
		$quota    = KIMO_Space::quota();
		$est      = KIMO_Bulk::estimate();

		self::header( __( 'Settings', 'kapatagan-image-optimizer' ), __( 'The defaults already work well. Change only what you need, then click Save.', 'kapatagan-image-optimizer' ) );
		?>
		<form method="post" action="options.php" class="kimo-settings">
			<?php settings_fields( 'kimo_settings_group' ); ?>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'New uploads', 'kapatagan-image-optimizer' ); ?></h2>
				<p class="kimo-intro"><?php esc_html_e( 'What happens when you add an image to the media library.', 'kapatagan-image-optimizer' ); ?></p>
				<?php
				self::switch_field( 'optimize_uploads', ! empty( $settings['optimize_uploads'] ), __( 'Make new uploads smaller automatically', 'kapatagan-image-optimizer' ), __( 'Each image (and its sizes) is re-saved smaller under the same name, so links keep working, and WebP/AVIF copies are made next to it.', 'kapatagan-image-optimizer' ), '', true );
				if ( $others ) {
					/* translators: %s: plugin names */
					self::switch_field( 'ignore_others', ! empty( $settings['ignore_others'] ), __( 'Work even though another image optimizer is active', 'kapatagan-image-optimizer' ), sprintf( __( '%s is active. Leave this off until you turn it off, or images may be compressed twice.', 'kapatagan-image-optimizer' ), implode( ', ', $others ) ) );
				}
				self::switch_field( 'webp_uploads', ! empty( $settings['webp_uploads'] ), __( 'Save new JPEG uploads as WebP', 'kapatagan-image-optimizer' ), __( 'Only affects new uploads: the sizes WordPress makes from a new JPEG (thumbnail, medium, large…) are saved as WebP. Images you already have aren\'t changed, so links in existing posts keep working. Note: some email newsletters and older programs can\'t show WebP.', 'kapatagan-image-optimizer' ) );
				?>
			</div>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'Backups', 'kapatagan-image-optimizer' ); ?></h2>
				<?php
				self::switch_field( 'backups', ! empty( $settings['backups'] ), __( 'Keep a backup of each original', 'kapatagan-image-optimizer' ), __( 'Lets you put any image back with "Restore original". Backups are kept in a private folder inside uploads/kapatagan-image-optimizer. Off: originals are replaced for good, which saves the most space.', 'kapatagan-image-optimizer' ), 'data-kimo-confirm-off="1"', true );
				?>
				<div class="kimo-field">
					<label for="kimo-backup-days"><?php esc_html_e( 'Delete backups after', 'kapatagan-image-optimizer' ); ?></label>
					<select id="kimo-backup-days" name="<?php echo esc_attr( $name ); ?>[backup_days]">
						<?php
						$day_choices = array( 0, 7, 14, 30, 90, 180, 365 );
						if ( ! in_array( (int) $settings['backup_days'], $day_choices, true ) ) {
							$day_choices[] = (int) $settings['backup_days'];
							sort( $day_choices );
						}
						foreach ( $day_choices as $d ) :
							/* translators: %d: number of days */
							$label = 0 === $d ? __( 'Never (keep them)', 'kapatagan-image-optimizer' ) : sprintf( _n( '%d day', '%d days', $d, 'kapatagan-image-optimizer' ), $d );
							?>
							<option value="<?php echo esc_attr( $d ); ?>" <?php selected( (int) $settings['backup_days'], $d ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="kimo-badge"><?php esc_html_e( 'Recommended: 30 days', 'kapatagan-image-optimizer' ); ?></span>
					<p class="kimo-help"><?php esc_html_e( 'Counted from the day each image was optimized. Gives you time to check the pictures, then frees the space. Images whose backup is deleted stay optimized but can\'t be restored. Backups less than a day old are never deleted automatically.', 'kapatagan-image-optimizer' ); ?></p>
				</div>
				<?php
				$prot      = KIMO_Optimizer::protection();
				$prot_path = (string) wp_parse_url( wp_upload_dir( null, false )['baseurl'], PHP_URL_PATH );
				$prot_rule = 'location ^~ ' . $prot_path . '/kapatagan-image-optimizer/ { deny all; return 404; }';
				$prot_url  = wp_nonce_url( admin_url( 'admin-post.php?action=kimo_check_protection' ), 'kimo_check_protection' );
				$prot_when = $prot['checked'] ? sprintf(
					/* translators: %s: date and time */
					__( 'Last checked %s.', 'kapatagan-image-optimizer' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $prot['checked'] )
				) : __( 'Not checked yet.', 'kapatagan-image-optimizer' );
				if ( 'public' === $prot['state'] ) :
					?>
					<p class="kimo-help kimo-warn"><?php esc_html_e( 'Your backups can be downloaded by anyone who knows the address. This server doesn\'t apply the plugin\'s .htaccess protection (common with Nginx). Ask your host to deny access to the backups folder, or add a rule like this to the Nginx server block:', 'kapatagan-image-optimizer' ); ?></p>
					<pre class="kimo-code"><?php echo esc_html( $prot_rule ); ?></pre>
					<p class="kimo-help"><?php esc_html_e( 'The path comes from your uploads address. If uploads are served from a CDN or a different folder, ask your host for the right path.', 'kapatagan-image-optimizer' ); ?></p>
				<?php elseif ( 'blocked' === $prot['state'] ) : ?>
					<p class="kimo-help"><?php esc_html_e( 'At the last check, the web server refused a test file in the backups folder while serving a test file from your uploads folder.', 'kapatagan-image-optimizer' ); ?></p>
				<?php else : ?>
					<p class="kimo-help kimo-warn"><?php esc_html_e( 'Could not confirm that the backups folder is blocked from the web. The check needs to reach your uploads folder from this server; a CDN, firewall or blocked loopback can stop it. Ask your host, or add a rule like this to the Nginx server block:', 'kapatagan-image-optimizer' ); ?></p>
					<pre class="kimo-code"><?php echo esc_html( $prot_rule ); ?></pre>
				<?php endif; ?>
				<p class="kimo-help"><?php echo esc_html( $prot_when ); ?> <?php esc_html_e( 'Checked again every day.', 'kapatagan-image-optimizer' ); ?> <a href="<?php echo esc_url( $prot_url ); ?>"><?php esc_html_e( 'Check again', 'kapatagan-image-optimizer' ); ?></a></p>
			</div>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'Serving to visitors', 'kapatagan-image-optimizer' ); ?></h2>
				<p class="kimo-intro"><?php esc_html_e( 'How visitors get the smaller WebP/AVIF copies. Browsers that can\'t show them still get the JPEG or PNG.', 'kapatagan-image-optimizer' ); ?></p>
				<div class="kimo-field">
					<label for="kimo-delivery"><?php esc_html_e( 'Method', 'kapatagan-image-optimizer' ); ?></label>
					<select id="kimo-delivery" name="<?php echo esc_attr( $name ); ?>[delivery]">
						<option value="picture" <?php selected( 'off' !== $settings['delivery'] ); ?>><?php esc_html_e( 'Picture tags (safe with Cloudflare and page caches)', 'kapatagan-image-optimizer' ); ?></option>
						<option value="off" <?php selected( $settings['delivery'], 'off' ); ?>><?php esc_html_e( 'Off (make copies, but don\'t serve them)', 'kapatagan-image-optimizer' ); ?></option>
					</select>
					<span class="kimo-badge"><?php esc_html_e( 'Recommended: Picture tags', 'kapatagan-image-optimizer' ); ?></span>
					<p class="kimo-help"><?php esc_html_e( 'Picture tags: images in posts, widgets and featured images get the best format the browser supports. Image addresses don\'t change, so it works with any cache or CDN. Images set as CSS backgrounds by your theme keep the JPEG.', 'kapatagan-image-optimizer' ); ?></p>
				</div>
			</div>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'WebP and AVIF copies', 'kapatagan-image-optimizer' ); ?></h2>
				<div class="kimo-field">
					<label for="kimo-avif"><?php esc_html_e( 'Copies to make', 'kapatagan-image-optimizer' ); ?></label>
					<select id="kimo-avif" name="<?php echo esc_attr( $name ); ?>[avif]" <?php disabled( ! $has_avif ); ?>>
						<option value="auto" <?php selected( $settings['avif'], 'auto' ); ?>>
							<?php
							$auto_mode = $quality['mode_auto'] ? $quality['mode_auto'] : 'large';
							/* translators: %s: what is made, e.g. "WebP only" */
							echo esc_html( sprintf( _x( 'Automatic (now: %s)', 'AVIF copies setting', 'kapatagan-image-optimizer' ), KIMO_Quality::mode_label( $has_avif ? $auto_mode : 'off' ) ) );
							?>
						</option>
						<?php foreach ( array( 'all', 'large', 'off' ) as $mode ) : ?>
							<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $settings['avif'], $mode ); ?>><?php echo esc_html( KIMO_Quality::mode_label( $mode ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="kimo-badge"><?php esc_html_e( 'Recommended: Automatic', 'kapatagan-image-optimizer' ); ?></span>
					<p class="kimo-help">
					<?php
					echo $has_avif
						? esc_html__( 'Automatic compares how much smaller AVIF is than WebP on your server, and how much longer it takes.', 'kapatagan-image-optimizer' )
						: esc_html__( 'Your server can\'t make AVIF, so WebP copies are made.', 'kapatagan-image-optimizer' );
					?>
					</p>
				</div>
			</div>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'Optimizing your library', 'kapatagan-image-optimizer' ); ?></h2>
				<p class="kimo-intro"><?php esc_html_e( 'When the plugin may work on the images you already have.', 'kapatagan-image-optimizer' ); ?></p>
				<div class="kimo-field">
					<label for="kimo-hours"><?php esc_html_e( 'Hours', 'kapatagan-image-optimizer' ); ?></label>
					<select id="kimo-hours" name="<?php echo esc_attr( $name ); ?>[bulk_hours]">
						<option value="any" <?php selected( $settings['bulk_hours'], 'any' ); ?>><?php esc_html_e( 'Any time', 'kapatagan-image-optimizer' ); ?></option>
						<option value="custom" <?php selected( $settings['bulk_hours'], 'custom' ); ?>><?php esc_html_e( 'Only during these hours', 'kapatagan-image-optimizer' ); ?></option>
					</select>
					<span class="kimo-badge"><?php esc_html_e( 'Recommended: Any time', 'kapatagan-image-optimizer' ); ?></span>
					<p class="kimo-hours-range" <?php echo 'custom' === $settings['bulk_hours'] ? '' : 'hidden'; ?>>
						<label for="kimo-from"><?php esc_html_e( 'From', 'kapatagan-image-optimizer' ); ?></label>
						<select id="kimo-from" name="<?php echo esc_attr( $name ); ?>[bulk_from]">
							<?php for ( $h = 0; $h < 24; $h++ ) : ?>
								<option value="<?php echo esc_attr( $h ); ?>" <?php selected( (int) $settings['bulk_from'], $h ); ?>><?php echo esc_html( wp_date( get_option( 'time_format' ), mktime( $h, 0, 0 ), new DateTimeZone( 'UTC' ) ) ); ?></option>
							<?php endfor; ?>
						</select>
						<label for="kimo-to"><?php esc_html_e( 'to', 'kapatagan-image-optimizer' ); ?></label>
						<select id="kimo-to" name="<?php echo esc_attr( $name ); ?>[bulk_to]">
							<?php for ( $h = 0; $h < 24; $h++ ) : ?>
								<option value="<?php echo esc_attr( $h ); ?>" <?php selected( (int) $settings['bulk_to'], $h ); ?>><?php echo esc_html( wp_date( get_option( 'time_format' ), mktime( $h, 0, 0 ), new DateTimeZone( 'UTC' ) ) ); ?></option>
							<?php endfor; ?>
						</select>
					</p>
					<p class="kimo-help">
					<?php
					/* translators: %s: current site time */
					echo esc_html( sprintf( __( 'Uses your site\'s time (now %s). The plugin already slows down when your server is busy, so most sites can leave this on Any time.', 'kapatagan-image-optimizer' ), wp_date( get_option( 'time_format' ) ) ) );
					?>
					</p>
				</div>
			</div>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'Disk space', 'kapatagan-image-optimizer' ); ?></h2>
				<p class="kimo-intro"><?php esc_html_e( 'WebP/AVIF copies and backups use extra space. The plugin always keeps a safety margin free and pauses before it runs out.', 'kapatagan-image-optimizer' ); ?></p>
				<div class="kimo-field">
					<label for="kimo-budget"><?php esc_html_e( 'Space the plugin may use', 'kapatagan-image-optimizer' ); ?></label>
					<input type="number" id="kimo-budget" min="0" step="0.5" class="small-text" name="<?php echo esc_attr( $name ); ?>[space_budget_gb]" value="<?php echo esc_attr( $settings['space_budget_gb'] ); ?>"> <?php esc_html_e( 'GB', 'kapatagan-image-optimizer' ); ?>
					<span class="kimo-badge">
					<?php
					if ( $quota || ! KIMO_Space::looks_shared() ) {
						esc_html_e( 'Recommended: 0 (no limit)', 'kapatagan-image-optimizer' );
					} else {
						/* translators: %s: number of GB */
						echo esc_html( sprintf( __( 'Suggested: %s GB', 'kapatagan-image-optimizer' ), self::gb( $est['suggest_gb'] ) ) );
					}
					?>
					</span>
					<p class="kimo-help">
					<?php
					/* translators: %s: size used now */
					echo esc_html( sprintf( __( 'For copies and backups together. 0 means no limit besides the safety margin. Used now: %s.', 'kapatagan-image-optimizer' ), KIMO_Space::used() > 0 ? size_format( KIMO_Space::used(), 1 ) : '0 MB' ) );
					echo ' ';
					if ( $quota && $quota['limit'] > 0 ) {
						/* translators: %s: plan size */
						echo esc_html( sprintf( __( 'Your hosting plan\'s limit (%s) was found and is always respected, so 0 is fine.', 'kapatagan-image-optimizer' ), size_format( $quota['limit'] ) ) );
					} elseif ( KIMO_Space::looks_shared() ) {
						esc_html_e( 'On shared hosting the plugin usually can\'t see your plan\'s limit, so set one here. The suggestion is the estimate for your library plus a quarter.', 'kapatagan-image-optimizer' );
					}
					?>
					</p>
				</div>
				<div class="kimo-field">
					<label for="kimo-files-budget"><?php esc_html_e( 'New files the plugin may add', 'kapatagan-image-optimizer' ); ?></label>
					<input type="number" id="kimo-files-budget" min="0" step="1000" class="regular-text kimo-num" name="<?php echo esc_attr( $name ); ?>[files_budget]" value="<?php echo esc_attr( $settings['files_budget'] ); ?>">
					<span class="kimo-badge"><?php esc_html_e( 'Recommended: 0 (no limit)', 'kapatagan-image-optimizer' ); ?></span>
					<p class="kimo-help">
					<?php
					/* translators: 1: files added so far, 2: estimate for the rest */
					echo esc_html( sprintf( __( 'Hosting plans often limit the number of files too (inodes). Each image adds a WebP copy per size, sometimes AVIF, and backups. Added so far: %1$s. Estimate for the rest of your library: about %2$s.', 'kapatagan-image-optimizer' ), number_format_i18n( KIMO_Space::files_used() ), number_format_i18n( $est['add_files'] ) ) );
					if ( $quota && $quota['files_limit'] > 0 ) {
						echo ' ';
						/* translators: %s: file limit */
						echo esc_html( sprintf( __( 'Your hosting plan\'s file limit (%s) was found and is always respected.', 'kapatagan-image-optimizer' ), number_format_i18n( $quota['files_limit'] ) ) );
					}
					?>
					</p>
				</div>
				<?php
				/* translators: %s: email address */
				self::switch_field( 'space_email', ! empty( $settings['space_email'] ), __( 'Email me when space runs low', 'kapatagan-image-optimizer' ), sprintf( __( 'One email to %s each time the plugin pauses for disk space.', 'kapatagan-image-optimizer' ), get_option( 'admin_email' ) ), '', true );
				?>
			</div>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'Pace', 'kapatagan-image-optimizer' ); ?></h2>
				<p class="kimo-intro"><?php esc_html_e( 'How hard the plugin may work on your server.', 'kapatagan-image-optimizer' ); ?></p>
				<div class="kimo-field">
					<label for="kimo-profile"><?php esc_html_e( 'Pace', 'kapatagan-image-optimizer' ); ?></label>
					<select id="kimo-profile" name="<?php echo esc_attr( $name ); ?>[profile]">
						<option value="auto" <?php selected( $settings['profile'], 'auto' ); ?>>
							<?php
							/* translators: %s: profile name, e.g. Standard */
							echo esc_html( sprintf( _x( 'Automatic (now: %s)', 'pace setting', 'kapatagan-image-optimizer' ), KIMO_Profile::label( $auto['auto'] ) ) );
							?>
						</option>
						<?php foreach ( KIMO_Profile::ids() as $id ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $settings['profile'], $id ); ?>><?php echo esc_html( KIMO_Profile::label( $id ) . ' — ' . KIMO_Profile::describe( $id ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="kimo-badge"><?php esc_html_e( 'Recommended: Automatic', 'kapatagan-image-optimizer' ); ?></span>
					<p class="kimo-help"><?php esc_html_e( 'Automatic picks the pace from your server\'s speed test and how busy it is.', 'kapatagan-image-optimizer' ); ?></p>
				</div>
			</div>

			<div class="kimo-card">
				<h2><?php esc_html_e( 'When you delete the plugin', 'kapatagan-image-optimizer' ); ?></h2>
				<?php
				self::switch_field( 'delete_on_uninstall', ! empty( $settings['delete_on_uninstall'] ), __( 'Also delete everything Kapatagan Image Optimizer saved', 'kapatagan-image-optimizer' ), __( 'Removes the plugin\'s records and settings. Your images, their WebP/AVIF copies and the backups folder are kept.', 'kapatagan-image-optimizer' ) );
				?>
			</div>

			<div class="kimo-savebar">
				<?php submit_button( __( 'Save settings', 'kapatagan-image-optimizer' ), 'primary', 'submit', false ); ?>
			</div>
		</form>
		<?php
		self::support_card();
		echo '</div>';
	}

	/* ------------------------------------------------------------------ *
	 * Optimize library
	 * ------------------------------------------------------------------ */

	/**
	 * Optimize library screen.
	 */
	public static function screen_bulk() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$inv      = KIMO_Inventory::state();
		$bulk     = KIMO_Bulk::state();
		$est      = KIMO_Bulk::estimate();
		$c        = KIMO_Store::counters();
		$settings = KIMO_Plugin::settings();
		$others   = KIMO_Plugin::other_optimizers();
		$budget   = KIMO_Space::budget();
		$size     = function ( $bytes ) {
			return $bytes > 0 ? size_format( (int) $bytes, 1 ) : '0 MB';
		};

		self::header( __( 'Optimize library', 'kapatagan-image-optimizer' ), __( 'Make the images you already have smaller, newest first, a little at a time.', 'kapatagan-image-optimizer' ) );

		if ( ! KIMO_Inventory::checked_once() ) {
			echo '<div class="kimo-callout kimo-callout-info"><p>' . esc_html__( 'The library check isn\'t finished yet. Open the Overview and let it finish first, so the plugin knows every image.', 'kapatagan-image-optimizer' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . KIMO_SLUG ) ) . '">' . esc_html__( 'Go to Overview', 'kapatagan-image-optimizer' ) . '</a></p></div></div>';
			return;
		}
		if ( $others ) {
			/* translators: %s: plugin names */
			echo '<div class="kimo-callout kimo-callout-info"><p>' . esc_html( sprintf( __( '%s is also active. That\'s fine for this: images it already compressed are only re-saved if the plugin can still make them at least 10%% smaller at good quality. To avoid double work on new uploads, turn the other optimizer off when you\'re ready.', 'kapatagan-image-optimizer' ), implode( ', ', $others ) ) ) . '</p></div>';
		}
		?>
		<div class="kimo-card kimo-card-wide" id="kimo-bulk" data-status="<?php echo esc_attr( $bulk['status'] ); ?>">
			<h2><?php esc_html_e( 'Progress', 'kapatagan-image-optimizer' ); ?></h2>
			<p class="kimo-bulk-line" data-kimo="bulk-line"><?php echo esc_html( self::bulk_line( $bulk, $est ) ); ?></p>
			<p class="kimo-help" data-kimo="bulk-current"><?php echo esc_html( 'running' === $bulk['status'] ? self::current_line() : '' ); ?></p>
			<div class="kimo-progress"><span class="kimo-progress-bar" data-kimo="bulk-bar" style="width:<?php echo esc_attr( KIMO_Bulk::percent() ); ?>%"></span></div>
			<p class="kimo-help" data-kimo="bulk-eta"><?php echo 'running' === $bulk['status'] ? esc_html( self::eta_text( $est ) ) : ''; ?></p>
			<div class="kimo-tiles">
				<div class="kimo-tile"><span class="kimo-tile-num" data-kimo="bulk-done"><?php echo esc_html( number_format_i18n( (int) $c['done'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'Optimized', 'kapatagan-image-optimizer' ); ?></span></div>
				<div class="kimo-tile"><span class="kimo-tile-num" data-kimo="bulk-remaining"><?php echo esc_html( number_format_i18n( (int) $est['remaining'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'To go', 'kapatagan-image-optimizer' ); ?></span></div>
				<div class="kimo-tile"><span class="kimo-tile-num" data-kimo="bulk-saved"><?php echo esc_html( $size( $c['saved_bytes'] ) ); ?></span><span class="kimo-tile-label"><?php esc_html_e( 'Space saved', 'kapatagan-image-optimizer' ); ?></span></div>
			</div>
			<p class="kimo-actions">
				<button type="button" class="button button-primary" data-kimo-bulk="start" <?php disabled( $est['remaining'] < 1 || 'running' === $bulk['status'] || in_array( KIMO_Backups::restore_state()['status'], array( 'running', 'paused' ), true ) ); ?>>
					<?php echo 'paused' === $bulk['status'] ? esc_html__( 'Resume', 'kapatagan-image-optimizer' ) : esc_html__( 'Start optimizing', 'kapatagan-image-optimizer' ); ?>
				</button>
				<button type="button" class="button" data-kimo-bulk="pause" <?php disabled( 'running' !== $bulk['status'] ); ?>><?php esc_html_e( 'Pause', 'kapatagan-image-optimizer' ); ?></button>
				<button type="button" class="button" data-kimo-bulk="skip" <?php echo null === KIMO_Bulk::current() ? 'hidden' : ''; ?>><?php esc_html_e( 'Skip this image', 'kapatagan-image-optimizer' ); ?></button>
			</p>
			<p class="kimo-help"><?php esc_html_e( 'It keeps going in the background after you leave this screen, and goes faster while the screen is open. You can pause any time.', 'kapatagan-image-optimizer' ); ?></p>
			<?php if ( ! KIMO_Bulk::background_ok() ) : ?>
				<p class="kimo-help kimo-warn"><?php esc_html_e( 'The background part doesn\'t seem to run on this site (WordPress\'s scheduled tasks may be turned off). Keep this screen open to make progress.', 'kapatagan-image-optimizer' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="kimo-card">
			<h2><?php esc_html_e( 'Disk space', 'kapatagan-image-optimizer' ); ?></h2>
			<?php if ( $est['remaining'] > 0 ) : ?>
				<p>
				<?php
				/* translators: 1: size to add, 2: number of new files */
				echo esc_html( sprintf( __( 'This will add about %1$s and about %2$s new files.', 'kapatagan-image-optimizer' ), $size( $est['add_bytes'] ), number_format_i18n( $est['add_files'] ) ) );
				?>
				</p>
			<?php endif; ?>
			<ul class="kimo-facts"><?php self::space_facts( (bool) $est['quota'] || $budget > 0 ); ?></ul>
			<?php if ( false === $est['fits'] ) : ?>
				<p class="kimo-warn"><?php esc_html_e( 'That may not fit. The plugin will pause by itself before space runs out. To fit more: turn off backups, or make WebP copies only.', 'kapatagan-image-optimizer' ); ?></p>
			<?php endif; ?>
			<?php if ( false === $est['files_fit'] ) : ?>
				<p class="kimo-warn"><?php esc_html_e( 'That may be more files than your hosting plan allows. The plugin will pause by itself before the limit. To add fewer files: turn off backups, or make WebP copies only.', 'kapatagan-image-optimizer' ); ?></p>
			<?php endif; ?>
			<?php if ( ! $est['quota'] && $budget <= 0 && KIMO_Space::looks_shared() ) : ?>
				<p class="kimo-callout kimo-callout-warn">
				<?php
				/* translators: %s: suggested limit, e.g. 2 GB */
				echo esc_html( sprintf( __( 'Before you start: set a space limit in Settings so the plugin stays within your hosting plan. Suggested: %s GB.', 'kapatagan-image-optimizer' ), self::gb( $est['suggest_gb'] ) ) );
				?>
				</p>
			<?php endif; ?>
			<p class="kimo-help">
			<?php
			echo esc_html( $settings['backups'] ? __( 'Includes backups of the originals.', 'kapatagan-image-optimizer' ) : __( 'Backups are off, so only the WebP/AVIF copies take space.', 'kapatagan-image-optimizer' ) );
			echo ' ';
			echo esc_html( (int) $c['done'] >= 20 ? __( 'Based on images done so far.', 'kapatagan-image-optimizer' ) : __( 'A first guess; it gets more exact as images are done.', 'kapatagan-image-optimizer' ) );
			?>
			</p>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . KIMO_SLUG . '-settings' ) ); ?>"><?php esc_html_e( 'Change hours, limits or email in Settings', 'kapatagan-image-optimizer' ); ?></a></p>
		</div>

		<?php
		$rst = KIMO_Backups::restore_state();
		if ( (int) $c['done'] > 0 || in_array( $rst['status'], array( 'running', 'paused', 'done' ), true ) ) :
			$rp = self::restore_payload();
			?>
			<div class="kimo-card" id="kimo-restore" data-status="<?php echo esc_attr( $rst['status'] ); ?>">
				<h2><?php esc_html_e( 'Undo: restore all images', 'kapatagan-image-optimizer' ); ?></h2>
				<p><?php esc_html_e( 'Puts every optimized image back as it was and removes the WebP/AVIF copies, a little at a time. Images whose backup was deleted keep their smaller file; only their copies are removed. Optimizing is paused while this runs.', 'kapatagan-image-optimizer' ); ?></p>
				<p class="kimo-bulk-line" data-kimo="restore-line"><?php echo esc_html( $rp['line'] ); ?></p>
				<p class="kimo-actions">
					<?php
					/* translators: %s: number of images */
					$rconfirm = sprintf( __( 'Restore all %s optimized images to their originals and remove their WebP/AVIF copies?', 'kapatagan-image-optimizer' ), number_format_i18n( (int) $c['done'] ) );
					?>
					<button type="button" class="button" data-kimo-restore="start" data-confirm="<?php echo esc_attr( $rconfirm ); ?>" <?php disabled( 'running' === $rst['status'] || (int) $c['done'] < 1 ); ?>><?php echo 'paused' === $rst['status'] ? esc_html__( 'Resume restoring', 'kapatagan-image-optimizer' ) : esc_html__( 'Restore all', 'kapatagan-image-optimizer' ); ?></button>
					<button type="button" class="button" data-kimo-restore="pause" <?php disabled( 'running' !== $rst['status'] ); ?>><?php esc_html_e( 'Pause', 'kapatagan-image-optimizer' ); ?></button>
					<?php if ( in_array( $rst['status'], array( 'paused', 'done' ), true ) ) : ?>
						<button type="button" class="button-link" data-kimo-restore="cancel"><?php echo 'done' === $rst['status'] ? esc_html__( 'Hide', 'kapatagan-image-optimizer' ) : esc_html__( 'Stop restoring', 'kapatagan-image-optimizer' ); ?></button>
					<?php endif; ?>
				</p>
			</div>
		<?php endif; ?>

		<div class="kimo-card">
			<h2><?php esc_html_e( 'How it works', 'kapatagan-image-optimizer' ); ?></h2>
			<ul class="kimo-list">
				<li><?php esc_html_e( 'Newest images first, since readers see them most.', 'kapatagan-image-optimizer' ); ?></li>
				<li><?php esc_html_e( 'Same file names, so every post keeps working.', 'kapatagan-image-optimizer' ); ?></li>
				<li><?php esc_html_e( 'An image is only replaced if it gets at least 10% smaller at good quality.', 'kapatagan-image-optimizer' ); ?></li>
				<li><?php esc_html_e( 'It takes a break when your server gets busy.', 'kapatagan-image-optimizer' ); ?></li>
				<li><?php esc_html_e( 'It pauses before disk space runs out, and tells you.', 'kapatagan-image-optimizer' ); ?></li>
			</ul>
		</div>
		<?php
		echo '</div>';
	}

	/* ------------------------------------------------------------------ *
	 * Your server
	 * ------------------------------------------------------------------ */

	/**
	 * Your server screen.
	 */
	public static function screen_server() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$env      = KIMO_Environment::get();
		$bench    = KIMO_Benchmark::get();
		$auto     = KIMO_Profile::compute( $env, $bench );
		$settings = KIMO_Plugin::settings();
		$labels   = self::engine_labels();
		$hosting  = self::hosting_text( $env['hosting'] );

		self::header( __( 'Your server', 'kapatagan-image-optimizer' ), __( 'What your server can do with images, and how fast it is.', 'kapatagan-image-optimizer' ) );

		$per_core = $env['load_per_core'];
		if ( null === $per_core ) {
			$busy = __( 'Hidden by your host', 'kapatagan-image-optimizer' );
		} else {
			$level = $per_core > 1.0 ? __( 'very busy', 'kapatagan-image-optimizer' ) : ( $per_core > 0.3 ? __( 'somewhat busy', 'kapatagan-image-optimizer' ) : __( 'quiet', 'kapatagan-image-optimizer' ) );
			/* translators: 1: busy level, e.g. quiet, 2: tasks per CPU core */
			$busy = sprintf( __( '%1$s (%2$s tasks waiting per CPU core)', 'kapatagan-image-optimizer' ), $level, number_format_i18n( $per_core, 2 ) );
		}
		$max_time = (int) $env['max_execution_time'];
		$rows     = array(
			array( __( 'Type of hosting', 'kapatagan-image-optimizer' ), $hosting[0], $hosting[1] ),
			array( __( 'Makes WebP', 'kapatagan-image-optimizer' ), self::format_support_text( $env, 'webp' ), '' ),
			array( __( 'Makes AVIF', 'kapatagan-image-optimizer' ), self::format_support_text( $env, 'avif' ), __( 'AVIF files are usually smaller than WebP, but take longer to make.', 'kapatagan-image-optimizer' ) ),
			array( __( 'Imagick', 'kapatagan-image-optimizer' ), $env['imagick_version'] ? $env['imagick_version'] : __( 'Not installed', 'kapatagan-image-optimizer' ), __( 'An image engine that usually makes smaller AVIF files than GD.', 'kapatagan-image-optimizer' ) ),
			array( __( 'Memory for PHP', 'kapatagan-image-optimizer' ), (int) $env['memory_limit_bytes'] > 0 ? (string) $env['memory_limit'] : __( 'No limit', 'kapatagan-image-optimizer' ), __( 'How much memory one request may use. Big photos need more.', 'kapatagan-image-optimizer' ) ),
			/* translators: %d: seconds */
			array( __( 'Time limit per request', 'kapatagan-image-optimizer' ), $max_time > 0 ? sprintf( _n( '%d second', '%d seconds', $max_time, 'kapatagan-image-optimizer' ), $max_time ) : __( 'No limit', 'kapatagan-image-optimizer' ), '' ),
			array( __( 'CPU cores', 'kapatagan-image-optimizer' ), $env['cpu_cores'] ? number_format_i18n( (int) $env['cpu_cores'] ) : __( 'Hidden by your host', 'kapatagan-image-optimizer' ), '' ),
			array( __( 'How busy it was', 'kapatagan-image-optimizer' ), $busy, __( 'Measured before the plugin did any work.', 'kapatagan-image-optimizer' ) ),
			/* translators: %s: pixels, e.g. 2560 */
			array( __( 'Very large photos', 'kapatagan-image-optimizer' ), $env['wp_scaled_limit'] > 0 ? sprintf( __( 'WordPress shows a smaller copy (up to %s px wide)', 'kapatagan-image-optimizer' ), number_format_i18n( (int) $env['wp_scaled_limit'] ) ) : __( 'WordPress keeps the full size', 'kapatagan-image-optimizer' ), __( 'We optimize the copy your visitors actually see.', 'kapatagan-image-optimizer' ) ),
		);
		?>
		<div class="kimo-card kimo-card-wide">
			<h2><?php esc_html_e( 'What we found', 'kapatagan-image-optimizer' ); ?></h2>
			<table class="widefat striped kimo-table">
				<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $row[0] ); ?></th>
						<td><strong><?php echo esc_html( $row[1] ); ?></strong><?php echo $row[2] ? '<br><span class="kimo-help">' . esc_html( $row[2] ) . '</span>' : ''; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kimo-actions">
				<input type="hidden" name="action" value="kimo_env_refresh" />
				<?php wp_nonce_field( 'kimo_env_refresh' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Check again', 'kapatagan-image-optimizer' ); ?></button>
				<span class="kimo-help">
				<?php
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Last checked %s.', 'kapatagan-image-optimizer' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $env['checked_at'] ) ) );
				?>
				</span>
			</form>
		</div>

		<div class="kimo-card kimo-card-wide" id="speed-test">
			<h2><?php esc_html_e( 'Speed test', 'kapatagan-image-optimizer' ); ?></h2>
			<p class="kimo-intro"><?php esc_html_e( 'Converts a test picture the plugin makes (1600 × 1067) with each engine on your server, times it, then tunes picture quality. It takes about a minute and doesn\'t touch your images.', 'kapatagan-image-optimizer' ); ?></p>
			<p class="kimo-actions">
				<button type="button" class="button button-primary" data-kimo-action="bench"><?php echo $bench ? esc_html__( 'Run the speed test again', 'kapatagan-image-optimizer' ) : esc_html__( 'Run the speed test', 'kapatagan-image-optimizer' ); ?></button>
				<span class="kimo-help" data-kimo="bench-status"></span>
			</p>
			<table class="widefat striped kimo-table" data-kimo="bench-table" <?php echo $bench ? '' : 'hidden'; ?>>
				<thead>
					<tr>
						<th><?php esc_html_e( 'Engine', 'kapatagan-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Makes', 'kapatagan-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Time', 'kapatagan-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'File is smaller by', 'kapatagan-image-optimizer' ); ?></th>
						<th><?php esc_html_e( 'Note', 'kapatagan-image-optimizer' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php
				if ( $bench ) {
					$chosen = KIMO_Quality::engines();
					foreach ( $bench['results'] as $r ) {
						// "Best" = the engine the quality tuning chose (smallest file that still looks right).
						$is_best = '' === $r['error'] && isset( $chosen[ $r['format'] ] ) && $chosen[ $r['format'] ] === $r['engine'];
						echo '<tr>';
						echo '<td>' . esc_html( isset( $labels[ $r['engine'] ] ) ? $labels[ $r['engine'] ] : $r['engine'] ) . '</td>';
						echo '<td>' . esc_html( strtoupper( $r['format'] ) ) . '</td>';
						echo '<td>' . ( '' === $r['error'] ? esc_html( number_format_i18n( (float) $r['seconds'], 2 ) . ' s' ) : '&ndash;' ) . '</td>';
						echo '<td>' . ( null !== $r['saving_pct'] ? esc_html( number_format_i18n( (float) $r['saving_pct'], 1 ) . '%' ) : '&ndash;' ) . '</td>';
						if ( '' !== $r['error'] ) {
							echo '<td><span class="kimo-bad">' . esc_html__( 'Didn\'t work on this server', 'kapatagan-image-optimizer' ) . '</span></td>';
						} elseif ( $is_best ) {
							echo '<td><span class="kimo-pill kimo-pill-good">' . esc_html__( 'Best', 'kapatagan-image-optimizer' ) . '</span></td>';
						} else {
							echo '<td></td>';
						}
						echo '</tr>';
					}
				}
				?>
				</tbody>
			</table>
			<?php if ( $bench ) : ?>
				<p class="kimo-help">
				<?php
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Tested %s. The test picture is made the same way each time, so you can compare runs on this server.', 'kapatagan-image-optimizer' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $bench['ran_at'] ) ) );
				?>
				</p>
			<?php endif; ?>
		</div>

		<?php $quality = KIMO_Quality::get(); ?>
		<div class="kimo-card kimo-card-wide" id="picture-quality">
			<h2><?php esc_html_e( 'Picture quality', 'kapatagan-image-optimizer' ); ?></h2>
			<?php if ( empty( $quality['calibrated'] ) ) : ?>
				<p class="kimo-intro"><?php esc_html_e( 'Not tuned yet. Run the speed test: it also picks quality settings that look the same on every server. Until then, safe standard settings are used.', 'kapatagan-image-optimizer' ); ?></p>
			<?php else : ?>
				<p class="kimo-intro"><?php esc_html_e( 'The same quality number looks different on different servers, so we tuned it on yours: each format uses the smallest setting (and the best engine) that still looks the same, and your JPEGs keep an even stricter standard because they replace the original.', 'kapatagan-image-optimizer' ); ?></p>
				<table class="widefat striped kimo-table">
					<tbody>
						<tr><th scope="row"><?php esc_html_e( 'WebP copies', 'kapatagan-image-optimizer' ); ?></th><td>
							<?php
							/* translators: 1: quality number, 2: percent smaller */
							echo esc_html( sprintf( __( 'Quality %1$d · sample photo %2$s%% smaller', 'kapatagan-image-optimizer' ), (int) $quality['webp'], number_format_i18n( (float) $quality['webp_saving'], 1 ) ) );
							?>
						</td></tr>
						<?php if ( null !== $quality['avif_saving'] ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'AVIF copies', 'kapatagan-image-optimizer' ); ?></th><td>
							<?php
							/* translators: 1: quality number, 2: percent smaller */
							echo esc_html( sprintf( __( 'Quality %1$d · sample photo %2$s%% smaller', 'kapatagan-image-optimizer' ), (int) $quality['avif'], number_format_i18n( (float) $quality['avif_saving'], 1 ) ) );
							?>
						</td></tr>
						<?php endif; ?>
						<?php if ( null !== $quality['jpeg_saving'] ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Your JPEGs, re-saved', 'kapatagan-image-optimizer' ); ?></th><td>
							<?php
							/* translators: 1: quality number, 2: percent smaller */
							echo esc_html( sprintf( __( 'Quality %1$d · sample photo %2$s%% smaller', 'kapatagan-image-optimizer' ), (int) $quality['jpeg'], number_format_i18n( (float) $quality['jpeg_saving'], 1 ) ) );
							?>
							<br><span class="kimo-help"><?php esc_html_e( 'An image is only replaced when it gets at least 10% smaller; otherwise it\'s left exactly as it was.', 'kapatagan-image-optimizer' ); ?></span>
						</td></tr>
						<?php endif; ?>
						<tr><th scope="row"><?php esc_html_e( 'Copies made', 'kapatagan-image-optimizer' ); ?></th><td>
							<strong><?php echo esc_html( KIMO_Quality::mode_label( KIMO_Quality::avif_mode() ) ); ?></strong>
							<?php if ( null !== $quality['avif_saving'] && null !== $quality['webp_saving'] ) : ?>
								<br><span class="kimo-help">
								<?php
								/* translators: %s: percentage points */
								echo esc_html( sprintf( __( 'On your server, AVIF is %s percentage points smaller than WebP.', 'kapatagan-image-optimizer' ), number_format_i18n( (float) $quality['avif_saving'] - (float) $quality['webp_saving'], 1 ) ) );
								?>
								</span>
							<?php endif; ?>
						</td></tr>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<div class="kimo-card kimo-card-wide">
			<h2><?php esc_html_e( 'Pace', 'kapatagan-image-optimizer' ); ?></h2>
			<p>
				<?php echo self::profile_pill( $auto['auto'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in profile_pill(). ?>
				<?php echo esc_html( KIMO_Profile::describe( $auto['auto'] ) ); ?>
			</p>
			<p><strong><?php esc_html_e( 'Why:', 'kapatagan-image-optimizer' ); ?></strong></p>
			<ul class="kimo-reasons">
				<?php foreach ( $auto['reasons'] as $reason ) : ?>
					<li><?php echo esc_html( $reason ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( 'auto' !== $settings['profile'] ) : ?>
				<p class="kimo-help">
				<?php
				/* translators: %s: profile name */
				echo esc_html( sprintf( __( 'You chose %s in Settings, so that pace is used instead.', 'kapatagan-image-optimizer' ), KIMO_Profile::label( $settings['profile'] ) ) );
				?>
				</p>
			<?php endif; ?>
		</div>

		<?php
		$tips = self::server_tips( $env, $bench );
		if ( $tips ) :
			?>
			<div class="kimo-card kimo-card-wide">
				<h2><?php esc_html_e( 'Could your server do more?', 'kapatagan-image-optimizer' ); ?></h2>
				<p class="kimo-intro"><?php esc_html_e( 'Optional. Everything works without these changes; they only make it faster or the files smaller.', 'kapatagan-image-optimizer' ); ?></p>
				<ul class="kimo-tips">
					<?php foreach ( $tips as $tip ) : ?>
						<li><strong><?php echo esc_html( $tip[0] ); ?></strong> <?php echo esc_html( $tip[1] ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php
		endif;

		echo '</div>';
	}

	/**
	 * Optional advice for the server.
	 *
	 * @param array      $env   Environment.
	 * @param array|null $bench Benchmark.
	 * @return array[] Each: title, explanation.
	 */
	private static function server_tips( $env, $bench ) {
		$tips = array();
		if ( empty( $env['imagick_avif'] ) && ( ! empty( $env['gd_avif'] ) || ! empty( $env['gd_webp'] ) ) ) {
			$tips[] = array(
				__( 'Ask your host to turn on Imagick.', 'kapatagan-image-optimizer' ),
				__( 'On our test servers, Imagick made AVIF files noticeably smaller than GD at about the same speed.', 'kapatagan-image-optimizer' ),
			);
		}
		$mem = (int) $env['memory_limit_bytes'];
		if ( $mem > 0 && $mem < 512 * 1048576 ) {
			$tips[] = array(
				__( 'Raise PHP memory to 512 MB.', 'kapatagan-image-optimizer' ),
				__( 'Lets the plugin convert bigger photos with GD. On cPanel: MultiPHP INI Editor, memory_limit.', 'kapatagan-image-optimizer' ),
			);
		}
		return $tips;
	}
}
