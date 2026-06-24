<?php
/**
 * Plugin Name: Smart WebP Optimizer
 * Plugin URI: https://github.com/Cornbip19/smart-webp-optimizer
 * Description: Converts Media Library images to WebP, targets small file sizes, replaces page URLs safely, and fills missing alt text.
 * Version: 1.1.1
 * Author: Cornbip19
 * Author URI: https://github.com/Cornbip19
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: https://github.com/Cornbip19/smart-webp-optimizer
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: smart-webp-optimizer
 *
 * @package SmartWebPOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load the optional GitHub updater. A missing file must never block the core plugin.
$swo_updater_file = plugin_dir_path( __FILE__ ) . 'includes/class-swo-github-updater.php';
if ( is_readable( $swo_updater_file ) ) {
	require_once $swo_updater_file;
}
unset( $swo_updater_file );

if ( ! class_exists( 'SWO_Smart_WebP_Optimizer' ) ) {
	/**
	 * Main plugin controller.
	 */
	final class SWO_Smart_WebP_Optimizer {
		const VERSION              = '1.1.1';
		const OPTION_SETTINGS      = 'swo_settings';
		const OPTION_QUEUE         = 'swo_queue';
		const OPTION_LOG           = 'swo_log';
		const OPTION_PAUSED        = 'swo_paused';
		const META_STATUS          = '_swo_status';
		const META_ORIGINAL_DATA   = '_swo_original_data';
		const META_RESULT          = '_swo_result';
		const META_ERROR           = '_swo_error';
		const META_ALT_GENERATED   = '_swo_alt_generated';
		const REST_NAMESPACE       = 'swo/v1';
		const WEBP_SUFFIX          = '-swo';
		const DEFAULT_BATCH_SIZE   = 3;
		const MAX_BATCH_SIZE       = 10;
		const START_QUALITY        = 85;
		const QUALITY_STEP         = 5;
		const DIMENSION_RATIO      = 0.9;
		const ABS_MIN_DIMENSION    = 200;

		/**
		 * Prevent recursive optimization during upload metadata generation.
		 *
		 * @var bool
		 */
		private $optimizing_upload = false;

		/**
		 * Get singleton instance.
		 *
		 * @return self
		 */
		public static function instance() {
			static $instance = null;

			if ( null === $instance ) {
				$instance = new self();
			}

			return $instance;
		}

		/**
		 * Constructor.
		 */
		private function __construct() {
			add_action( 'init', array( $this, 'register_hooks' ) );
		}

		/**
		 * Plugin activation.
		 *
		 * @return void
		 */
		public static function activate() {
			if ( false === get_option( self::OPTION_SETTINGS, false ) ) {
				add_option( self::OPTION_SETTINGS, self::default_settings(), '', false );
			}

			if ( false === get_option( self::OPTION_QUEUE, false ) ) {
				add_option( self::OPTION_QUEUE, array(), '', false );
			}

			if ( false === get_option( self::OPTION_LOG, false ) ) {
				add_option( self::OPTION_LOG, array(), '', false );
			}

			if ( false === get_option( self::OPTION_PAUSED, false ) ) {
				add_option( self::OPTION_PAUSED, false, '', false );
			}
		}

		/**
		 * Register WordPress hooks.
		 *
		 * @return void
		 */
		public function register_hooks() {
			add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
			add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'maybe_optimize_upload' ), 20, 3 );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
		}

		/**
		 * Default plugin settings.
		 *
		 * @return array
		 */
		public static function default_settings() {
			return array(
				'target_kb'                => 75,
				'max_kb'                   => 200,
				'min_quality'              => 72,
				'allow_downscale'          => true,
				'min_dimension'            => 640,
				'max_dimension'            => 2560,
				'auto_optimize_uploads'    => true,
				'reoptimize_from_original' => true,
				'generate_alt_text'        => true,
				'replace_post_content'     => true,
				'keep_originals'           => true,
			);
		}

		/**
		 * Get sanitized settings with defaults.
		 *
		 * @return array
		 */
		private function get_settings() {
			$saved    = get_option( self::OPTION_SETTINGS, array() );
			$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );

			$settings['target_kb']                = max( 1, absint( $settings['target_kb'] ) );
			$settings['max_kb']                   = max( $settings['target_kb'], absint( $settings['max_kb'] ) );
			$settings['min_quality']              = min( 100, max( 1, absint( $settings['min_quality'] ) ) );
			$settings['allow_downscale']          = (bool) $settings['allow_downscale'];
			$settings['min_dimension']            = max( self::ABS_MIN_DIMENSION, absint( $settings['min_dimension'] ) );
			$settings['max_dimension']            = max( $settings['min_dimension'], absint( $settings['max_dimension'] ) );
			$settings['auto_optimize_uploads']    = (bool) $settings['auto_optimize_uploads'];
			$settings['reoptimize_from_original'] = (bool) $settings['reoptimize_from_original'];
			$settings['generate_alt_text']        = (bool) $settings['generate_alt_text'];
			$settings['replace_post_content']     = (bool) $settings['replace_post_content'];
			$settings['keep_originals']           = true;

			return $settings;
		}

		/**
		 * Sanitize options from the admin settings form.
		 *
		 * @param array $input Raw input.
		 * @return array
		 */
		public function sanitize_settings( $input ) {
			$defaults = self::default_settings();
			$input    = is_array( $input ) ? $input : array();

			$target_kb     = min( 2048, max( 1, absint( $input['target_kb'] ?? $defaults['target_kb'] ) ) );
			$min_dimension = min( 8192, max( self::ABS_MIN_DIMENSION, absint( $input['min_dimension'] ?? $defaults['min_dimension'] ) ) );

			return array(
				'target_kb'                => $target_kb,
				'max_kb'                   => min( 4096, max( $target_kb, absint( $input['max_kb'] ?? $defaults['max_kb'] ) ) ),
				'min_quality'              => min( 100, max( 1, absint( $input['min_quality'] ?? $defaults['min_quality'] ) ) ),
				'allow_downscale'          => ! empty( $input['allow_downscale'] ),
				'min_dimension'            => $min_dimension,
				'max_dimension'            => min( 8192, max( $min_dimension, absint( $input['max_dimension'] ?? $defaults['max_dimension'] ) ) ),
				'auto_optimize_uploads'    => ! empty( $input['auto_optimize_uploads'] ),
				'reoptimize_from_original' => ! empty( $input['reoptimize_from_original'] ),
				'generate_alt_text'        => ! empty( $input['generate_alt_text'] ),
				'replace_post_content'     => ! empty( $input['replace_post_content'] ),
				'keep_originals'           => true,
			);
		}

		/**
		 * Register admin settings.
		 *
		 * @return void
		 */
		public function register_settings() {
			register_setting(
				'swo_settings_group',
				self::OPTION_SETTINGS,
				array(
					'type'              => 'array',
					'sanitize_callback' => array( $this, 'sanitize_settings' ),
					'default'           => self::default_settings(),
				)
			);
		}

		/**
		 * Add settings link on Plugins screen.
		 *
		 * @param array $links Existing action links.
		 * @return array
		 */
		public function plugin_action_links( $links ) {
			$url = admin_url( 'upload.php?page=smart-webp-optimizer' );
			array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'smart-webp-optimizer' ) . '</a>' );

			return $links;
		}

		/**
		 * Register admin page.
		 *
		 * @return void
		 */
		public function register_admin_page() {
			add_media_page(
				__( 'Image Optimizer', 'smart-webp-optimizer' ),
				__( 'Image Optimizer', 'smart-webp-optimizer' ),
				'manage_options',
				'smart-webp-optimizer',
				array( $this, 'render_admin_page' )
			);
		}

		/**
		 * Enqueue admin assets.
		 *
		 * @param string $hook Current admin page hook.
		 * @return void
		 */
		public function enqueue_admin_assets( $hook ) {
			if ( false === strpos( $hook, 'smart-webp-optimizer' ) ) {
				return;
			}

			$base_url = plugin_dir_url( __FILE__ );

			wp_enqueue_style(
				'swo-admin',
				$base_url . 'assets/admin.css',
				array(),
				self::VERSION
			);

			wp_enqueue_script(
				'swo-admin',
				$base_url . 'assets/admin.js',
				array(),
				self::VERSION,
				true
			);

			wp_localize_script(
				'swo-admin',
				'SmartWebpOptimizer',
				array(
					'restUrl' => esc_url_raw( rest_url( self::REST_NAMESPACE ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
				)
			);
		}

		/**
		 * Render the Media admin page.
		 *
		 * @return void
		 */
		public function render_admin_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$settings = $this->get_settings();
			$opt      = esc_attr( self::OPTION_SETTINGS );
			?>
			<div class="wrap swo-app">
				<header class="swo-topbar">
					<div class="swo-topbar-title">
						<span class="swo-logo" aria-hidden="true">WebP</span>
						<div>
							<h1><?php esc_html_e( 'Smart WebP Optimizer', 'smart-webp-optimizer' ); ?></h1>
							<p class="swo-subtitle"><?php esc_html_e( 'Compress and convert your Media Library to WebP under your size target.', 'smart-webp-optimizer' ); ?></p>
						</div>
					</div>
					<span class="swo-status-pill" id="swo-paused-state"><?php esc_html_e( 'Loading…', 'smart-webp-optimizer' ); ?></span>
				</header>

				<nav class="swo-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Optimizer sections', 'smart-webp-optimizer' ); ?>">
					<button type="button" class="swo-tab is-active" id="swo-tab-dashboard" data-tab="dashboard" role="tab" aria-selected="true" aria-controls="swo-panel-dashboard"><?php esc_html_e( 'Dashboard', 'smart-webp-optimizer' ); ?></button>
					<button type="button" class="swo-tab" id="swo-tab-settings" data-tab="settings" role="tab" aria-selected="false" aria-controls="swo-panel-settings"><?php esc_html_e( 'Settings', 'smart-webp-optimizer' ); ?></button>
					<button type="button" class="swo-tab" id="swo-tab-activity" data-tab="activity" role="tab" aria-selected="false" aria-controls="swo-panel-activity"><?php esc_html_e( 'Activity Log', 'smart-webp-optimizer' ); ?></button>
				</nav>

				<section class="swo-tabpanel is-active" id="swo-panel-dashboard" data-panel="dashboard" role="tabpanel" aria-labelledby="swo-tab-dashboard">
					<div class="swo-stats" id="swo-stats" aria-live="polite">
						<div class="swo-stat" data-accent="supported"><strong data-stat="supported_total">—</strong><span><?php esc_html_e( 'Supported images', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="queued"><strong data-stat="queue_count">—</strong><span><?php esc_html_e( 'Queued', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="optimized"><strong data-stat="optimized">—</strong><span><?php esc_html_e( 'Optimized', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="skipped"><strong data-stat="skipped">—</strong><span><?php esc_html_e( 'Skipped', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="error"><strong data-stat="error">—</strong><span><?php esc_html_e( 'Errors', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="saved"><strong id="swo-saved">0 KB</strong><span><?php esc_html_e( 'Saved this run', 'smart-webp-optimizer' ); ?></span></div>
					</div>

					<div class="swo-panel swo-run">
						<div class="swo-progress-row">
							<div class="swo-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
								<div id="swo-progress-bar"></div>
							</div>
							<div class="swo-progress-label" id="swo-progress-label"><?php esc_html_e( 'Idle', 'smart-webp-optimizer' ); ?></div>
						</div>

						<div class="swo-actions">
							<button type="button" class="button button-primary button-hero" id="swo-scan"><?php esc_html_e( 'Scan Media Library', 'smart-webp-optimizer' ); ?></button>
							<button type="button" class="button button-hero" id="swo-process"><?php esc_html_e( 'Optimize Queue', 'smart-webp-optimizer' ); ?></button>
							<button type="button" class="button" id="swo-pause"><?php esc_html_e( 'Pause', 'smart-webp-optimizer' ); ?></button>
							<button type="button" class="button" id="swo-resume"><?php esc_html_e( 'Resume', 'smart-webp-optimizer' ); ?></button>
							<span class="swo-actions-spacer"></span>
							<button type="button" class="button button-link-delete" id="swo-rollback"><?php esc_html_e( 'Rollback all', 'smart-webp-optimizer' ); ?></button>
						</div>

						<p class="description" id="swo-message">
							<?php esc_html_e( 'Scan the Media Library, then optimize the queue. Originals are always kept for rollback.', 'smart-webp-optimizer' ); ?>
						</p>
					</div>

					<div class="swo-panel">
						<div class="swo-panel-header">
							<h2><?php esc_html_e( 'Live results', 'smart-webp-optimizer' ); ?></h2>
							<span class="swo-chip" id="swo-session-summary" hidden></span>
						</div>
						<div id="swo-results" class="swo-results" aria-live="polite">
							<p class="swo-empty"><?php esc_html_e( 'Results from the current optimization run will appear here, newest first.', 'smart-webp-optimizer' ); ?></p>
						</div>
					</div>
				</section>

				<section class="swo-tabpanel" id="swo-panel-settings" data-panel="settings" role="tabpanel" aria-labelledby="swo-tab-settings" hidden>
					<form method="post" action="options.php">
						<?php settings_fields( 'swo_settings_group' ); ?>

						<div class="swo-settings-grid">
							<div class="swo-card">
								<h3><?php esc_html_e( 'Size budget', 'smart-webp-optimizer' ); ?></h3>
								<p class="swo-card-hint"><?php esc_html_e( 'The two-tier target: hit the first size; only use the maximum when quality would otherwise suffer.', 'smart-webp-optimizer' ); ?></p>

								<div class="swo-field">
									<label for="swo-target-kb"><?php esc_html_e( 'Target size', 'smart-webp-optimizer' ); ?></label>
									<div class="swo-input-unit"><input id="swo-target-kb" name="<?php echo $opt; ?>[target_kb]" type="number" min="1" max="2048" value="<?php echo esc_attr( $settings['target_kb'] ); ?>" /><span><?php esc_html_e( 'KB', 'smart-webp-optimizer' ); ?></span></div>
									<p class="description"><?php esc_html_e( 'Primary goal. Each image is compressed (and resized if allowed) to stay under this size.', 'smart-webp-optimizer' ); ?></p>
								</div>

								<div class="swo-field">
									<label for="swo-max-kb"><?php esc_html_e( 'Maximum size', 'smart-webp-optimizer' ); ?></label>
									<div class="swo-input-unit"><input id="swo-max-kb" name="<?php echo $opt; ?>[max_kb]" type="number" min="1" max="4096" value="<?php echo esc_attr( $settings['max_kb'] ); ?>" /><span><?php esc_html_e( 'KB', 'smart-webp-optimizer' ); ?></span></div>
									<p class="description"><?php esc_html_e( 'Used only when the target cannot be met without dropping below the minimum quality.', 'smart-webp-optimizer' ); ?></p>
								</div>
							</div>

							<div class="swo-card">
								<h3><?php esc_html_e( 'Quality &amp; resizing', 'smart-webp-optimizer' ); ?></h3>
								<p class="swo-card-hint"><?php esc_html_e( 'Quality is never pushed below the floor; resizing is what lets large photos reach the target.', 'smart-webp-optimizer' ); ?></p>

								<div class="swo-field">
									<label for="swo-min-quality"><?php esc_html_e( 'Minimum quality', 'smart-webp-optimizer' ); ?></label>
									<div class="swo-input-unit"><input id="swo-min-quality" name="<?php echo $opt; ?>[min_quality]" type="number" min="1" max="100" value="<?php echo esc_attr( $settings['min_quality'] ); ?>" /><span><?php esc_html_e( '/ 100', 'smart-webp-optimizer' ); ?></span></div>
									<p class="description"><?php esc_html_e( 'WebP quality is never reduced below this value.', 'smart-webp-optimizer' ); ?></p>
								</div>

								<label class="swo-toggle"><input name="<?php echo $opt; ?>[allow_downscale]" type="checkbox" value="1" <?php checked( $settings['allow_downscale'] ); ?> /><span><?php esc_html_e( 'Resize large images when needed to meet the target size', 'smart-webp-optimizer' ); ?></span></label>

								<div class="swo-field-inline">
									<div class="swo-field">
										<label for="swo-min-dimension"><?php esc_html_e( 'Smallest dimension when resizing', 'smart-webp-optimizer' ); ?></label>
										<div class="swo-input-unit"><input id="swo-min-dimension" name="<?php echo $opt; ?>[min_dimension]" type="number" min="200" max="8192" value="<?php echo esc_attr( $settings['min_dimension'] ); ?>" /><span><?php esc_html_e( 'px', 'smart-webp-optimizer' ); ?></span></div>
									</div>
									<div class="swo-field">
										<label for="swo-max-dimension"><?php esc_html_e( 'Largest stored dimension', 'smart-webp-optimizer' ); ?></label>
										<div class="swo-input-unit"><input id="swo-max-dimension" name="<?php echo $opt; ?>[max_dimension]" type="number" min="200" max="8192" value="<?php echo esc_attr( $settings['max_dimension'] ); ?>" /><span><?php esc_html_e( 'px', 'smart-webp-optimizer' ); ?></span></div>
									</div>
								</div>
							</div>

							<div class="swo-card">
								<h3><?php esc_html_e( 'Automation &amp; behavior', 'smart-webp-optimizer' ); ?></h3>
								<p class="swo-card-hint"><?php esc_html_e( 'How the plugin behaves around uploads, content, and rollbacks.', 'smart-webp-optimizer' ); ?></p>

								<label class="swo-toggle"><input name="<?php echo $opt; ?>[auto_optimize_uploads]" type="checkbox" value="1" <?php checked( $settings['auto_optimize_uploads'] ); ?> /><span><?php esc_html_e( 'Optimize new uploads automatically', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[reoptimize_from_original]" type="checkbox" value="1" <?php checked( $settings['reoptimize_from_original'] ); ?> /><span><?php esc_html_e( 'Re-optimize already-converted images from their saved originals', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[generate_alt_text]" type="checkbox" value="1" <?php checked( $settings['generate_alt_text'] ); ?> /><span><?php esc_html_e( 'Generate missing alt text locally', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[replace_post_content]" type="checkbox" value="1" <?php checked( $settings['replace_post_content'] ); ?> /><span><?php esc_html_e( 'Replace page and post image URLs', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle is-locked"><input type="checkbox" value="1" checked disabled /><span><?php esc_html_e( 'Keep originals for rollback (always on)', 'smart-webp-optimizer' ); ?></span></label>
							</div>
						</div>

						<?php submit_button( __( 'Save Settings', 'smart-webp-optimizer' ) ); ?>
					</form>
				</section>

				<section class="swo-tabpanel" id="swo-panel-activity" data-panel="activity" role="tabpanel" aria-labelledby="swo-tab-activity" hidden>
					<div class="swo-panel">
						<div class="swo-panel-header">
							<h2><?php esc_html_e( 'Activity Log', 'smart-webp-optimizer' ); ?></h2>
							<button type="button" class="button" id="swo-refresh"><?php esc_html_e( 'Refresh', 'smart-webp-optimizer' ); ?></button>
						</div>
						<div id="swo-log" class="swo-log" aria-live="polite"></div>
					</div>
				</section>
			</div>
			<?php
		}

		/**
		 * Register REST routes.
		 *
		 * @return void
		 */
		public function register_rest_routes() {
			register_rest_route(
				self::REST_NAMESPACE,
				'/status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_status' ),
					'permission_callback' => array( $this, 'rest_permission' ),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/scan',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_scan' ),
					'permission_callback' => array( $this, 'rest_permission' ),
					'args'                => array(
						'force' => array(
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/process',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_process' ),
					'permission_callback' => array( $this, 'rest_permission' ),
					'args'                => array(
						'batch_size' => array(
							'default'           => self::DEFAULT_BATCH_SIZE,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/rollback',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_rollback' ),
					'permission_callback' => array( $this, 'rest_permission' ),
					'args'                => array(
						'attachment_id' => array(
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'batch_size'    => array(
							'default'           => self::DEFAULT_BATCH_SIZE,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/pause',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_pause' ),
					'permission_callback' => array( $this, 'rest_permission' ),
					'args'                => array(
						'paused' => array(
							'default'           => true,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				)
			);
		}

		/**
		 * REST permission callback.
		 *
		 * @return bool
		 */
		public function rest_permission() {
			return current_user_can( 'manage_options' );
		}

		/**
		 * REST status endpoint.
		 *
		 * @return WP_REST_Response
		 */
		public function rest_status() {
			return rest_ensure_response( $this->get_status_payload() );
		}

		/**
		 * REST scan endpoint.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public function rest_scan( $request ) {
			$force = rest_sanitize_boolean( $request->get_param( 'force' ) );
			$ids   = $this->get_candidate_attachment_ids( $force );

			foreach ( $ids as $attachment_id ) {
				update_post_meta( $attachment_id, self::META_STATUS, 'queued' );
				delete_post_meta( $attachment_id, self::META_ERROR );
			}

			$this->set_queue( $ids );
			update_option( self::OPTION_PAUSED, false, false );
			$this->add_log( sprintf( 'Scan completed. %d image(s) queued.', count( $ids ) ) );

			return rest_ensure_response(
				array_merge(
					$this->get_status_payload(),
					array(
						'queued_ids' => $ids,
					)
				)
			);
		}

		/**
		 * REST process endpoint.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public function rest_process( $request ) {
			if ( (bool) get_option( self::OPTION_PAUSED, false ) ) {
				return rest_ensure_response(
					array_merge(
						$this->get_status_payload(),
						array(
							'processed' => array(),
							'message'   => 'Optimization is paused.',
						)
					)
				);
			}

			$batch_size = min( self::MAX_BATCH_SIZE, max( 1, absint( $request->get_param( 'batch_size' ) ) ) );
			$queue      = $this->get_queue();
			$batch      = array_splice( $queue, 0, $batch_size );
			$processed  = array();

			foreach ( $batch as $attachment_id ) {
				$attachment_id = absint( $attachment_id );

				if ( ! $attachment_id ) {
					continue;
				}

				update_post_meta( $attachment_id, self::META_STATUS, 'processing' );

				$result = $this->optimize_attachment( $attachment_id );

				if ( is_wp_error( $result ) ) {
					update_post_meta( $attachment_id, self::META_STATUS, 'error' );
					update_post_meta( $attachment_id, self::META_ERROR, $result->get_error_message() );
					$this->add_log( sprintf( 'Attachment %d failed: %s', $attachment_id, $result->get_error_message() ), 'error' );
					$processed[] = array(
						'id'      => $attachment_id,
						'name'    => $this->attachment_label( $attachment_id ),
						'status'  => 'error',
						'message' => $result->get_error_message(),
					);
					continue;
				}

				$processed[] = $this->processed_item( $attachment_id, $result );
			}

			$this->set_queue( $queue );

			return rest_ensure_response(
				array_merge(
					$this->get_status_payload(),
					array(
						'processed' => $processed,
					)
				)
			);
		}

		/**
		 * Build an enriched processed-item payload for the admin live feed.
		 *
		 * @param int   $attachment_id Attachment ID.
		 * @param array $result        Optimization result.
		 * @return array
		 */
		private function processed_item( $attachment_id, $result ) {
			$converted = isset( $result['converted'] ) && is_array( $result['converted'] ) ? $result['converted'] : array();
			$saved     = 0;
			$orig_full = 0;
			$new_full  = 0;

			foreach ( $converted as $variant ) {
				$saved += max( 0, (int) $variant['source_size'] - (int) $variant['target_size'] );

				if ( 'full' === $variant['name'] ) {
					$orig_full = (int) $variant['source_size'];
					$new_full  = (int) $variant['target_size'];
				}
			}

			$summary = isset( $result['summary'] ) && is_array( $result['summary'] ) ? $result['summary'] : array();
			$tier    = ! empty( $result['target_met'] ) ? 'target' : ( ! empty( $summary['within_max'] ) ? 'within_max' : 'best_effort' );

			return array(
				'id'        => $attachment_id,
				'name'      => $this->attachment_label( $attachment_id ),
				'status'    => $result['status'] ?? 'unknown',
				'message'   => $result['message'] ?? '',
				'tier'      => 'skipped' === ( $result['status'] ?? '' ) ? 'skipped' : $tier,
				'files'     => count( $converted ),
				'orig_kb'   => $orig_full ? round( $orig_full / 1024, 1 ) : 0,
				'new_kb'    => $new_full ? round( $new_full / 1024, 1 ) : 0,
				'saved_kb'  => round( $saved / 1024, 1 ),
				'saved'     => $saved,
			);
		}

		/**
		 * Human-readable label for an attachment (title or filename).
		 *
		 * @param int $attachment_id Attachment ID.
		 * @return string
		 */
		private function attachment_label( $attachment_id ) {
			$title = get_the_title( $attachment_id );

			if ( '' !== trim( (string) $title ) ) {
				return $title;
			}

			$file = get_attached_file( $attachment_id );

			return $file ? wp_basename( $file ) : ( 'Attachment #' . absint( $attachment_id ) );
		}

		/**
		 * REST pause/resume endpoint.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public function rest_pause( $request ) {
			$paused = rest_sanitize_boolean( $request->get_param( 'paused' ) );
			update_option( self::OPTION_PAUSED, $paused, false );
			$this->add_log( $paused ? 'Optimization paused.' : 'Optimization resumed.' );

			return rest_ensure_response( $this->get_status_payload() );
		}

		/**
		 * REST rollback endpoint.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public function rest_rollback( $request ) {
			$attachment_id = absint( $request->get_param( 'attachment_id' ) );
			$batch_size    = min( self::MAX_BATCH_SIZE, max( 1, absint( $request->get_param( 'batch_size' ) ) ) );
			$rolled_back   = array();

			if ( $attachment_id ) {
				$result = $this->rollback_attachment( $attachment_id );

				if ( is_wp_error( $result ) ) {
					return new WP_Error( 'swo_rollback_failed', $result->get_error_message(), array( 'status' => 400 ) );
				}

				$rolled_back[] = $attachment_id;
			} else {
				$ids = $this->get_rollback_attachment_ids( $batch_size );

				foreach ( $ids as $id ) {
					$result = $this->rollback_attachment( $id );

					if ( ! is_wp_error( $result ) ) {
						$rolled_back[] = $id;
					}
				}
			}

			if ( $rolled_back ) {
				$this->add_log( sprintf( 'Rolled back %d attachment(s).', count( $rolled_back ) ) );
			}

			return rest_ensure_response(
				array_merge(
					$this->get_status_payload(),
					array(
						'rolled_back' => $rolled_back,
					)
				)
			);
		}

		/**
		 * Optimize new uploads when metadata is generated.
		 *
		 * @param array  $metadata      Attachment metadata.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $context       Metadata generation context.
		 * @return array
		 */
		public function maybe_optimize_upload( $metadata, $attachment_id, $context = 'create' ) {
			$settings = $this->get_settings();

			if ( $this->optimizing_upload || ! $settings['auto_optimize_uploads'] || 'create' !== $context ) {
				return $metadata;
			}

			$this->optimizing_upload = true;
			$result                  = $this->optimize_attachment( $attachment_id, $metadata, false );
			$this->optimizing_upload = false;

			if ( is_wp_error( $result ) || empty( $result['metadata'] ) || ! is_array( $result['metadata'] ) ) {
				return $metadata;
			}

			return $result['metadata'];
		}

		/**
		 * Optimize one attachment.
		 *
		 * @param int        $attachment_id Attachment ID.
		 * @param array|null $metadata      Optional current metadata.
		 * @param bool       $persist       Whether to persist attachment metadata here.
		 * @return array|WP_Error
		 */
		private function optimize_attachment( $attachment_id, $metadata = null, $persist = true ) {
			$attachment_id = absint( $attachment_id );
			$post          = get_post( $attachment_id );

			if ( ! $post || 'attachment' !== $post->post_type ) {
				return new WP_Error( 'swo_invalid_attachment', 'Attachment not found.' );
			}

			$settings      = $this->get_settings();
			$mime_type     = get_post_mime_type( $attachment_id );
			$original_data = get_post_meta( $attachment_id, self::META_ORIGINAL_DATA, true );

			// Re-optimize a previously converted image by restoring its saved original first.
			// Gated on $persist so the upload path (persist=false) never writes mid-filter.
			if ( $persist && 'image/webp' === $mime_type && $settings['reoptimize_from_original'] && $this->has_restorable_original( $original_data ) ) {
				$restored = $this->restore_original_state( $attachment_id, $original_data );

				if ( ! is_wp_error( $restored ) ) {
					$mime_type     = $restored['mime_type'];
					$metadata      = $restored['metadata'];
					$original_data = get_post_meta( $attachment_id, self::META_ORIGINAL_DATA, true );
				}
			}

			if ( 'image/gif' === $mime_type ) {
				return $this->mark_skipped( $attachment_id, 'GIF images are skipped to avoid breaking animation.' );
			}

			if ( 'image/webp' === $mime_type ) {
				return $this->mark_skipped( $attachment_id, 'Image is already WebP.' );
			}

			if ( ! in_array( $mime_type, array( 'image/jpeg', 'image/png' ), true ) ) {
				return $this->mark_skipped( $attachment_id, 'Unsupported image format.' );
			}

			$source_file = get_attached_file( $attachment_id );

			if ( ! $source_file || ! file_exists( $source_file ) ) {
				return new WP_Error( 'swo_missing_file', 'Original image file is missing.' );
			}

			if ( ! function_exists( 'wp_get_image_editor' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}

			if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
				return new WP_Error( 'swo_no_webp_support', 'This server image editor cannot write WebP files.' );
			}

			$metadata       = is_array( $metadata ) ? $metadata : wp_get_attachment_metadata( $attachment_id, true );
			$metadata       = is_array( $metadata ) ? $metadata : array();
			$new_metadata   = $metadata;
			$variants       = $this->collect_variants( $attachment_id, $metadata );
			$converted      = array();
			$created_files  = array();
			$url_map        = array();
			$full_file      = '';
			$full_long_edge = 0;
			$summary        = array(
				'target'      => 0,
				'within_max'  => 0,
				'best_effort' => 0,
				'max_size'    => 0,
			);

			if ( empty( $variants ) ) {
				return new WP_Error( 'swo_no_variants', 'No readable image files were found for this attachment.' );
			}

			if ( ! $this->has_restorable_original( $original_data ) ) {
				$original_data = array(
					'attached_file' => get_post_meta( $attachment_id, '_wp_attached_file', true ),
					'metadata'      => $metadata,
					'mime_type'     => $mime_type,
					'url_map'       => array(),
					'updated_posts' => array(),
					'created_files' => array(),
					'created_at'    => current_time( 'mysql' ),
				);
				update_post_meta( $attachment_id, self::META_ORIGINAL_DATA, $original_data );
			}

			foreach ( $variants as $variant ) {
				$is_full       = ( 'full' === $variant['name'] );
				$dimension_cap = $is_full ? 0 : $full_long_edge;
				$conversion    = $this->convert_variant( $variant['path'], $settings, $dimension_cap );

				if ( is_wp_error( $conversion ) || empty( $conversion['target_path'] ) ) {
					// The full image is authoritative: if it cannot be optimized, leave the whole
					// attachment untouched rather than mixing an original main file with WebP sub-sizes.
					// (collect_variants always returns 'full' first, so no sub-size has been written yet.)
					if ( $is_full ) {
						$reason = is_wp_error( $conversion ) ? $conversion->get_error_message() : 'No smaller WebP could be produced.';
						return $this->mark_skipped( $attachment_id, 'Full-size image left unchanged: ' . $reason );
					}

					continue;
				}

				$target_url = $this->path_to_url( $conversion['target_path'] );

				if ( $variant['url'] && $target_url ) {
					$url_map[ $variant['url'] ] = $target_url;
				}

				$target_rel      = $this->relative_upload_path( $conversion['target_path'] );
				$created_files[] = $target_rel;

				$tier                = $conversion['tier'];
				$summary[ $tier ]    = isset( $summary[ $tier ] ) ? $summary[ $tier ] + 1 : 1;
				$summary['max_size'] = max( $summary['max_size'], $conversion['target_size'] );

				$converted[] = array(
					'name'        => $variant['name'],
					'source_file' => wp_basename( $variant['path'] ),
					'target_file' => wp_basename( $conversion['target_path'] ),
					'source_size' => $conversion['source_size'],
					'target_size' => $conversion['target_size'],
					'quality'     => $conversion['quality'],
					'width'       => $conversion['width'],
					'height'      => $conversion['height'],
					'tier'        => $tier,
					'target_met'  => ( 'target' === $tier ),
				);

				if ( 'full' === $variant['name'] ) {
					$full_file                = $conversion['target_path'];
					$full_long_edge           = max( $conversion['width'], $conversion['height'] );
					$new_metadata['file']     = $target_rel;
					$new_metadata['width']    = $conversion['width'];
					$new_metadata['height']   = $conversion['height'];
					$new_metadata['filesize'] = $conversion['target_size'];
				} elseif ( isset( $new_metadata['sizes'][ $variant['name'] ] ) ) {
					$new_metadata['sizes'][ $variant['name'] ]['file']      = wp_basename( $conversion['target_path'] );
					$new_metadata['sizes'][ $variant['name'] ]['mime-type'] = 'image/webp';
					$new_metadata['sizes'][ $variant['name'] ]['filesize']  = $conversion['target_size'];
					$new_metadata['sizes'][ $variant['name'] ]['width']     = $conversion['width'];
					$new_metadata['sizes'][ $variant['name'] ]['height']    = $conversion['height'];
				}
			}

			if ( empty( $converted ) ) {
				return $this->mark_skipped( $attachment_id, 'No smaller WebP file could be produced.' );
			}

			if ( $full_file ) {
				update_attached_file( $attachment_id, $full_file );
				wp_update_post(
					array(
						'ID'             => $attachment_id,
						'post_mime_type' => 'image/webp',
					)
				);
			}

			if ( $persist ) {
				wp_update_attachment_metadata( $attachment_id, $new_metadata );
			}

			$replacement = array(
				'updated_posts' => array(),
				'replacements'  => 0,
			);

			if ( $settings['replace_post_content'] && ! empty( $url_map ) ) {
				$replacement = $this->replace_urls_in_posts( $url_map );
			}

			if ( $settings['generate_alt_text'] ) {
				$this->maybe_generate_alt_text( $attachment_id );
			}

			$original_data['url_map']       = array_merge( $original_data['url_map'] ?? array(), $url_map );
			$original_data['updated_posts'] = array_values( array_unique( array_merge( $original_data['updated_posts'] ?? array(), $replacement['updated_posts'] ) ) );
			$original_data['created_files'] = array_values( array_unique( array_merge( $original_data['created_files'] ?? array(), $created_files ) ) );
			update_post_meta( $attachment_id, self::META_ORIGINAL_DATA, $original_data );

			$all_target  = ( 0 === $summary['within_max'] + $summary['best_effort'] );
			$largest_kb  = round( $summary['max_size'] / 1024, 1 );
			$message     = sprintf(
				'Converted %d file(s). Largest %s KB. Under %d KB target: %d, within %d KB allowance: %d, best effort: %d.',
				count( $converted ),
				$largest_kb,
				$settings['target_kb'],
				$summary['target'],
				$settings['max_kb'],
				$summary['within_max'],
				$summary['best_effort']
			);

			$result = array(
				'status'          => 'optimized',
				'message'         => $message,
				'converted'       => $converted,
				'target_met'      => $all_target,
				'summary'         => $summary,
				'url_map'         => $url_map,
				'updated_posts'   => $replacement['updated_posts'],
				'replacements'    => $replacement['replacements'],
				'metadata'        => $new_metadata,
				'optimized_at'    => current_time( 'mysql' ),
				'allow_downscale' => $settings['allow_downscale'],
				'target_size_kb'  => $settings['target_kb'],
				'maximum_size_kb' => $settings['max_kb'],
				'minimum_quality' => $settings['min_quality'],
			);

			update_post_meta( $attachment_id, self::META_STATUS, 'optimized' );
			update_post_meta( $attachment_id, self::META_RESULT, $result );
			delete_post_meta( $attachment_id, self::META_ERROR );
			$this->add_log( sprintf( 'Attachment %d optimized. %s', $attachment_id, $message ) );

			return $result;
		}

		/**
		 * Mark an attachment as skipped.
		 *
		 * @param int    $attachment_id Attachment ID.
		 * @param string $message       Reason.
		 * @return array
		 */
		private function mark_skipped( $attachment_id, $message ) {
			update_post_meta( $attachment_id, self::META_STATUS, 'skipped' );
			update_post_meta( $attachment_id, self::META_ERROR, $message );
			$this->add_log( sprintf( 'Attachment %d skipped: %s', $attachment_id, $message ), 'warning' );

			return array(
				'status'  => 'skipped',
				'message' => $message,
			);
		}

		/**
		 * Collect original and resized image variants.
		 *
		 * @param int   $attachment_id Attachment ID.
		 * @param array $metadata      Attachment metadata.
		 * @return array
		 */
		private function collect_variants( $attachment_id, $metadata ) {
			$variants      = array();
			$seen_paths    = array();
			$attached_file = get_attached_file( $attachment_id );
			$attached_rel  = get_post_meta( $attachment_id, '_wp_attached_file', true );

			if ( $attached_file && file_exists( $attached_file ) ) {
				$variants[]                               = array(
					'name' => 'full',
					'path' => $attached_file,
					'rel'  => $attached_rel,
					'url'  => $this->path_to_url( $attached_file ),
				);
				$seen_paths[ wp_normalize_path( $attached_file ) ] = true;
			}

			if ( empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) || ! $attached_file ) {
				return $variants;
			}

			$base_dir = dirname( $attached_file );
			$rel_dir  = dirname( $attached_rel );
			$rel_dir  = in_array( $rel_dir, array( '.', '\\', '/' ), true ) ? '' : trim( $rel_dir, '/\\' );

			foreach ( $metadata['sizes'] as $size_name => $size_data ) {
				if ( empty( $size_data['file'] ) ) {
					continue;
				}

				$path = wp_normalize_path( $base_dir . '/' . $size_data['file'] );

				if ( isset( $seen_paths[ $path ] ) || ! file_exists( $path ) ) {
					continue;
				}

				$seen_paths[ $path ] = true;
				$rel                 = $rel_dir ? $rel_dir . '/' . $size_data['file'] : $size_data['file'];
				$variants[]          = array(
					// Keep the raw size key so metadata['sizes'][ name ] lookups match exactly
					// (sanitize_key would lowercase/strip custom size names and miss the entry).
					'name' => (string) $size_name,
					'path' => $path,
					'rel'  => $rel,
					'url'  => $this->path_to_url( $path ),
				);
			}

			return $variants;
		}

		/**
		 * Convert one file to WebP, searching dimension and quality to meet the size budget.
		 *
		 * Search order:
		 *   1. target  - largest dimension that fits the target size at quality >= floor.
		 *   2. within_max - keep the largest possible dimension at quality >= floor, using the
		 *      up-to-maximum allowance when the target cannot be met without losing quality.
		 *   3. within_max (forced) - shrink below the dimension floor only to honor the hard ceiling.
		 *   4. best_effort - the smallest WebP we could produce when even the ceiling is unreachable.
		 *
		 * @param string $source_path   Source file path.
		 * @param array  $settings      Plugin settings.
		 * @param int    $dimension_cap Optional extra cap on the long edge (used to keep sub-sizes
		 *                              no larger than the full image). 0 means no extra cap.
		 * @return array|WP_Error
		 */
		private function convert_variant( $source_path, $settings, $dimension_cap = 0 ) {
			$source_path = wp_normalize_path( $source_path );
			$source_size = file_exists( $source_path ) ? filesize( $source_path ) : 0;

			if ( ! $source_size ) {
				return new WP_Error( 'swo_empty_source', 'Source file is empty or missing.' );
			}

			$filetype = wp_check_filetype( $source_path );

			if ( empty( $filetype['type'] ) || ! in_array( $filetype['type'], array( 'image/jpeg', 'image/png' ), true ) ) {
				return new WP_Error( 'swo_unsupported_variant', 'Variant format is not supported.' );
			}

			$dimensions = @getimagesize( $source_path );

			if ( ! is_array( $dimensions ) || empty( $dimensions[0] ) || empty( $dimensions[1] ) ) {
				return new WP_Error( 'swo_unreadable_variant', 'Variant dimensions could not be read.' );
			}

			$native_long  = max( (int) $dimensions[0], (int) $dimensions[1] );
			$target_bytes = absint( $settings['target_kb'] ) * 1024;
			$max_bytes    = max( $target_bytes, absint( $settings['max_kb'] ) * 1024 );
			$q_start      = self::START_QUALITY;
			$q_floor      = min( $q_start, max( 1, absint( $settings['min_quality'] ) ) );
			$qualities    = $this->quality_steps( $q_start, $q_floor );

			$allow_downscale = ! empty( $settings['allow_downscale'] );
			$max_dimension   = absint( $settings['max_dimension'] );

			if ( $dimension_cap > 0 ) {
				$max_dimension = min( $max_dimension, absint( $dimension_cap ) );
			}

			// The "largest stored dimension" ceiling applies even when resize-to-target is off
			// (it only ever shrinks, never upscales). When resizing is off we keep a single rung at the cap.
			$start_long = min( $native_long, max( 1, $max_dimension ) );
			$dim_floor  = $allow_downscale ? max( 1, min( absint( $settings['min_dimension'] ), $start_long ) ) : $start_long;
			$ladder     = $this->dimension_ladder( $start_long, $dim_floor );

			$floor_sizes = array();
			$smallest    = null;
			$choice      = null;
			$tier        = '';

			// Phase 1: largest dimension that meets the target at an acceptable quality.
			foreach ( $ladder as $long_edge ) {
				$rung = $this->evaluate_rung( $source_path, $long_edge, $native_long, $qualities, $target_bytes, $smallest );

				if ( is_wp_error( $rung ) ) {
					continue;
				}

				$floor_sizes[ $long_edge ] = $rung['floor_size'];

				if ( $rung['meets'] ) {
					$choice = $rung['best'];
					$tier   = 'target';
					break;
				}
			}

			// Phase 2: keep quality and use the up-to-maximum allowance at the largest dimension.
			if ( ! $choice ) {
				foreach ( $ladder as $long_edge ) {
					if ( ! isset( $floor_sizes[ $long_edge ] ) || $floor_sizes[ $long_edge ] > $max_bytes ) {
						continue;
					}

					$rung = $this->evaluate_rung( $source_path, $long_edge, $native_long, $qualities, $max_bytes, $smallest );

					if ( is_wp_error( $rung ) ) {
						continue;
					}

					$choice = $rung['best'];
					$tier   = 'within_max';
					break;
				}
			}

			// Phase 3: shrink below the dimension floor only to respect the hard ceiling.
			if ( ! $choice && $allow_downscale ) {
				$long_edge = $dim_floor;

				while ( $long_edge > self::ABS_MIN_DIMENSION ) {
					$long_edge = max( self::ABS_MIN_DIMENSION, (int) floor( $long_edge * self::DIMENSION_RATIO ) );
					$rung      = $this->evaluate_rung( $source_path, $long_edge, $native_long, $qualities, $max_bytes, $smallest );

					if ( ! is_wp_error( $rung ) && $rung['floor_size'] <= $max_bytes ) {
						$choice = $rung['best'];
						$tier   = 'within_max';
						break;
					}

					if ( $long_edge <= self::ABS_MIN_DIMENSION ) {
						break;
					}
				}
			}

			// Phase 4: best effort - the smallest WebP we managed to produce.
			if ( ! $choice ) {
				if ( ! $smallest ) {
					return new WP_Error( 'swo_conversion_failed', 'The image editor could not create a WebP file.' );
				}

				$choice = $smallest;
				$tier   = 'best_effort';
			}

			// Render the winning combination to its final destination, reusing one decode.
			$target_path = $this->webp_target_path( $source_path );
			$editor      = $this->prepare_editor( $source_path, $choice['long'], $native_long );

			if ( is_wp_error( $editor ) ) {
				return $editor;
			}

			$final = $this->encode_to( $editor, $choice['quality'], $target_path );

			if ( is_wp_error( $final ) ) {
				return $final;
			}

			$final_path  = isset( $final['path'] ) ? $final['path'] : $target_path;
			$target_size = isset( $final['filesize'] ) ? (int) $final['filesize'] : ( file_exists( $final_path ) ? (int) filesize( $final_path ) : 0 );

			if ( ! $target_size || $target_size >= $source_size ) {
				wp_delete_file( $final_path );
				return new WP_Error( 'swo_not_smaller', 'Generated WebP was not smaller than the source file.' );
			}

			return array(
				'target_path' => $final_path,
				'source_size' => $source_size,
				'target_size' => $target_size,
				'quality'     => (int) $choice['quality'],
				'width'       => (int) $final['width'],
				'height'      => (int) $final['height'],
				'tier'        => $tier,
				'target_met'  => ( 'target' === $tier ),
			);
		}

		/**
		 * Build the descending list of qualities to try, from start down to the floor.
		 *
		 * @param int $start Highest quality.
		 * @param int $floor Lowest acceptable quality.
		 * @return array
		 */
		private function quality_steps( $start, $floor ) {
			$steps = array();

			for ( $quality = (int) $start; $quality > (int) $floor; $quality -= self::QUALITY_STEP ) {
				$steps[] = $quality;
			}

			$steps[] = (int) $floor;

			return array_values( array_unique( $steps ) );
		}

		/**
		 * Build a descending ladder of candidate long-edge dimensions.
		 *
		 * @param int $start Largest long edge.
		 * @param int $floor Smallest long edge.
		 * @return array
		 */
		private function dimension_ladder( $start, $floor ) {
			$start  = max( 1, (int) $start );
			$floor  = max( 1, min( (int) $floor, $start ) );
			$ladder = array();
			$dim    = $start;

			while ( true ) {
				$ladder[] = $dim;

				if ( $dim <= $floor ) {
					break;
				}

				$next = (int) floor( $dim * self::DIMENSION_RATIO );

				if ( $next >= $dim ) {
					$next = $dim - 1;
				}

				if ( $next < $floor ) {
					$next = $floor;
				}

				$dim = $next;
			}

			return array_values( array_unique( $ladder ) );
		}

		/**
		 * Return whichever probe result is smaller in bytes.
		 *
		 * @param array|null $current Current smallest probe.
		 * @param array      $probe   Candidate probe.
		 * @return array
		 */
		private function smaller_probe( $current, $probe ) {
			if ( null === $current || $probe['size'] < $current['size'] ) {
				return $probe;
			}

			return $current;
		}

		/**
		 * Evaluate one dimension rung: decode/resize once, then find the highest quality whose
		 * output fits within $limit_bytes (reusing the same in-memory editor for every quality).
		 *
		 * @param string     $source_path Source file path.
		 * @param int        $long_edge   Target long edge for this rung.
		 * @param int        $native_long Native long edge of the source.
		 * @param array      $qualities   Descending quality list (floor last).
		 * @param int        $limit_bytes Size budget to satisfy at this rung.
		 * @param array|null $smallest    Running smallest probe, updated by reference.
		 * @return array|WP_Error array{floor_size:int,best:array,meets:bool}
		 */
		private function evaluate_rung( $source_path, $long_edge, $native_long, $qualities, $limit_bytes, &$smallest ) {
			$editor = $this->prepare_editor( $source_path, $long_edge, $native_long );

			if ( is_wp_error( $editor ) ) {
				return $editor;
			}

			$q_floor = (int) end( $qualities );

			// Encode at the floor quality first - the smallest this rung can produce.
			$floor_probe = $this->encode_probe( $editor, $q_floor, $long_edge );

			if ( is_wp_error( $floor_probe ) ) {
				return $floor_probe;
			}

			$smallest = $this->smaller_probe( $smallest, $floor_probe );
			$best     = $floor_probe;
			$meets    = ( $floor_probe['size'] <= $limit_bytes );

			// If the budget is reachable here, find the HIGHEST quality that still fits it.
			if ( $meets ) {
				foreach ( $qualities as $quality ) {
					if ( $quality <= $q_floor ) {
						break;
					}

					$probe = $this->encode_probe( $editor, $quality, $long_edge );

					if ( is_wp_error( $probe ) ) {
						continue;
					}

					$smallest = $this->smaller_probe( $smallest, $probe );

					if ( $probe['size'] <= $limit_bytes ) {
						$best = $probe;
						break;
					}
				}
			}

			return array(
				'floor_size' => $floor_probe['size'],
				'best'       => $best,
				'meets'      => $meets,
			);
		}

		/**
		 * Load the source and downscale it once (downscale only, never upscale).
		 *
		 * @param string $source_path Source file path.
		 * @param int    $long_edge   Target long edge.
		 * @param int    $native_long Native long edge of the source.
		 * @return WP_Image_Editor|WP_Error
		 */
		private function prepare_editor( $source_path, $long_edge, $native_long ) {
			$editor = wp_get_image_editor( $source_path );

			if ( is_wp_error( $editor ) ) {
				return $editor;
			}

			if ( (int) $long_edge > 0 && (int) $long_edge < (int) $native_long ) {
				$resized = $editor->resize( (int) $long_edge, (int) $long_edge, false );

				if ( is_wp_error( $resized ) ) {
					return $resized;
				}
			}

			return $editor;
		}

		/**
		 * Save the current editor image as WebP at the given quality to a throwaway file,
		 * measure it, then delete it. Returns size and dimensions only.
		 *
		 * @param WP_Image_Editor $editor    Prepared (and possibly resized) editor.
		 * @param int             $quality   WebP quality.
		 * @param int             $long_edge Long edge this rung represents.
		 * @return array|WP_Error
		 */
		private function encode_probe( $editor, $quality, $long_edge ) {
			$saved = $this->encode_to( $editor, $quality, $this->temp_webp_path() );

			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$probe = array(
				'size'    => (int) $saved['filesize'],
				'width'   => (int) ( $saved['width'] ?? 0 ),
				'height'  => (int) ( $saved['height'] ?? 0 ),
				'quality' => (int) $quality,
				'long'    => (int) $long_edge,
			);

			wp_delete_file( $saved['path'] );

			return $probe;
		}

		/**
		 * Set quality and save the current editor image as WebP to a destination path.
		 * The editor image is not mutated, so the same editor can be saved repeatedly.
		 *
		 * @param WP_Image_Editor $editor      Prepared editor.
		 * @param int             $quality     WebP quality.
		 * @param string          $destination Output path.
		 * @return array|WP_Error Save result with a guaranteed 'path' and 'filesize'.
		 */
		private function encode_to( $editor, $quality, $destination ) {
			$editor->set_quality( (int) $quality );
			$saved = $editor->save( $destination, 'image/webp' );

			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$path = isset( $saved['path'] ) ? $saved['path'] : $destination;

			if ( ! $this->is_valid_webp( $path ) ) {
				wp_delete_file( $path );
				return new WP_Error( 'swo_invalid_webp', 'The image editor produced an invalid WebP file.' );
			}

			clearstatcache( true, $path );
			$saved['path']     = $path;
			$saved['filesize'] = isset( $saved['filesize'] ) ? (int) $saved['filesize'] : ( file_exists( $path ) ? (int) filesize( $path ) : 0 );

			return $saved;
		}

		/**
		 * Build a unique temporary WebP path for probing.
		 *
		 * @return string
		 */
		private function temp_webp_path() {
			return wp_normalize_path( trailingslashit( get_temp_dir() ) . uniqid( 'swo-probe-', true ) . '.webp' );
		}

		/**
		 * Build deterministic WebP target path.
		 *
		 * @param string $source_path Source path.
		 * @return string
		 */
		private function webp_target_path( $source_path ) {
			$info = pathinfo( $source_path );
			$base = wp_normalize_path( $info['dirname'] . '/' . $info['filename'] . self::WEBP_SUFFIX );
			$path = $base . '.webp';

			if ( ! file_exists( $path ) ) {
				return $path;
			}

			for ( $i = 2; $i < 100; $i++ ) {
				$candidate = $base . '-' . $i . '.webp';

				if ( ! file_exists( $candidate ) ) {
					return $candidate;
				}
			}

			// Fall back to a unique name rather than silently overwriting an existing file.
			return $base . '-' . uniqid() . '.webp';
		}

		/**
		 * Validate WebP image file.
		 *
		 * @param string $path File path.
		 * @return bool
		 */
		private function is_valid_webp( $path ) {
			if ( ! file_exists( $path ) ) {
				return false;
			}

			$size = @getimagesize( $path );

			return is_array( $size ) && ! empty( $size['mime'] ) && 'image/webp' === $size['mime'];
		}

		/**
		 * Generate missing alt text from local metadata.
		 *
		 * @param int $attachment_id Attachment ID.
		 * @return void
		 */
		private function maybe_generate_alt_text( $attachment_id ) {
			$current_alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );

			if ( '' !== $current_alt ) {
				return;
			}

			$attachment = get_post( $attachment_id );

			if ( ! $attachment ) {
				return;
			}

			$candidates = array(
				$this->clean_alt_candidate( wp_get_attachment_caption( $attachment_id ) ),
				$this->clean_alt_candidate( $attachment->post_title ),
				$this->humanize_filename( get_attached_file( $attachment_id ) ),
			);

			if ( $attachment->post_parent ) {
				$parent_title = get_the_title( $attachment->post_parent );

				if ( $parent_title ) {
					$candidates[] = $this->clean_alt_candidate( $parent_title );
				}
			}

			$alt = '';

			foreach ( $candidates as $candidate ) {
				if ( $candidate && ! $this->looks_like_placeholder_alt( $candidate ) ) {
					$alt = $candidate;
					break;
				}
			}

			if ( '' === $alt ) {
				return;
			}

			$alt = mb_substr( $alt, 0, 125 );
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
			update_post_meta( $attachment_id, self::META_ALT_GENERATED, true );
		}

		/**
		 * Clean alt text candidate.
		 *
		 * @param string $text Candidate text.
		 * @return string
		 */
		private function clean_alt_candidate( $text ) {
			$text = wp_strip_all_tags( (string) $text );
			$text = preg_replace( '/\s+/', ' ', $text );
			$text = trim( $text );

			return $text;
		}

		/**
		 * Convert filename into human readable text.
		 *
		 * @param string $path File path.
		 * @return string
		 */
		private function humanize_filename( $path ) {
			if ( ! $path ) {
				return '';
			}

			$name = pathinfo( $path, PATHINFO_FILENAME );
			$name = preg_replace( '/-\d+x\d+$/', '', $name );
			$name = preg_replace( '/-swo$/', '', $name );
			$name = str_replace( array( '-', '_' ), ' ', $name );
			$name = preg_replace( '/\s+/', ' ', $name );
			$name = trim( strtolower( $name ) );

			return $name ? ucwords( $name ) : '';
		}

		/**
		 * Detect weak placeholder alt text.
		 *
		 * @param string $text Candidate text.
		 * @return bool
		 */
		private function looks_like_placeholder_alt( $text ) {
			$normalized = strtolower( trim( $text ) );

			if ( preg_match( '/^(img|image|photo|picture|screenshot|untitled)(\s+\d+)?$/', $normalized ) ) {
				return true;
			}

			return (bool) preg_match( '/^(dsc|img|image)[\s_-]?\d+$/', $normalized );
		}

		/**
		 * Replace URLs in public post content.
		 *
		 * @param array      $url_map  Map old URL => new URL.
		 * @param array|null $post_ids Optional post IDs to limit updates.
		 * @return array
		 */
		private function replace_urls_in_posts( $url_map, $post_ids = null ) {
			global $wpdb;

			$url_map = array_filter( $url_map );

			if ( empty( $url_map ) ) {
				return array(
					'updated_posts' => array(),
					'replacements'  => 0,
				);
			}

			$post_types = array_values( get_post_types( array( 'public' => true ), 'names' ) );
			$post_types = array_diff( $post_types, array( 'attachment' ) );

			if ( empty( $post_types ) ) {
				return array(
					'updated_posts' => array(),
					'replacements'  => 0,
				);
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
					$args[]         = '%' . $wpdb->esc_like( $this->json_escape_url( $old_url ) ) . '%';
				}

				$sql .= ' AND (' . implode( ' OR ', $like_clauses ) . ')';
			}

			$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
			$updated      = array();
			$replacements = 0;

			foreach ( $rows as $row ) {
				$new_content = $row->post_content;

				foreach ( $url_map as $old_url => $new_url ) {
					$count       = 0;
					$new_content = str_replace( $old_url, $new_url, $new_content, $count );
					$replacements += $count;

					$count       = 0;
					$new_content = str_replace( $this->json_escape_url( $old_url ), $this->json_escape_url( $new_url ), $new_content, $count );
					$replacements += $count;
				}

				if ( $new_content !== $row->post_content ) {
					wp_update_post(
						array(
							'ID'           => absint( $row->ID ),
							'post_content' => wp_slash( $new_content ),
						)
					);
					$updated[] = absint( $row->ID );
				}
			}

			return array(
				'updated_posts' => array_values( array_unique( $updated ) ),
				'replacements'  => $replacements,
			);
		}

		/**
		 * Escape URL the same way block JSON content often stores it.
		 *
		 * @param string $url URL.
		 * @return string
		 */
		private function json_escape_url( $url ) {
			return str_replace( '/', '\\/', $url );
		}

		/**
		 * Roll back one optimized attachment.
		 *
		 * @param int $attachment_id Attachment ID.
		 * @return array|WP_Error
		 */
		private function rollback_attachment( $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			$original_data = get_post_meta( $attachment_id, self::META_ORIGINAL_DATA, true );

			if ( ! is_array( $original_data ) || empty( $original_data['attached_file'] ) ) {
				return new WP_Error( 'swo_no_rollback_data', 'No rollback data exists for this attachment.' );
			}

			$restored = $this->restore_original_state( $attachment_id, $original_data );

			if ( is_wp_error( $restored ) ) {
				return $restored;
			}

			update_post_meta( $attachment_id, self::META_STATUS, 'rolled_back' );
			delete_post_meta( $attachment_id, self::META_RESULT );
			delete_post_meta( $attachment_id, self::META_ERROR );

			return array(
				'status'  => 'rolled_back',
				'message' => 'Attachment restored to original files and metadata.',
			);
		}

		/**
		 * Whether an attachment has a saved original that can be restored and re-optimized.
		 *
		 * @param mixed $original_data Saved original data.
		 * @return bool
		 */
		private function has_restorable_original( $original_data ) {
			if ( ! is_array( $original_data ) || empty( $original_data['attached_file'] ) ) {
				return false;
			}

			$mime_type = isset( $original_data['mime_type'] ) ? $original_data['mime_type'] : '';

			if ( ! in_array( $mime_type, array( 'image/jpeg', 'image/png' ), true ) ) {
				return false;
			}

			$path = $this->absolute_upload_path( $original_data['attached_file'] );

			return $path && file_exists( $path );
		}

		/**
		 * Restore an attachment's original files, metadata, mime type and URLs.
		 *
		 * Reverses the content URL replacements, deletes generated WebP files, restores the
		 * original attached file/metadata/mime, and clears the "what we changed" bookkeeping
		 * while preserving the pristine original data for future rollbacks.
		 *
		 * @param int   $attachment_id Attachment ID.
		 * @param array $original_data Saved original data.
		 * @return array|WP_Error
		 */
		private function restore_original_state( $attachment_id, $original_data ) {
			if ( ! is_array( $original_data ) || empty( $original_data['attached_file'] ) ) {
				return new WP_Error( 'swo_no_rollback_data', 'No rollback data exists for this attachment.' );
			}

			$url_map = isset( $original_data['url_map'] ) && is_array( $original_data['url_map'] ) ? $original_data['url_map'] : array();

			if ( $url_map ) {
				$reverse_map = array();

				foreach ( $url_map as $old_url => $new_url ) {
					$reverse_map[ $new_url ] = $old_url;
				}

				$this->replace_urls_in_posts( $reverse_map, $original_data['updated_posts'] ?? null );
			}

			if ( ! empty( $original_data['created_files'] ) && is_array( $original_data['created_files'] ) ) {
				foreach ( $original_data['created_files'] as $relative_file ) {
					$path = $this->absolute_upload_path( $relative_file );

					if ( $path && file_exists( $path ) && $this->is_inside_uploads( $path ) ) {
						wp_delete_file( $path );
					}
				}
			}

			$original_path = $this->absolute_upload_path( $original_data['attached_file'] );

			if ( $original_path && file_exists( $original_path ) ) {
				update_attached_file( $attachment_id, $original_path );
			}

			$metadata = isset( $original_data['metadata'] ) && is_array( $original_data['metadata'] ) ? $original_data['metadata'] : array();
			wp_update_attachment_metadata( $attachment_id, $metadata );

			$mime_type = ! empty( $original_data['mime_type'] ) ? sanitize_mime_type( $original_data['mime_type'] ) : get_post_mime_type( $attachment_id );

			if ( ! empty( $original_data['mime_type'] ) ) {
				wp_update_post(
					array(
						'ID'             => $attachment_id,
						'post_mime_type' => $mime_type,
					)
				);
			}

			$original_data['url_map']       = array();
			$original_data['updated_posts'] = array();
			$original_data['created_files'] = array();
			update_post_meta( $attachment_id, self::META_ORIGINAL_DATA, $original_data );

			return array(
				'metadata'      => $metadata,
				'mime_type'     => $mime_type,
				'attached_file' => $original_path,
			);
		}

		/**
		 * Get attachment IDs that can be rolled back.
		 *
		 * @param int $limit Max IDs.
		 * @return array
		 */
		private function get_rollback_attachment_ids( $limit ) {
			$query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => max( 1, absint( $limit ) ),
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array(
						array(
							'key'   => self::META_STATUS,
							'value' => 'optimized',
						),
					),
				)
			);

			return array_map( 'absint', $query->posts );
		}

		/**
		 * Get candidate attachment IDs.
		 *
		 * @param bool $force Include already optimized images.
		 * @return array
		 */
		private function get_candidate_attachment_ids( $force = false ) {
			$query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);

			$ids = array();

			foreach ( $query->posts as $attachment_id ) {
				$attachment_id = absint( $attachment_id );
				$status        = (string) get_post_meta( $attachment_id, self::META_STATUS, true );

				if ( ! $force && in_array( $status, array( 'optimized', 'queued', 'processing' ), true ) ) {
					continue;
				}

				$ids[] = $attachment_id;
			}

			return $ids;
		}

		/**
		 * Get current status payload for admin UI.
		 *
		 * @return array
		 */
		private function get_status_payload() {
			return array(
				'time'            => current_time( 'mysql' ),
				'paused'          => (bool) get_option( self::OPTION_PAUSED, false ),
				'queue_count'     => count( $this->get_queue() ),
				'supported_total' => $this->count_supported_attachments(),
				'counts'          => array(
					'queued'      => $this->count_by_status( 'queued' ),
					'processing'  => $this->count_by_status( 'processing' ),
					'optimized'   => $this->count_by_status( 'optimized' ),
					'skipped'     => $this->count_by_status( 'skipped' ),
					'error'       => $this->count_by_status( 'error' ),
					'rolled_back' => $this->count_by_status( 'rolled_back' ),
				),
				'logs'            => $this->get_logs(),
			);
		}

		/**
		 * Count attachments by plugin status.
		 *
		 * @param string $status Status value.
		 * @return int
		 */
		private function count_by_status( $status ) {
			$query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => false,
					'meta_query'     => array(
						array(
							'key'   => self::META_STATUS,
							'value' => sanitize_key( $status ),
						),
					),
				)
			);

			return absint( $query->found_posts );
		}

		/**
		 * Count JPEG/PNG attachments.
		 *
		 * @return int
		 */
		private function count_supported_attachments() {
			$query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => array( 'image/jpeg', 'image/png' ),
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => false,
				)
			);

			return absint( $query->found_posts );
		}

		/**
		 * Get queue option.
		 *
		 * @return array
		 */
		private function get_queue() {
			$queue = get_option( self::OPTION_QUEUE, array() );

			if ( ! is_array( $queue ) ) {
				return array();
			}

			return array_values( array_filter( array_map( 'absint', $queue ) ) );
		}

		/**
		 * Set queue option.
		 *
		 * @param array $queue Attachment IDs.
		 * @return void
		 */
		private function set_queue( $queue ) {
			$queue = array_values( array_unique( array_filter( array_map( 'absint', (array) $queue ) ) ) );
			update_option( self::OPTION_QUEUE, $queue, false );
		}

		/**
		 * Add log item.
		 *
		 * @param string $message Log message.
		 * @param string $level   Log level.
		 * @return void
		 */
		private function add_log( $message, $level = 'info' ) {
			$logs = get_option( self::OPTION_LOG, array() );
			$logs = is_array( $logs ) ? $logs : array();

			array_unshift(
				$logs,
				array(
					'time'    => current_time( 'mysql' ),
					'level'   => sanitize_key( $level ),
					'message' => sanitize_text_field( $message ),
				)
			);

			$logs = array_slice( $logs, 0, 100 );
			update_option( self::OPTION_LOG, $logs, false );
		}

		/**
		 * Get logs.
		 *
		 * @return array
		 */
		private function get_logs() {
			$logs = get_option( self::OPTION_LOG, array() );

			return is_array( $logs ) ? $logs : array();
		}

		/**
		 * Convert absolute upload path to relative path.
		 *
		 * @param string $path Absolute path.
		 * @return string
		 */
		private function relative_upload_path( $path ) {
			$uploads = wp_upload_dir();
			$path    = wp_normalize_path( $path );
			$base    = wp_normalize_path( $uploads['basedir'] );

			if ( 0 === strpos( $path, trailingslashit( $base ) ) ) {
				return ltrim( substr( $path, strlen( $base ) ), '/' );
			}

			return _wp_relative_upload_path( $path );
		}

		/**
		 * Convert relative upload path to absolute path.
		 *
		 * @param string $relative_path Relative upload path.
		 * @return string
		 */
		private function absolute_upload_path( $relative_path ) {
			if ( ! $relative_path ) {
				return '';
			}

			$uploads = wp_upload_dir();

			return wp_normalize_path( trailingslashit( $uploads['basedir'] ) . ltrim( $relative_path, '/\\' ) );
		}

		/**
		 * Convert upload file path to URL.
		 *
		 * @param string $path File path.
		 * @return string
		 */
		private function path_to_url( $path ) {
			$uploads = wp_upload_dir();
			$path    = wp_normalize_path( $path );
			$base    = wp_normalize_path( $uploads['basedir'] );

			if ( 0 !== strpos( $path, trailingslashit( $base ) ) ) {
				return '';
			}

			$relative = ltrim( substr( $path, strlen( $base ) ), '/' );

			return trailingslashit( $uploads['baseurl'] ) . str_replace( '%2F', '/', rawurlencode( $relative ) );
		}

		/**
		 * Check if a path is inside uploads.
		 *
		 * @param string $path File path.
		 * @return bool
		 */
		private function is_inside_uploads( $path ) {
			$uploads = wp_upload_dir();
			$path    = wp_normalize_path( $path );
			$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );

			return 0 === strpos( $path, $base );
		}
	}
}

register_activation_hook( __FILE__, array( 'SWO_Smart_WebP_Optimizer', 'activate' ) );
SWO_Smart_WebP_Optimizer::instance();

/**
 * Deliver plugin updates from the GitHub repository.
 *
 * Define SWO_GITHUB_TOKEN in wp-config.php only if the repository is private.
 * Guarded so the plugin still works if the optional updater file is absent.
 */
if ( class_exists( 'SWO_GitHub_Updater' ) ) {
	new SWO_GitHub_Updater(
		__FILE__,
		'Cornbip19',
		'smart-webp-optimizer',
		defined( 'SWO_GITHUB_TOKEN' ) ? SWO_GITHUB_TOKEN : ''
	);
}
