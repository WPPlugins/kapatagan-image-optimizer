<?php
/**
 * Media Library: a per-image report, plus "Optimize now" and "Restore original".
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Media Library integration.
 */
class KIMO_Media {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'manage_media_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'add_field' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_kimo_media_optimize', array( __CLASS__, 'ajax_optimize' ) );
		add_action( 'wp_ajax_kimo_media_restore', array( __CLASS__, 'ajax_restore' ) );
	}

	/**
	 * Load the small media script where the Media Library or the editor can open.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'kimo-media', KIMO_URL . 'assets/media.css', array(), KIMO_VERSION );
		wp_enqueue_script( 'kimo-media', KIMO_URL . 'assets/media.js', array(), KIMO_VERSION, true );
		wp_localize_script(
			'kimo-media',
			'kimoMedia',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'kimo_media' ),
				'i18n'    => array(
					'working'        => __( 'Working…', 'kapatagan-image-optimizer' ),
					'failed'         => __( 'That didn\'t work. Please try again.', 'kapatagan-image-optimizer' ),
					'confirmRestore' => __( 'Put back the original image and remove its WebP/AVIF copies?', 'kapatagan-image-optimizer' ),
					'confirmNoBackup' => __( 'This image\'s backup was deleted, so the original can\'t come back. Remove its WebP/AVIF copies only?', 'kapatagan-image-optimizer' ),
				),
			)
		);
	}

	/**
	 * Media list column.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function add_column( $cols ) {
		$cols['kimo'] = __( 'Kapatagan Image Optimizer', 'kapatagan-image-optimizer' );
		return $cols;
	}

	/**
	 * Media list column content.
	 *
	 * @param string $col Column.
	 * @param int    $id  Attachment ID.
	 */
	public static function render_column( $col, $id ) {
		if ( 'kimo' === $col ) {
			echo self::report_html( (int) $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside report_html().
		}
	}

	/**
	 * Field in the attachment details (media modal and edit screen).
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   Attachment.
	 * @return array
	 */
	public static function add_field( $fields, $post ) {
		if ( ! in_array( get_post_mime_type( $post ), KIMO_Store::source_mimes(), true ) ) {
			return $fields;
		}
		$fields['kimo'] = array(
			'label' => __( 'Kapatagan Image Optimizer', 'kapatagan-image-optimizer' ),
			'input' => 'html',
			'html'  => self::report_html( (int) $post->ID ),
		);
		return $fields;
	}

	/**
	 * Short report for one image, with action buttons.
	 *
	 * @param int $id Attachment ID.
	 * @return string HTML.
	 */
	public static function report_html( $id ) {
		if ( ! in_array( get_post_mime_type( $id ), KIMO_Store::source_mimes(), true ) ) {
			return '<span class="kimo-m-muted">&ndash;</span>';
		}
		$row  = KIMO_Store::get( $id );
		$out  = '<div class="kimo-m" data-kimo-id="' . esc_attr( (string) $id ) . '">';
		$can  = current_user_can( 'edit_post', $id );
		$stat = $row ? $row['status'] : 'pending';

		if ( 'done' === $stat ) {
			$before = (int) $row['bytes_before'];
			$after  = (int) $row['bytes_after'];
			$pct    = $before > 0 ? round( 100 - 100 * $after / $before ) : 0;
			if ( $after < $before ) {
				/* translators: 1: percent, 2: size before, 3: size after */
				$out .= '<span class="kimo-m-good">' . esc_html( sprintf( __( '%1$d%% smaller (%2$s → %3$s)', 'kapatagan-image-optimizer' ), $pct, size_format( $before, 1 ), size_format( $after, 1 ) ) ) . '</span>';
			} else {
				$out .= '<span class="kimo-m-good">' . esc_html__( 'Already well compressed (perhaps by another optimizer), so the original was kept as it was.', 'kapatagan-image-optimizer' ) . '</span>';
			}
			$files = json_decode( (string) $row['files'], true );
			if ( is_array( $files ) && ! empty( $files[0] ) ) {
				$m   = $files[0];
				$bits = array( size_format( (int) $m['b'], 1 ) . ' → ' . size_format( (int) $m['a'], 1 ) );
				if ( ! empty( $m['w'] ) ) {
					/* translators: %s: size */
					$bits[] = sprintf( __( 'WebP %s', 'kapatagan-image-optimizer' ), size_format( (int) $m['w'], 1 ) );
				}
				if ( ! empty( $m['v'] ) ) {
					/* translators: %s: size */
					$bits[] = sprintf( __( 'AVIF %s', 'kapatagan-image-optimizer' ), size_format( (int) $m['v'], 1 ) );
				}
				/* translators: %s: sizes, e.g. "298.8 KB → 257 KB · WebP 140 KB" */
				$out .= '<br><span class="kimo-m-muted">' . esc_html( sprintf( __( 'Main image: %s', 'kapatagan-image-optimizer' ), implode( ' · ', $bits ) ) ) . '</span>';
				/* translators: %d: number of files */
				$out .= '<br><span class="kimo-m-muted">' . esc_html( sprintf( _n( 'All sizes together (%d file):', 'All sizes together (%d files):', count( $files ), 'kapatagan-image-optimizer' ), count( $files ) ) ) . '</span>';
			}
			$parts = array();
			if ( (int) $row['webp_bytes'] > 0 ) {
				/* translators: %s: size */
				$parts[] = sprintf( __( 'WebP copies %s', 'kapatagan-image-optimizer' ), size_format( (int) $row['webp_bytes'], 1 ) );
			}
			if ( (int) $row['avif_bytes'] > 0 ) {
				/* translators: %s: size */
				$parts[] = sprintf( __( 'AVIF copies %s', 'kapatagan-image-optimizer' ), size_format( (int) $row['avif_bytes'], 1 ) );
			}
			$deleted = 0;
			$changed = false;
			foreach ( (array) $files as $f ) {
				$deleted = max( $deleted, isset( $f['x'] ) ? (int) $f['x'] : 0 );
				$changed = $changed || (int) $f['a'] !== (int) $f['b'];
			}
			if ( (int) $row['backup_bytes'] > 0 ) {
				$parts[] = __( 'original backed up', 'kapatagan-image-optimizer' );
			} elseif ( $deleted ) {
				/* translators: %s: date */
				$parts[] = sprintf( __( 'backup deleted %s', 'kapatagan-image-optimizer' ), wp_date( get_option( 'date_format' ), $deleted ) );
			}
			if ( $parts ) {
				$out .= '<br><span class="kimo-m-muted">' . esc_html( implode( ' · ', $parts ) ) . '</span>';
			}
			if ( $can ) {
				$has_backup = (int) $row['backup_bytes'] > 0 || ! $changed;
				$label      = $has_backup ? __( 'Restore original', 'kapatagan-image-optimizer' ) : __( 'Remove WebP/AVIF copies', 'kapatagan-image-optimizer' );
				if ( false !== strpos( (string) $row['note'], 'legacy-unverified' ) ) {
					$out .= '<br><button type="button" class="button-link kimo-m-restore" data-kimo-act="restore" data-kimo-force="1" data-kimo-confirm="' . esc_attr__( 'This image was optimized by an earlier version, so the plugin cannot check that it is unchanged. Put the original back anyway? A newer file would be replaced.', 'kapatagan-image-optimizer' ) . '">' . esc_html__( 'Restore anyway (unverified)', 'kapatagan-image-optimizer' ) . '</button>';
				} else {
					$out .= '<br><button type="button" class="button-link kimo-m-restore" data-kimo-act="restore" data-kimo-nobackup="' . ( $has_backup ? '0' : '1' ) . '">' . esc_html( $label ) . '</button>';
				}
			}
		} else {
			$labels = array(
				'pending' => __( 'Not optimized yet', 'kapatagan-image-optimizer' ),
				'queued'  => __( 'Waiting to be optimized', 'kapatagan-image-optimizer' ),
				'failed'  => __( 'Couldn\'t be optimized', 'kapatagan-image-optimizer' ),
				'skipped' => __( 'Skipped', 'kapatagan-image-optimizer' ),
				'missing' => __( 'File is missing from the server', 'kapatagan-image-optimizer' ),
			);
			$out .= '<span class="kimo-m-muted">' . esc_html( isset( $labels[ $stat ] ) ? $labels[ $stat ] : $stat ) . '</span>';
			$note = $row ? self::note_text( (string) $row['note'] ) : '';
			if ( '' !== $note ) {
				$out .= '<br><span class="kimo-m-muted">' . esc_html( $note ) . '</span>';
			}
			if ( $can && 'missing' !== $stat ) {
				$label = in_array( $stat, array( 'failed', 'skipped' ), true ) ? __( 'Try again', 'kapatagan-image-optimizer' ) : __( 'Optimize now', 'kapatagan-image-optimizer' );
				$out  .= '<br><button type="button" class="button button-small kimo-m-opt" data-kimo-act="optimize">' . esc_html( $label ) . '</button>';
			}
		}
		$out .= '</div>';
		return $out;
	}

	/**
	 * Plain words for a stored note.
	 *
	 * @param string $note Note codes, comma separated.
	 * @return string
	 */
	private static function note_text( $note ) {
		$map = array(
			'low-space'               => __( 'Not enough free disk space.', 'kapatagan-image-optimizer' ),
			'backup-failed'           => __( 'The backup couldn\'t be saved, so the original was left alone.', 'kapatagan-image-optimizer' ),
			'too-big-for-memory'      => __( 'Too big for the memory PHP is allowed to use.', 'kapatagan-image-optimizer' ),
			'encode-failed'           => __( 'The image engine couldn\'t convert it.', 'kapatagan-image-optimizer' ),
			'no-metadata'             => __( 'WordPress has no size information for this image.', 'kapatagan-image-optimizer' ),
			'restored'                => __( 'Original restored.', 'kapatagan-image-optimizer' ),
			'restored-without-backup' => __( 'Copies removed. Some originals had no backup and stay compressed.', 'kapatagan-image-optimizer' ),
			'copies-removed'          => __( 'WebP/AVIF copies removed. The original had no backup, so it stays compressed.', 'kapatagan-image-optimizer' ),
			'no-space-partial'        => __( 'Some sizes were left as they were: the disk or hosting plan was full.', 'kapatagan-image-optimizer' ),
			'stopped-server-twice'    => __( 'The server stopped the work on this image twice (it may be too large for the server). It was skipped. Use Try again to retry it.', 'kapatagan-image-optimizer' ),
			'skipped-by-owner'        => __( 'Skipped by you. Use Try again to optimize it later.', 'kapatagan-image-optimizer' ),
			'restore-incomplete'      => __( 'Some originals couldn\'t be fully put back: they changed after optimizing, their backup didn\'t match, or a copy couldn\'t be removed. Nothing was overwritten. Try again.', 'kapatagan-image-optimizer' ),
			'legacy-unverified'       => __( 'Optimized by an earlier version, so it can\'t be checked against its backup. Restore is only possible with "Restore anyway".', 'kapatagan-image-optimizer' ),
			'replaced-since-optimized' => __( 'The file was replaced after it was optimized. The old copies were removed and the new file will be optimized again.', 'kapatagan-image-optimizer' ),
			'replaced-cleanup-failed' => __( 'The file was replaced, but some old copies or backups couldn\'t be removed. They are not served. The new file will be optimized once they are gone (retried daily). Check the file permissions.', 'kapatagan-image-optimizer' ),
			'size-cleanup-failed'     => __( 'WordPress rebuilt some image sizes, but their old WebP/AVIF copies couldn\'t be removed yet. They are not served, and removal is retried daily.', 'kapatagan-image-optimizer' ),
			'changed-while-optimizing' => __( 'The file was replaced while it was being optimized. Nothing was overwritten; it will be checked again.', 'kapatagan-image-optimizer' ),
			'list-unavailable'        => __( 'The plugin couldn\'t update its list of copies that must not be served (database problem), so this image was left as it was. It is tried again once the list works.', 'kapatagan-image-optimizer' ),
			'cannot-rotate'           => __( 'This rotated photo needs GD or Imagick to be turned upright before conversion, so it was left alone.', 'kapatagan-image-optimizer' ),
			'sizes-regenerated'       => __( 'WordPress rebuilt some image sizes. The rebuilt sizes are not optimized.', 'kapatagan-image-optimizer' ),
			'backup-conflict'         => __( 'An older backup of this image doesn\'t match the current file, so the image was left alone.', 'kapatagan-image-optimizer' ),
			'rename-failed'           => __( 'A converted copy couldn\'t be saved, so it was not kept.', 'kapatagan-image-optimizer' ),
			'work-copy-failed'        => __( 'A smaller working copy of this large photo couldn\'t be made, so it was left alone.', 'kapatagan-image-optimizer' ),
		);
		$out = array();
		foreach ( array_filter( explode( ',', $note ) ) as $code ) {
			if ( isset( $map[ $code ] ) ) {
				$out[] = $map[ $code ];
			}
		}
		return implode( ' ', array_unique( $out ) );
	}

	/**
	 * Shared checks for the media AJAX actions.
	 *
	 * @return int Attachment ID.
	 */
	private static function guard() {
		check_ajax_referer( 'kimo_media', 'nonce' );
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( ! $id || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'You don\'t have permission to do this.', 'kapatagan-image-optimizer' ) ), 403 );
		}
		return $id;
	}

	/**
	 * "Optimize now".
	 */
	public static function ajax_optimize() {
		$id = self::guard();
		$row = KIMO_Optimizer::optimize( $id ); // Takes the per-image lock itself.
		if ( isset( $row['note'] ) && 'busy' === $row['note'] ) {
			wp_send_json_error( array( 'message' => __( 'This image is already being optimized.', 'kapatagan-image-optimizer' ) ), 409 );
		}
		wp_send_json_success( array( 'html' => self::report_html( $id ) ) );
	}

	/**
	 * "Restore original".
	 */
	public static function ajax_restore() {
		$id    = self::guard();
		$force = ! empty( $_POST['force'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		KIMO_Optimizer::restore( $id, $force );
		wp_send_json_success( array( 'html' => self::report_html( $id ) ) );
	}
}
