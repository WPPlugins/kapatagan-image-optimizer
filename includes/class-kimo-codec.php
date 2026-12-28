<?php
/**
 * Reading and writing images with GD, Imagick or command-line converters,
 * plus a simple "how close does it look to the original" score.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Image codec helper.
 */
class KIMO_Codec {

	const AVIF_SPEED = 6;

	/**
	 * Load an image into memory with GD or Imagick.
	 *
	 * @param string $engine 'gd' or 'imagick'.
	 * @param string $path   File path.
	 * @return array|null { engine, res, w, h, mime } or null when it can't be read.
	 */
	public static function load( $engine, $path ) {
		$info = getimagesize( $path );
		if ( ! $info ) {
			return null;
		}
		$mime = $info['mime'];
		if ( 'imagick' === $engine && class_exists( 'Imagick' ) ) {
			try {
				$im = new Imagick( $path );
				if ( method_exists( $im, 'autoOrient' ) ) {
					$im->autoOrient();
				} elseif ( method_exists( $im, 'autoOrientImage' ) ) {
					$im->autoOrientImage();
				}
				return array(
					'engine' => 'imagick',
					'res'    => $im,
					'w'      => (int) $info[0],
					'h'      => (int) $info[1],
					'mime'   => $mime,
				);
			} catch ( Exception $e ) {
				return null;
			}
		}
		if ( 'image/png' === $mime ) {
			$im = imagecreatefrompng( $path );
			if ( $im ) {
				imagealphablending( $im, false );
				imagesavealpha( $im, true );
			}
		} elseif ( 'image/jpeg' === $mime ) {
			$im = imagecreatefromjpeg( $path );
			if ( $im ) {
				$im = self::orient_gd( $im, self::orientation( $path ) );
			}
		} else {
			$im = false;
		}
		if ( ! $im ) {
			return null;
		}
		return array(
			'engine' => 'gd',
			'res'    => $im,
			'w'      => imagesx( $im ),
			'h'      => imagesy( $im ),
			'mime'   => $mime,
		);
	}

	/**
	 * Free a loaded image.
	 *
	 * @param array|null $img Loaded image.
	 */
	public static function free( $img ) {
		if ( ! $img ) {
			return;
		}
		if ( 'imagick' === $img['engine'] ) {
			$img['res']->clear();
		} elseif ( $img['res'] instanceof GdImage || is_resource( $img['res'] ) ) {
			imagedestroy( $img['res'] );
		}
	}

	/**
	 * Write a loaded image (or, for command-line engines, convert the source file).
	 *
	 * @param string     $engine  'gd' or 'imagick'.
	 * @param array|null $img     Loaded image (gd/imagick), or null for command-line engines.
	 * @param string     $src     Source file path (used by command-line engines).
	 * @param string     $format  'jpeg', 'png', 'webp' or 'avif'.
	 * @param int        $quality 1–100 (ignored for PNG).
	 * @param string     $out     Output path.
	 * @return bool
	 */
	public static function encode( $engine, $img, $src, $format, $quality, $out ) {
		$quality = max( 1, min( 100, (int) $quality ) );
		try {
			switch ( $engine ) {
				case 'gd':
					if ( ! $img || 'gd' !== $img['engine'] ) {
						return false;
					}
					$im = $img['res'];
					if ( 'jpeg' === $format ) {
						imageinterlace( $im, true );
						return imagejpeg( $im, $out, $quality );
					}
					if ( 'png' === $format ) {
						return imagepng( $im, $out, 9 );
					}
					if ( 'webp' !== $format && 'avif' !== $format ) {
						return false;
					}
					if ( ! function_exists( 'webp' === $format ? 'imagewebp' : 'imageavif' ) ) {
						return false;
					}
					// WebP/AVIF need a full-colour image; palette PNGs get a full-colour copy (alpha kept).
					$copy = null;
					if ( ! imageistruecolor( $im ) ) {
						$copy = imagecreatetruecolor( imagesx( $im ), imagesy( $im ) );
						imagealphablending( $copy, false );
						imagesavealpha( $copy, true );
						imagefill( $copy, 0, 0, imagecolorallocatealpha( $copy, 0, 0, 0, 127 ) );
						imagecopy( $copy, $im, 0, 0, 0, 0, imagesx( $im ), imagesy( $im ) );
					}
					$use = $copy ? $copy : $im;
					$ok  = 'webp' === $format ? imagewebp( $use, $out, $quality ) : imageavif( $use, $out, $quality, self::AVIF_SPEED );
					if ( $copy ) {
						imagedestroy( $copy );
					}
					return $ok;

				case 'imagick':
					if ( ! $img || 'imagick' !== $img['engine'] ) {
						return false;
					}
					$im = clone $img['res'];
					// Remove camera details but keep the colour profile, so colours don't shift.
					$profiles = $im->getImageProfiles( 'icc', true );
					$im->stripImage();
					if ( ! empty( $profiles['icc'] ) ) {
						$im->profileImage( 'icc', $profiles['icc'] );
					}
					$im->setImageFormat( $format );
					if ( 'png' === $format ) {
						$im->setOption( 'png:compression-level', '9' );
					} else {
						// Some ImageMagick builds read one setting, some the other.
						$im->setImageCompressionQuality( $quality );
						$im->setCompressionQuality( $quality );
						if ( 'webp' === $format ) {
							$im->setOption( 'webp:lossless', 'false' );
						}
					}
					if ( 'jpeg' === $format ) {
						$im->setInterlaceScheme( Imagick::INTERLACE_JPEG );
					}
					$ok = $im->writeImage( $out );
					$im->clear();
					return (bool) $ok;
			}
		} catch ( Throwable $e ) {
			return false;
		}
		return false;
	}

