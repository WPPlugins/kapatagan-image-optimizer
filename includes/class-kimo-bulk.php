<?php
/**
 * Bulk optimizing of the existing media library.
 *
 * - Newest images first (what readers see most).
 * - Small steps within a time budget; resumes where it stopped.
 * - Runs from WP-Cron, and faster while the Optimize library screen is open.
 * - Optional hours (e.g. only at night).
 * - Backs off when the server gets busier than it was before we started, or
 *   when images suddenly take much longer than usual.
 * - Pauses by itself when disk space or the owner's space limit runs out.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bulk optimizer.
 */
class KIMO_Bulk {

	const OPTION    = 'kimo_bulk';
	const CRON_HOOK = 'kimo_bulk_step';

	/**
	 * Current state.
	 *
	 * @return array
	 */
	public static function state() {
		$defaults = array(
			'status'    => 'idle', // idle | running | paused | done.
			'reason'    => '',     // Why paused: user | low-space | budget.
			'started'   => 0,
			'finished'  => 0,
			'processed' => 0,
			'seconds'   => 0.0,    // Total work time.
			'avg'       => 0.0,    // Rolling average seconds per image.
			'backoff'   => 1,      // Multiplies the pause when the server is busy or slow.
			'last_step' => 0,
			'last_cron' => 0,
			'waiting'   => '',     // '' | hours | busy.
		);
		$saved    = get_option( self::OPTION, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Status as saved right now (another request may have paused meanwhile).
	 *
	 * @return array { status, reason }
	 */
	private static function live() {
		wp_cache_delete( self::OPTION, 'options' );
		$saved = get_option( self::OPTION, array() );
		return array(
			'status' => isset( $saved['status'] ) ? $saved['status'] : 'idle',
			'reason' => isset( $saved['reason'] ) ? $saved['reason'] : '',
		);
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
	 * Start (or resume) bulk optimizing.
	 */
	public static function start() {
		if ( in_array( KIMO_Backups::restore_state()['status'], array( 'running', 'paused' ), true ) ) {
			return; // "Restore all" is in progress; optimizing would undo it.
		}
		$state = self::state();
		KIMO_Space::clear_alert();
		KIMO_Space::quota( true ); // Fresh numbers from the host before starting.
		KIMO_Store::requeue_low_space();
		if ( 'idle' === $state['status'] || 'done' === $state['status'] ) {
			$state['started']   = time();
			$state['processed'] = 0;
			$state['seconds']   = 0.0;
			$state['finished']  = 0;
		}
		$state['status']  = 'running';
		$state['reason']  = '';
		$state['backoff'] = 1;
		self::save( $state );
		self::schedule( 5 );
	}

	/**
	 * Pause.
	 *
	 * @param string $reason user | low-space | budget.
	 */
	public static function pause( $reason = 'user' ) {
		$state           = self::state();
		$state['status'] = 'paused';
		$state['reason'] = $reason;
		self::save( $state );
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Schedule the next background step.
	 *
	 * @param int $delay Seconds.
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
		$state              = self::state();
		$state['last_cron'] = time();
		self::save( $state );
		self::step();
	}

	/**
	 * Inside the owner's chosen hours?
	 *
	 * @return bool
	 */
	public static function in_hours() {
		$s = KIMO_Plugin::settings();
		if ( 'custom' !== $s['bulk_hours'] ) {
			return true;
		}
		$from = (int) $s['bulk_from'];
		$to   = (int) $s['bulk_to'];
		$hour = (int) wp_date( 'G' );
		if ( $from === $to ) {
			return true;
		}
		return $from < $to ? ( $hour >= $from && $hour < $to ) : ( $hour >= $from || $hour < $to );
	}

	/**
	 * Is the server much busier than before we started?
	 *
	 * @return bool
	 */
	public static function server_busy() {
		$env   = KIMO_Environment::get();
		$load  = KIMO_Environment::load_avg();
		$cores = (int) $env['cpu_cores'];
		if ( ! $load || ! $cores ) {
			return false; // Can't see the load: rely on image timing instead.
		}
		$now      = $load[0] / $cores;
		$baseline = null === $env['load_per_core'] ? 0.3 : (float) $env['load_per_core'];
		return $now > max( 1.5, $baseline * 2 + 0.5 );
	}

	/**
	 * Do one step of bulk work.
	 *
	 * @param int $max_seconds Optional shorter time budget (the screen asks for short steps so progress shows quickly).
	 * @return array State after the step.
	 */
	public static function step( $max_seconds = 0 ) {
		$state = self::state();
		if ( 'paused' === $state['status'] && ! KIMO_Store::pending_ids( 1 ) && ! KIMO_Store::queued_ids( 1 ) ) {
			$state['status']   = 'done'; // Finished just as it was paused.
			$state['finished'] = time();
			self::save( $state );
		}
		if ( 'running' !== $state['status'] ) {
			return $state;
		}
		$pace = KIMO_Profile::pace( KIMO_Profile::active() );

		if ( ! self::in_hours() ) {
			$state['waiting'] = 'hours';
			self::save( $state );
			self::schedule( 600 );
			return $state;
		}
		if ( self::server_busy() ) {
			$state['waiting'] = 'busy';
			$state['backoff'] = min( 8, (int) $state['backoff'] * 2 );
			self::save( $state );
			self::schedule( (int) $pace['cron_delay'] * (int) $state['backoff'] + 30 );
			return $state;
		}
		$state['waiting'] = '';

		if ( ! KIMO_Lock::acquire( KIMO_Optimizer::LOCK, KIMO_Optimizer::LOCK_SECS ) ) {
			return $state; // An upload or another step is being optimized right now.
		}

		$profile = KIMO_Profile::active();
		$budgets = array(
			'gentle'   => 5,
			'standard' => 15,
			'turbo'    => 30,
		);
		$budget  = isset( $budgets[ $profile ] ) ? $budgets[ $profile ] : 15;
		$limit   = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 ) {
			$budget = min( $budget, max( 5, (int) floor( $limit * 0.25 ) ) );
		}
		if ( $max_seconds > 0 ) {
			$budget = min( $budget, (int) $max_seconds );
		}
		$deadline = microtime( true ) + $budget;

		do {
			// New uploads go first.
			$ids = KIMO_Store::queued_ids( 1 );
			if ( ! $ids ) {
				$ids = KIMO_Store::pending_ids( 1 );
			}
			if ( ! $ids ) {
				$state['status']   = 'done';
				$state['finished'] = time();
				break;
			}
			$t0  = microtime( true );
			// Kept in its own option, not in the run state, so a Pause made meanwhile is never overwritten.
			update_option( 'kimo_current', array( 'id' => (int) $ids[0], 'started' => time() ), false );
			$row = KIMO_Optimizer::optimize( $ids[0] );
			delete_option( 'kimo_current' );
			if ( isset( $row['note'] ) && 'busy' === $row['note'] ) {
				break; // Another operation holds this image; the next step tries again.
			}
			$dt  = microtime( true ) - $t0;
			if ( ! isset( $row['status'] ) || in_array( $row['status'], array( 'pending', 'queued' ), true ) ) {
				// Safety net: never pick the same image forever.
				KIMO_Store::update_row( $ids[0], array( 'status' => 'failed', 'note' => 'no-progress' ) );
			}

			++$state['processed'];
			$state['seconds'] += $dt;
			$slow              = $state['processed'] > 10 && $state['avg'] > 0 && $dt > 3 * $state['avg'];
			$state['avg']      = $state['avg'] > 0 ? ( 0.9 * $state['avg'] + 0.1 * $dt ) : $dt;
			$state['backoff']  = $slow ? min( 8, (int) $state['backoff'] * 2 ) : max( 1, (int) floor( $state['backoff'] / 2 ) );

			$no_room = isset( $row['status'] ) && (
				( 'skipped' === $row['status'] && 'low-space' === $row['note'] )
				|| false !== strpos( (string) $row['note'], 'no-space-partial' )
			);
			if ( $no_room ) {
				$alert           = KIMO_Space::alert();
				$state['status'] = 'paused';
				$state['reason'] = ( $alert && in_array( $alert['reason'], array( 'budget', 'files', 'quota', 'refused' ), true ) ) ? $alert['reason'] : 'low-space';
				break;
			}
			if ( $slow ) {
				break; // Let the server breathe.
			}
			$live = self::live();
			if ( 'running' !== $live['status'] ) {
				break; // Paused from the screen while this step was working.
			}
		} while ( microtime( true ) < $deadline );

		// Never undo a pause that happened while this step was working.
		$live = self::live();
		if ( 'running' === $state['status'] && 'running' !== $live['status'] ) {
			$state['status'] = $live['status'];
			$state['reason'] = $live['reason'];
		}
		$state['last_step'] = time();
		self::save( $state );
		KIMO_Lock::release( KIMO_Optimizer::LOCK );

		if ( 'running' === $state['status'] ) {
			self::schedule( (int) $pace['cron_delay'] * (int) $state['backoff'] );
		}
		return $state;
	}

	/**
	 * The image being worked on right now, for the progress screen.
	 *
	 * @return array|null { id, name, width, height } or null when nothing is in progress.
	 */
	public static function current() {
		$cur = get_option( 'kimo_current', array() );
		if ( ! is_array( $cur ) || empty( $cur['id'] ) || ( time() - (int) $cur['started'] ) > 600 ) {
			return null;
		}
		$id   = (int) $cur['id'];
		$meta = wp_get_attachment_metadata( $id );
		return array(
			'id'      => $id,
			'name'    => (string) basename( (string) get_attached_file( $id ) ),
			'width'   => is_array( $meta ) && ! empty( $meta['width'] ) ? (int) $meta['width'] : 0,
			'height'  => is_array( $meta ) && ! empty( $meta['height'] ) ? (int) $meta['height'] : 0,
			'started' => (int) $cur['started'],
		);
	}

	/**
	 * "Skip this image": mark the image in progress as skipped and move on.
	 * A step that is still running may finish it, but it stays out of the queue.
	 *
	 * @return bool True when an image was skipped.
	 */
	public static function skip_current() {
		$cur = self::current();
		if ( ! $cur ) {
			return false;
		}
		KIMO_Store::update_row( $cur['id'], array( 'status' => 'skipped', 'note' => 'skipped-by-owner' ) );
		delete_option( 'kimo_current' );
		delete_option( KIMO_Optimizer::RUN_PREFIX . (int) $cur['id'] );
		return true;
	}

	/**
	 * Rough seconds of work per image before any real timing exists, from the speed test.
	 *
	 * @return float
	 */
	private static function guess_seconds_per_image() {
		$bench = KIMO_Benchmark::get();
		$per   = 1.2;
		if ( $bench ) {
			$by = array();
			foreach ( $bench['results'] as $r ) {
				if ( '' === $r['error'] ) {
					$by[ $r['engine'] . ':' . $r['format'] ] = (float) $r['seconds'];
				}
			}
			$e    = KIMO_Quality::engines();
			$webp = isset( $by[ $e['webp'] . ':webp' ] ) ? $by[ $e['webp'] . ':webp' ] : 0.4;
			$avif = ( 'off' !== KIMO_Quality::avif_mode() && isset( $by[ $e['avif'] . ':avif' ] ) ) ? $by[ $e['avif'] . ':avif' ] : 0;
			// The speed-test picture is 1600 x 1067 (1.71 MP). A typical image plus its sizes is about
			// 3 MP, so the measured time is scaled up. The JPEG re-save costs about as much as the WebP copy.
			$per = ( 2 * $webp + $avif ) * 1.1 * ( 3.0 / 1.71 );
		}
		return max( 0.2, $per );
	}

	/**
	 * Estimate of time and disk space for the images still to do.
	 *
	 * @return array { remaining, seconds, background_seconds, add_bytes, free, fits, measured }
	 */
	public static function estimate() {
		$c         = KIMO_Store::counters();
		$state     = self::state();
		$remaining = (int) $c['pending'] + (int) $c['queued'];
		$measured  = $state['processed'] >= 10 && $state['avg'] > 0;
		$per       = $measured ? (float) $state['avg'] : self::guess_seconds_per_image();

		$pace     = KIMO_Profile::pace( KIMO_Profile::active() );
		$budgets  = array(
			'gentle'   => 5,
			'standard' => 15,
			'turbo'    => 30,
		);
		$budget   = isset( $budgets[ KIMO_Profile::active() ] ) ? $budgets[ KIMO_Profile::active() ] : 15;
		$duty     = $budget / ( $budget + max( 1, (int) $pace['cron_delay'] ) );
		$work     = $remaining * $per;

		// Disk space: what's still to do, times what each byte has cost so far.
		$total     = max( 1, (int) $c['total'] - (int) $c['missing'] );
		$todo_main = (int) round( (int) $c['orig_bytes'] * $remaining / $total );
		$with_size = $todo_main * 1.6; // The served file plus its sizes.
		$backups   = ! empty( KIMO_Plugin::settings()['backups'] );
		if ( (int) $c['done'] >= 20 && (int) $c['done_before'] > 0 ) {
			$ratio = ( (int) $c['copies_bytes'] + ( $backups ? (int) $c['backup_bytes'] : 0 ) ) / (int) $c['done_before'];
		} else {
			$copy  = 0.5 + array( 'all' => 0.3, 'large' => 0.15, 'off' => 0 )[ KIMO_Quality::avif_mode() ];
			$ratio = $copy + ( $backups ? 1.0 : 0 ); // A backup is a full copy of the original.
		}
		$add  = (int) ( $with_size * $ratio );
		$free = KIMO_Space::free();

		// New files: from images done so far, or a first guess (about 6 files per image:
		// the served file plus its sizes; each gets a WebP copy, sometimes AVIF, and a backup).
		if ( (int) $c['done'] >= 20 && (int) $c['files_added'] > 0 ) {
			$per_image = (int) $c['files_added'] / (int) $c['done'];
		} else {
			$per_image = 6 * ( 1 + array( 'all' => 1, 'large' => 0.3, 'off' => 0 )[ KIMO_Quality::avif_mode() ] + ( $backups ? 0.8 : 0 ) );
		}
		$add_files  = (int) round( $remaining * $per_image );
		$files_free = KIMO_Space::quota_files_free();

		// Suggested space limit: the estimate plus a quarter, rounded up to half a GB, at least 1 GB.
		$suggest = max( 1.0, ceil( ( ( $add + KIMO_Space::used() ) * 1.25 ) / 1073741824 * 2 ) / 2 );

		return array(
			'add_files'          => $add_files,
			'files_free'         => $files_free,
			'files_fit'          => null === $files_free ? null : ( $files_free - $add_files >= max( 1000, (int) ( KIMO_Space::quota()['files_limit'] * 0.02 ) ) ),
			'suggest_gb'         => $suggest,
			'quota'              => KIMO_Space::quota(),
			'remaining'          => $remaining,
			'seconds'            => (int) $work,
			'background_seconds' => (int) ( $work / max( 0.05, $duty ) ),
			'add_bytes'          => $add,
			'free'               => $free,
			'fits'               => null === $free ? null : ( $free - $add >= KIMO_Space::margin() ),
			'measured'           => $measured,
		);
	}

	/**
	 * Progress from 0 to 100.
	 *
	 * @return int
	 */
	public static function percent() {
		$c     = KIMO_Store::counters();
		$work  = (int) $c['done'] + (int) $c['failed'] + (int) $c['skipped'];
		$total = $work + (int) $c['pending'] + (int) $c['queued'];
		return $total > 0 ? (int) floor( 100 * $work / $total ) : 0;
	}

	/**
	 * Is the background side running on its own?
	 *
	 * @return bool
	 */
	public static function background_ok() {
		$state = self::state();
		return 'running' !== $state['status'] || ( $state['last_cron'] && time() - (int) $state['last_cron'] < 900 ) || time() - (int) $state['started'] < 300;
	}
}
