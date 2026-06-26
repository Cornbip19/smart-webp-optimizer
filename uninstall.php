<?php
/**
 * Uninstall cleanup for Smart WebP Optimizer.
 *
 * Cleanup defaults are intentionally conservative: originals and optimized WebP
 * files are kept unless the site owner explicitly enables full WebP cleanup.
 *
 * @package SmartWebPOptimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$swo_cleaner_file = __DIR__ . '/includes/class-swo-uninstall-cleaner.php';

if ( is_readable( $swo_cleaner_file ) ) {
	require_once $swo_cleaner_file;
}

unset( $swo_cleaner_file );

if ( ! class_exists( 'SWO_Uninstall_Cleaner' ) ) {
	return;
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
		SWO_Uninstall_Cleaner::cleanup_site();
		restore_current_blog();
	}
} else {
	SWO_Uninstall_Cleaner::cleanup_site();
}
