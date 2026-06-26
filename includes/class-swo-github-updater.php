<?php
/**
 * Self-hosted plugin updates served from GitHub releases.
 *
 * Compares the installed plugin version against the latest published GitHub
 * release and feeds WordPress's normal update machinery so updates appear and
 * install from Plugins > Installed Plugins (and via auto-updates / wp-cron).
 *
 * To ship an update: bump the "Version" header, commit, and publish a GitHub
 * release whose tag matches the new version (e.g. v1.1.1). The repository's
 * release workflow can create that release automatically when a v* tag is pushed.
 *
 * @package SmartWebPOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'SWO_GitHub_Updater' ) ) {
	/**
	 * GitHub-backed update provider for a single plugin.
	 */
	final class SWO_GitHub_Updater {

		/**
		 * Absolute path to the plugin's main file.
		 *
		 * @var string
		 */
		private $file;

		/**
		 * Plugin basename, e.g. "smart-webp-optimizer/smart-webp-optimizer.php".
		 *
		 * @var string
		 */
		private $basename;

		/**
		 * Plugin folder slug, e.g. "smart-webp-optimizer".
		 *
		 * @var string
		 */
		private $slug;

		/**
		 * GitHub repository owner.
		 *
		 * @var string
		 */
		private $owner;

		/**
		 * GitHub repository name.
		 *
		 * @var string
		 */
		private $repo;

		/**
		 * Optional personal access token (only needed for private repositories).
		 *
		 * @var string
		 */
		private $token;

		/**
		 * Transient key used to cache the latest-release lookup.
		 *
		 * @var string
		 */
		private $cache_key;

		/**
		 * How long to cache the GitHub release response.
		 *
		 * @var int
		 */
		private $cache_ttl;

		/**
		 * Memoized release object for the current request.
		 *
		 * @var object|null|false
		 */
		private $release = null;

		/**
		 * Constructor.
		 *
		 * @param string $file  Absolute path to the plugin main file.
		 * @param string $owner GitHub repository owner.
		 * @param string $repo  GitHub repository name.
		 * @param string $token Optional access token for private repositories.
		 */
		public function __construct( $file, $owner, $repo, $token = '' ) {
			$this->file      = $file;
			$this->basename  = plugin_basename( $file );
			$this->slug      = dirname( $this->basename );
			$this->owner     = $owner;
			$this->repo      = $repo;
			$this->token     = (string) $token;
			$this->cache_key = 'swo_github_release_' . md5( $owner . '/' . $repo );
			$this->cache_ttl = 6 * HOUR_IN_SECONDS;

			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
			add_filter( 'plugins_api', array( $this, 'plugin_information' ), 20, 3 );
			add_filter( 'upgrader_source_selection', array( $this, 'rename_source' ), 10, 4 );
			add_action( 'upgrader_process_complete', array( $this, 'purge_cache' ), 10, 2 );

			// WordPress 5.8+ routes plugins that declare a non-wordpress.org "Update URI" through
			// this host-specific filter. Providing it here is a second, officially-sanctioned
			// detection path alongside pre_set_site_transient_update_plugins.
			add_filter( 'update_plugins_github.com', array( $this, 'update_uri_filter' ), 10, 4 );

			// Manual "Check for updates" action: lets an admin force a real re-check that bypasses
			// both this plugin's release cache and WordPress's update transient (essential on sites
			// where wp-cron is disabled and the update would otherwise take hours to appear).
			add_filter( 'plugin_action_links_' . $this->basename, array( $this, 'action_links' ) );
			add_action( 'admin_post_swo_force_update_check', array( $this, 'handle_force_check' ) );
			add_action( 'admin_notices', array( $this, 'maybe_admin_notice' ) );

			if ( '' !== $this->token ) {
				add_filter( 'http_request_args', array( $this, 'authorize_download' ), 10, 2 );
			}
		}

		/**
		 * Provide update data via the WordPress 5.8+ "update_plugins_{$hostname}" filter.
		 *
		 * @param array|false $update      Existing update payload (false if none).
		 * @param array       $plugin_data Plugin headers.
		 * @param string      $plugin_file Plugin basename being checked.
		 * @param array       $locales     Requested locales.
		 * @return array|false
		 */
		public function update_uri_filter( $update, $plugin_data, $plugin_file, $locales = array() ) {
			if ( $plugin_file !== $this->basename ) {
				return $update;
			}

			$release = $this->get_release();

			if ( ! $release ) {
				return $update;
			}

			$headers        = $this->plugin_headers();
			$remote_version = $this->version_from_tag( $release->tag_name );

			if ( ! version_compare( $remote_version, $headers['Version'], '>' ) ) {
				return $update;
			}

			return array(
				'id'           => $this->repo_url(),
				'slug'         => $this->slug,
				'plugin'       => $this->basename,
				'version'      => $remote_version,
				'new_version'  => $remote_version,
				'url'          => $this->repo_url(),
				'package'      => $this->package_url( $release ),
				'requires'     => $headers['RequiresWP'],
				'requires_php' => $headers['RequiresPHP'],
				'tested'       => '',
				'icons'        => array(),
				'banners'      => array(),
				'banners_rtl'  => array(),
			);
		}

		/**
		 * Add a "Check for updates" link to the plugin's row on the Plugins screen.
		 *
		 * @param array $links Existing action links.
		 * @return array
		 */
		public function action_links( $links ) {
			if ( ! current_user_can( 'update_plugins' ) ) {
				return $links;
			}

			$url = wp_nonce_url(
				admin_url( 'admin-post.php?action=swo_force_update_check' ),
				'swo_force_update_check'
			);

			$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for updates', 'smart-webp-optimizer' ) . '</a>';

			return $links;
		}

		/**
		 * Handle the manual update check: clear caches and force WordPress to re-check now.
		 *
		 * @return void
		 */
		public function handle_force_check() {
			if ( ! current_user_can( 'update_plugins' ) ) {
				wp_die( esc_html__( 'You are not allowed to check for plugin updates.', 'smart-webp-optimizer' ) );
			}

			check_admin_referer( 'swo_force_update_check' );

			// Clear this plugin's cached GitHub response and WordPress's plugin-update transient,
			// then run a fresh check so the result is ready on the next screen.
			delete_transient( $this->cache_key );
			$this->release = null;
			delete_site_transient( 'update_plugins' );

			if ( function_exists( 'wp_update_plugins' ) ) {
				wp_update_plugins();
			}

			wp_safe_redirect( add_query_arg( 'swo_update_checked', '1', self_admin_url( 'plugins.php' ) ) );
			exit;
		}

		/**
		 * Show a one-time notice after a manual update check.
		 *
		 * @return void
		 */
		public function maybe_admin_notice() {
			if ( empty( $_GET['swo_update_checked'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return;
			}

			if ( ! current_user_can( 'update_plugins' ) || ! function_exists( 'get_current_screen' ) ) {
				return;
			}

			$screen = get_current_screen();

			if ( ! $screen || 'plugins' !== $screen->id ) {
				return;
			}

			$transient = get_site_transient( 'update_plugins' );
			$has_update = is_object( $transient ) && isset( $transient->response[ $this->basename ] );

			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				$has_update ? 'warning' : 'success',
				$has_update
					? esc_html__( 'Smart WebP Optimizer: a new version is available - use the Update link below.', 'smart-webp-optimizer' )
					: esc_html__( 'Smart WebP Optimizer is up to date.', 'smart-webp-optimizer' )
			);
		}

		/**
		 * Read selected headers from the installed plugin file.
		 *
		 * Uses get_file_data() so it works in any context (admin, cron, REST).
		 *
		 * @return array
		 */
		private function plugin_headers() {
			return get_file_data(
				$this->file,
				array(
					'Name'        => 'Plugin Name',
					'Version'     => 'Version',
					'Author'      => 'Author',
					'Description' => 'Description',
					'PluginURI'   => 'Plugin URI',
					'RequiresWP'  => 'Requires at least',
					'RequiresPHP' => 'Requires PHP',
				)
			);
		}

		/**
		 * Fetch (and cache) the latest published release from GitHub.
		 *
		 * @return object|false Release object, or false when none/unavailable.
		 */
		private function get_release() {
			if ( null !== $this->release ) {
				return $this->release;
			}

			$cached = get_transient( $this->cache_key );

			if ( false !== $cached ) {
				$this->release = ( 'none' === $cached ) ? false : $cached;
				return $this->release;
			}

			$url      = sprintf( 'https://api.github.com/repos/%s/%s/releases/latest', rawurlencode( $this->owner ), rawurlencode( $this->repo ) );
			$response = wp_remote_get( $url, $this->request_args() );

			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				// Cache a short-lived miss so a flaky API or rate limit does not hammer GitHub.
				set_transient( $this->cache_key, 'none', 30 * MINUTE_IN_SECONDS );
				$this->release = false;
				return false;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ) );

			if ( ! is_object( $body ) || empty( $body->tag_name ) ) {
				set_transient( $this->cache_key, 'none', 30 * MINUTE_IN_SECONDS );
				$this->release = false;
				return false;
			}

			set_transient( $this->cache_key, $body, $this->cache_ttl );
			$this->release = $body;

			return $body;
		}

		/**
		 * Build request arguments for the GitHub API.
		 *
		 * @return array
		 */
		private function request_args() {
			$headers = array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'SmartWebPOptimizer-Updater',
			);

			if ( '' !== $this->token ) {
				$headers['Authorization'] = 'Bearer ' . $this->token;
			}

			return array(
				'timeout' => 15,
				'headers' => $headers,
			);
		}

		/**
		 * Normalize a release tag into a plain version string (strips a leading "v").
		 *
		 * @param string $tag Tag name.
		 * @return string
		 */
		private function version_from_tag( $tag ) {
			return ltrim( (string) $tag, 'vV' );
		}

		/**
		 * Resolve the downloadable package URL for a release.
		 *
		 * Prefers an uploaded .zip asset; otherwise falls back to the source archive.
		 *
		 * @param object $release Release object.
		 * @return string
		 */
		private function package_url( $release ) {
			if ( ! empty( $release->assets ) && is_array( $release->assets ) ) {
				foreach ( $release->assets as $asset ) {
					if ( empty( $asset->name ) || '.zip' !== strtolower( substr( $asset->name, -4 ) ) ) {
						continue;
					}

					// Private repositories must download the asset through the API endpoint with an
					// "Accept: application/octet-stream" header (added in authorize_download());
					// the public browser_download_url 302-redirects to storage that rejects the token.
					if ( '' !== $this->token && ! empty( $asset->url ) ) {
						return $asset->url;
					}

					if ( ! empty( $asset->browser_download_url ) ) {
						return $asset->browser_download_url;
					}
				}
			}

			return sprintf(
				'https://github.com/%s/%s/archive/refs/tags/%s.zip',
				rawurlencode( $this->owner ),
				rawurlencode( $this->repo ),
				rawurlencode( $release->tag_name )
			);
		}

		/**
		 * Repository homepage URL.
		 *
		 * @return string
		 */
		private function repo_url() {
			return sprintf( 'https://github.com/%s/%s', $this->owner, $this->repo );
		}

		/**
		 * Inject an available update into the plugins update transient.
		 *
		 * @param mixed $transient Update transient.
		 * @return mixed
		 */
		public function check_for_update( $transient ) {
			if ( ! is_object( $transient ) ) {
				return $transient;
			}

			$release = $this->get_release();

			if ( ! $release ) {
				return $transient;
			}

			$headers         = $this->plugin_headers();
			$local_version   = $headers['Version'];
			$remote_version  = $this->version_from_tag( $release->tag_name );
			$has_new_version = version_compare( $remote_version, $local_version, '>' );

			$item                = new stdClass();
			$item->id            = $this->repo_url();
			$item->slug          = $this->slug;
			$item->plugin        = $this->basename;
			$item->new_version   = $has_new_version ? $remote_version : $local_version;
			$item->url           = $this->repo_url();
			$item->package       = $has_new_version ? $this->package_url( $release ) : '';
			$item->tested        = '';
			$item->requires      = $headers['RequiresWP'];
			$item->requires_php  = $headers['RequiresPHP'];
			$item->icons         = array();
			$item->banners       = array();
			$item->banners_rtl   = array();

			if ( $has_new_version ) {
				$transient->response[ $this->basename ] = $item;
			} else {
				// Record an explicit "no update" entry so the row shows as current.
				$transient->no_update[ $this->basename ] = $item;
			}

			return $transient;
		}

		/**
		 * Provide the "View details" popup content.
		 *
		 * @param mixed  $result Default result.
		 * @param string $action Requested action.
		 * @param object $args   Request arguments.
		 * @return mixed
		 */
		public function plugin_information( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->slug ) {
				return $result;
			}

			$release = $this->get_release();

			if ( ! $release ) {
				return $result;
			}

			$headers = $this->plugin_headers();

			$info               = new stdClass();
			$info->name         = $headers['Name'];
			$info->slug         = $this->slug;
			$info->version      = $this->version_from_tag( $release->tag_name );
			$info->author       = sprintf( '<a href="%s">%s</a>', esc_url( $this->repo_url() ), esc_html( $headers['Author'] ) );
			$info->homepage     = $this->repo_url();
			$info->download_link = $this->package_url( $release );
			$info->trunk        = $this->package_url( $release );
			$info->requires     = $headers['RequiresWP'];
			$info->requires_php = $headers['RequiresPHP'];
			$info->last_updated = isset( $release->published_at ) ? $release->published_at : '';
			$info->sections     = array(
				'description' => wpautop( esc_html( $headers['Description'] ) ),
				'changelog'   => $this->format_changelog( isset( $release->body ) ? $release->body : '' ),
			);

			return $info;
		}

		/**
		 * Convert a release body into safe changelog HTML.
		 *
		 * @param string $body Release notes (Markdown).
		 * @return string
		 */
		private function format_changelog( $body ) {
			$body = trim( (string) $body );

			if ( '' === $body ) {
				return __( 'See the GitHub release notes for details.', 'smart-webp-optimizer' );
			}

			return wpautop( wp_kses_post( $body ) );
		}

		/**
		 * Rename the extracted GitHub archive folder to the plugin slug.
		 *
		 * GitHub archives unpack to "{repo}-{version}/" (or "{owner}-{repo}-{sha}/"),
		 * but WordPress needs the folder to match the existing plugin slug.
		 *
		 * @param string      $source        Path to the unpacked source folder.
		 * @param string      $remote_source Path to the upgrade working directory.
		 * @param WP_Upgrader $upgrader      Upgrader instance.
		 * @param array       $hook_extra    Extra arguments (includes 'plugin').
		 * @return string|WP_Error
		 */
		public function rename_source( $source, $remote_source, $upgrader, $hook_extra = array() ) {
			global $wp_filesystem;

			if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->basename ) {
				return $source;
			}

			if ( ! $wp_filesystem ) {
				return $source;
			}

			$desired = trailingslashit( dirname( untrailingslashit( $source ) ) ) . $this->slug;
			$desired = trailingslashit( $desired );

			if ( trailingslashit( $source ) === $desired ) {
				return $source;
			}

			if ( $wp_filesystem->exists( $desired ) ) {
				$wp_filesystem->delete( $desired, true );
			}

			if ( $wp_filesystem->move( $source, $desired, true ) ) {
				return $desired;
			}

			return new WP_Error( 'swo_rename_failed', __( 'Could not rename the downloaded update folder.', 'smart-webp-optimizer' ) );
		}

		/**
		 * Add the access token to GitHub download requests (private repositories).
		 *
		 * @param array  $args HTTP request arguments.
		 * @param string $url  Request URL.
		 * @return array
		 */
		public function authorize_download( $args, $url ) {
			if ( '' === $this->token ) {
				return $args;
			}

			$host = wp_parse_url( $url, PHP_URL_HOST );

			// Authenticate only to GitHub's own hosts: the API (release lookups + asset
			// downloads), github.com (source-archive fallback), and codeload (where both
			// redirect to). The token must NEVER be attached to the storage redirect target
			// (objects.githubusercontent.com / S3), which rejects an Authorization header.
			if ( ! in_array( $host, array( 'api.github.com', 'github.com', 'codeload.github.com' ), true ) ) {
				return $args;
			}

			if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
				$args['headers'] = array();
			}

			$args['headers']['Authorization'] = 'Bearer ' . $this->token;

			// Downloading a release asset through the API requires octet-stream to receive the
			// binary rather than the asset's JSON metadata.
			if ( 'api.github.com' === $host && false !== strpos( $url, '/releases/assets/' ) ) {
				$args['headers']['Accept'] = 'application/octet-stream';
			}

			return $args;
		}

		/**
		 * Clear the cached release after an update completes.
		 *
		 * @param WP_Upgrader $upgrader Upgrader instance.
		 * @param array       $data     Update context.
		 * @return void
		 */
		public function purge_cache( $upgrader, $data ) {
			if ( isset( $data['action'], $data['type'] ) && 'update' === $data['action'] && 'plugin' === $data['type'] ) {
				delete_transient( $this->cache_key );
			}
		}
	}
}
