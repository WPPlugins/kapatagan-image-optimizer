<?php
/**
 * Serving the WebP/AVIF copies to visitors.
 *
 * Picture mode (default): images from the uploads folder in posts, widgets and
 * featured images are wrapped in <picture> with AVIF and WebP sources. Browsers
 * pick the best format they support; others keep the JPEG/PNG. Image addresses
 * don't change, so page caches and CDNs (Cloudflare) are safe.
 *
 * Server rewrite rules (.htaccess) were removed in 1.0.4: the web server can't
 * check whether a copy still matches its original. Rules left by an earlier
 * version are removed on update; if that isn't possible the Overview says so.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Delivery.
 */
class KIMO_Delivery {

	/**
	 * WordPress's direct file tool, created when first needed.
	 *
	 * @var WP_Filesystem_Direct|null
	 */
	private static $fs = null;

	const MARKER = 'Kapatagan Image Optimizer';

	/**
	 * Uploads base URL and folder, cached for the request.
	 *
	 * @var array|null
	 */
	private static $up = null;

	/**
	 * Current mode: picture | off. ("rewrite", from before 1.0.4, counts as picture.)
	 *
	 * @return string
	 */
	public static function mode() {
		$mode = (string) KIMO_Plugin::settings()['delivery'];
		return 'off' === $mode ? 'off' : 'picture';
	}

	/**
	 * Hook into the front end.
	 */
	public static function init() {
		if ( 'picture' !== self::mode() ) {
			return;
		}
		add_filter( 'the_content', array( __CLASS__, 'filter_html' ), 100 );
		add_filter( 'widget_text_content', array( __CLASS__, 'filter_html' ), 100 );
		add_filter( 'widget_block_content', array( __CLASS__, 'filter_html' ), 100 );
		add_filter( 'render_block_core/post-featured-image', array( __CLASS__, 'filter_html' ), 100 );
		add_filter( 'render_block_core/cover', array( __CLASS__, 'filter_html' ), 100 );
		add_filter( 'post_thumbnail_html', array( __CLASS__, 'filter_html' ), 100 );
		add_filter( 'wp_get_attachment_image', array( __CLASS__, 'filter_html' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'head_style' ) );
	}

	/**
	 * <picture> takes no space of its own, so themes lay images out as before.
	 */
	public static function head_style() {
		if ( self::should_skip() ) {
			return;
		}
		wp_register_style( 'kimo-picture', false, array(), KIMO_VERSION );
		wp_enqueue_style( 'kimo-picture' );
		wp_add_inline_style( 'kimo-picture', 'picture.kimo-picture{display:contents}' );
	}

