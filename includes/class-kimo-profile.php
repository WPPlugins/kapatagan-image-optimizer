<?php
/**
 * Picks how hard the plugin may work on this server: Gentle, Standard or Turbo.
 *
 * Profile = speed × headroom × limits, not speed alone. A fast machine that is
 * shared with many other sites still gets Standard.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Profile selection.
 */
class KIMO_Profile {

	/**
	 * Profile ids in order.
	 *
	 * @return string[]
	 */
	public static function ids() {
		return array( 'gentle', 'standard', 'turbo' );
	}

	/**
	 * Friendly name.
	 *
	 * @param string $id Profile id.
	 * @return string
	 */
	public static function label( $id ) {
		$labels = array(
			'gentle'   => __( 'Gentle', 'kapatagan-image-optimizer' ),
			'standard' => __( 'Standard', 'kapatagan-image-optimizer' ),
			'turbo'    => __( 'Turbo', 'kapatagan-image-optimizer' ),
		);
		return isset( $labels[ $id ] ) ? $labels[ $id ] : $id;
	}

	/**
	 * One-line description.
	 *
	 * @param string $id Profile id.
	 * @return string
	 */
	public static function describe( $id ) {
		$text = array(
			'gentle'   => __( 'Works slowly with long pauses, so a busy or small server stays fast for your visitors.', 'kapatagan-image-optimizer' ),
			'standard' => __( 'A steady pace with short pauses. Right for most hosting.', 'kapatagan-image-optimizer' ),
			'turbo'    => __( 'Works quickly with hardly any pauses. Only for a strong server with room to spare.', 'kapatagan-image-optimizer' ),
		);
		return isset( $text[ $id ] ) ? $text[ $id ] : '';
	}

	/**
	 * How much work each profile does per step.
	 *
	 * @param string $id Profile id.
	 * @return array
	 */
	public static function pace( $id ) {
		$pace = array(
			'gentle'   => array(
				'inventory_window' => 2000,
				'cron_delay'       => 60,
				'pause_ms'         => 3000,
			),
			'standard' => array(
				'inventory_window' => 5000,
				'cron_delay'       => 20,
				'pause_ms'         => 1000,
			),
			'turbo'    => array(
				'inventory_window' => 10000,
				'cron_delay'       => 5,
				'pause_ms'         => 300,
			),
		);
		return isset( $pace[ $id ] ) ? $pace[ $id ] : $pace['standard'];
	}

	/**
	 * Work out the profile for this server.
	 *
	 * @param array      $env   Environment.
	 * @param array|null $bench Benchmark, or null if the speed test hasn't run.
	 * @return array {
	 *     @type string   $auto        Profile chosen automatically.
	 *     @type string[] $reasons     Why, in plain words.
	 *     @type bool     $provisional True until the speed test has run.
	 * }
	 */
	public static function compute( $env, $bench ) {
		$rank    = array_flip( self::ids() );
		$reasons = array();

		// 1. Speed, from the speed test.
		if ( $bench && ( $bench['best_avif'] || $bench['best_webp'] ) ) {
			if ( $bench['best_avif'] ) {
				$spm  = (float) $bench['best_avif']['s_per_mp'];
				$tier = $spm < 0.4 ? 'turbo' : ( $spm < 1.0 ? 'standard' : 'gentle' );
				/* translators: %s: seconds per megapixel, e.g. 0.35 */
				$reasons[] = sprintf( __( 'Speed test: AVIF takes %s seconds per megapixel on this server.', 'kapatagan-image-optimizer' ), number_format_i18n( $spm, 2 ) );
			} else {
				$spm  = (float) $bench['best_webp']['s_per_mp'];
				$tier = $spm < 0.15 ? 'turbo' : ( $spm < 0.4 ? 'standard' : 'gentle' );
				/* translators: %s: seconds per megapixel, e.g. 0.12 */
				$reasons[] = sprintf( __( 'Speed test: WebP takes %s seconds per megapixel on this server.', 'kapatagan-image-optimizer' ), number_format_i18n( $spm, 2 ) );
			}
			$provisional = false;
		} else {
			$tier        = 'standard';
			$provisional = true;
			$reasons[]   = __( 'The speed test hasn\'t run yet, so this is a safe first guess.', 'kapatagan-image-optimizer' );
		}

		$cap = function ( $max, $why ) use ( &$tier, &$reasons, $rank ) {
			if ( $rank[ $tier ] > $rank[ $max ] ) {
				$tier      = $max;
				$reasons[] = $why;
			}
		};

		// 2. Headroom: how busy the server was before we did anything.
		$per_core = isset( $env['load_per_core'] ) ? $env['load_per_core'] : null;
		if ( null !== $per_core && $per_core > 1.0 ) {
			/* translators: %s: load per CPU core, e.g. 8.6 */
			$cap( 'gentle', sprintf( __( 'Your server was already very busy before we started (%s tasks waiting per CPU core), so we go gently.', 'kapatagan-image-optimizer' ), number_format_i18n( $per_core, 1 ) ) );
		} elseif ( null !== $per_core && $per_core > 0.3 ) {
			$cap( 'standard', __( 'Your server shares its power with other work, so we keep a steady pace instead of Turbo.', 'kapatagan-image-optimizer' ) );
		}

		// 3. Limits.
		$mem = isset( $env['memory_limit_bytes'] ) ? (int) $env['memory_limit_bytes'] : -1;
		if ( $mem > 0 && $mem < 512 * 1048576 ) {
			/* translators: %s: PHP memory limit, e.g. 256M */
			$cap( 'standard', sprintf( __( 'PHP memory is %s. Turbo needs 512 MB or more.', 'kapatagan-image-optimizer' ), $env['memory_limit'] ) );
		}
		$max_time = isset( $env['max_execution_time'] ) ? (int) $env['max_execution_time'] : 0;
		if ( $max_time > 0 && $max_time <= 30 ) {
			/* translators: %d: seconds */
			$cap( 'gentle', sprintf( __( 'Each request may only run for %d seconds, so we work in very small steps.', 'kapatagan-image-optimizer' ), $max_time ) );
		} elseif ( $max_time > 0 && $max_time < 180 ) {
			/* translators: %d: seconds */
			$cap( 'standard', sprintf( __( 'Each request may only run for %d seconds. Turbo needs 3 minutes or more.', 'kapatagan-image-optimizer' ), $max_time ) );
		}
		if ( empty( $env['imagick_avif'] ) ) {
			$cap(
				'standard',
				! empty( $env['imagick_webp'] )
					? __( 'Imagick on this server can\'t make AVIF. Turbo needs Imagick with AVIF.', 'kapatagan-image-optimizer' )
					: __( 'This server converts images with GD only. Turbo needs Imagick with AVIF.', 'kapatagan-image-optimizer' )
			);
		}

		return array(
			'auto'        => $tier,
			'reasons'     => $reasons,
			'provisional' => $provisional,
		);
	}

	/**
	 * The profile in use: the user's choice, or the automatic one.
	 *
	 * @return string
	 */
	public static function active() {
		$settings = KIMO_Plugin::settings();
		if ( in_array( $settings['profile'], self::ids(), true ) ) {
			return $settings['profile'];
		}
		$result = self::compute( KIMO_Environment::get(), KIMO_Benchmark::get() );
		return $result['auto'];
	}
}
