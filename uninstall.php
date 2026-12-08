<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package Lingora
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$tables = array(
	$wpdb->prefix . 'lingora_strings',
	$wpdb->prefix . 'lingora_translations',
	$wpdb->prefix . 'lingora_queue',
	$wpdb->prefix . 'lingora_pages',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from prefix only.
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

delete_option( 'lingora_settings' );
delete_option( 'lingora_languages' );
delete_option( 'lingora_db_version' );
delete_option( 'lingora_cron_version' );
delete_option( 'lingora_ui_version' );
delete_option( 'lingora_ai_version' );
delete_option( 'lingora_scan_state' );
delete_option( 'lingora_perf_version' );
delete_option( 'lingora_cache_version' );
delete_option( 'lingora_cleanup_version' );

wp_clear_scheduled_hook( 'lingora_process_queue' );
wp_clear_scheduled_hook( 'lingora_scan_published' );
wp_clear_scheduled_hook( 'lingora_scan_step' );
wp_clear_scheduled_hook( 'lingora_run_queue' );
wp_clear_scheduled_hook( 'lingora_page_cache_cleanup' );
wp_unschedule_hook( 'lingora_scan_post' );
