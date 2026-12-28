<?php
/**
 * Picks quality settings so pictures look the same on every server.
 *
 * The same "quality 60" gives different results on different servers (we saw
 * 77% vs 87% smaller from two Imagick builds, and one Imagick build that
 * ignores WebP quality altogether). So during the speed test we convert the
 * sample photo at a few quality levels, score how close each one looks to the
 * original, and keep the lowest setting that reaches a fixed visual target:
 * - WebP/AVIF copies: 40 dB (GD's WebP at quality 80 scores 40.5 on the sample);
 * - JPEGs re-saved in place: a stricter 42 dB and never below quality 75,
 *   because that file replaces the original.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Quality calibration and AVIF mode.
 */
class KIMO_Quality {

	const OPTION     = 'kimo_quality';
	const RUN_OPTION = 'kimo_quality_run';
	const WEBP_Q      = 80;
	const TARGET_COPY = 40.0; // dB, WebP/AVIF copies.
	const TARGET_JPEG = 42.0; // dB, JPEG/PNG re-saved in place.

	/**
	 * Saved quality settings (with safe defaults before calibration).
	 *
	 * @return array
	 */
	public static function get() {
		$defaults = array(
			'calibrated'  => false,
			'target'      => null,
			'webp'        => self::WEBP_Q,
			'avif'        => 60,
			'jpeg'        => 82,
			'webp_saving' => null,
			'avif_saving' => null,
			'jpeg_saving' => null,
			'mode_auto'   => null,
			'engine_webp' => '',
			'engine_avif' => '',
			'engine_jpeg' => '',
			'at'          => 0,
		);
		$saved    = get_option( self::OPTION, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Engines that can make a format here: from the speed test when it has run
	 * (only engines that actually worked), otherwise from what the server reports.
	 *
	 * @param string $format 'webp', 'avif' or 'jpeg'.
	 * @return string[]
	 */
	public static function candidates_for( $format ) {
		if ( 'jpeg' === $format ) {
			$list = array();
			if ( class_exists( 'Imagick' ) ) {
				$list[] = 'imagick';
			}
			if ( extension_loaded( 'gd' ) ) {
				$list[] = 'gd';
			}
			return $list;
		}
		$bench = KIMO_Benchmark::get();
		if ( $bench ) {
			$list = array();
			foreach ( $bench['results'] as $r ) {
				// Only engines this version uses (results saved by 1.0.4 or earlier may list command-line tools).
				if ( $r['format'] === $format && '' === $r['error'] && in_array( $r['engine'], array( 'gd', 'imagick' ), true ) ) {
					$list[] = $r['engine'];
				}
			}
			return array_values( array_unique( $list ) );
		}
		$best = KIMO_Environment::best_engine( KIMO_Environment::get(), $format );
		return $best ? array( $best ) : array();
	}

	/**
	 * Which engine to use for each format on this server: the one picked by the
	 * quality calibration, otherwise the first that works.
	 *
	 * @return array { webp, avif, jpeg } engine ids ('' when not available).
	 */
	public static function engines() {
		$q   = self::get();
		$out = array();
		foreach ( array( 'webp', 'avif', 'jpeg' ) as $format ) {
			$list   = self::candidates_for( $format );
			$picked = isset( $q[ 'engine_' . $format ] ) ? (string) $q[ 'engine_' . $format ] : '';
			if ( '' !== $picked && in_array( $picked, $list, true ) ) {
				$out[ $format ] = $picked;
			} else {
				$out[ $format ] = $list ? (string) $list[0] : '';
			}
		}

		/**
		 * Engines used for each format (e.g. to force GD for testing).
		 *
		 * @param array $engines { webp, avif, jpeg }.
		 */
		return (array) apply_filters( 'kimo_engines', $out );
	}

	/**
	 * Steps of the calibration, in order.
	 *
	 * @return string[]
	 */
	public static function steps() {
		$steps = array();
		foreach ( array( 'webp', 'avif', 'jpeg' ) as $format ) {
			if ( self::candidates_for( $format ) ) {
				$steps[] = $format;
			}
		}
		return $steps;
	}

	/**
	 * Quality levels tried for each format.
	 *
	 * @param string $format Format.
	 * @return int[]
	 */
	private static function candidates( $format ) {
		$c = array(
			'webp' => array( 70, 75, 80, 85, 90 ),
			'avif' => array( 35, 45, 55, 65, 75 ),
			'jpeg' => array( 75, 78, 82, 86, 90 ),
		);
		return $c[ $format ];
	}

	/**
	 * Run one calibration step (one AJAX request each).
	 *
	 * @param string $step 'webp', 'avif' or 'jpeg'.
	 * @return array Result for the step.
	 */
	public static function run_step( $step ) {
		$run = get_option( self::RUN_OPTION );
		$run = is_array( $run ) ? $run : array();
		if ( ! in_array( $step, self::steps(), true ) ) {
			return array( 'error' => 'not-available' );
		}
		if ( KIMO_Environment::fn_enabled( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Only where the host allows it: measuring picture quality on a large image must not be cut off halfway.
			set_time_limit( 120 );
		}

		$src = KIMO_Benchmark::sample_path();
		$dir = KIMO_Benchmark::work_dir();
		$ref = KIMO_Codec::to_gd( $src );
		if ( ! $ref || '' === $dir ) {
			return array( 'error' => 'cannot-read-sample' );
		}
		$src_bytes = (int) filesize( $src );
		$target    = ( 'jpeg' === $step ) ? self::TARGET_JPEG : self::TARGET_COPY;
		$tries     = array();

		foreach ( self::candidates_for( $step ) as $engine ) {
			$img = in_array( $engine, array( 'gd', 'imagick' ), true ) ? KIMO_Codec::load( $engine, $src ) : null;
			foreach ( self::candidates( $step ) as $q ) {
				$out = $dir . '/cal-' . wp_generate_password( 8, false ) . '.' . $step;
				$ok  = KIMO_Codec::encode( $engine, $img, $src, $step, $q, $out );
				if ( $ok && file_exists( $out ) ) {
					$test = KIMO_Codec::to_gd( $out );
					if ( $test ) {
						$tries[] = array(
							'engine' => $engine,
							'q'      => $q,
							'score'  => KIMO_Codec::similarity( $ref, $test ),
							'bytes'  => (int) filesize( $out ),
						);
						imagedestroy( $test );
					}
				}
				if ( file_exists( $out ) ) {
					wp_delete_file( $out );
				}
			}
			KIMO_Codec::free( $img );
		}
		imagedestroy( $ref );

		if ( ! $tries ) {
			return array( 'error' => 'encode-failed' );
		}

		// Smallest file that reaches the quality target, across every engine.
		// If none reaches it, the closest-looking one.
		$pick = null;
		foreach ( $tries as $t ) {
			if ( $t['score'] >= $target && ( null === $pick || $t['bytes'] < $pick['bytes'] ) ) {
				$pick = $t;
			}
		}
		if ( null === $pick ) {
			foreach ( $tries as $t ) {
				if ( null === $pick || $t['score'] > $pick['score'] ) {
					$pick = $t;
				}
			}
		}
		$pick['met'] = $pick['score'] >= $target;
		$pick['saving'] = round( 100 - ( 100 * $pick['bytes'] / max( 1, $src_bytes ) ), 1 );
		$run[ $step ]   = $pick;
		update_option( self::RUN_OPTION, $run, false );
		return $pick;
	}

	/**
	 * Save the calibration and decide whether AVIF is worth it.
	 *
	 * @return array Saved settings.
	 */
	public static function finish() {
		$run = get_option( self::RUN_OPTION );
		$run = is_array( $run ) ? $run : array();
		$q   = self::get();
		if ( ! empty( $run['webp'] ) || ! empty( $run['jpeg'] ) ) {
			$q['calibrated'] = true;
			$q['target']     = self::TARGET_COPY;
			foreach ( array( 'webp', 'avif', 'jpeg' ) as $format ) {
				$q[ 'engine_' . $format ] = ! empty( $run[ $format ] ) ? $run[ $format ]['engine'] : '';
			}
			if ( ! empty( $run['webp'] ) ) {
				$q['webp']        = (int) $run['webp']['q'];
				$q['webp_saving'] = $run['webp']['saving'];
			}
			if ( ! empty( $run['avif'] ) ) {
				$q['avif']        = (int) $run['avif']['q'];
				$q['avif_saving'] = $run['avif']['saving'];
			} else {
				$q['avif_saving'] = null;
			}
			if ( ! empty( $run['jpeg'] ) ) {
				$q['jpeg']        = (int) $run['jpeg']['q'];
				$q['jpeg_saving'] = $run['jpeg']['saving'];
			}
			$q['mode_auto'] = self::decide_mode( $q );
			$q['at']        = time();
			update_option( self::OPTION, $q, false );
		}
		delete_option( self::RUN_OPTION );
		return $q;
	}

	/**
	 * Is AVIF worth it here? Compares how much smaller AVIF is than WebP.
	 *
	 * @param array $q Quality settings.
	 * @return string 'all', 'large' or 'off'.
	 */
	public static function decide_mode( $q ) {
		if ( null === $q['avif_saving'] || null === $q['webp_saving'] ) {
			return 'off';
		}
		$extra = (float) $q['avif_saving'] - (float) $q['webp_saving'];
		if ( $extra >= 20 ) {
			return 'all';
		}
		return $extra >= 8 ? 'large' : 'off';
	}

	/**
	 * AVIF mode in use: the user's choice, or the automatic one.
	 *
	 * @return string 'all', 'large' or 'off'.
	 */
	public static function avif_mode() {
		$engines = self::engines();
		if ( '' === $engines['avif'] ) {
			return 'off';
		}
		$choice = KIMO_Plugin::settings()['avif'];
		if ( in_array( $choice, array( 'all', 'large', 'off' ), true ) ) {
			return $choice;
		}
		$q = self::get();
		return $q['mode_auto'] ? $q['mode_auto'] : 'large';
	}

	/**
	 * Plain words for an AVIF mode.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	public static function mode_label( $mode ) {
		$labels = array(
			'all'   => __( 'WebP and AVIF for every size', 'kapatagan-image-optimizer' ),
			'large' => __( 'WebP for every size, AVIF for large images only', 'kapatagan-image-optimizer' ),
			'off'   => __( 'WebP only', 'kapatagan-image-optimizer' ),
		);
		return isset( $labels[ $mode ] ) ? $labels[ $mode ] : $mode;
	}
}
