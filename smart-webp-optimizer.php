<?php
/**
 * Plugin Name: Smart WebP Optimizer
 * Plugin URI: https://github.com/Cornbip19/smart-webp-optimizer
 * Description: Converts Media Library images to WebP, targets small file sizes without changing image dimensions by default, serves WebP on the front end automatically, and fills missing alt text.
 * Version: 1.3.2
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

$swo_uninstall_cleaner_file = plugin_dir_path( __FILE__ ) . 'includes/class-swo-uninstall-cleaner.php';
if ( is_readable( $swo_uninstall_cleaner_file ) ) {
	require_once $swo_uninstall_cleaner_file;
}
unset( $swo_uninstall_cleaner_file );

if ( ! class_exists( 'SWO_Smart_WebP_Optimizer' ) ) {
	/**
	 * Main plugin controller.
	 */
	final class SWO_Smart_WebP_Optimizer {
		// Keep in sync with the "Version" header above when shipping a release.
		const VERSION              = '1.3.2';
		const SETTINGS_SCHEMA      = 3;
		const OPTION_SETTINGS      = 'swo_settings';
		const OPTION_QUEUE         = 'swo_queue';
		const OPTION_LOG           = 'swo_log';
		const OPTION_PAUSED        = 'swo_paused';
		const OPTION_URL_MAP       = 'swo_url_map';
		const OPTION_MAP_BUILT     = 'swo_url_map_built';
		const OPTION_UNINSTALL_REPORT = 'swo_uninstall_report';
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
		 * Admin page hook returned by add_media_page().
		 *
		 * @var string
		 */
		private $admin_page_hook = '';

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
		public static function activate( $network_wide = false ) {
			if ( is_multisite() && $network_wide ) {
				$site_ids = get_sites(
					array(
						'fields'                 => 'ids',
						'number'                 => 0,
						'update_site_meta_cache' => false,
					)
				);

				foreach ( $site_ids as $site_id ) {
					switch_to_blog( (int) $site_id );
					self::seed_options();
					restore_current_blog();
				}

				return;
			}

			self::seed_options();
		}

		/**
		 * Seed default options for the current site if they are missing.
		 *
		 * @return void
		 */
		private static function seed_options() {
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

			if ( false === get_option( self::OPTION_URL_MAP, false ) ) {
				add_option( self::OPTION_URL_MAP, array(), '', false );
			}
		}

		/**
		 * Seed options for a newly created site when the plugin is network-active.
		 *
		 * @param int|WP_Site $site New site ID or object.
		 * @return void
		 */
		public static function on_new_site( $site ) {
			if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			if ( ! is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
				return;
			}

			$site_id = is_object( $site ) ? (int) $site->blog_id : (int) $site;
			switch_to_blog( $site_id );
			self::seed_options();
			restore_current_blog();
		}

		/**
		 * Register WordPress hooks.
		 *
		 * @return void
		 */
		public function register_hooks() {
			load_plugin_textdomain( 'smart-webp-optimizer', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

			add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_action( 'admin_init', array( $this, 'maybe_build_url_map' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
			add_action( 'admin_post_swo_clear_uninstall_report', array( $this, 'handle_clear_uninstall_report' ) );
			add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'maybe_optimize_upload' ), 20, 3 );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
			add_action( 'wp_initialize_site', array( __CLASS__, 'on_new_site' ), 100 );

			// Front-end WebP delivery: add WebP candidates while keeping original URLs as fallback.
			if ( ! is_admin() ) {
				add_action( 'template_redirect', array( $this, 'maybe_start_frontend_rewrite' ), 0 );
			}

			add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ) );
		}

		/* -------------------------------------------------------------------------
		 * Front-end WebP delivery
		 *
		 * The optimizer writes image.jpg as image-swo.webp and keeps the original on disk.
		 * Front-end delivery should prefer WebP where available without making the page
		 * require WebP support. Rendered img tags are wrapped in picture/source markup,
		 * existing WebP-only img URLs are restored to original fallback URLs, and inline
		 * background URLs are upgraded to image-set() when possible.
		 * ---------------------------------------------------------------------- */

		/**
		 * Start output buffering on front-end page views so WebP fallbacks can be added.
		 *
		 * @return void
		 */
		public function maybe_start_frontend_rewrite() {
			if ( ! $this->should_rewrite_frontend() ) {
				return;
			}

			$maps = $this->get_delivery_maps();

			if ( empty( $maps['original_to_webp'] ) && empty( $maps['webp_to_original'] ) ) {
				return;
			}

			ob_start( array( $this, 'rewrite_frontend_html' ) );
		}

		/**
		 * Decide whether the current request should have its image URLs rewritten.
		 *
		 * @return bool
		 */
		private function should_rewrite_frontend() {
			if ( is_admin() || is_feed() ) {
				return false;
			}

			if ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
				return false;
			}

			if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
				return false;
			}

			if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
				return false;
			}

			if ( function_exists( 'is_robots' ) && is_robots() ) {
				return false;
			}

			$settings = $this->get_settings();

			return ! empty( $settings['serve_webp_frontend'] );
		}

		/**
		 * Add fallback-preserving WebP delivery markup to a block of HTML.
		 *
		 * @param string $html Buffered HTML.
		 * @return string
		 */
		public function rewrite_frontend_html( $html ) {
			if ( ! is_string( $html ) || '' === $html ) {
				return $html;
			}

			$maps = $this->get_delivery_maps();

			if ( empty( $maps['original_to_webp'] ) && empty( $maps['webp_to_original'] ) ) {
				return $html;
			}

			$html = $this->rewrite_img_tags_with_webp_fallback( $html, $maps );
			$html = $this->rewrite_inline_backgrounds_with_image_set( $html, $maps );

			return $html;
		}

		/**
		 * Get the original-URL => WebP-URL map used for front-end rewriting.
		 *
		 * @return array
		 */
		private function get_url_map() {
			static $map = null;

			if ( null !== $map ) {
				return $map;
			}

			$stored = get_option( self::OPTION_URL_MAP, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$map    = array();

			// Match both http:// and https:// in stored content for sites that switched schemes.
			foreach ( $stored as $old => $new ) {
				if ( ! $old || ! $new ) {
					continue;
				}

				$this->add_scheme_variant( $map, $old, $new );
			}

			return $map;
		}

		/**
		 * Get forward and reverse maps for front-end delivery.
		 *
		 * @return array
		 */
		private function get_delivery_maps() {
			static $maps = null;

			if ( null !== $maps ) {
				return $maps;
			}

			$original_to_webp = $this->get_url_map();
			$webp_to_original = array();

			foreach ( $original_to_webp as $original => $webp ) {
				if ( $original && $webp ) {
					$this->add_scheme_variant( $webp_to_original, $webp, $original );
				}
			}

			$maps = array(
				'original_to_webp' => $original_to_webp,
				'webp_to_original' => $webp_to_original,
			);

			return $maps;
		}

		/**
		 * Add a URL map entry and an http/https alternate for the key.
		 *
		 * @param array  $map   Map to mutate.
		 * @param string $key   Source URL.
		 * @param string $value Target URL.
		 * @return void
		 */
		private function add_scheme_variant( &$map, $key, $value ) {
			$map[ $key ] = $value;

			if ( 0 === strpos( $key, 'https://' ) ) {
				$map[ 'http://' . substr( $key, 8 ) ] = $this->url_with_scheme( $value, 'http' );
			} elseif ( 0 === strpos( $key, 'http://' ) ) {
				$map[ 'https://' . substr( $key, 7 ) ] = $this->url_with_scheme( $value, 'https' );
			}
		}

		/**
		 * Return a URL with the requested http/https scheme when possible.
		 *
		 * @param string $url    URL to adjust.
		 * @param string $scheme Target scheme.
		 * @return string
		 */
		private function url_with_scheme( $url, $scheme ) {
			if ( 0 === strpos( $url, 'https://' ) || 0 === strpos( $url, 'http://' ) ) {
				return preg_replace( '/^https?:\/\//i', $scheme . '://', $url, 1 );
			}

			return $url;
		}

		/**
		 * Wrap eligible img tags in picture markup with original fallback URLs preserved.
		 *
		 * @param string $html Buffered HTML.
		 * @param array  $maps Delivery maps.
		 * @return string
		 */
		private function rewrite_img_tags_with_webp_fallback( $html, $maps ) {
			if ( ! preg_match_all( '/<img\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
				return $html;
			}

			$out  = '';
			$last = 0;

			foreach ( $matches[0] as $match ) {
				$tag    = $match[0];
				$offset = (int) $match[1];

				$out .= substr( $html, $last, $offset - $last );

				if ( $this->is_inside_picture_tag( $html, $offset ) ) {
					$out .= $tag;
				} else {
					$out .= $this->rewrite_single_img_tag( $tag, $maps );
				}

				$last = $offset + strlen( $tag );
			}

			$out .= substr( $html, $last );

			return $out;
		}

		/**
		 * Determine whether a tag offset is already inside an open picture element.
		 *
		 * @param string $html   Full HTML.
		 * @param int    $offset Current tag offset.
		 * @return bool
		 */
		private function is_inside_picture_tag( $html, $offset ) {
			$before        = substr( $html, 0, $offset );
			$last_open     = strripos( $before, '<picture' );
			$last_close    = strripos( $before, '</picture>' );
			$has_open      = false !== $last_open;
			$closed_after  = false !== $last_close && $last_close > $last_open;

			return $has_open && ! $closed_after;
		}

		/**
		 * Build picture markup for one img tag when a WebP candidate is known.
		 *
		 * @param string $tag  Img tag.
		 * @param array  $maps Delivery maps.
		 * @return string
		 */
		private function rewrite_single_img_tag( $tag, $maps ) {
			$src    = $this->get_tag_attribute( $tag, 'src' );
			$srcset = $this->get_tag_attribute( $tag, 'srcset' );
			$sizes  = $this->get_tag_attribute( $tag, 'sizes' );

			if ( '' === $src && '' === $srcset ) {
				return $tag;
			}

			$webp_srcset = $this->srcset_to_webp( $srcset, $maps );

			if ( '' === $webp_srcset && '' !== $src ) {
				$webp_src = $this->map_url_to_webp( $src, $maps );

				if ( $webp_src ) {
					$webp_srcset = $webp_src;
				}
			}

			if ( '' === $webp_srcset ) {
				return $tag;
			}

			if ( '' !== $src ) {
				$fallback_src = $this->map_url_to_original( $src, $maps );

				if ( $fallback_src ) {
					$tag = $this->set_tag_attribute( $tag, 'src', $fallback_src );
				}
			}

			if ( '' !== $srcset ) {
				$fallback_srcset = $this->srcset_to_original( $srcset, $maps );
				$tag             = $this->set_tag_attribute( $tag, 'srcset', $fallback_srcset );
			}

			$source = '<source type="image/webp" srcset="' . esc_attr( $webp_srcset ) . '"';

			if ( '' !== $sizes ) {
				$source .= ' sizes="' . esc_attr( $sizes ) . '"';
			}

			$source .= '>';

			return '<picture>' . $source . $tag . '</picture>';
		}

		/**
		 * Rewrite inline background url() values to image-set() where a WebP pair exists.
		 *
		 * @param string $html Buffered HTML.
		 * @param array  $maps Delivery maps.
		 * @return string
		 */
		private function rewrite_inline_backgrounds_with_image_set( $html, $maps ) {
			return preg_replace_callback(
				'/\sstyle\s*=\s*(["\'])(.*?)\1/si',
				function ( $match ) use ( $maps ) {
					$style = html_entity_decode( $match[2], ENT_QUOTES, 'UTF-8' );

					if ( false === stripos( $style, 'background' ) || false !== stripos( $style, 'image-set(' ) || false === stripos( $style, 'url(' ) ) {
						return $match[0];
					}

					$new_style    = array();
					$changed      = false;
					$declarations = explode( ';', $style );

					foreach ( $declarations as $declaration ) {
						$declaration = trim( $declaration );

						if ( '' === $declaration ) {
							continue;
						}

						$rewritten = $this->rewrite_background_declaration_with_image_set( $declaration, $maps );

						if ( 1 !== count( $rewritten ) || $rewritten[0] !== $declaration ) {
							$changed = true;
						}

						foreach ( $rewritten as $rewritten_declaration ) {
							$new_style[] = $rewritten_declaration;
						}
					}

					if ( ! $changed ) {
						return $match[0];
					}

					return ' style="' . esc_attr( implode( '; ', $new_style ) ) . '"';
				},
				$html
			);
		}

		/**
		 * Duplicate one background declaration with image-set(), preserving the original fallback.
		 *
		 * @param string $declaration CSS declaration.
		 * @param array  $maps        Delivery maps.
		 * @return array
		 */
		private function rewrite_background_declaration_with_image_set( $declaration, $maps ) {
			if ( false === stripos( $declaration, 'background' ) || false === stripos( $declaration, 'url(' ) ) {
				return array( $declaration );
			}

			$has_pair = false;

			$fallback_declaration = preg_replace_callback(
				'/url\(\s*(["\']?)(.*?)\1\s*\)/i',
				function ( $url_match ) use ( $maps, &$has_pair ) {
					$url      = trim( $url_match[2] );
					$webp_url = $this->map_url_to_webp( $url, $maps );
					$orig_url = $this->map_url_to_original( $url, $maps );

					if ( ! $webp_url && $orig_url ) {
						$webp_url = $url;
					}

					if ( ! $orig_url && $webp_url ) {
						$orig_url = $url;
					}

					if ( ! $webp_url || ! $orig_url || $webp_url === $orig_url ) {
						return $url_match[0];
					}

					$has_pair = true;

					return 'url("' . $this->css_url( $orig_url ) . '")';
				},
				$declaration
			);

			if ( ! $has_pair ) {
				return array( $declaration );
			}

			$webp_declaration = preg_replace_callback(
				'/url\(\s*(["\']?)(.*?)\1\s*\)/i',
				function ( $url_match ) use ( $maps ) {
					$url      = trim( $url_match[2] );
					$webp_url = $this->map_url_to_webp( $url, $maps );
					$orig_url = $this->map_url_to_original( $url, $maps );

					if ( ! $webp_url && $orig_url ) {
						$webp_url = $url;
					}

					if ( ! $orig_url && $webp_url ) {
						$orig_url = $url;
					}

					if ( ! $webp_url || ! $orig_url || $webp_url === $orig_url ) {
						return $url_match[0];
					}

					return 'image-set(url("' . $this->css_url( $webp_url ) . '") type("image/webp"), url("' . $this->css_url( $orig_url ) . '"))';
				},
				$declaration
			);

			return array( $fallback_declaration, $webp_declaration );
		}

		/**
		 * Convert a srcset to WebP-only candidates where mappings exist.
		 *
		 * @param string $srcset Srcset attribute.
		 * @param array  $maps   Delivery maps.
		 * @return string
		 */
		private function srcset_to_webp( $srcset, $maps ) {
			$candidates = $this->parse_srcset( $srcset );
			$rewritten  = array();

			foreach ( $candidates as $candidate ) {
				$webp_url = $this->map_url_to_webp( $candidate['url'], $maps );

				if ( $webp_url ) {
					$rewritten[] = trim( $webp_url . ( $candidate['descriptor'] ? ' ' . $candidate['descriptor'] : '' ) );
				}
			}

			return implode( ', ', $rewritten );
		}

		/**
		 * Convert WebP URLs in a srcset back to original fallback URLs.
		 *
		 * @param string $srcset Srcset attribute.
		 * @param array  $maps   Delivery maps.
		 * @return string
		 */
		private function srcset_to_original( $srcset, $maps ) {
			$candidates = $this->parse_srcset( $srcset );
			$rewritten  = array();

			foreach ( $candidates as $candidate ) {
				$url        = $candidate['url'];
				$orig_url   = $this->map_url_to_original( $url, $maps );
				$rewritten[] = trim( ( $orig_url ? $orig_url : $url ) . ( $candidate['descriptor'] ? ' ' . $candidate['descriptor'] : '' ) );
			}

			return implode( ', ', $rewritten );
		}

		/**
		 * Parse a srcset into URL and descriptor pairs.
		 *
		 * @param string $srcset Srcset attribute.
		 * @return array
		 */
		private function parse_srcset( $srcset ) {
			$items = array();

			foreach ( explode( ',', (string) $srcset ) as $part ) {
				$part = trim( $part );

				if ( '' === $part ) {
					continue;
				}

				$bits = preg_split( '/\s+/', $part, 2 );

				$items[] = array(
					'url'        => isset( $bits[0] ) ? trim( $bits[0] ) : '',
					'descriptor' => isset( $bits[1] ) ? trim( $bits[1] ) : '',
				);
			}

			return $items;
		}

		/**
		 * Find a WebP URL for an original or already-WebP URL.
		 *
		 * @param string $url  URL to map.
		 * @param array  $maps Delivery maps.
		 * @return string
		 */
		private function map_url_to_webp( $url, $maps ) {
			$url = html_entity_decode( trim( (string) $url ), ENT_QUOTES, 'UTF-8' );

			if ( isset( $maps['original_to_webp'][ $url ] ) ) {
				return $maps['original_to_webp'][ $url ];
			}

			if ( isset( $maps['webp_to_original'][ $url ] ) ) {
				return $url;
			}

			return '';
		}

		/**
		 * Find an original URL for a WebP URL.
		 *
		 * @param string $url  URL to map.
		 * @param array  $maps Delivery maps.
		 * @return string
		 */
		private function map_url_to_original( $url, $maps ) {
			$url = html_entity_decode( trim( (string) $url ), ENT_QUOTES, 'UTF-8' );

			if ( isset( $maps['webp_to_original'][ $url ] ) ) {
				return $maps['webp_to_original'][ $url ];
			}

			if ( isset( $maps['original_to_webp'][ $url ] ) ) {
				return $url;
			}

			return '';
		}

		/**
		 * Read an attribute from a simple HTML tag.
		 *
		 * @param string $tag  Tag HTML.
		 * @param string $name Attribute name.
		 * @return string
		 */
		private function get_tag_attribute( $tag, $name ) {
			if ( ! preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $tag, $match ) ) {
				return '';
			}

			$value = '';

			if ( isset( $match[1] ) && '' !== $match[1] ) {
				$value = $match[1];
			} elseif ( isset( $match[2] ) && '' !== $match[2] ) {
				$value = $match[2];
			} elseif ( isset( $match[3] ) ) {
				$value = $match[3];
			}

			return html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		}

		/**
		 * Set an attribute on a simple HTML tag.
		 *
		 * @param string $tag   Tag HTML.
		 * @param string $name  Attribute name.
		 * @param string $value Attribute value.
		 * @return string
		 */
		private function set_tag_attribute( $tag, $name, $value ) {
			$escaped = esc_attr( $value );
			$pattern = '/\s(' . preg_quote( $name, '/' ) . ')\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)/i';

			if ( preg_match( $pattern, $tag ) ) {
				return preg_replace_callback(
					$pattern,
					static function ( $match ) use ( $escaped ) {
						return ' ' . $match[1] . '="' . $escaped . '"';
					},
					$tag,
					1
				);
			}

			$closing = preg_match( '/\s*\/>$/', $tag ) ? ' />' : '>';
			$tag     = preg_replace( '/\s*\/?>$/', '', $tag );

			return $tag . ' ' . $name . '="' . $escaped . '"' . $closing;
		}

		/**
		 * Escape a URL for use inside a CSS url("...") value.
		 *
		 * @param string $url URL.
		 * @return string
		 */
		private function css_url( $url ) {
			return str_replace( '"', '%22', $url );
		}

		/**
		 * Merge an attachment's original => WebP URL pairs into the global delivery map.
		 *
		 * @param array $url_map Map of original URL => WebP URL.
		 * @return void
		 */
		private function add_to_url_map( $url_map ) {
			if ( empty( $url_map ) || ! is_array( $url_map ) ) {
				return;
			}

			$stored  = get_option( self::OPTION_URL_MAP, array() );
			$stored  = is_array( $stored ) ? $stored : array();
			$changed = false;

			foreach ( $url_map as $old => $new ) {
				if ( $old && $new && ( ! isset( $stored[ $old ] ) || $stored[ $old ] !== $new ) ) {
					$stored[ $old ] = $new;
					$changed        = true;
				}
			}

			if ( $changed ) {
				update_option( self::OPTION_URL_MAP, $stored, false );
			}
		}

		/**
		 * Remove a set of original URLs from the global delivery map (e.g. on rollback/delete).
		 *
		 * @param array $old_urls Original URLs to remove.
		 * @return void
		 */
		private function remove_from_url_map( $old_urls ) {
			if ( empty( $old_urls ) ) {
				return;
			}

			$stored = get_option( self::OPTION_URL_MAP, array() );

			if ( ! is_array( $stored ) || empty( $stored ) ) {
				return;
			}

			$changed = false;

			foreach ( (array) $old_urls as $old ) {
				if ( isset( $stored[ $old ] ) ) {
					unset( $stored[ $old ] );
					$changed = true;
				}
			}

			if ( $changed ) {
				update_option( self::OPTION_URL_MAP, $stored, false );
			}
		}

		/**
		 * Build the front-end delivery map once from already-optimized attachments.
		 *
		 * Runs a single time after upgrading so images converted before this feature existed are
		 * served as WebP too, without the user having to re-optimize.
		 *
		 * @return void
		 */
		public function maybe_build_url_map() {
			if ( 'built' === (string) get_option( self::OPTION_MAP_BUILT, '' ) ) {
				return;
			}

			$this->rebuild_url_map();
			update_option( self::OPTION_MAP_BUILT, 'built', false );
		}

		/**
		 * Rebuild the entire delivery map from every attachment's saved conversion data.
		 *
		 * @return void
		 */
		private function rebuild_url_map() {
			$query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => self::META_ORIGINAL_DATA, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				)
			);

			$post_ids = array_map( 'absint', (array) $query->posts );

			if ( $post_ids ) {
				update_meta_cache( 'post', $post_ids );
			}

			$map = array();

			foreach ( $post_ids as $attachment_id ) {
				$original_data = get_post_meta( $attachment_id, self::META_ORIGINAL_DATA, true );

				if ( ! is_array( $original_data ) || empty( $original_data['url_map'] ) || ! is_array( $original_data['url_map'] ) ) {
					continue;
				}

				foreach ( $original_data['url_map'] as $old => $new ) {
					if ( $old && $new ) {
						$map[ $old ] = $new;
					}
				}
			}

			update_option( self::OPTION_URL_MAP, $map, false );
		}

		/**
		 * Drop a deleted attachment's URLs from the delivery map.
		 *
		 * @param int $attachment_id Attachment ID.
		 * @return void
		 */
		public function on_delete_attachment( $attachment_id ) {
			$original_data = get_post_meta( $attachment_id, self::META_ORIGINAL_DATA, true );

			if ( is_array( $original_data ) && ! empty( $original_data['url_map'] ) && is_array( $original_data['url_map'] ) ) {
				$this->remove_from_url_map( array_keys( $original_data['url_map'] ) );
			}
		}

		/**
		 * Default plugin settings.
		 *
		 * @return array
		 */
		public static function default_settings() {
			$settings = array(
				'settings_version'         => self::SETTINGS_SCHEMA,
				'target_kb'                => 75,
				'max_kb'                   => 200,
				'min_quality'              => 72,
				'prefer_lossless'          => true,
				// Off by default: resizing the registered full/large images is the
				// number-one cause of broken theme/builder layouts after install.
				// When enabled it never shrinks below "min_dimension".
				'allow_downscale'          => false,
				'min_dimension'            => 1024,
				'max_dimension'            => 2560,
				'auto_optimize_uploads'    => true,
				'reoptimize_from_original' => true,
				'generate_alt_text'        => true,
				// Serve WebP on the front end for already-used images, without editing pages.
				'serve_webp_frontend'      => true,
				// Off for new installs. Front-end picture/image-set delivery keeps fallbacks.
				'replace_post_content'     => false,
				'keep_originals'           => true,
			);

			if ( class_exists( 'SWO_Uninstall_Cleaner' ) ) {
				$settings = array_merge( $settings, SWO_Uninstall_Cleaner::default_cleanup_settings() );
			}

			return $settings;
		}

		/**
		 * Get sanitized settings with defaults.
		 *
		 * @return array
		 */
		private function get_settings() {
			$saved          = get_option( self::OPTION_SETTINGS, array() );
			$saved          = is_array( $saved ) ? $saved : array();
			$defaults       = self::default_settings();
			$needs_migration = empty( $saved['settings_version'] )
				|| (int) $saved['settings_version'] !== self::SETTINGS_SCHEMA
				|| ! empty( array_diff_key( $saved, $defaults ) );
			$saved          = $this->migrate_settings( $saved );
			$settings       = array_intersect_key( wp_parse_args( $saved, $defaults ), $defaults );

			$settings['settings_version']         = self::SETTINGS_SCHEMA;
			$settings['target_kb']                = max( 1, absint( $settings['target_kb'] ) );
			$settings['max_kb']                   = max( $settings['target_kb'], absint( $settings['max_kb'] ) );
			$settings['min_quality']              = min( 100, max( 1, absint( $settings['min_quality'] ) ) );
			$settings['prefer_lossless']          = ! empty( $settings['prefer_lossless'] );
			$settings['allow_downscale']          = ! empty( $settings['allow_downscale'] );
			$settings['min_dimension']            = max( self::ABS_MIN_DIMENSION, absint( $settings['min_dimension'] ) );
			$settings['max_dimension']            = max( $settings['min_dimension'], absint( $settings['max_dimension'] ) );
			$settings['auto_optimize_uploads']    = (bool) $settings['auto_optimize_uploads'];
			$settings['reoptimize_from_original'] = (bool) $settings['reoptimize_from_original'];
			$settings['generate_alt_text']        = (bool) $settings['generate_alt_text'];
			$settings['serve_webp_frontend']      = ! empty( $settings['serve_webp_frontend'] );
			$settings['replace_post_content']     = (bool) $settings['replace_post_content'];
			$settings['keep_originals']           = true;

			if ( class_exists( 'SWO_Uninstall_Cleaner' ) ) {
				$cleanup_settings = SWO_Uninstall_Cleaner::normalize_cleanup_settings( $settings );
				$settings         = array_merge( $settings, $cleanup_settings );
			}

			if ( $needs_migration ) {
				update_option( self::OPTION_SETTINGS, $settings, false );
			}

			return $settings;
		}

		/**
		 * Migrate saved settings without overwriting explicit user choices.
		 *
		 * @param array $saved Saved settings.
		 * @return array
		 */
		private function migrate_settings( $saved ) {
			if ( empty( $saved['settings_version'] ) ) {
				if ( ! array_key_exists( 'serve_webp_frontend', $saved ) ) {
					$saved['serve_webp_frontend'] = true;
				}

				if ( ! array_key_exists( 'replace_post_content', $saved ) ) {
					// Older plugin versions permanently replaced content by default.
					$saved['replace_post_content'] = true;
				}
			}

			$saved['settings_version'] = self::SETTINGS_SCHEMA;

			return $saved;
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

			$settings = array(
				'settings_version'         => self::SETTINGS_SCHEMA,
				'target_kb'                => $target_kb,
				'max_kb'                   => min( 4096, max( $target_kb, absint( $input['max_kb'] ?? $defaults['max_kb'] ) ) ),
				'min_quality'              => min( 100, max( 1, absint( $input['min_quality'] ?? $defaults['min_quality'] ) ) ),
				'prefer_lossless'          => ! empty( $input['prefer_lossless'] ),
				'allow_downscale'          => ! empty( $input['allow_downscale'] ),
				'min_dimension'            => $min_dimension,
				'max_dimension'            => min( 8192, max( $min_dimension, absint( $input['max_dimension'] ?? $defaults['max_dimension'] ) ) ),
				'auto_optimize_uploads'    => ! empty( $input['auto_optimize_uploads'] ),
				'reoptimize_from_original' => ! empty( $input['reoptimize_from_original'] ),
				'generate_alt_text'        => ! empty( $input['generate_alt_text'] ),
				'serve_webp_frontend'      => ! empty( $input['serve_webp_frontend'] ),
				'replace_post_content'     => ! empty( $input['replace_post_content'] ),
				'keep_originals'           => true,
			);

			if ( class_exists( 'SWO_Uninstall_Cleaner' ) ) {
				$settings = array_merge(
					$settings,
					array(
						'uninstall_keep_webp'               => ! empty( $input['uninstall_keep_webp'] ),
						'uninstall_delete_cache'            => ! empty( $input['uninstall_delete_cache'] ),
						'uninstall_delete_logs_temp'        => ! empty( $input['uninstall_delete_logs_temp'] ),
						'uninstall_delete_settings_history' => ! empty( $input['uninstall_delete_settings_history'] ),
					)
				);
			}

			return $settings;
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
		 * Clear the stored uninstall report.
		 *
		 * @return void
		 */
		public function handle_clear_uninstall_report() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to clear this report.', 'smart-webp-optimizer' ) );
			}

			check_admin_referer( 'swo_clear_uninstall_report' );
			delete_option( self::OPTION_UNINSTALL_REPORT );

			wp_safe_redirect( admin_url( 'upload.php?page=smart-webp-optimizer&tab=settings&swo_report_cleared=1' ) );
			exit;
		}

		/**
		 * Register admin page.
		 *
		 * @return void
		 */
		public function register_admin_page() {
			$this->admin_page_hook = add_media_page(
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
			if ( $hook !== $this->admin_page_hook ) {
				return;
			}

			$base_url = plugin_dir_url( __FILE__ );
			$base_dir = plugin_dir_path( __FILE__ );
			$css_file = $base_dir . 'assets/admin.css';
			$js_file  = $base_dir . 'assets/admin.js';

			wp_enqueue_style(
				'swo-admin',
				$base_url . 'assets/admin.css',
				array(),
				$this->asset_version( $css_file )
			);

			wp_enqueue_script(
				'swo-admin',
				$base_url . 'assets/admin.js',
				array(),
				$this->asset_version( $js_file ),
				true
			);

			wp_localize_script(
				'swo-admin',
				'SWOData',
				array(
					'restUrl'           => esc_url_raw( rest_url( self::REST_NAMESPACE ) ),
					'nonce'             => wp_create_nonce( 'wp_rest' ),
					'webpSupported'     => $this->webp_supported(),
					'losslessSupported' => $this->lossless_supported(),
					'strings'           => array(
						'webpUnsupported' => __( 'This server image library cannot create WebP files. Ask your host to enable WebP support in Imagick or GD, or the optimizer will be unable to convert images.', 'smart-webp-optimizer' ),
						'loadingFailed'   => __( 'The optimizer UI could not load. Refresh the page, then check your browser console or WordPress debug log if this continues.', 'smart-webp-optimizer' ),
					),
				)
			);
		}

		/**
		 * Return a cache-busting version for an asset.
		 *
		 * @param string $path Asset path.
		 * @return string
		 */
		private function asset_version( $path ) {
			return is_readable( $path ) ? (string) filemtime( $path ) : self::VERSION;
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
			$filesystem_status = class_exists( 'SWO_Uninstall_Cleaner' ) ? SWO_Uninstall_Cleaner::filesystem_status( __FILE__ ) : array(
				'ok'     => false,
				'issues' => array( __( 'Uninstall cleaner is unavailable.', 'smart-webp-optimizer' ) ),
			);
			$uninstall_report = get_option( self::OPTION_UNINSTALL_REPORT, array() );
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
					<span class="swo-status-pill" id="swo-paused-state"><?php esc_html_e( 'Loading...', 'smart-webp-optimizer' ); ?></span>
				</header>

				<?php if ( empty( $filesystem_status['ok'] ) && ! empty( $filesystem_status['issues'] ) ) : ?>
					<div class="swo-notice swo-notice-warning" role="alert">
						<strong><?php esc_html_e( 'Deletion readiness needs attention.', 'smart-webp-optimizer' ); ?></strong>
						<p><?php esc_html_e( 'The plugin found filesystem conditions that can prevent WordPress from deleting the plugin directory on some hosts. Review the Uninstall cleanup settings below.', 'smart-webp-optimizer' ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( is_array( $uninstall_report ) && ! empty( $uninstall_report['failures'] ) ) : ?>
					<div class="swo-notice swo-notice-error" role="alert">
						<strong><?php esc_html_e( 'Previous uninstall cleanup recorded failures.', 'smart-webp-optimizer' ); ?></strong>
						<p><?php esc_html_e( 'The plugin saved the failed paths so you can inspect permissions before trying deletion again.', 'smart-webp-optimizer' ); ?></p>
						<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=swo_clear_uninstall_report' ), 'swo_clear_uninstall_report' ) ); ?>"><?php esc_html_e( 'Clear uninstall report', 'smart-webp-optimizer' ); ?></a></p>
					</div>
				<?php endif; ?>

				<?php if ( ! $this->webp_supported() ) : ?>
					<div class="swo-notice swo-notice-error" role="alert">
						<strong><?php esc_html_e( 'WebP support not detected.', 'smart-webp-optimizer' ); ?></strong>
						<?php esc_html_e( 'This server image library (Imagick or GD) cannot create WebP files, so the optimizer cannot convert images. Please ask your host to enable WebP support.', 'smart-webp-optimizer' ); ?>
					</div>
				<?php elseif ( ! $this->lossless_supported() ) : ?>
					<div class="swo-notice swo-notice-warning" role="status">
						<?php esc_html_e( 'Lossless WebP is not available on this server. PNG graphics will use high-quality lossy compression instead. Conversion still works normally.', 'smart-webp-optimizer' ); ?>
					</div>
				<?php endif; ?>

				<nav class="swo-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Optimizer sections', 'smart-webp-optimizer' ); ?>">
					<button type="button" class="swo-tab is-active" id="swo-tab-dashboard" data-tab="dashboard" role="tab" aria-selected="true" aria-controls="swo-panel-dashboard"><?php esc_html_e( 'Dashboard', 'smart-webp-optimizer' ); ?></button>
					<button type="button" class="swo-tab" id="swo-tab-settings" data-tab="settings" role="tab" aria-selected="false" aria-controls="swo-panel-settings"><?php esc_html_e( 'Settings', 'smart-webp-optimizer' ); ?></button>
					<button type="button" class="swo-tab" id="swo-tab-activity" data-tab="activity" role="tab" aria-selected="false" aria-controls="swo-panel-activity"><?php esc_html_e( 'Activity Log', 'smart-webp-optimizer' ); ?></button>
				</nav>

				<section class="swo-tabpanel is-active" id="swo-panel-dashboard" data-panel="dashboard" role="tabpanel" aria-labelledby="swo-tab-dashboard">
					<div class="swo-stats" id="swo-stats" aria-live="polite">
						<div class="swo-stat" data-accent="supported"><strong data-stat="supported_total">-</strong><span><?php esc_html_e( 'Supported images', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="queued"><strong data-stat="queue_count">-</strong><span><?php esc_html_e( 'Queued', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="optimized"><strong data-stat="optimized">-</strong><span><?php esc_html_e( 'Optimized', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="skipped"><strong data-stat="skipped">-</strong><span><?php esc_html_e( 'Skipped', 'smart-webp-optimizer' ); ?></span></div>
						<div class="swo-stat" data-accent="error"><strong data-stat="error">-</strong><span><?php esc_html_e( 'Errors', 'smart-webp-optimizer' ); ?></span></div>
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
								<p class="swo-card-hint"><?php esc_html_e( 'Quality is never pushed below the floor. Resizing is off by default so your themes and page builders keep their full-resolution images.', 'smart-webp-optimizer' ); ?></p>

								<label class="swo-toggle"><input name="<?php echo $opt; ?>[prefer_lossless]" type="checkbox" value="1" <?php checked( $settings['prefer_lossless'] ); ?> /><span><?php esc_html_e( 'Prefer lossless WebP for PNG graphics when it fits the size budget (perfect quality)', 'smart-webp-optimizer' ); ?></span></label>

								<div class="swo-field">
									<label for="swo-min-quality"><?php esc_html_e( 'Minimum quality', 'smart-webp-optimizer' ); ?></label>
									<div class="swo-input-unit"><input id="swo-min-quality" name="<?php echo $opt; ?>[min_quality]" type="number" min="1" max="100" value="<?php echo esc_attr( $settings['min_quality'] ); ?>" /><span><?php esc_html_e( '/ 100', 'smart-webp-optimizer' ); ?></span></div>
									<p class="description"><?php esc_html_e( 'WebP quality is never reduced below this value.', 'smart-webp-optimizer' ); ?></p>
								</div>

								<label class="swo-toggle"><input name="<?php echo $opt; ?>[allow_downscale]" type="checkbox" value="1" <?php checked( $settings['allow_downscale'] ); ?> /><span><?php esc_html_e( 'Allow resizing large images to meet the target size (never below the minimum dimension below)', 'smart-webp-optimizer' ); ?></span></label>
								<p class="description"><?php esc_html_e( 'Leave this off to guarantee image dimensions never change - recommended for sites with page builders or carefully sized layouts.', 'smart-webp-optimizer' ); ?></p>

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
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[serve_webp_frontend]" type="checkbox" value="1" <?php checked( $settings['serve_webp_frontend'] ); ?> /><span><?php esc_html_e( 'Serve WebP on the front end automatically (recommended - updates already-used images on every page and page builder without editing them)', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[replace_post_content]" type="checkbox" value="1" <?php checked( $settings['replace_post_content'] ); ?> /><span><?php esc_html_e( 'Also rewrite image URLs permanently in post/page content (Classic & Block editor)', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle is-locked"><input type="checkbox" value="1" checked disabled /><span><?php esc_html_e( 'Keep originals for rollback (always on)', 'smart-webp-optimizer' ); ?></span></label>
							</div>

							<div class="swo-card">
								<h3><?php esc_html_e( 'Uninstall cleanup', 'smart-webp-optimizer' ); ?></h3>
								<p class="swo-card-hint"><?php esc_html_e( 'These settings control what uninstall.php removes when WordPress deletes the plugin. Defaults are conservative to protect live media.', 'smart-webp-optimizer' ); ?></p>

								<label class="swo-toggle"><input name="<?php echo $opt; ?>[uninstall_keep_webp]" type="checkbox" value="1" <?php checked( $settings['uninstall_keep_webp'] ); ?> /><span><?php esc_html_e( 'Keep optimized WebP files after uninstall (safest)', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[uninstall_delete_cache]" type="checkbox" value="1" <?php checked( $settings['uninstall_delete_cache'] ); ?> /><span><?php esc_html_e( 'Delete plugin cache and update-check transients on uninstall', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[uninstall_delete_logs_temp]" type="checkbox" value="1" <?php checked( $settings['uninstall_delete_logs_temp'] ); ?> /><span><?php esc_html_e( 'Delete logs and temporary probe files on uninstall', 'smart-webp-optimizer' ); ?></span></label>
								<label class="swo-toggle"><input name="<?php echo $opt; ?>[uninstall_delete_settings_history]" type="checkbox" value="1" <?php checked( $settings['uninstall_delete_settings_history'] ); ?> /><span><?php esc_html_e( 'Delete plugin settings and optimization history on uninstall', 'smart-webp-optimizer' ); ?></span></label>
								<p class="description"><?php esc_html_e( 'If WebP files are not kept, uninstall first restores original attachment metadata and deletes only Smart WebP files tracked in uploads.', 'smart-webp-optimizer' ); ?></p>
							</div>

							<div class="swo-card">
								<div class="swo-card-heading-row">
									<h3><?php esc_html_e( 'Deletion readiness', 'smart-webp-optimizer' ); ?></h3>
									<button type="button" class="button" id="swo-filesystem-refresh"><?php esc_html_e( 'Check now', 'smart-webp-optimizer' ); ?></button>
								</div>
								<p class="swo-card-hint"><?php esc_html_e( 'Checks for plugin-directory files, permissions, upload temp files, and tracked WebP cleanup data that can affect WordPress deletion.', 'smart-webp-optimizer' ); ?></p>
								<div id="swo-filesystem-status" class="swo-filesystem-status">
									<?php echo $this->filesystem_status_html( $filesystem_status ); ?>
								</div>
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
		 * Render filesystem diagnostic status.
		 *
		 * @param array $status Filesystem status.
		 * @return string
		 */
		private function filesystem_status_html( $status ) {
			$status = is_array( $status ) ? $status : array();
			$ok     = ! empty( $status['ok'] );
			$issues = isset( $status['issues'] ) && is_array( $status['issues'] ) ? $status['issues'] : array();
			$tracked = isset( $status['tracked_webp'] ) && is_array( $status['tracked_webp'] ) ? $status['tracked_webp'] : array();
			$plugin_dir = isset( $status['plugin_dir'] ) && is_array( $status['plugin_dir'] ) ? $status['plugin_dir'] : array();
			$temp_dir = isset( $status['upload_temp'] ) && is_array( $status['upload_temp'] ) ? $status['upload_temp'] : array();

			ob_start();
			?>
			<div class="swo-fs-box <?php echo $ok ? 'is-ok' : 'is-warning'; ?>">
				<p class="swo-fs-heading">
					<strong><?php echo esc_html( $ok ? __( 'Ready for WordPress deletion', 'smart-webp-optimizer' ) : __( 'Needs attention before deletion', 'smart-webp-optimizer' ) ); ?></strong>
				</p>

				<?php if ( $issues ) : ?>
					<ul class="swo-fs-issues">
						<?php foreach ( $issues as $issue ) : ?>
							<li><?php echo esc_html( $issue ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<dl class="swo-fs-details">
					<dt><?php esc_html_e( 'Filesystem method', 'smart-webp-optimizer' ); ?></dt>
					<dd><?php echo esc_html( $status['filesystem_method'] ?? 'unknown' ); ?></dd>

					<dt><?php esc_html_e( 'Plugin directory', 'smart-webp-optimizer' ); ?></dt>
					<dd><?php echo esc_html( $plugin_dir['display'] ?? 'smart-webp-optimizer' ); ?> <?php echo ! empty( $plugin_dir['writable'] ) ? esc_html__( '(writable)', 'smart-webp-optimizer' ) : esc_html__( '(not writable)', 'smart-webp-optimizer' ); ?></dd>

					<dt><?php esc_html_e( 'Upload temp files', 'smart-webp-optimizer' ); ?></dt>
					<dd><?php echo esc_html( sprintf( '%d file(s)', (int) ( $temp_dir['file_count'] ?? 0 ) ) ); ?></dd>

					<dt><?php esc_html_e( 'Tracked WebP files', 'smart-webp-optimizer' ); ?></dt>
					<dd><?php echo esc_html( sprintf( '%d existing / %d tracked', (int) ( $tracked['existing'] ?? 0 ), (int) ( $tracked['total'] ?? 0 ) ) ); ?></dd>
				</dl>

				<?php if ( ! empty( $status['unexpected_entries'] ) && is_array( $status['unexpected_entries'] ) ) : ?>
					<p class="description"><?php esc_html_e( 'Unexpected plugin-directory entries:', 'smart-webp-optimizer' ); ?> <?php echo esc_html( implode( ', ', array_slice( $status['unexpected_entries'], 0, 8 ) ) ); ?></p>
				<?php endif; ?>

				<?php if ( ! empty( $status['development_entries'] ) && is_array( $status['development_entries'] ) ) : ?>
					<p class="description"><?php esc_html_e( 'Development entries present locally:', 'smart-webp-optimizer' ); ?> <?php echo esc_html( implode( ', ', array_unique( $status['development_entries'] ) ) ); ?></p>
				<?php endif; ?>
			</div>
			<?php

			return ob_get_clean();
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

			register_rest_route(
				self::REST_NAMESPACE,
				'/filesystem-status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_filesystem_status' ),
					'permission_callback' => array( $this, 'rest_permission' ),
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
		 * REST filesystem diagnostics endpoint.
		 *
		 * @return WP_REST_Response
		 */
		public function rest_filesystem_status() {
			if ( ! class_exists( 'SWO_Uninstall_Cleaner' ) ) {
				return rest_ensure_response(
					array(
						'ok'     => false,
						'issues' => array( 'Uninstall cleaner is unavailable.' ),
					)
				);
			}

			$status = SWO_Uninstall_Cleaner::filesystem_status( __FILE__ );

			if ( empty( $status['ok'] ) ) {
				$this->log_filesystem_status_issues( $status );
			}

			return rest_ensure_response( $status );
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
			$saved      = 0;
			$orig_full  = 0;
			$new_full   = 0;
			$full_w     = 0;
			$full_h     = 0;
			$lossless   = false;

			foreach ( $converted as $variant ) {
				$saved += max( 0, (int) $variant['source_size'] - (int) $variant['target_size'] );

				if ( 'full' === $variant['name'] ) {
					$orig_full = (int) $variant['source_size'];
					$new_full  = (int) $variant['target_size'];
					$full_w    = (int) ( $variant['width'] ?? 0 );
					$full_h    = (int) ( $variant['height'] ?? 0 );
					$lossless  = ! empty( $variant['lossless'] );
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
				'width'     => $full_w,
				'height'    => $full_h,
				'lossless'  => $lossless,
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
			$failed        = array();
			$last_error    = '';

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

					if ( is_wp_error( $result ) ) {
						$failed[]   = $id;
						$last_error = $result->get_error_message();
						$this->add_log( sprintf( 'Rollback failed for attachment %d: %s', $id, $last_error ), 'error' );
						continue;
					}

					$rolled_back[] = $id;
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
						'failed'      => $failed,
						'last_error'  => $last_error,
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
				'lossless'    => 0,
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

				if ( $variant['url'] && $target_url && file_exists( $conversion['target_path'] ) && $this->is_valid_webp( $conversion['target_path'] ) ) {
					$url_map[ $variant['url'] ] = $target_url;
				}

				$target_rel      = $this->relative_upload_path( $conversion['target_path'] );
				$created_files[] = $target_rel;

				$tier                = $conversion['tier'];
				$summary[ $tier ]    = isset( $summary[ $tier ] ) ? $summary[ $tier ] + 1 : 1;
				$summary['max_size'] = max( $summary['max_size'], $conversion['target_size'] );

				if ( ! empty( $conversion['lossless'] ) ) {
					$summary['lossless'] = isset( $summary['lossless'] ) ? $summary['lossless'] + 1 : 1;
				}

				$converted[] = array(
					'name'        => $variant['name'],
					'source_file' => wp_basename( $variant['path'] ),
					'target_file' => wp_basename( $conversion['target_path'] ),
					'source_size' => $conversion['source_size'],
					'target_size' => $conversion['target_size'],
					'quality'     => $conversion['quality'],
					'lossless'    => ! empty( $conversion['lossless'] ),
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

			// Register the mapping for front-end delivery regardless of the DB-rewrite setting,
			// so already-used images (including in page builders) are served as WebP automatically.
			$this->add_to_url_map( $url_map );

			if ( $settings['generate_alt_text'] ) {
				$this->maybe_generate_alt_text( $attachment_id );
			}

			$original_data['url_map']       = array_merge( $original_data['url_map'] ?? array(), $url_map );
			$original_data['updated_posts'] = array_values( array_unique( array_merge( $original_data['updated_posts'] ?? array(), $replacement['updated_posts'] ) ) );
			$original_data['created_files'] = array_values( array_unique( array_merge( $original_data['created_files'] ?? array(), $created_files ) ) );
			update_post_meta( $attachment_id, self::META_ORIGINAL_DATA, $original_data );

			$all_target  = ( 0 === $summary['within_max'] + $summary['best_effort'] );
			$largest_kb  = round( $summary['max_size'] / 1024, 1 );
			$dims        = ( isset( $new_metadata['width'], $new_metadata['height'] ) && $new_metadata['width'] && $new_metadata['height'] )
				? sprintf( ' Full image %dx%d px.', (int) $new_metadata['width'], (int) $new_metadata['height'] )
				: '';
			$lossless_note = ! empty( $summary['lossless'] ) ? sprintf( ' %d lossless.', (int) $summary['lossless'] ) : '';
			$message     = sprintf(
				/* translators: 1: file count, 2: largest KB, 3: target KB, 4: target count, 5: max KB, 6: within-max count, 7: best-effort count, 8: dimensions note, 9: lossless note */
				__( 'Converted %1$d file(s). Largest %2$s KB. Under %3$d KB target: %4$d, within %5$d KB allowance: %6$d, best effort: %7$d.%8$s%9$s', 'smart-webp-optimizer' ),
				count( $converted ),
				$largest_kb,
				$settings['target_kb'],
				$summary['target'],
				$settings['max_kb'],
				$summary['within_max'],
				$summary['best_effort'],
				$dims,
				$lossless_note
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
		 * Search order (highest visual quality first):
		 *   A. lossless WebP that already fits the target size (zero quality loss; PNG sources only).
		 *   B. lossy WebP at the largest allowed dimension that fits the target at quality >= floor.
		 *   C. lossless WebP that fits the up-to-maximum allowance (still zero quality loss).
		 *   D. lossy WebP at the largest allowed dimension that fits the maximum allowance.
		 *   E. best_effort - the smallest valid WebP when even the ceiling is unreachable.
		 *
		 * Dimensions are NEVER reduced below the configured "min_dimension", and never reduced at
		 * all unless "allow_downscale" is enabled. This keeps the registered full/large images that
		 * themes and page builders depend on at a usable resolution.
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

			if ( $allow_downscale ) {
				// Resizing is opt-in. Cap at the configured maximum, never shrink below the
				// configured minimum, and never upscale. This is the only path that can change
				// stored dimensions, and it can never collapse an image (the old sub-floor
				// "shrink to 200px" behaviour that broke layouts has been removed).
				$max_dimension = absint( $settings['max_dimension'] );

				if ( $dimension_cap > 0 ) {
					$max_dimension = min( $max_dimension, absint( $dimension_cap ) );
				}

				$start_long = min( $native_long, max( 1, $max_dimension ) );
				$dim_floor  = max( self::ABS_MIN_DIMENSION, min( absint( $settings['min_dimension'] ), $start_long ) );
			} else {
				// Resizing disabled (default): keep the native dimensions exactly, so themes and
				// page builders always retain their full-resolution images. Quality/format change only.
				$start_long = $native_long;
				$dim_floor  = $native_long;
			}

			$ladder = $this->dimension_ladder( $start_long, $dim_floor );

			$floor_sizes = array();
			$smallest    = null;
			$choice      = null;
			$tier        = '';

			// Phase 0: lossless WebP at the largest allowed dimension. Only attempted for PNG
			// sources (lossless WebP shines on graphics/screenshots/line-art and is pointless on
			// already-lossy JPEGs), and only when the server can encode lossless WebP.
			$lossless = null;
			$lossless_temp = '';

			if ( ! empty( $settings['prefer_lossless'] ) && 'image/png' === $filetype['type'] && $this->lossless_supported() ) {
				$tmp    = $this->temp_webp_path();
				$probed = $this->encode_lossless_to_file( $source_path, $start_long, $native_long, $tmp );

				if ( ! is_wp_error( $probed ) && (int) $probed['filesize'] > 0 ) {
					$lossless_temp = $probed['path'];
					$lossless      = array(
						'size'     => (int) $probed['filesize'],
						'width'    => (int) $probed['width'],
						'height'   => (int) $probed['height'],
						'long'     => max( (int) $probed['width'], (int) $probed['height'] ),
						'quality'  => 100,
						'lossless' => true,
					);
				}
			}

			// A: lossless already meets the target size.
			if ( $lossless && $lossless['size'] <= $target_bytes ) {
				$choice = $lossless;
				$tier   = 'target';
			}

			// B: lossy at the largest dimension that meets the target at acceptable quality.
			if ( ! $choice ) {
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
			}

			// C: lossless within the up-to-maximum allowance (preferred over degrading quality).
			if ( ! $choice && $lossless && $lossless['size'] <= $max_bytes ) {
				$choice = $lossless;
				$tier   = 'within_max';
			}

			// D: lossy at the largest dimension within the up-to-maximum allowance.
			if ( ! $choice ) {
				foreach ( $ladder as $long_edge ) {
					if ( isset( $floor_sizes[ $long_edge ] ) && $floor_sizes[ $long_edge ] > $max_bytes ) {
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

			// E: best effort - the smallest valid WebP we managed to produce (lossy or lossless).
			if ( ! $choice ) {
				$candidates = array();

				if ( $smallest ) {
					$candidates[] = $smallest;
				}

				if ( $lossless ) {
					$candidates[] = $lossless;
				}

				if ( empty( $candidates ) ) {
					if ( $lossless_temp ) {
						wp_delete_file( $lossless_temp );
					}
					return new WP_Error( 'swo_conversion_failed', 'The image editor could not create a WebP file.' );
				}

				usort( $candidates, static function ( $a, $b ) {
					return (int) $a['size'] - (int) $b['size'];
				} );

				$choice = $candidates[0];
				$tier   = 'best_effort';
			}

			// Render the winning combination to its final destination.
			$target_path = $this->webp_target_path( $source_path );

			if ( ! empty( $choice['lossless'] ) && $lossless_temp && file_exists( $lossless_temp ) ) {
				// Promote the already-encoded lossless temp file rather than re-encoding it.
				if ( ! @copy( $lossless_temp, $target_path ) ) { // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
					wp_delete_file( $lossless_temp );
					return new WP_Error( 'swo_lossless_move_failed', 'Could not write the lossless WebP file.' );
				}

				$this->normalize_generated_path_permissions( $target_path, false );
				wp_delete_file( $lossless_temp );
				$lossless_temp = '';

				clearstatcache( true, $target_path );
				$final = array(
					'path'     => $target_path,
					'filesize' => file_exists( $target_path ) ? (int) filesize( $target_path ) : 0,
					'width'    => (int) $choice['width'],
					'height'   => (int) $choice['height'],
				);

				if ( ! $this->is_valid_webp( $target_path ) ) {
					wp_delete_file( $target_path );
					return new WP_Error( 'swo_invalid_webp', 'The lossless encoder produced an invalid WebP file.' );
				}
			} else {
				if ( $lossless_temp ) {
					wp_delete_file( $lossless_temp );
					$lossless_temp = '';
				}

				// This branch always produces a lossy encode, so the result is never lossless
				// even if a lossless candidate was chosen but its temp file went missing.
				$choice['lossless'] = false;

				$editor = $this->prepare_editor( $source_path, $choice['long'], $native_long );

				if ( is_wp_error( $editor ) ) {
					return $editor;
				}

				$final = $this->encode_to( $editor, $choice['quality'], $target_path );

				if ( is_wp_error( $final ) ) {
					return $final;
				}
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
				'lossless'    => ! empty( $choice['lossless'] ),
				'width'       => (int) $final['width'],
				'height'      => (int) $final['height'],
				'tier'        => $tier,
				'target_met'  => ( 'target' === $tier ),
			);
		}

		/**
		 * Whether the current server can encode lossless WebP (Imagick or GD).
		 *
		 * @return bool
		 */
		private function lossless_supported() {
			static $supported = null;

			if ( null !== $supported ) {
				return $supported;
			}

			$supported = false;

			if ( class_exists( 'Imagick' ) ) {
				try {
					$formats = Imagick::queryFormats( 'WEBP' );

					if ( ! empty( $formats ) ) {
						$supported = true;
					}
				} catch ( Exception $e ) {
					$supported = false;
				}
			}

			if ( ! $supported && function_exists( 'imagewebp' ) && defined( 'IMG_WEBP_LOSSLESS' ) ) {
				$supported = true;
			}

			return $supported;
		}

		/**
		 * Encode a source image to a lossless WebP file, optionally downscaling the long edge.
		 *
		 * Bypasses WP_Image_Editor (which only exposes lossy set_quality()) and writes lossless
		 * WebP directly via Imagick or GD. Any failure returns WP_Error so the caller falls back
		 * to the lossy quality ladder.
		 *
		 * @param string $source_path Source file path.
		 * @param int    $long_edge   Target long edge (downscale only).
		 * @param int    $native_long Native long edge of the source.
		 * @param string $destination Destination file path.
		 * @return array|WP_Error Result with 'path', 'filesize', 'width', 'height'.
		 */
		private function encode_lossless_to_file( $source_path, $long_edge, $native_long, $destination ) {
			if ( class_exists( 'Imagick' ) ) {
				$result = $this->lossless_via_imagick( $source_path, $long_edge, $native_long, $destination );

				if ( ! is_wp_error( $result ) ) {
					return $result;
				}
			}

			if ( function_exists( 'imagewebp' ) && defined( 'IMG_WEBP_LOSSLESS' ) ) {
				return $this->lossless_via_gd( $source_path, $long_edge, $native_long, $destination );
			}

			return new WP_Error( 'swo_no_lossless', 'Lossless WebP encoding is not available on this server.' );
		}

		/**
		 * Lossless WebP encode using Imagick.
		 *
		 * @param string $source_path Source file path.
		 * @param int    $long_edge   Target long edge.
		 * @param int    $native_long Native long edge.
		 * @param string $destination Destination path.
		 * @return array|WP_Error
		 */
		private function lossless_via_imagick( $source_path, $long_edge, $native_long, $destination ) {
			try {
				$image = new Imagick();
				$image->readImage( $source_path );

				if ( method_exists( $image, 'getNumberImages' ) && $image->getNumberImages() > 1 ) {
					// Static output only; never touch animated frames here.
					$image->clear();
					$image->destroy();
					return new WP_Error( 'swo_lossless_multiframe', 'Multi-frame image cannot be losslessly converted safely.' );
				}

				$width  = $image->getImageWidth();
				$height = $image->getImageHeight();

				if ( $long_edge > 0 && $long_edge < $native_long && $width && $height ) {
					$scale  = $long_edge / max( $width, $height );
					$new_w  = max( 1, (int) round( $width * $scale ) );
					$new_h  = max( 1, (int) round( $height * $scale ) );
					$image->resizeImage( $new_w, $new_h, Imagick::FILTER_LANCZOS, 1 );
					$width  = $new_w;
					$height = $new_h;
				}

				$image->setImageFormat( 'webp' );
				$image->setOption( 'webp:lossless', 'true' );
				$image->setOption( 'webp:method', '6' );
				$written = $image->writeImage( $destination );

				$width  = $image->getImageWidth();
				$height = $image->getImageHeight();
				$image->clear();
				$image->destroy();

				if ( ! $written || ! file_exists( $destination ) ) {
					return new WP_Error( 'swo_lossless_imagick_failed', 'Imagick could not write the lossless WebP.' );
				}
			} catch ( Exception $e ) {
				return new WP_Error( 'swo_lossless_imagick_exception', $e->getMessage() );
			}

			clearstatcache( true, $destination );
			$this->normalize_generated_path_permissions( $destination, false );

			return array(
				'path'     => $destination,
				'filesize' => (int) filesize( $destination ),
				'width'    => (int) $width,
				'height'   => (int) $height,
			);
		}

		/**
		 * Lossless WebP encode using GD (PHP 8.1+ for IMG_WEBP_LOSSLESS).
		 *
		 * @param string $source_path Source file path.
		 * @param int    $long_edge   Target long edge.
		 * @param int    $native_long Native long edge.
		 * @param string $destination Destination path.
		 * @return array|WP_Error
		 */
		private function lossless_via_gd( $source_path, $long_edge, $native_long, $destination ) {
			$type = @getimagesize( $source_path ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged

			if ( ! is_array( $type ) || empty( $type['mime'] ) ) {
				return new WP_Error( 'swo_lossless_gd_unreadable', 'GD could not read the source image.' );
			}

			if ( 'image/png' === $type['mime'] && function_exists( 'imagecreatefrompng' ) ) {
				$image = @imagecreatefrompng( $source_path ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
			} elseif ( 'image/jpeg' === $type['mime'] && function_exists( 'imagecreatefromjpeg' ) ) {
				$image = @imagecreatefromjpeg( $source_path ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
			} else {
				return new WP_Error( 'swo_lossless_gd_unsupported', 'GD cannot decode this image type.' );
			}

			if ( ! $image ) {
				return new WP_Error( 'swo_lossless_gd_decode', 'GD could not decode the source image.' );
			}

			imagealphablending( $image, false );
			imagesavealpha( $image, true );

			$width  = imagesx( $image );
			$height = imagesy( $image );

			if ( $long_edge > 0 && $long_edge < $native_long && $width && $height ) {
				$scale = $long_edge / max( $width, $height );
				$new_w = max( 1, (int) round( $width * $scale ) );
				$new_h = max( 1, (int) round( $height * $scale ) );
				$dest  = imagecreatetruecolor( $new_w, $new_h );

				imagealphablending( $dest, false );
				imagesavealpha( $dest, true );
				$transparent = imagecolorallocatealpha( $dest, 0, 0, 0, 127 );
				imagefilledrectangle( $dest, 0, 0, $new_w, $new_h, $transparent );
				imagecopyresampled( $dest, $image, 0, 0, 0, 0, $new_w, $new_h, $width, $height );
				imagedestroy( $image );

				$image  = $dest;
				$width  = $new_w;
				$height = $new_h;
			}

			$written = imagewebp( $image, $destination, IMG_WEBP_LOSSLESS );
			imagedestroy( $image );

			if ( ! $written || ! file_exists( $destination ) ) {
				return new WP_Error( 'swo_lossless_gd_failed', 'GD could not write the lossless WebP.' );
			}

			clearstatcache( true, $destination );
			$this->normalize_generated_path_permissions( $destination, false );

			return array(
				'path'     => $destination,
				'filesize' => (int) filesize( $destination ),
				'width'    => (int) $width,
				'height'   => (int) $height,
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

			$probe_files = array();
			$q_floor     = (int) end( $qualities );

			try {
				// Encode at the floor quality first - the smallest this rung can produce.
				$floor_probe = $this->encode_probe( $editor, $q_floor, $long_edge, $probe_files );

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

						$probe = $this->encode_probe( $editor, $quality, $long_edge, $probe_files );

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
			} finally {
				$this->delete_probe_files( $probe_files );
			}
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
		 * Save the current editor image as WebP at the given quality to a throwaway file
		 * and measure it. Probe deletion is deferred until the rung is complete because
		 * WP_Image_Editor_Imagick mutates its internal file path to the last saved file.
		 *
		 * @param WP_Image_Editor $editor    Prepared (and possibly resized) editor.
		 * @param int             $quality   WebP quality.
		 * @param int             $long_edge Long edge this rung represents.
		 * @param array           $probe_files Probe files to delete after the rung completes.
		 * @return array|WP_Error
		 */
		private function encode_probe( $editor, $quality, $long_edge, &$probe_files ) {
			$saved = $this->encode_to( $editor, $quality, $this->temp_webp_path() );

			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$probe_files[] = $saved['path'];

			$probe = array(
				'size'    => (int) $saved['filesize'],
				'width'   => (int) ( $saved['width'] ?? 0 ),
				'height'  => (int) ( $saved['height'] ?? 0 ),
				'quality' => (int) $quality,
				'long'    => (int) $long_edge,
			);

			return $probe;
		}

		/**
		 * Delete temporary probe files.
		 *
		 * @param array $probe_files Probe file paths.
		 * @return void
		 */
		private function delete_probe_files( $probe_files ) {
			foreach ( array_unique( array_filter( (array) $probe_files ) ) as $path ) {
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}

		/**
		 * Set quality and save the current editor image as WebP to a destination path.
		 * Some editor implementations update internal file metadata after saving; callers
		 * that reuse an editor must keep probe files available until reuse is complete.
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
			$this->normalize_generated_path_permissions( $path, false );
			$saved['path']     = $path;
			$saved['filesize'] = isset( $saved['filesize'] ) ? (int) $saved['filesize'] : ( file_exists( $path ) ? (int) filesize( $path ) : 0 );

			return $saved;
		}

		/**
		 * Normalize permissions for files and directories created by this plugin.
		 *
		 * @param string    $path   File or directory path.
		 * @param bool|null $is_dir Whether the path is a directory. Null detects from disk.
		 * @return void
		 */
		private function normalize_generated_path_permissions( $path, $is_dir = null ) {
			if ( ! $path || ! file_exists( $path ) ) {
				return;
			}

			if ( null === $is_dir ) {
				$is_dir = is_dir( $path );
			}

			if ( $is_dir ) {
				$mode = defined( 'FS_CHMOD_DIR' ) ? FS_CHMOD_DIR : 0755;
			} else {
				$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
			}

			@chmod( $path, $mode ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		}

		/**
		 * Build a unique temporary WebP path for probing.
		 *
		 * Prefers uploads because some Windows/PHP builds report the system temp dir as writable
		 * while WordPress image validation cannot read the just-created probe path.
		 *
		 * @return string
		 */
		private function temp_webp_path() {
			$uploads = wp_upload_dir();
			$dir     = '';

			if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && wp_is_writable( $uploads['basedir'] ) ) {
				$dir = trailingslashit( $uploads['basedir'] ) . 'smart-webp-optimizer-temp';

				if ( ! is_dir( $dir ) ) {
					wp_mkdir_p( $dir );
				}

				$this->normalize_generated_path_permissions( $dir, true );
			}

			if ( ! $dir || ! wp_is_writable( $dir ) ) {
				$dir = get_temp_dir();
			}

			return wp_normalize_path( trailingslashit( $dir ) . uniqid( 'swo-probe-', true ) . '.webp' );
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

			$rows               = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
			$updated            = array();
			$replacements       = 0;
			$skipped_serialized = 0;

			foreach ( $rows as $row ) {
				// A naive str_replace that changes a URL's byte length corrupts any PHP-serialized
				// blob embedded in the content (the s:NN: length prefix would no longer match).
				// Originals are always kept, so leaving such posts untouched is safe - the old URL
				// still resolves - and far better than silently breaking a serialized widget/section.
				if ( $this->content_has_serialized( $row->post_content ) ) {
					++$skipped_serialized;
					continue;
				}

				$new_content = $row->post_content;

				foreach ( $url_map as $old_url => $new_url ) {
					$count         = 0;
					$new_content   = str_replace( $old_url, $new_url, $new_content, $count );
					$replacements += $count;

					$count         = 0;
					$new_content   = str_replace( $this->json_escape_url( $old_url ), $this->json_escape_url( $new_url ), $new_content, $count );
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

			if ( $skipped_serialized > 0 ) {
				$this->add_log(
					sprintf(
						/* translators: %d: number of posts skipped */
						_n( 'Skipped URL replacement in %d post containing serialized data (left untouched to avoid corruption).', 'Skipped URL replacement in %d posts containing serialized data (left untouched to avoid corruption).', $skipped_serialized, 'smart-webp-optimizer' ),
						$skipped_serialized
					),
					'warning'
				);
			}

			return array(
				'updated_posts'      => array_values( array_unique( $updated ) ),
				'replacements'       => $replacements,
				'skipped_serialized' => $skipped_serialized,
			);
		}

		/**
		 * Detect PHP-serialized data inside a content string.
		 *
		 * We only need to recognise length-prefixed structures (strings/arrays/objects) because
		 * those are the parts a byte-length-changing str_replace would corrupt.
		 *
		 * @param string $content Content to inspect.
		 * @return bool
		 */
		private function content_has_serialized( $content ) {
			if ( ! is_string( $content ) || '' === $content ) {
				return false;
			}

			return (bool) preg_match( '/(?:^|[;{])(?:s:\d+:"|a:\d+:\{|O:\d+:")/', $content );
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

				// Stop serving WebP for this attachment on the front end.
				$this->remove_from_url_map( array_keys( $url_map ) );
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

			$ids        = array();
			$post_ids   = array_map( 'absint', (array) $query->posts );

			// Prime the meta cache in one query so the status lookups below are not N+1.
			if ( $post_ids ) {
				update_meta_cache( 'post', $post_ids );
			}

			foreach ( $post_ids as $attachment_id ) {
				$status = (string) get_post_meta( $attachment_id, self::META_STATUS, true );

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
				'time'              => current_time( 'mysql' ),
				'paused'            => (bool) get_option( self::OPTION_PAUSED, false ),
				'queue_count'       => count( $this->get_queue() ),
				'supported_total'   => $this->count_supported_attachments(),
				'webp_supported'    => $this->webp_supported(),
				'lossless_supported' => $this->lossless_supported(),
				'counts'            => $this->status_counts(),
				'logs'              => $this->get_logs(),
			);
		}

		/**
		 * Count attachments grouped by plugin status in a single query.
		 *
		 * @return array Map of status => count for every tracked status.
		 */
		private function status_counts() {
			global $wpdb;

			$counts = array(
				'queued'      => 0,
				'processing'  => 0,
				'optimized'   => 0,
				'skipped'     => 0,
				'error'       => 0,
				'rolled_back' => 0,
			);

			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT meta_value AS status, COUNT(*) AS total FROM {$wpdb->postmeta} WHERE meta_key = %s GROUP BY meta_value",
					self::META_STATUS
				)
			);

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$status = (string) $row->status;

					if ( isset( $counts[ $status ] ) ) {
						$counts[ $status ] = (int) $row->total;
					}
				}
			}

			return $counts;
		}

		/**
		 * Whether this server's image editor can write WebP at all.
		 *
		 * @return bool
		 */
		private function webp_supported() {
			static $supported = null;

			if ( null !== $supported ) {
				return $supported;
			}

			if ( ! function_exists( 'wp_image_editor_supports' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}

			$supported = (bool) wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );

			return $supported;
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
		 * Log filesystem diagnostic issues with path details.
		 *
		 * @param array $status Filesystem status.
		 * @return void
		 */
		private function log_filesystem_status_issues( $status ) {
			$issues = isset( $status['issues'] ) && is_array( $status['issues'] ) ? $status['issues'] : array();

			foreach ( $issues as $issue ) {
				$this->add_log( 'Deletion readiness: ' . $issue, 'warning' );
				error_log( 'Smart WebP Optimizer deletion readiness: ' . $issue ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}

			if ( ! empty( $status['unwritable_entries'] ) && is_array( $status['unwritable_entries'] ) ) {
				foreach ( array_slice( $status['unwritable_entries'], 0, 20 ) as $entry ) {
					error_log( 'Smart WebP Optimizer unwritable plugin entry: ' . $entry ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			}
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
