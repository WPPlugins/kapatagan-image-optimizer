<?php
/**
 * Uninstall. Keeps data unless "Also delete everything Kapatagan Image Optimizer saved" is on.
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'kimo_inventory_batch' );
wp_clear_scheduled_hook( 'kimo_optimize_queue' );
wp_clear_scheduled_hook( 'kimo_bulk_step' );
wp_clear_scheduled_hook( 'kimo_daily' );
wp_clear_scheduled_hook( 'kimo_backups_expire' );
wp_clear_scheduled_hook( 'kimo_restore_all_step' );
wp_unschedule_hook( 'kimo_recheck_image' );
wp_clear_scheduled_hook( 'kimo_freshen' );
wp_clear_scheduled_hook( 'kimo_reverify' );
wp_clear_scheduled_hook( 'kimo_reconcile' );
wp_clear_scheduled_hook( 'kimo_backup_move' );
delete_option( 'kimo_lock_inventory' );
delete_option( 'kimo_lock_optimize' );
delete_option( 'kimo_lock_image' );

$kimo_settings = get_option( 'kimo_settings', array() );
if ( empty( $kimo_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;
$kimo_table = esc_sql( $wpdb->prefix . 'kimo_images' );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removing our own table on uninstall.
$wpdb->query( "DROP TABLE IF EXISTS `{$kimo_table}`" );
$kimo_stale = esc_sql( $wpdb->prefix . 'kimo_stale' );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removing our own table on uninstall.
$wpdb->query( "DROP TABLE IF EXISTS `{$kimo_stale}`" );

foreach ( array( 'kimo_settings', 'kimo_environment', 'kimo_benchmark', 'kimo_benchmark_run', 'kimo_counters', 'kimo_inventory', 'kimo_db_version', 'kimo_version', 'kimo_quality', 'kimo_quality_run', 'kimo_space_alert', 'kimo_bulk', 'kimo_quota', 'kimo_inventory_once', 'kimo_restore_all', 'kimo_protection', 'kimo_inflight', 'kimo_current', 'kimo_cleanup', 'kimo_recheck', 'kimo_freshen', 'kimo_reverify', 'kimo_stale', 'kimo_delivery_hold', 'kimo_hold_paths', 'kimo_hold_overflow', 'kimo_reconcile', 'kimo_reconcile_last', 'kimo_backup_move', 'kimo_backup_folder' ) as $kimo_option ) {
	delete_option( $kimo_option );
}
// Per-image run records and named locks.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing our own options on uninstall.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'kimo_run_' ) . '%', $wpdb->esc_like( 'kimo_lock_' ) . '%' ) );

// Remove our temporary work folder. Backups of original images (the backups-… folder in uploads/kapatagan-image-optimizer)
// are never deleted automatically: they may be the only copy of an original photo.
$kimo_uploads = wp_upload_dir( null, false );
$kimo_dir     = trailingslashit( $kimo_uploads['basedir'] ) . 'kapatagan-image-optimizer/tmp';
if ( is_dir( $kimo_dir ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( WP_Filesystem() ) {
		global $wp_filesystem;
		$wp_filesystem->delete( $kimo_dir, true );
	}
}
