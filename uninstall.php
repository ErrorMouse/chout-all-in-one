<?php
/**
 * Uninstall Chout - All in One.
 *
 * @package Chout_All_In_One
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete per-user settings notice transients for the current site.
 */
function chout_aio_delete_settings_updated_transients() {
	$chout_aio_user_ids = get_users(
		array(
			'fields' => 'ID',
		)
	);

	foreach ( $chout_aio_user_ids as $chout_aio_user_id ) {
		delete_transient( 'chout_aio_settings_updated_' . $chout_aio_user_id );
	}
}

/**
 * Delete plugin data for the current site.
 */
function chout_aio_uninstall_site() {
	delete_option( 'chout_aio_features' );
	delete_option( 'chout_aio_update_mode' );
	
	// Clean up Scroll Add action data
	delete_option( 'chout_aio_scroll_add_action_class' );
	delete_option( 'chout_aio_scroll_add_action_custom_css' );
	
	// Clean up Scroll Progress Bar data
	delete_option( 'chout_aio_scroll_progress_bar' );
	
	// Clean up Block IPs data
	delete_option( 'chout_aio_custom_blocked_ips' );
	delete_option( 'chout_aio_whitelisted_ips' );
	delete_option( 'chout_aio_use_aio_ips' );
	delete_option( 'chout_aio_last_sync_time' );
	delete_option( 'chout_aio_block_ips_early_mu' );
	delete_option( 'chout_aio_block_history' );
	delete_option( 'chout_aio_max_history_records' );
	delete_option( 'chout_aio_log_throttle_seconds' );
	delete_option( 'chout_aio_block_history_db_version' );
	delete_transient( 'chout_aio_github_blocked_ips' );
	delete_transient( 'chout_aio_blocklist_rebuild_lock' );
	wp_clear_scheduled_hook( 'chout_aio_daily_ip_update' );

	// Drop dedicated Block History table
	global $wpdb;
	$chout_aio_history_table = $wpdb->prefix . 'chout_aio_block_history';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$chout_aio_history_table}" );

	// Remove generated PHP hash files (both legacy uploads root and protected storage directory)
	$upload_dir  = wp_upload_dir();
	$legacy_file = trailingslashit( $upload_dir['basedir'] ) . 'chout-aio-blocked-ips.php';
	if ( file_exists( $legacy_file ) ) {
		wp_delete_file( $legacy_file );
	}

	$storage_dir = trailingslashit( $upload_dir['basedir'] ) . 'chout-aio-security';
	if ( is_dir( $storage_dir ) ) {
		$storage_entries = scandir( $storage_dir );
		if ( is_array( $storage_entries ) ) {
			foreach ( $storage_entries as $storage_entry ) {
				if ( '.' === $storage_entry || '..' === $storage_entry ) {
					continue;
				}
				$storage_item = trailingslashit( $storage_dir ) . $storage_entry;
				if ( is_file( $storage_item ) ) {
					wp_delete_file( $storage_item );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $storage_dir );
	}

	// Remove optional Early Blocking MU-Plugin drop-in
	$mu_dir  = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
	$mu_file = trailingslashit( $mu_dir ) . 'chout-aio-block-ips-early.php';
	if ( file_exists( $mu_file ) ) {
		wp_delete_file( $mu_file );
	}

	chout_aio_delete_settings_updated_transients();
}

if ( is_multisite() ) {
	$chout_aio_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $chout_aio_site_ids as $chout_aio_site_id ) {
		switch_to_blog( $chout_aio_site_id );
		chout_aio_uninstall_site();
		restore_current_blog();
	}
} else {
	chout_aio_uninstall_site();
}

delete_site_option( 'external_updates-chout-all-in-one' );
delete_site_transient( 'puc_manual_check_errors-chout-all-in-one' );
