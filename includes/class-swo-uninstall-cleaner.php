<?php
/**
 * Shared uninstall cleanup and filesystem diagnostics for Smart WebP Optimizer.
 *
 * @package SmartWebPOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'SWO_Uninstall_Cleaner' ) ) {
	/**
	 * Cleanup helpers that can run from uninstall.php without loading the main plugin.
	 */
	final class SWO_Uninstall_Cleaner {
		const OPTION_SETTINGS    = 'swo_settings';
		const OPTION_QUEUE       = 'swo_queue';
		const OPTION_LOG         = 'swo_log';
		const OPTION_PAUSED      = 'swo_paused';
		const OPTION_URL_MAP     = 'swo_url_map';
		const OPTION_MAP_BUILT   = 'swo_url_map_built';
		const OPTION_REPORT      = 'swo_uninstall_report';
		const TEMP_DIR           = 'smart-webp-optimizer-temp';
		const WEBP_SUFFIX        = '-swo';
		const PLUGIN_BASENAME    = 'smart-webp-optimizer/smart-webp-optimizer.php';
		const GITHUB_CACHE_PREFIX = 'swo_github_release_';

		/**
		 * Post meta keys owned by the plugin.
		 *
		 * @var string[]
		 */
		private static $meta_keys = array(
			'_swo_status',
			'_swo_original_data',
			'_swo_result',
			'_swo_error',
			'_swo_alt_generated',
		);

		/**
		 * Cleanup defaults. These are intentionally conservative.
		 *
		 * @return array
		 */
		public static function default_cleanup_settings() {
			return array(
				'uninstall_keep_webp'                => true,
				'uninstall_delete_cache'             => true,
				'uninstall_delete_logs_temp'         => true,
				'uninstall_delete_settings_history'  => false,
			);
		}

		/**
		 * Merge and normalize cleanup settings.
		 *
		 * @param array $settings Saved settings.
		 * @return array
		 */
		public static function normalize_cleanup_settings( $settings ) {
			$settings = is_array( $settings ) ? $settings : array();
			$settings = wp_parse_args( $settings, self::default_cleanup_settings() );

			return array(
				'uninstall_keep_webp'               => ! empty( $settings['uninstall_keep_webp'] ),
				'uninstall_delete_cache'            => ! empty( $settings['uninstall_delete_cache'] ),
				'uninstall_delete_logs_temp'        => ! empty( $settings['uninstall_delete_logs_temp'] ),
				'uninstall_delete_settings_history' => ! empty( $settings['uninstall_delete_settings_history'] ),
			);
		}

		/**
		 * Get cleanup settings from the current site.
		 *
		 * @return array
		 */
		public static function get_cleanup_settings() {
			return self::normalize_cleanup_settings( get_option( self::OPTION_SETTINGS, array() ) );
		}

		/**
		 * Cleanup a single site during uninstall.
		 *
		 * @return array Cleanup report.
		 */
		public static function cleanup_site() {
			$settings = self::get_cleanup_settings();
			$report   = array(
				'time'     => current_time( 'mysql' ),
				'settings' => $settings,
				'actions'  => array(),
				'failures' => array(),
			);

			self::record_action( $report, 'start', 'Started Smart WebP Optimizer uninstall cleanup.' );

			if ( empty( $settings['uninstall_keep_webp'] ) ) {
				self::rollback_tracked_attachments( $report );
			}

			if ( ! empty( $settings['uninstall_delete_logs_temp'] ) ) {
				delete_option( self::OPTION_LOG );
				self::record_action( $report, 'delete_option', self::OPTION_LOG );
				self::delete_temp_directory( $report );
			}

			if ( ! empty( $settings['uninstall_delete_cache'] ) ) {
				foreach ( array( self::OPTION_QUEUE, self::OPTION_PAUSED, self::OPTION_URL_MAP, self::OPTION_MAP_BUILT ) as $option ) {
					delete_option( $option );
					self::record_action( $report, 'delete_option', $option );
				}

				self::delete_github_release_transients( $report );
			}

			if ( ! empty( $settings['uninstall_delete_settings_history'] ) ) {
				foreach ( self::$meta_keys as $meta_key ) {
					delete_post_meta_by_key( $meta_key );
					self::record_action( $report, 'delete_post_meta_by_key', $meta_key );
				}

				delete_option( self::OPTION_SETTINGS );
				self::record_action( $report, 'delete_option', self::OPTION_SETTINGS );
			}

			if ( empty( $report['failures'] ) ) {
				delete_option( self::OPTION_REPORT );
				self::record_action( $report, 'complete', 'Cleanup completed without recorded failures.' );
			} else {
				update_option( self::OPTION_REPORT, $report, false );
				self::log_failures( $report );
			}

			return $report;
		}

		/**
		 * Delete updater release transients.
		 *
		 * @param array $report Cleanup report.
		 * @return void
		 */
		private static function delete_github_release_transients( &$report ) {
			global $wpdb;

			$release_like = $wpdb->esc_like( '_transient_' . self::GITHUB_CACHE_PREFIX ) . '%';
			$timeout_like = $wpdb->esc_like( '_transient_timeout_' . self::GITHUB_CACHE_PREFIX ) . '%';
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$release_like,
					$timeout_like
				)
			);

			self::record_action( $report, 'delete_transients', self::GITHUB_CACHE_PREFIX );
		}

		/**
		 * Roll back optimized attachments and delete only tracked generated WebP files.
		 *
		 * @param array $report Cleanup report.
		 * @return void
		 */
		private static function rollback_tracked_attachments( &$report ) {
			$query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => '_swo_original_data', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				)
			);

			$attachment_ids = array_map( 'absint', (array) $query->posts );

			if ( $attachment_ids ) {
				update_meta_cache( 'post', $attachment_ids );
			}

			foreach ( $attachment_ids as $attachment_id ) {
				$original_data = get_post_meta( $attachment_id, '_swo_original_data', true );

				if ( ! is_array( $original_data ) ) {
					continue;
				}

				self::rollback_attachment( $attachment_id, $original_data, $report );
			}
		}

		/**
		 * Roll back one attachment from saved original data.
		 *
		 * @param int   $attachment_id Attachment ID.
		 * @param array $original_data Original metadata.
		 * @param array $report        Cleanup report.
		 * @return void
		 */
		private static function rollback_attachment( $attachment_id, $original_data, &$report ) {
			$url_map = isset( $original_data['url_map'] ) && is_array( $original_data['url_map'] ) ? $original_data['url_map'] : array();

			if ( $url_map ) {
				$reverse_map = array();

				foreach ( $url_map as $old_url => $new_url ) {
					$reverse_map[ $new_url ] = $old_url;
				}

				self::replace_urls_in_posts( $reverse_map, isset( $original_data['updated_posts'] ) ? $original_data['updated_posts'] : null, $report );
				self::remove_from_url_map( array_keys( $url_map ) );
			}

			if ( ! empty( $original_data['attached_file'] ) ) {
				$original_path = self::absolute_upload_path( $original_data['attached_file'] );

				if ( $original_path && file_exists( $original_path ) ) {
					update_attached_file( $attachment_id, $original_path );
					self::record_action( $report, 'restore_attached_file', $attachment_id . ': ' . $original_data['attached_file'] );
				} else {
					self::record_failure( $report, 'restore_attached_file', $original_data['attached_file'], 'Original file is missing; generated WebP files were not treated as originals.' );
				}
			}

			if ( isset( $original_data['metadata'] ) && is_array( $original_data['metadata'] ) ) {
				wp_update_attachment_metadata( $attachment_id, $original_data['metadata'] );
			}

			if ( ! empty( $original_data['mime_type'] ) ) {
				wp_update_post(
					array(
						'ID'             => $attachment_id,
						'post_mime_type' => sanitize_mime_type( $original_data['mime_type'] ),
					)
				);
			}

			if ( ! empty( $original_data['created_files'] ) && is_array( $original_data['created_files'] ) ) {
				foreach ( $original_data['created_files'] as $relative_file ) {
					self::delete_tracked_webp_file( $relative_file, $report );
				}
			}

			$original_data['url_map']       = array();
			$original_data['updated_posts'] = array();
			$original_data['created_files'] = array();
			update_post_meta( $attachment_id, '_swo_original_data', $original_data );
			update_post_meta( $attachment_id, '_swo_status', 'rolled_back' );
			delete_post_meta( $attachment_id, '_swo_result' );
			delete_post_meta( $attachment_id, '_swo_error' );
		}

		/**
		 * Delete a tracked generated WebP file only if it is safely inside uploads.
		 *
		 * @param string $relative_file Relative upload path.
		 * @param array  $report        Cleanup report.
		 * @return void
		 */
		private static function delete_tracked_webp_file( $relative_file, &$report ) {
			$path = self::absolute_upload_path( $relative_file );

			if ( ! $path || ! self::is_inside_uploads( $path ) ) {
				self::record_failure( $report, 'delete_webp', (string) $relative_file, 'Skipped because the path is outside uploads.' );
				return;
			}

			if ( '.webp' !== strtolower( substr( $path, -5 ) ) || false === strpos( wp_basename( $path ), self::WEBP_SUFFIX ) ) {
				self::record_failure( $report, 'delete_webp', $path, 'Skipped because the file is not a tracked Smart WebP output.' );
				return;
			}

			if ( ! file_exists( $path ) ) {
				self::record_action( $report, 'delete_webp_missing', $path );
				return;
			}

			if ( wp_delete_file( $path ) || ! file_exists( $path ) ) {
				self::record_action( $report, 'delete_webp', $path );
				return;
			}

			self::record_failure( $report, 'delete_webp', $path, 'WordPress could not delete the tracked WebP file.' );
		}

		/**
		 * Delete the plugin-owned temporary uploads directory.
		 *
		 * @param array $report Cleanup report.
		 * @return void
		 */
		private static function delete_temp_directory( &$report ) {
			$uploads = wp_upload_dir();

			if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
				self::record_failure( $report, 'delete_temp_dir', self::TEMP_DIR, 'Uploads directory is unavailable.' );
				return;
			}

			$dir = wp_normalize_path( trailingslashit( $uploads['basedir'] ) . self::TEMP_DIR );

			if ( ! is_dir( $dir ) ) {
				self::record_action( $report, 'delete_temp_dir_missing', $dir );
				return;
			}

			if ( ! self::is_inside_uploads( $dir ) || self::TEMP_DIR !== basename( $dir ) ) {
				self::record_failure( $report, 'delete_temp_dir', $dir, 'Skipped because the directory is not the plugin temp directory inside uploads.' );
				return;
			}

			self::delete_directory_recursive( $dir, $report );
		}

		/**
		 * Recursively delete a known-safe directory.
		 *
		 * @param string $dir    Directory path.
		 * @param array  $report Cleanup report.
		 * @return void
		 */
		private static function delete_directory_recursive( $dir, &$report ) {
			$dir = wp_normalize_path( $dir );

			if ( ! is_dir( $dir ) ) {
				return;
			}

			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $iterator as $item ) {
				$path = wp_normalize_path( $item->getPathname() );

				if ( $item->isDir() ) {
					if ( ! @rmdir( $path ) && is_dir( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
						self::record_failure( $report, 'delete_temp_subdir', $path, 'Could not remove temporary directory.' );
					}
				} elseif ( wp_delete_file( $path ) || ! file_exists( $path ) ) {
					self::record_action( $report, 'delete_temp_file', $path );
				} else {
					self::record_failure( $report, 'delete_temp_file', $path, 'Could not remove temporary file.' );
				}
			}

			if ( ! @rmdir( $dir ) && is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
				self::record_failure( $report, 'delete_temp_dir', $dir, 'Could not remove temporary directory.' );
				return;
			}

			self::record_action( $report, 'delete_temp_dir', $dir );
		}

		/**
		 * Replace URLs in public post content.
		 *
		 * @param array      $url_map  Map old URL => new URL.
		 * @param array|null $post_ids Optional post IDs.
		 * @param array      $report   Cleanup report.
		 * @return void
		 */
		private static function replace_urls_in_posts( $url_map, $post_ids, &$report ) {
			global $wpdb;

			$url_map = array_filter( (array) $url_map );

			if ( empty( $url_map ) ) {
				return;
			}

			$post_types = array_values( get_post_types( array( 'public' => true ), 'names' ) );
			$post_types = array_diff( $post_types, array( 'attachment' ) );

			if ( empty( $post_types ) ) {
				return;
			}

			$args         = $post_types;
			$type_tokens  = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
			$sql          = "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type IN ($type_tokens) AND post_status <> 'auto-draft'";
			$post_ids     = is_array( $post_ids ) ? array_filter( array_map( 'absint', $post_ids ) ) : null;
			$like_clauses = array();

			if ( $post_ids ) {
				$id_tokens = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
				$sql      .= " AND ID IN ($id_tokens)";
				$args      = array_merge( $args, $post_ids );
			} else {
				foreach ( array_keys( $url_map ) as $old_url ) {
					$like_clauses[] = 'post_content LIKE %s';
					$args[]         = '%' . $wpdb->esc_like( $old_url ) . '%';
					$like_clauses[] = 'post_content LIKE %s';
					$args[]         = '%' . $wpdb->esc_like( self::json_escape_url( $old_url ) ) . '%';
				}

				$sql .= ' AND (' . implode( ' OR ', $like_clauses ) . ')';
			}

			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );

			foreach ( (array) $rows as $row ) {
				if ( self::content_has_serialized( $row->post_content ) ) {
					self::record_failure( $report, 'reverse_content_replacement', 'post:' . absint( $row->ID ), 'Skipped serialized content to avoid corruption.' );
					continue;
				}

				$new_content = $row->post_content;

				foreach ( $url_map as $old_url => $new_url ) {
					$new_content = str_replace( $old_url, $new_url, $new_content );
					$new_content = str_replace( self::json_escape_url( $old_url ), self::json_escape_url( $new_url ), $new_content );
				}

				if ( $new_content !== $row->post_content ) {
					wp_update_post(
						array(
							'ID'           => absint( $row->ID ),
							'post_content' => wp_slash( $new_content ),
						)
					);
					self::record_action( $report, 'reverse_content_replacement', 'post:' . absint( $row->ID ) );
				}
			}
		}

		/**
		 * Remove original URL keys from the global delivery map.
		 *
		 * @param array $old_urls Original URLs.
		 * @return void
		 */
		private static function remove_from_url_map( $old_urls ) {
			$stored = get_option( self::OPTION_URL_MAP, array() );

			if ( ! is_array( $stored ) || empty( $stored ) ) {
				return;
			}

			$changed = false;

			foreach ( (array) $old_urls as $old_url ) {
				if ( isset( $stored[ $old_url ] ) ) {
					unset( $stored[ $old_url ] );
					$changed = true;
				}
			}

			if ( $changed ) {
				update_option( self::OPTION_URL_MAP, $stored, false );
			}
		}

		/**
		 * Build filesystem status for the active admin diagnostics.
		 *
		 * @param string $plugin_file Main plugin file path.
		 * @return array
		 */
		public static function filesystem_status( $plugin_file ) {
			if ( ! function_exists( 'get_filesystem_method' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			$plugin_dir = wp_normalize_path( dirname( $plugin_file ) );
			$uploads    = wp_upload_dir();
			$status     = array(
				'ok'                  => true,
				'filesystem_method'   => function_exists( 'get_filesystem_method' ) ? get_filesystem_method( array(), defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : dirname( $plugin_dir ) ) : 'unknown',
				'issues'              => array(),
				'plugin_dir'          => self::path_status( $plugin_dir ),
				'plugin_parent'       => self::path_status( dirname( $plugin_dir ) ),
				'unexpected_entries'  => array(),
				'development_entries' => array(),
				'unwritable_entries'  => array(),
				'upload_temp'         => array(),
				'tracked_webp'        => self::tracked_webp_status(),
				'last_report'         => self::safe_report_summary( get_option( self::OPTION_REPORT, array() ) ),
			);

			self::inspect_plugin_directory( $plugin_dir, $status );

			if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
				$temp_dir              = wp_normalize_path( trailingslashit( $uploads['basedir'] ) . self::TEMP_DIR );
				$status['upload_temp'] = self::path_status( $temp_dir );
				$status['upload_temp']['exists'] = is_dir( $temp_dir );
				$status['upload_temp']['file_count'] = is_dir( $temp_dir ) ? self::count_directory_files( $temp_dir ) : 0;
			} else {
				$status['upload_temp'] = array(
					'exists'  => false,
					'issue'   => 'Uploads directory unavailable.',
					'display' => self::TEMP_DIR,
				);
				$status['issues'][] = 'Uploads directory is unavailable.';
			}

			if ( ! is_writable( dirname( $plugin_dir ) ) ) {
				$status['issues'][] = 'The plugins directory is not writable by PHP; WordPress may need filesystem credentials or corrected ownership to delete this plugin.';
			}

			if ( ! is_writable( $plugin_dir ) ) {
				$status['issues'][] = 'The plugin directory is not writable by PHP; recursive deletion may fail on direct-filesystem hosts.';
			}

			if ( ! empty( $status['unwritable_entries'] ) ) {
				$status['issues'][] = 'One or more plugin files or folders are not writable by PHP.';
			}

			if ( ! empty( $status['unexpected_entries'] ) ) {
				$status['issues'][] = 'Unexpected files or folders exist in the plugin directory.';
			}

			$status['ok'] = empty( $status['issues'] );

			return $status;
		}

		/**
		 * Inspect plugin directory contents.
		 *
		 * @param string $plugin_dir Plugin directory.
		 * @param array  $status     Status object.
		 * @return void
		 */
		private static function inspect_plugin_directory( $plugin_dir, &$status ) {
			$expected = array(
				'assets',
				'assets/admin.css',
				'assets/admin.js',
				'includes',
				'includes/class-swo-github-updater.php',
				'includes/class-swo-uninstall-cleaner.php',
				'LICENSE',
				'README.md',
				'smart-webp-optimizer.php',
				'uninstall.php',
			);
			$development = array( '.git', '.github', '.gitignore', '.distignore' );
			$expected    = array_fill_keys( $expected, true );
			$development = array_fill_keys( $development, true );

			if ( ! is_dir( $plugin_dir ) ) {
				$status['issues'][] = 'Plugin directory does not exist.';
				return;
			}

			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $plugin_dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				$path     = wp_normalize_path( $item->getPathname() );
				$relative = ltrim( substr( $path, strlen( trailingslashit( $plugin_dir ) ) ), '/' );
				$top      = strtok( $relative, '/' );

				if ( isset( $development[ $top ] ) ) {
					if ( ! in_array( $top, $status['development_entries'], true ) ) {
						$status['development_entries'][] = $top;
					}
					continue;
				}

				if ( ! isset( $expected[ $relative ] ) ) {
					$status['unexpected_entries'][] = $relative;
				}

				if ( ! is_writable( $path ) ) {
					$status['unwritable_entries'][] = $relative;
				}
			}
		}

		/**
		 * Gather tracked WebP file status from attachment metadata.
		 *
		 * @return array
		 */
		private static function tracked_webp_status() {
			$query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => '_swo_original_data', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				)
			);

			$attachment_ids = array_map( 'absint', (array) $query->posts );
			$total          = 0;
			$existing       = 0;
			$missing        = 0;
			$outside        = 0;

			if ( $attachment_ids ) {
				update_meta_cache( 'post', $attachment_ids );
			}

			foreach ( $attachment_ids as $attachment_id ) {
				$original_data = get_post_meta( $attachment_id, '_swo_original_data', true );
				$created_files = isset( $original_data['created_files'] ) && is_array( $original_data['created_files'] ) ? $original_data['created_files'] : array();

				foreach ( $created_files as $relative_file ) {
					++$total;
					$path = self::absolute_upload_path( $relative_file );

					if ( ! $path || ! self::is_inside_uploads( $path ) ) {
						++$outside;
					} elseif ( file_exists( $path ) ) {
						++$existing;
					} else {
						++$missing;
					}
				}
			}

			return array(
				'attachments' => count( $attachment_ids ),
				'total'       => $total,
				'existing'    => $existing,
				'missing'     => $missing,
				'outside'     => $outside,
			);
		}

		/**
		 * Return safe status for one path.
		 *
		 * @param string $path File or directory path.
		 * @return array
		 */
		private static function path_status( $path ) {
			$exists = file_exists( $path );

			return array(
				'display'  => self::display_path( $path ),
				'exists'   => $exists,
				'writable' => $exists ? is_writable( $path ) : is_writable( dirname( $path ) ),
				'mode'     => $exists ? substr( sprintf( '%o', fileperms( $path ) ), -4 ) : '',
				'owner'    => $exists ? (string) @fileowner( $path ) : '', // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
				'group'    => $exists ? (string) @filegroup( $path ) : '', // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
			);
		}

		/**
		 * Count files in a directory.
		 *
		 * @param string $dir Directory path.
		 * @return int
		 */
		private static function count_directory_files( $dir ) {
			$count = 0;

			if ( ! is_dir( $dir ) ) {
				return 0;
			}

			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( $item->isFile() ) {
					++$count;
				}
			}

			return $count;
		}

		/**
		 * Record a cleanup action.
		 *
		 * @param array  $report Cleanup report.
		 * @param string $action Action name.
		 * @param string $path   Path or detail.
		 * @return void
		 */
		private static function record_action( &$report, $action, $path ) {
			$report['actions'][] = array(
				'action' => sanitize_key( $action ),
				'path'   => (string) $path,
			);
		}

		/**
		 * Record a cleanup failure.
		 *
		 * @param array  $report Cleanup report.
		 * @param string $action Action name.
		 * @param string $path   Path or detail.
		 * @param string $reason Failure reason.
		 * @return void
		 */
		private static function record_failure( &$report, $action, $path, $reason ) {
			$report['failures'][] = array(
				'action' => sanitize_key( $action ),
				'path'   => (string) $path,
				'reason' => (string) $reason,
			);
		}

		/**
		 * Write cleanup failures to PHP error log.
		 *
		 * @param array $report Cleanup report.
		 * @return void
		 */
		public static function log_failures( $report ) {
			if ( empty( $report['failures'] ) || ! is_array( $report['failures'] ) ) {
				return;
			}

			foreach ( $report['failures'] as $failure ) {
				error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					sprintf(
						'Smart WebP Optimizer uninstall cleanup failed: action=%s path=%s reason=%s',
						isset( $failure['action'] ) ? $failure['action'] : '',
						isset( $failure['path'] ) ? $failure['path'] : '',
						isset( $failure['reason'] ) ? $failure['reason'] : ''
					)
				);
			}
		}

		/**
		 * Return a REST-safe summary of the saved uninstall report.
		 *
		 * @param mixed $report Stored report.
		 * @return array
		 */
		private static function safe_report_summary( $report ) {
			if ( ! is_array( $report ) ) {
				return array();
			}

			$summary = array(
				'time'          => isset( $report['time'] ) ? (string) $report['time'] : '',
				'failure_count' => ! empty( $report['failures'] ) && is_array( $report['failures'] ) ? count( $report['failures'] ) : 0,
				'failures'      => array(),
			);

			if ( empty( $report['failures'] ) || ! is_array( $report['failures'] ) ) {
				return $summary;
			}

			foreach ( array_slice( $report['failures'], 0, 20 ) as $failure ) {
				$path = isset( $failure['path'] ) ? (string) $failure['path'] : '';

				$summary['failures'][] = array(
					'action' => isset( $failure['action'] ) ? sanitize_key( $failure['action'] ) : '',
					'path'   => self::display_path( $path ),
					'reason' => isset( $failure['reason'] ) ? (string) $failure['reason'] : '',
				);
			}

			return $summary;
		}

		/**
		 * Detect PHP-serialized content.
		 *
		 * @param string $content Content.
		 * @return bool
		 */
		private static function content_has_serialized( $content ) {
			if ( ! is_string( $content ) || '' === $content ) {
				return false;
			}

			return (bool) preg_match( '/(?:^|[;{])(?:s:\d+:"|a:\d+:\{|O:\d+:")/', $content );
		}

		/**
		 * Escape URLs as block JSON often stores them.
		 *
		 * @param string $url URL.
		 * @return string
		 */
		private static function json_escape_url( $url ) {
			return str_replace( '/', '\\/', $url );
		}

		/**
		 * Convert relative upload path to absolute path.
		 *
		 * @param string $relative_path Relative path.
		 * @return string
		 */
		private static function absolute_upload_path( $relative_path ) {
			if ( '' === (string) $relative_path ) {
				return '';
			}

			$uploads = wp_upload_dir();

			if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
				return '';
			}

			return wp_normalize_path( trailingslashit( $uploads['basedir'] ) . ltrim( $relative_path, '/\\' ) );
		}

		/**
		 * Whether a path is inside uploads.
		 *
		 * @param string $path Path.
		 * @return bool
		 */
		private static function is_inside_uploads( $path ) {
			$uploads = wp_upload_dir();

			if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
				return false;
			}

			$path = wp_normalize_path( $path );
			$base = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );

			return 0 === strpos( $path, $base );
		}

		/**
		 * Return a non-secret display path.
		 *
		 * @param string $path Absolute path.
		 * @return string
		 */
		private static function display_path( $path ) {
			$path = wp_normalize_path( $path );

			if ( defined( 'ABSPATH' ) ) {
				$root = wp_normalize_path( ABSPATH );

				if ( 0 === strpos( $path, $root ) ) {
					return ltrim( substr( $path, strlen( $root ) ), '/' );
				}
			}

			if ( defined( 'WP_CONTENT_DIR' ) ) {
				$content = wp_normalize_path( WP_CONTENT_DIR );

				if ( 0 === strpos( $path, $content ) ) {
					return 'wp-content/' . ltrim( substr( $path, strlen( $content ) ), '/' );
				}
			}

			return wp_basename( $path );
		}
	}
}
