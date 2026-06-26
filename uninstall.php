<?php
/**
 * Uninstall cleanup for Smart WebP Optimizer.
 *
 * Removes the plugin's own options and post meta. Optimized WebP files and the
 * preserved originals are intentionally left on disk so an accidental uninstall
 * never destroys media; users who want a clean slate can run "Rollback all"
 * before deleting the plugin.
 *
 * @package SmartWebPOptimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete this plugin's data for a single site.
 *
 * @return void
 */
function swo_uninstall_cleanup_site() {
	global $wpdb;

	$options = array( 'swo_settings', 'swo_queue', 'swo_log', 'swo_paused', 'swo_url_map', 'swo_url_map_built' );

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Remove transients used by the GitHub updater (key is md5-suffixed).
	$wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_swo\_github\_release\_%' OR option_name LIKE '\_transient\_timeout\_swo\_github\_release\_%'"
	);

	// Remove all plugin post meta.
	$meta_keys = array( '_swo_status', '_swo_original_data', '_swo_result', '_swo_error', '_swo_alt_generated' );

	foreach ( $meta_keys as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}
}

if ( is_multisite() ) {
	$site_ids = get_sites(
		array(
			'fields'                 => 'ids',
			'number'                 => 0,
			'update_site_meta_cache' => false,
		)
	);

	foreach ( $site_ids as $site_id ) {
		switch_to_blog( (int) $site_id );
		swo_uninstall_cleanup_site();
		restore_current_blog();
	}
} else {
	swo_uninstall_cleanup_site();
}
