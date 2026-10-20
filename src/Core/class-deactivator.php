<?php
/**
 * Deactivation.
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Deactivator {
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'lingora_process_queue' );
		wp_clear_scheduled_hook( 'lingora_scan_published' );
		wp_clear_scheduled_hook( 'lingora_scan_step' );
		wp_clear_scheduled_hook( 'lingora_run_queue' );
		wp_clear_scheduled_hook( Lingora_Page_Cache::CLEANUP_HOOK );
		wp_unschedule_hook( 'lingora_scan_post' );
		delete_option( 'lingora_scan_state' );
		// 停用期间无法监听内容变化，重新启用时不能回放旧的页面缓存。
		Lingora_Page_Cache::invalidate();
		flush_rewrite_rules();
	}
}