	/**
	 * Load any image file (JPEG, PNG, WebP, AVIF) as a GD image, for comparing.
	 *
	 * @param string $path File path.
	 * @return GdImage|resource|null
	 */
	/**
	 * Write a smaller copy of a large JPEG or PNG, for making WebP/AVIF copies from.
	 * Uses GD only, so the full-size image is never handed to Imagick.
	 *
	 * @param string $src  Source file.
	 * @param string $dest Destination (.jpg or .png, chosen by the caller).
	 * @param int    $max  Longest side in pixels.
	 * @return bool
	 */
	public static function downscale( $src, $dest, $max ) {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			return false;
		}
		$info = getimagesize( $src );
		if ( ! $info ) {
			return false;
		}
		$png = ( IMAGETYPE_PNG === $info[2] );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed decode is handled below.
		$im  = $png ? @imagecreatefrompng( $src ) : @imagecreatefromjpeg( $src );
		if ( ! $im ) {
			return false;
		}
		if ( ! $png ) {
			$im = self::orient_gd( $im, self::orientation( $src ) );
		}
		$w     = imagesx( $im );
		$h     = imagesy( $im );
		$scale = min( 1, $max / max( 1, max( $w, $h ) ) );
		$nw    = max( 1, (int) round( $w * $scale ) );
		$nh    = max( 1, (int) round( $h * $scale ) );
		$out   = imagecreatetruecolor( $nw, $nh );
		if ( $png ) {
			imagealphablending( $out, false );
			imagesavealpha( $out, true );
		}
		imagecopyresampled( $out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h );
		$ok = $png ? imagepng( $out, $dest, 6 ) : imagejpeg( $out, $dest, 92 );
		imagedestroy( $out );
		imagedestroy( $im );
		clearstatcache( true, $dest );
		return $ok && file_exists( $dest ) && filesize( $dest ) > 0;
	}

	/**
	 * EXIF orientation of a JPEG (1 = upright, or unknown).
	 *
	 * @param string $path File path.
	 * @return int
	 */
	public static function orientation( $path ) {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return 1;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Many files have no readable EXIF block.
		$exif = @exif_read_data( $path );
		return ( is_array( $exif ) && isset( $exif['Orientation'] ) ) ? (int) $exif['Orientation'] : 1;
	}

	/**
	 * Turn a GD image upright according to its EXIF orientation.
	 *
	 * @param resource|\GdImage $im          Image.
	 * @param int                $orientation EXIF orientation 1-8.
	 * @return resource|\GdImage
	 */
	public static function orient_gd( $im, $orientation ) {
		$new = $im;
		switch ( (int) $orientation ) {
			case 2:
				imageflip( $im, IMG_FLIP_HORIZONTAL );
				break;
			case 3:
				$new = imagerotate( $im, 180, 0 );
				break;
			case 4:
				imageflip( $im, IMG_FLIP_VERTICAL );
				break;
			case 5:
				$new = imagerotate( $im, -90, 0 );
				if ( $new ) {
					imageflip( $new, IMG_FLIP_HORIZONTAL );
				}
				break;
			case 6:
				$new = imagerotate( $im, -90, 0 );
				break;
			case 7:
				$new = imagerotate( $im, 90, 0 );
				if ( $new ) {
					imageflip( $new, IMG_FLIP_HORIZONTAL );
				}
				break;
			case 8:
				$new = imagerotate( $im, 90, 0 );
				break;
		}
		if ( $new && $new !== $im ) {
			imagedestroy( $im );
			return $new;
		}
		return $im;
	}

	public static function to_gd( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file we just wrote.
		$data = file_get_contents( $path );
		if ( false === $data ) {
			return null;
		}
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			return null; // GD isn't installed: callers fall back to a default profile.
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- GD may not read every format; we try Imagick next.
		$im = @imagecreatefromstring( $data );
		if ( $im ) {
			return $im;
		}
		if ( class_exists( 'Imagick' ) ) {
			try {
				$ik = new Imagick( $path );
				$ik->setImageFormat( 'png' );
				$im = imagecreatefromstring( $ik->getImageBlob() );
				$ik->clear();
				return $im ? $im : null;
			} catch ( Exception $e ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * How close an image looks to the original, as a PSNR score in dB on brightness
	 * (higher = closer). Both are shrunk to 600 px wide first, which is fast and
	 * matches how differences show on screen.
	 *
	 * @param GdImage|resource $ref  Original.
	 * @param GdImage|resource $test Converted.
	 * @return float
	 */
	public static function similarity( $ref, $test ) {
		$w  = 600;
		$h  = max( 1, (int) round( imagesy( $ref ) * $w / max( 1, imagesx( $ref ) ) ) );
		$a  = imagescale( $ref, $w, $h, IMG_BILINEAR_FIXED );
		$b  = imagescale( $test, $w, $h, IMG_BILINEAR_FIXED );
		$se = 0.0;
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				$p   = imagecolorat( $a, $x, $y );
				$q   = imagecolorat( $b, $x, $y );
				$ya  = 0.299 * ( ( $p >> 16 ) & 0xFF ) + 0.587 * ( ( $p >> 8 ) & 0xFF ) + 0.114 * ( $p & 0xFF );
				$yb  = 0.299 * ( ( $q >> 16 ) & 0xFF ) + 0.587 * ( ( $q >> 8 ) & 0xFF ) + 0.114 * ( $q & 0xFF );
				$d   = $ya - $yb;
				$se += $d * $d;
			}
		}
		imagedestroy( $a );
		imagedestroy( $b );
		$mse = $se / ( $w * $h );
		return $mse <= 0 ? 99.0 : round( 10 * log10( ( 255 * 255 ) / $mse ), 2 );
	}
}
