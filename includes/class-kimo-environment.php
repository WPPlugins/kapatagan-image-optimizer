<?php
/**
 * Works out what this server can do for image conversion.
 *
 * Runs on activation and when the user clicks "Check again", never on normal page views.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server capability detection.
 */
class KIMO_Environment {

	const OPTION = 'kimo_environment';

	/**
	 * Saved environment, detecting it first if needed.
	 *
	 * @return array
	 */
	public static function get() {
		$env = get_option( self::OPTION );
		if ( ! is_array( $env ) || empty( $env['checked_at'] ) ) {
			$env = self::refresh();
		}
		return $env;
	}

	/**
	 * Detect again and save.
	 *
	 * @return array
	 */
	public static function refresh() {
		$env = self::detect();
		update_option( self::OPTION, $env, false );
		return $env;
	}

	/**
	 * Is a PHP function available (exists and not disabled by the host)?
	 *
	 * @param string $name Function name.
	 * @return bool
	 */
	public static function fn_enabled( $name ) {
		if ( ! function_exists( $name ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		return ! in_array( $name, $disabled, true );
	}

	/**
	 * PHP memory_limit in bytes (-1 = no limit).
	 *
	 * @return int
	 */
	public static function memory_limit_bytes() {
		$bytes = function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : -1;
		/**
		 * Memory limit the plugin plans with (bytes, -1 = none).
		 *
		 * @param int $bytes Bytes.
		 */
		return (int) apply_filters( 'kimo_memory_limit_bytes', $bytes );
	}

	/**
	 * Number of CPU cores, when the host lets us see it.
	 *
	 * @return int|null
	 */
	private static function cpu_cores() {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may block this path.
		if ( @is_readable( '/proc/cpuinfo' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Local system file.
			$info = @file_get_contents( '/proc/cpuinfo' );
			if ( $info ) {
				$n = preg_match_all( '/^processor\s*:/m', $info );
				if ( $n ) {
					return (int) $n;
				}
			}
		}
		return null; // Hidden by the host. The plugin runs no programs to find out.
	}

	/**
	 * Load average (1, 5, 15 minutes), when available.
	 *
	 * @return float[]|null
	 */
	public static function load_avg() {
		$out = null;
		if ( self::fn_enabled( 'sys_getloadavg' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- May fail on some hosts.
			$load = @sys_getloadavg();
			if ( is_array( $load ) && isset( $load[0] ) ) {
				$out = array_map( 'floatval', $load );
			}
		}
		/**
		 * Filters the server load average (1, 5, 15 minutes), or null if unknown.
		 *
		 * @param float[]|null $out Load averages.
		 */
		return apply_filters( 'kimo_load_avg', $out );
	}

	/**
	 * Does an engine support a format?
	 *
	 * @param string $engine 'gd' or 'imagick'.
	 * @param string $format 'webp' or 'avif'.
	 * @return bool
	 */
	public static function engine_supports( $engine, $format ) {
		return self::engine_claims( $engine, $format ) && self::engine_writes( $engine, $format );
	}

	/**
	 * Does the engine say it supports a format?
	 *
	 * @param string $engine 'gd' or 'imagick'.
	 * @param string $format 'webp' or 'avif'.
	 * @return bool
	 */
	private static function engine_claims( $engine, $format ) {
		if ( 'gd' === $engine ) {
			if ( ! extension_loaded( 'gd' ) ) {
				return false;
			}
			if ( 'avif' === $format ) {
				$info = function_exists( 'gd_info' ) ? gd_info() : array();
				return function_exists( 'imageavif' ) && ! empty( $info['AVIF Support'] );
			}
			return function_exists( 'imagewebp' );
		}
		if ( 'imagick' === $engine ) {
			if ( ! extension_loaded( 'imagick' ) || ! class_exists( 'Imagick' ) ) {
				return false;
			}
			try {
				return (bool) Imagick::queryFormats( strtoupper( $format ) );
			} catch ( Exception $e ) {
				return false;
			}
		}
		return false;
	}

	/**
	 * Can the engine really write the format? Some builds list AVIF but have
	 * no encoder, so we make a tiny 16×16 test image in memory.
	 *
	 * @param string $engine 'gd' or 'imagick'.
	 * @param string $format 'webp' or 'avif'.
	 * @return bool
	 */
	private static function engine_writes( $engine, $format ) {
		try {
			if ( 'imagick' === $engine ) {
				$im = new Imagick();
				$im->newImage( 16, 16, new ImagickPixel( '#3366cc' ) );
				$im->setImageFormat( $format );
				$blob = $im->getImageBlob();
				$im->clear();
				return strlen( $blob ) > 0;
			}
			$im = imagecreatetruecolor( 16, 16 );
			ob_start();
			$ok = ( 'avif' === $format ) ? imageavif( $im, null, 60, 8 ) : imagewebp( $im, null, 80 );
			$blob = ob_get_clean();
			imagedestroy( $im );
			return $ok && strlen( (string) $blob ) > 0;
		} catch ( Throwable $e ) {
			if ( ob_get_level() ) {
				ob_end_clean();
			}
			return false;
		}
	}

	/**
	 * Detect everything.
	 *
	 * @return array
	 */
	public static function detect() {
		$cores = self::cpu_cores();
		$load  = self::load_avg();

		$imagick_version = '';
		$imagick_threads = null;
		if ( class_exists( 'Imagick' ) ) {
			try {
				$v               = Imagick::getVersion();
				$imagick_version = isset( $v['versionString'] ) ? (string) $v['versionString'] : '';
				// Keep just "ImageMagick 7.1.2-36"; drop the build details and web address.
				if ( preg_match( '/ImageMagick\s+[0-9][0-9.\-]*/', $imagick_version, $m ) ) {
					$imagick_version = trim( $m[0] );
				}
				$imagick_threads = (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_THREAD );
			} catch ( Exception $e ) {
				$imagick_version = '';
			}
		}

		$signals = array();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may block these checks.
		if ( @is_dir( '/usr/share/cagefs' ) || @file_exists( '/proc/lve/list' ) || @is_dir( '/var/cagefs' ) ) {
			$signals[] = 'cloudlinux';
		}
		if ( ini_get( 'open_basedir' ) ) {
			$signals[] = 'open_basedir';
		}
		// cPanel: the server folder, or a .cpanel folder in the account's home (e.g. /home/user/.cpanel).
		$home = preg_match( '#^(/home\d*/[^/]+)/#', wp_normalize_path( ABSPATH ), $m ) ? $m[1] : '';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may block these checks.
		if ( @is_dir( '/usr/local/cpanel' ) || ( '' !== $home && @is_dir( $home . '/.cpanel' ) ) ) {
			$signals[] = 'cpanel';
		}

		$per_core = ( $load && $cores ) ? round( $load[0] / $cores, 2 ) : null;

		$env = array(
			'checked_at'         => time(),
			'php'                => PHP_VERSION,
			'php_sapi'           => PHP_SAPI,
			'server_software'    => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'memory_limit'       => (string) ini_get( 'memory_limit' ),
			'memory_limit_bytes' => self::memory_limit_bytes(),
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
			'cpu_cores'          => $cores,
			'load_avg'           => $load,
			'load_per_core'      => $per_core,
			'gd_webp'            => self::engine_supports( 'gd', 'webp' ),
			'gd_avif'            => self::engine_supports( 'gd', 'avif' ),
			'imagick_webp'       => self::engine_supports( 'imagick', 'webp' ),
			'imagick_avif'       => self::engine_supports( 'imagick', 'avif' ),
			'imagick_version'    => $imagick_version,
			'imagick_threads'    => $imagick_threads,
			'signals'            => $signals,
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, read to match the size at which WordPress scales big uploads.
			'wp_scaled_limit'    => (int) apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 ),
		);

		$env['hosting'] = self::guess_hosting( $env );
		return $env;
	}

	/**
	 * A plain-words guess at the type of hosting.
	 *
	 * @param array $env Detected environment.
	 * @return string 'shared', 'busy-shared', 'overloaded', 'own-server', 'own-server-busy' or 'unknown'.
	 */
	private static function guess_hosting( $env ) {
		$per_core = $env['load_per_core'];
		$cores    = (int) $env['cpu_cores'];

		if ( null !== $per_core && $per_core > 1.0 ) {
			return 'overloaded';
		}
		if ( in_array( 'cloudlinux', $env['signals'], true ) ) {
			return 'shared';
		}
		if ( null !== $per_core && $per_core > 0.3 && $cores >= 12 ) {
			return 'busy-shared';
		}
		if ( $cores >= 2 && null !== $per_core ) {
			return ( $per_core > 0.3 ) ? 'own-server-busy' : 'own-server';
		}
		return 'unknown';
	}

	/**
	 * Best available engine for a format, in our preference order.
	 *
	 * @param array  $env    Environment.
	 * @param string $format 'webp' or 'avif'.
	 * @return string Engine id or ''.
	 */
	public static function best_engine( $env, $format ) {
		if ( 'avif' === $format ) {
			if ( ! empty( $env['imagick_avif'] ) ) {
				return 'imagick';
			}
			return ! empty( $env['gd_avif'] ) ? 'gd' : '';
		}
		if ( ! empty( $env['gd_webp'] ) ) {
			return 'gd';
		}
		return ! empty( $env['imagick_webp'] ) ? 'imagick' : '';
	}
}