	/**
	 * Pages where nothing should change.
	 *
	 * @return bool
	 */
	public static function should_skip() {
		if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return true;
		}
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return true;
		}
		if ( function_exists( 'is_embed' ) && is_embed() ) {
			return true;
		}
		/**
		 * Return true to leave this page's images alone.
		 *
		 * @param bool $skip Skip.
		 */
		return (bool) apply_filters( 'kimo_skip_delivery', false );
	}

	/**
	 * Uploads URL + folder.
	 *
	 * @return array { url, dir, rel_url }
	 */
	private static function uploads() {
		if ( null === self::$up ) {
			$u        = wp_upload_dir( null, false );
			$url      = set_url_scheme( untrailingslashit( (string) $u['baseurl'] ) );
			self::$up = array(
				'url'  => $url,
				'dir'  => untrailingslashit( wp_normalize_path( (string) $u['basedir'] ) ),
				'path' => (string) wp_parse_url( $url, PHP_URL_PATH ),
				'host' => (string) wp_parse_url( $url, PHP_URL_HOST ),
			);
		}
		return self::$up;
	}

	/**
	 * File path for an uploads URL, or '' if the URL isn't in the uploads folder.
	 *
	 * @param string $url Image URL (absolute, protocol-relative or root-relative).
	 * @return string
	 */
	public static function path_for_url( $url ) {
		$up  = self::uploads();
		$url = html_entity_decode( trim( (string) $url ), ENT_QUOTES );
		$url = preg_replace( '/[?#].*$/', '', $url );
		if ( '' === $url || '' === $up['path'] ) {
			return '';
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' !== $host && strtolower( $host ) !== strtolower( $up['host'] ) ) {
			return ''; // Another site or a CDN address.
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 0 !== strpos( $path, $up['path'] . '/' ) ) {
			return '';
		}
		$rel = rawurldecode( substr( $path, strlen( $up['path'] ) + 1 ) );
		if ( '' === $rel || false !== strpos( $rel, '..' ) || ! preg_match( '/\.(jpe?g|png)$/i', $rel ) ) {
			return '';
		}
		return $up['dir'] . '/' . $rel;
	}

	/**
	 * The copy's URL if the copy exists on disk, else ''.
	 *
	 * @param string $url    Image URL.
	 * @param string $format webp | avif.
	 * @return string
	 */
	public static function copy_url( $url, $format ) {
		static $seen = array();
		$key = $format . '|' . $url;
		if ( ! isset( $seen[ $key ] ) ) {
			$path         = self::path_for_url( $url );
			$seen[ $key ] = ( '' !== $path && self::is_fresh( $path, $format ) ) ? preg_replace( '/([?#].*)?$/', '.' . $format . '$1', trim( $url ), 1 ) : '';
		}
		return $seen[ $key ];
	}

	/**
	 * Is the copy current for its original? A copy older than its original was made from an earlier
	 * file (the original was replaced or regenerated since), so it is never served. Copies made by this
	 * plugin are refreshed when the original is re-saved, so they stay current.
	 *
	 * @param string $path   Original file path.
	 * @param string $format webp | avif.
	 * @return bool
	 */
	public static function is_fresh( $path, $format ) {
		$copy = $path . '.' . $format;
		if ( self::on_hold() || ! is_file( $copy ) || ! is_file( $path ) || self::under_link( $path ) || self::is_stale_listed( $copy ) ) {
			return false;
		}
		clearstatcache( true, $copy );
		clearstatcache( true, $path );
		$orig = filemtime( $path );
		$made = filemtime( $copy );
		// Strictly newer: file times have one-second steps, so a replacement in the same second never passes.
		return false !== $orig && false !== $made && $made > $orig;
	}

	/**
	 * Is this file reached through a symlinked folder inside uploads? Such folders are not covered by the
	 * full check, so their copies are never served (the JPEG/PNG is). An uploads folder that is itself a
	 * symlink is fine: only links below the uploads root count. Answers are kept per folder for the request.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	public static function under_link( $path ) {
		static $seen = array();
		$root = self::uploads()['dir'];
		$dir  = wp_normalize_path( dirname( $path ) );
		if ( 0 !== strpos( $dir . '/', $root . '/' ) ) {
			return true; // Not inside uploads: never served.
		}
		$walk = array();
		while ( strlen( $dir ) > strlen( $root ) ) {
			if ( isset( $seen[ $dir ] ) ) {
				$hit = $seen[ $dir ];
				break;
			}
			$walk[] = $dir;
			if ( is_link( $dir ) ) {
				$hit = true;
				break;
			}
			$dir = wp_normalize_path( dirname( $dir ) );
		}
		$hit = $hit ?? false;
		foreach ( $walk as $d ) {
			// A folder below a link is linked too; a folder above one may not be, so only record what was proven.
			if ( $hit || ! isset( $seen[ $d ] ) ) {
				$seen[ $d ] = $hit;
			}
		}
		return $hit;
	}

	/**
	 * Set a file's modified time with WordPress's direct file tool. Image files are changed during
	 * background work, where the filesystem method that asks for FTP details can't be used.
	 *
	 * @param string $file File path.
	 * @param int    $time Unix time (at least 1).
	 * @return bool True when set.
	 */
	public static function set_time( $file, $time ) {
		if ( null === self::$fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			self::$fs = new WP_Filesystem_Direct( null );
		}
		if ( ! self::$fs->is_file( $file ) || ! self::$fs->is_writable( $file ) ) {
			return false;
		}
		return (bool) self::$fs->touch( $file, max( 1, (int) $time ) );
	}

	/**
	 * Mark a WebP or AVIF copy as current: its time is set newer than its original's.
	 *
	 * @param string $copy Copy path.
	 * @param string $path Original path.
	 */
	public static function mark_fresh( $copy, $path ) {
		clearstatcache( true, $path );
		$orig = (int) filemtime( $path );
		self::set_time( $copy, max( time(), $orig + 1 ) );
		clearstatcache( true, $copy );
	}

	/**
	 * Is this copy on the never-serve list (couldn't be deleted, or left by a run that lost its lock)?
	 *
	 * @param string $copy Copy path.
	 * @return bool
	 */
	public static function is_stale_listed( $copy ) {
		return KIMO_Store::stale_has( $copy );
	}

	/**
	 * Put a copy on the never-serve list, or take it off once it is gone.
	 *
	 * @param string $copy  Copy path.
	 * @param bool   $stale True to list it, false to remove it from the list.
	 */
	public static function set_stale( $copy, $stale ) {
		if ( $stale ) {
			self::never_serve( $copy, 'undeletable' );
		} else {
			KIMO_Store::stale_remove( $copy );
		}
	}

	/**
	 * Never serve this copy: list it, and date it as older than any original, so picture mode refuses it
	 * even if the list couldn't be written.
	 *
	 * @param string $copy   Copy path.
	 * @param string $reason Listing reason.
	 * @return bool True when the listing was saved.
	 */
	public static function never_serve( $copy, $reason ) {
		$dated = true;
		if ( file_exists( $copy ) ) {
			self::set_time( $copy, 1 ); // Checked below.
			clearstatcache( true, $copy );
			$dated = 1 === (int) filemtime( $copy );
		}
		$listed = KIMO_Store::stale_add( $copy, $reason );
		if ( ! $listed && ! $dated ) {
			self::hold( $copy ); // Neither protection worked: stop serving copies until it is resolved.
		}
		return $listed;
	}

	/**
	 * Remove what earlier versions used for server rewrite rules: their block in uploads/.htaccess and the
	 * pause file. Runs on update and daily; if the block can't be removed, the Overview says so.
	 *
	 * @return bool True when no rules are left.
	 */
	public static function cleanup_rewrite() {
		self::remove_rules();
		$pause = self::uploads()['dir'] . '/kapatagan-image-optimizer/serve-paused';
		if ( is_file( $pause ) ) {
			wp_delete_file( $pause );
		}
		return ! self::rules_present();
	}

	/**
	 * Stop serving all WebP/AVIF copies: a copy could not be protected. Each pause writes a new unique value,
	 * so two pauses at once can't lose each other: the marker is set either way. Only a full check of the
	 * uploads folder that started after the latest pause may clear it (KIMO_Optimizer::reconcile_*()).
	 *
	 * @param string $copy The copy that could not be protected (not stored: the full check finds it).
	 */
	public static function hold( $copy ) {
		unset( $copy );
		update_option( 'kimo_delivery_hold', time() . '-' . wp_generate_password( 12, false ), true );
		KIMO_Optimizer::reconcile_start();
	}

	/**
	 * Is serving copies on hold?
	 *
	 * @return bool
	 */
	public static function on_hold() {
		return (bool) get_option( 'kimo_delivery_hold' );
	}

	/**
	 * Resume serving: starts the full check, which clears the pause when it finds nothing unprotected.
	 *
	 * @return bool True when serving is not paused.
	 */
	public static function try_resume() {
		if ( ! self::on_hold() ) {
			return true;
		}
		KIMO_Optimizer::reconcile_start();
		return false;
	}

	/**
	 * Wrap the uploads images in some HTML in <picture>. Images already inside a
	 * <picture> (from the theme, a page builder or another plugin) are left alone.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function filter_html( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) || self::should_skip() ) {
			return $html;
		}
		// Split so that existing <picture>…</picture> blocks pass through untouched.
		$parts = preg_split( '#(<picture\b.*?</picture>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html;
		}
		foreach ( $parts as $i => $part ) {
			if ( 0 === stripos( $part, '<picture' ) || false === stripos( $part, '<img' ) ) {
				continue;
			}
			$parts[ $i ] = preg_replace_callback( '#<img\b[^>]*>#i', array( __CLASS__, 'wrap_img' ), $part );
		}
		return implode( '', $parts );
	}

	/**
	 * Wrap one <img> tag.
	 *
	 * @param array $m Regex match.
	 * @return string
	 */
	public static function wrap_img( $m ) {
		$img = $m[0];
		if ( preg_match( '/\bdata-kimo-skip\b|\bclass\s*=\s*["\'][^"\']*\bkimo-skip\b/i', $img ) ) {
			return $img;
		}
		$src = self::attr( $img, 'src' );
		if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
			return $img; // Lazy-load placeholders from other plugins: leave alone.
		}
		$srcset = self::attr( $img, 'srcset' );
		$sizes  = self::attr( $img, 'sizes' );

		// Candidates: "url width/density" pairs; plain src when there is no srcset.
		$cands = array();
		if ( '' !== $srcset ) {
			foreach ( explode( ',', $srcset ) as $c ) {
				$bits = preg_split( '/\s+/', trim( $c ), 2 );
				if ( ! empty( $bits[0] ) ) {
					$cands[] = array( $bits[0], isset( $bits[1] ) ? $bits[1] : '' );
				}
			}
		}
		if ( ! $cands ) {
			$cands[] = array( $src, '' );
		}

		$sources = '';
		foreach ( array( 'avif', 'webp' ) as $format ) {
			$set = array();
			foreach ( $cands as $c ) {
				$u = self::copy_url( $c[0], $format );
				if ( '' !== $u ) {
					$set[] = trim( $u . ' ' . $c[1] );
				}
			}
			if ( ! $set ) {
				continue;
			}
			$attrs = ' type="image/' . $format . '" srcset="' . esc_attr( implode( ', ', $set ) ) . '"';
			if ( '' !== $sizes ) {
				// "auto" only works on <img>; a <source> takes the rest of the list.
				$s = trim( preg_replace( '/^auto\s*,?\s*/i', '', $sizes ) );
				if ( '' !== $s ) {
					$attrs .= ' sizes="' . esc_attr( $s ) . '"';
				}
			}
			$sources .= '<source' . $attrs . '>';
		}
		if ( '' === $sources ) {
			return $img;
		}
		return '<picture class="kimo-picture">' . $sources . $img . '</picture>';
	}

	/**
	 * Read an attribute from a tag.
	 *
	 * @param string $tag  Tag.
	 * @param string $name Attribute name.
	 * @return string Decoded value, or ''.
	 */
	private static function attr( $tag, $name ) {
		if ( preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m ) ) {
			$v = isset( $m[4] ) && '' !== $m[4] ? $m[4] : ( isset( $m[3] ) && '' !== $m[3] ? $m[3] : $m[2] );
			return html_entity_decode( $v, ENT_QUOTES );
		}
		return '';
	}

	/* ------------------------------------------------------------------ *
	 * Rules left by earlier versions (server rewrite was removed in 1.0.4)
	 * ------------------------------------------------------------------ */

	/**
	 * Path of uploads/.htaccess.
	 *
	 * @return string
	 */
	private static function htaccess() {
		return self::uploads()['dir'] . '/.htaccess';
	}

	/**
	 * Remove our block from uploads/.htaccess, if an earlier version left one.
	 */
	public static function remove_rules() {
		$file = self::htaccess();
		if ( ! file_exists( $file ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( false === strpos( (string) file_get_contents( $file ), '# BEGIN ' . self::MARKER ) ) {
			return;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		insert_with_markers( $file, self::MARKER, array() );
	}

	/**
	 * Is a block of rules from an earlier version still in uploads/.htaccess?
	 *
	 * @return bool
	 */
	public static function rules_present() {
		$file = self::htaccess();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		return file_exists( $file ) && false !== strpos( (string) file_get_contents( $file ), 'kimo_vary' );
	}

	/* ------------------------------------------------------------------ *
	 * Page check
	 * ------------------------------------------------------------------ */

	/**
	 * Look at a page of this site the way a modern browser would.
	 *
	 * @param string $url Page URL (must be on this site).
	 * @return array|WP_Error { images: [ {src, served, format, before, now} ], totals }
	 */
	public static function check_page( $url ) {
		$url  = esc_url_raw( trim( (string) $url ) );
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $url || strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== strtolower( $home ) ) {
			return new WP_Error( 'kimo_bad_url', __( 'Enter the address of a page on this site.', 'kapatagan-image-optimizer' ) );
		}
		$res = wp_safe_remote_get(
			add_query_arg( 'kimo_check', time(), $url ),
			array(
				'timeout'             => 20,
				'redirection'         => 2,
				'sslverify'           => true,
				'limit_response_size' => 2097152, // 2 MB is plenty for a page's HTML.
				'headers'             => array( 'Accept' => 'text/html' ),
				'user-agent'          => 'Mozilla/5.0 (KapataganImageOptimizer page check)',
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$html = (string) wp_remote_retrieve_body( $res );
		if ( 200 !== $code || '' === $html ) {
			/* translators: %d: HTTP status code */
			return new WP_Error( 'kimo_fetch', sprintf( __( 'The page couldn\'t be loaded (status %d). A firewall such as Cloudflare\'s "Under Attack" mode can block this check.', 'kapatagan-image-optimizer' ), $code ) );
		}
		$result         = self::analyze( $html );
		$result['diag'] = self::diagnose( $res, $html, $code );
		return $result;
	}

	/**
	 * What the page check actually received, so an empty result can be explained.
	 *
	 * @param array  $res  wp_remote_get response.
	 * @param string $html Page HTML.
	 * @param int    $code HTTP status.
	 * @return array
	 */
	public static function diagnose( $res, $html, $code ) {
		$title = '';
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $t ) ) {
			$title = trim( wp_strip_all_tags( html_entity_decode( $t[1], ENT_QUOTES, 'UTF-8' ) ) );
		}
		$headers = wp_remote_retrieve_headers( $res );
		$header  = static function ( $name ) use ( $headers ) {
			$value = isset( $headers[ $name ] ) ? $headers[ $name ] : '';
			return is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		};
		$uploads = wp_get_upload_dir();
		$base    = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		$path    = $base ? (string) wp_parse_url( $base, PHP_URL_PATH ) : '/wp-content/uploads';
		return array(
			'status'        => $code,
			'bytes'         => strlen( $html ),
			'title'         => $title,
			'uploads_refs'  => $path ? substr_count( $html, $path . '/' ) : 0,
			'picture_tags'  => preg_match_all( '#<picture\b#i', $html ),
			'cache'         => $header( 'x-litespeed-cache' ),
			'cf_mitigated'  => $header( 'cf-mitigated' ),
			'server'        => $header( 'server' ),
			'challenge'     => (bool) preg_match( '#(cf-challenge|challenge-platform|Just a moment|Attention Required)#i', $html ),
		);
	}

	/**
	 * What a modern browser would download for each uploads image in some HTML.
	 *
	 * @param string $html Page HTML.
	 * @return array
	 */
	public static function analyze( $html ) {
		$images  = array();
		$parts   = preg_split( '#(<picture\b.*?</picture>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( (array) $parts as $part ) {
			if ( 0 === stripos( $part, '<picture' ) ) {
				if ( ! preg_match( '#<img\b[^>]*>#i', $part, $im ) ) {
					continue;
				}
				$src    = self::attr( $im[0], 'src' );
				$format = '';
				foreach ( array( 'avif', 'webp' ) as $f ) {
					if ( preg_match( '#<source\b[^>]*type=["\']image/' . $f . '["\'][^>]*>#i', $part, $sm ) ) {
						$format = $f;
						break;
					}
				}
				$images[] = self::image_row( $src, $format );
				continue;
			}
			if ( preg_match_all( '#<img\b[^>]*>#i', $part, $all ) ) {
				foreach ( $all[0] as $tag ) {
					$images[] = self::image_row( self::attr( $tag, 'src' ), '' );
				}
			}
		}
		$images = array_values( array_filter( $images ) );
		$totals = array(
			'count'  => count( $images ),
			'avif'   => 0,
			'webp'   => 0,
			'plain'  => 0,
			'before' => 0,
			'now'    => 0,
		);
		foreach ( $images as $im ) {
			$totals[ '' === $im['format'] ? 'plain' : $im['format'] ]++;
			$totals['before'] += $im['before'];
			$totals['now']    += $im['now'];
		}
		return array(
			'images' => $images,
			'totals' => $totals,
		);
	}

	/**
	 * One image's numbers: the src file's size before optimizing (backup or record)
	 * and what is sent now (the copy, or the file as it is).
	 *
	 * @param string $src    Image src.
	 * @param string $format '' | webp | avif.
	 * @return array|null
	 */
	private static function image_row( $src, $format ) {
		$path = self::path_for_url( $src );
		if ( '' === $path || ! is_file( $path ) ) {
			return null; // Not one of ours (other host, SVG, GIF, data URL…).
		}
		$current = (int) filesize( $path );
		$before  = $current;
		$backup  = KIMO_Optimizer::backup_path( ltrim( substr( $path, strlen( self::uploads()['dir'] ) ), '/' ) );
		if ( is_file( $backup ) ) {
			$before = (int) filesize( $backup );
		}
		$now = $current;
		if ( '' !== $format && is_file( $path . '.' . $format ) ) {
			$now = (int) filesize( $path . '.' . $format );
		}
		return array(
			'src'    => $src,
			'format' => $format,
			'before' => $before,
			'now'    => $now,
		);
	}
}
