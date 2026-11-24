<?php

namespace Wpo\Core;

// No ABSPATH guard: Services/Secure_Download_Proxy.php loads this file before WordPress. It only declares a class.

if ( ! class_exists( '\Wpo\Core\Secure_Download_Handler' ) ) {

	/**
	 * Serves the Media Library items that the .htaccess rule of "Media Library Protection" routes to
	 * Services/Secure_Download_Proxy.php.
	 *
	 * The site that owns the file decides: the site named by a "sites/<id>/" prefix of the file path, or else the main
	 * site. A request with a valid cookie for that site, or for a site that has the feature off (dedicated multisite
	 * mode), is served here without loading WordPress (fast path). Otherwise WordPress is loaded for the owner site and
	 * the Secure_Download_Service of an active premium plugin decides who may get the file and issues the cookie.
	 * Because the service is autoloaded, a premium plugin that is merely installed (inactive, possibly outdated) never
	 * runs.
	 *
	 * The fast path reads what the premium service writes, so both must agree on the cookie name, the location and
	 * format of the cache file and the HMAC (Secure_Download_Service::MLDA_VER).
	 *
	 * Since 45.5 the handler also answers the test requests of Media_Library_Protection_Helpers::probe(), and finds
	 * WordPress through the folder that Media_Library_Protection_Helpers::remember_wp_root() records when wp-content
	 * isn't inside the WordPress folder. Those helpers run inside WordPress; this class only holds what runs for a request
	 * for a Media Library item.
	 *
	 * @since   45.1
	 */
	class Secure_Download_Handler {

		/**
		 * Base name of the download cookie. A site whose uploads live in "sites/<id>" uses "<base>_<id>". Must match
		 * Secure_Download_Service::COOKIE_NAME.
		 *
		 * @var string
		 */
		const COOKIE_NAME = 'wordpress_wpo365_mlda';

		/**
		 * Version of what this handler reads (see Secure_Download_Service::MLDA_VER), a counter that is not tied to the
		 * plugin's version. Bump it by one when the cookie, the cache file or the HMAC change. The premium service only
		 * enables the feature on a multisite network when this is defined, because without it WPO365 | LOGIN loads the
		 * wrong site there.
		 *
		 * @var string
		 */
		const MLDA_VER = '1';

		/**
		 * Response header with which the handler answers a test request of Media_Library_Protection_Helpers::probe(),
		 * carrying the request's random token.
		 *
		 * @var string
		 */
		const PROBE_HEADER = 'X-WPO365-Media-Probe';

		/**
		 * The requested file, normalized and relative to the uploads folder of the network (or single site).
		 *
		 * @var string
		 */
		private $path;

		/**
		 * The site named by a "sites/<id>/" prefix of $path, or null for the main site.
		 *
		 * @var int|null
		 */
		private $site_id;

		/**
		 * @var string
		 */
		private $upload_dir;

		/**
		 * @var string
		 */
		private $mode;

		/**
		 * Whether the request looks like a direct request for the proxy URL (see is_routed_request()). Some hosts rewrite
		 * before PHP sees the request (e.g. WP Engine's rules engine), so that a routed request looks like that too. Such
		 * a request is only handled while Media Library Protection is on for the owner site, and never served as public.
		 *
		 * @var bool
		 */
		private $looks_direct = false;

		/**
		 *
		 * @since   45.1
		 * @since   45.3    Refuses a request for the proxy URL itself, whether the feature is on or off.
		 * @since   45.5    Handles a request that looks direct while Media Library Protection is on for the owner site,
		 *                  because some hosts rewrite before PHP sees the request (e.g. WP Engine's rules engine). Such a
		 *                  request is never served as public, so a site that protects its media another way stays closed.
		 *
		 * @param   string $file The requested file, relative to the uploads folder.
		 * @return  never
		 */
		public function handle( $file ) {
			$this->looks_direct = ! self::is_routed_request( $file );

			$this->path    = $this->normalize_path( $file );
			$this->site_id = preg_match( '#^sites/(\d+)/#', $this->path, $matches ) === 1 ? (int) $matches[1] : null;

			$cache = $this->read_cache_file( $this->site_id === null ? 1 : $this->site_id );

			// A request that looks direct, part 1, before WordPress loads: only a "v1" entry in the cache file says that the
			// feature is on for the owner site. First, so that a site without the feature (which may protect its media in
			// another way) answers every direct request alike, as before 45.5.
			if ( $this->looks_direct && ( $cache === false || $cache['public'] ) ) {
				$this->not_found();
			}

			// The owner comes from the same path, so ".." is the only way a path could reach another site's folder.
			if ( preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)#', $this->path ) === 1 ) {
				$this->deny_access( 'The requested file path is not valid. Please verify the link or contact support if you believe this is an error.', 403 );
			}

			// Before any of the paths below, so that no mode or site configuration ever serves such a file.
			if ( self::is_blocked_file( $this->path ) ) {
				$this->not_found();
			}

			// A test request of Media_Library_Protection_Helpers::probe() is answered here, in any folder: it proves the
			// routing, without reading the file or loading WordPress.
			if ( preg_match( '#(?:^|/)wpo365-mlda-probe-([a-f0-9]{32})\.jpg$#', $this->path, $probe_matches ) === 1 ) {
				self::answer_probe( $probe_matches[1] );
			}

			$this->try_fast_path( $cache );
			$this->load_owner_site();

			$service       = class_exists( '\Wpo\Services\Secure_Download_Service' ) ? new \Wpo\Services\Secure_Download_Service() : null;
			$can_authorize = $service !== null && method_exists( $service, 'authorize_request' );

			// A request that looks direct, part 2, after WordPress has loaded: only a premium plugin of 45.1 or later protects
			// files, and only in a scenario that requires signing in (otherwise everyone counts as entitled). Before
			// authorize_request(), which may issue a cookie.
			if ( $this->looks_direct && ( ! $can_authorize || ! self::protecting_scenario() ) ) {
				$this->not_found();
			}

			if ( $can_authorize ) {
				list( $this->upload_dir, $this->mode, $cacheable ) = $service->authorize_request();

				// A request that looks direct, part 3: never public, e.g. when the option was switched off without the
				// toggle, so that the cache file is outdated.
				if ( $this->looks_direct && $cacheable ) {
					$this->not_found();
				}

				$this->serve( $cacheable );
			}

			// A premium plugin older than 45.1 decides and serves itself.
			if ( $service !== null ) {
				$service->serve_file( $file );
				exit;
			}

			// No active premium plugin provides the feature, so it is off: serve the file as public, without a cookie.
			// Compatibility_Helpers::check_media_folder_without_premium() warns the administrator while the option is on.
			// Not cacheable, because the file is protected again as soon as the premium plugin is active again.
			$upload_dir       = wp_upload_dir();
			$this->upload_dir = $upload_dir['basedir'];
			$this->mode       = 'php';
			$this->serve( false );
		}

		/**
		 * The name of the download cookie for a site, derived the same way by the premium service that sets it.
		 *
		 * @since   45.1
		 *
		 * @param   string $basedir The site's uploads folder.
		 * @param   int    $blog_id
		 * @return  string
		 */
		public static function cookie_name_for( $basedir, $blog_id ) {
			return self::is_site_folder( $basedir, $blog_id ) ? self::COOKIE_NAME . '_' . (int) $blog_id : self::COOKIE_NAME;
		}

		/**
		 * Removes every cache file the premium service wrote, the file that records where WordPress is
		 * (wp_root_file_path()), and the directory when it is then empty. Used when this plugin is deactivated and when the
		 * WPMU mode is switched. A missing cache file only sends the next request down the slow path, which reads the
		 * configuration that applies from then on.
		 *
		 * @since   45.1
		 * @since   45.5    Also removes the file that records where WordPress is.
		 *
		 * @return  void
		 */
		public static function delete_cache_files() {
			$dir = self::cache_dir();

			$cache_files = glob( $dir . '/mlda-*.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_glob

			if ( is_array( $cache_files ) ) {
				foreach ( $cache_files as $cache_file ) {
					wp_delete_file( $cache_file );
				}
			}

			$remaining = glob( $dir . '/*' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_glob

			if ( $remaining === array() && is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_dir
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}

		/**
		 * Removes a site's "public" cache entry, which the fast path would otherwise keep serving to anyone. Called while
		 * the site's option is on, e.g. after a configuration import that switched it on without the toggle.
		 *
		 * @since   45.1
		 *
		 * @param   int $blog_id
		 * @return  void
		 */
		public static function delete_public_entry( $blog_id ) {
			$path = self::cache_file_path( $blog_id );

			if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
				return;
			}

			$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( $raw !== false && strpos( $raw, '/* public|' ) !== false ) {
				wp_delete_file( $path );
			}
		}

		/**
		 * The folder above wp-content, where bootstrap_wp() looks for wp-load.php first, as before 45.5. Plain PHP.
		 *
		 * @since   45.5
		 *
		 * @return  string
		 */
		public static function default_wp_root() {
			return dirname( __DIR__, 4 );
		}

		/**
		 * The folder bootstrap_wp() loads WordPress from: the default folder when it holds wp-load.php, or else the folder
		 * that Media_Library_Protection_Helpers::remember_wp_root() recorded. False when neither applies. Plain PHP,
		 * because it runs before WordPress loads.
		 *
		 * @since   45.5
		 *
		 * @return  string|false
		 */
		public static function wp_root() {
			$default = self::default_wp_root();

			if ( is_file( $default . '/wp-load.php' ) ) {
				return $default;
			}

			return self::read_wp_root_file();
		}

		/**
		 * The file in which Media_Library_Protection_Helpers::remember_wp_root() records where WordPress is.
		 *
		 * @since   45.5
		 *
		 * @return  string
		 */
		public static function wp_root_file_path() {
			return self::cache_dir() . '/mlda-wp-root.php';
		}

		/**
		 * The content of that file for a WordPress folder, as read_wp_root_file() reads it: as text, never executed. It
		 * also records this cache folder, so that a copy of the file that came along with another website is ignored.
		 * Only called inside WordPress.
		 *
		 * @since   45.5
		 *
		 * @param   string $wp_root
		 * @return  string
		 */
		public static function wp_root_file_contents( $wp_root ) {
			return '<?php exit; /* ' . rawurlencode( $wp_root ) . '|' . rawurlencode( wp_normalize_path( self::cache_dir() ) ) . ' */';
		}

		/**
		 * Serves the file from $this->upload_dir in $this->mode.
		 *
		 * @since   45.1
		 *
		 * @param   bool $cacheable Whether the file is public because the owner site has the feature off.
		 * @return  never
		 */
		private function serve( $cacheable ) {
			$full_path = $this->resolve_path();
			$file_name = str_replace( array( "\r", "\n", '"' ), '', basename( $full_path ) );

			if ( ! file_exists( $full_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_exists
				$this->not_found();
			}

			if ( ! is_readable( $full_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
				$this->deny_access(
					'The requested file is not accessible at this time. Please try again later or contact support for assistance.',
					403
				);
			}

			clearstatcache( true, $full_path );

			$file_size = filesize( $full_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filesize

			if ( $file_size === false ) {
				$this->deny_access(
					'The requested file could not be processed at this time. Please try again later or contact support for assistance.',
					500
				);
			}

			$mime_type = mime_content_type( $full_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mime_content_type

			if ( empty( $mime_type ) || ! is_string( $mime_type ) ) {
				$mime_type = 'application/octet-stream';
			}

			header( 'Content-Type: ' . $mime_type );

			if ( $cacheable ) {
				$this->send_static_file_headers( $full_path, $file_size );
				header( 'Content-Length: ' . (string) $file_size );
				readfile( $full_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
				exit;
			}

			// The response is entitlement-gated and comes from one generically-keyed endpoint, so no caching layer may
			// store or replay it (see Secure_Download_Service::serve_file()).
			header( 'Cache-Control: private, no-cache, no-store, must-revalidate' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );

			if ( $this->mode === 'litespeed' ) {
				// The checked path, never the raw request: /protected_files/ maps the uploads folder.
				header( 'Content-Disposition: attachment; filename="' . $file_name . '"' );
				header( 'X-LiteSpeed-Location: /protected_files/' . $this->path );
			} elseif ( $this->mode === 'apache_x_sendfile' ) {
				header( 'Content-Disposition: attachment; filename="' . $file_name . '"' );
				header( 'X-Sendfile: ' . $full_path );
			} else {
				header( 'Content-Length: ' . (string) $file_size );
				readfile( $full_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			}

			exit;
		}

		/**
		 * Serves the request without loading WordPress when the owner site's cache file allows it: a "public" entry, or
		 * a "v1" entry plus a valid cookie for that site. Returns, to fall through to the slow path, otherwise. Nothing
		 * but the token is read from the cookie, so a forged cookie can never point a read outside the real uploads
		 * directory.
		 *
		 * @since   45.1
		 * @since   45.5    Takes the cache file that handle() has read.
		 *
		 * @param   false|array{key:string,basedir:string,mode:string,public:bool} $cache
		 * @return  void
		 */
		private function try_fast_path( $cache ) {
			$blog_id = $this->site_id === null ? 1 : $this->site_id;

			if ( $cache === false ) {
				return;
			}

			// A path without a site prefix belongs to the main site. If blog 1 has a subsite folder, the main site is
			// another blog, and only the slow path knows which.
			if ( $this->site_id === null && preg_match( '#[/\\\\]sites[/\\\\]\d+$#', rtrim( $cache['basedir'], '/\\' ) ) === 1 ) {
				return;
			}

			$this->upload_dir = $cache['basedir'];

			if ( $cache['public'] ) {
				$this->mode = 'php';
				$this->serve( true );
			}

			if ( ! $this->validate_cookie( $cache['key'], self::cookie_name_for( $cache['basedir'], $blog_id ) ) ) {
				return;
			}

			$this->mode = $cache['mode'];
			$this->serve( false );
		}

		/**
		 * Loads WordPress for the site that owns the file, instead of the site WordPress would pick from the host and
		 * the first path segment of the URL. That site's options, authentication, site membership check, mode and
		 * signing key then apply. Refuses the request when WordPress loaded another site anyway, e.g. for an unknown
		 * site or because a sunrise.php chose the site itself.
		 *
		 * @since   45.1
		 *
		 * @return  void
		 */
		private function load_owner_site() {
			global $wp_filter;

			$owner_id = $this->site_id;
			$applied  = false;

			// WordPress turns callbacks registered before it loads into hooks (WP_Hook::build_preinitialized_hooks()).
			// On a single site the filter never fires.
			$wp_filter['pre_get_site_by_path'][10][] = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				'function'      => function ( $site ) use ( $owner_id, &$applied ) {

					// Only for the lookup of the current request, not for later calls by other code.
					if ( $applied ) {
						return $site;
					}

					$applied = true;
					$main_id = defined( 'BLOG_ID_CURRENT_SITE' ) ? (int) constant( 'BLOG_ID_CURRENT_SITE' ) : 1;
					$owner   = \WP_Site::get_instance( $owner_id === null ? $main_id : $owner_id );

					// Unknown site: WordPress decides, and the check below refuses the request.
					return $owner instanceof \WP_Site ? $owner : $site;
				},
				'accepted_args' => 1,
			);

			$this->bootstrap_wp();

			if ( ! is_multisite() ) {
				return;
			}

			$expected_id = $owner_id === null ? (int) get_main_site_id( get_main_network_id() ) : $owner_id;

			if ( get_current_blog_id() !== $expected_id ) {
				$this->not_found();
			}
		}

		/**
		 * Applies the same normalization as before 45.1 (query string, tags, octets, whitespace, null bytes and invalid
		 * UTF-8), and drops leading slashes, so that the owner, the served file and the LiteSpeed header all come from
		 * one string.
		 *
		 * @since   45.1
		 *
		 * @param   string $file
		 * @return  string
		 */
		private function normalize_path( $file ) {
			// Remove query string
			$file = parse_url( $file, PHP_URL_PATH ) ?: $file; // phpcs:ignore

			// Remove all tags
			$file = strip_tags( $file ); // phpcs:ignore

			// Remove octets
			$file = preg_replace( '/%[a-f0-9]{2}/i', '', $file );

			// Normalize whitespace
			$file = preg_replace( '/\s+/', ' ', $file );

			// Remove null bytes, which realpath() rejects
			$file = str_replace( "\0", '', $file );

			// Trim
			$file = trim( $file );

			// Remove invalid UTF-8
			$file = mb_convert_encoding( $file, 'UTF-8', 'UTF-8' );

			return ltrim( $file, '/' );
		}

		/**
		 * The full path of the requested file in the owner site's uploads folder. A subsite's folder already ends with
		 * "sites/<id>", so that prefix is stripped from the path first. When the folder doesn't end like that (a
		 * single site with a "sites" folder of its own, or a custom upload location), nothing is stripped, and a
		 * custom location then simply doesn't have the file.
		 *
		 * @since   45.1
		 *
		 * @return  string
		 */
		private function resolve_path() {
			$file = $this->path;

			if ( $this->site_id !== null && self::is_site_folder( $this->upload_dir, $this->site_id ) ) {
				$file = substr( $file, strlen( 'sites/' . $this->site_id . '/' ) );
			}

			$full_path = $this->upload_dir . '/' . $file;
			$real_path = realpath( $full_path );
			$real_base = realpath( $this->upload_dir );

			// With the separator, so that a sibling folder such as uploads-backup does not count as inside uploads.
			if ( $real_path === false || $real_base === false || stripos( $real_path, $real_base . DIRECTORY_SEPARATOR ) !== 0 ) {
				$this->deny_access( 'The requested file path is not valid. Please verify the link or contact support if you believe this is an error.', 404 );
			}

			return $full_path;
		}

		/**
		 * What the web server sends for a static file: no caching restrictions, Last-Modified and ETag, and 304 Not
		 * Modified for a matching conditional request.
		 *
		 * @since   45.1
		 *
		 * @param   string $full_path
		 * @param   int    $file_size
		 * @return  void
		 */
		private function send_static_file_headers( $full_path, $file_size ) {
			// Possibly set while WordPress loaded on the slow path, e.g. by nocache_headers().
			header_remove( 'Cache-Control' );
			header_remove( 'Pragma' );
			header_remove( 'Expires' );

			$modified = (int) filemtime( $full_path );
			$etag     = sprintf( '"%x-%x"', $file_size, $modified );

			header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $modified ) . ' GMT' );
			header( 'ETag: ' . $etag );

			$if_none_match     = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? (string) $_SERVER['HTTP_IF_NONE_MATCH'] : ''; // phpcs:ignore
			$if_modified_since = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? (string) $_SERVER['HTTP_IF_MODIFIED_SINCE'] : ''; // phpcs:ignore

			$since = $if_modified_since !== '' ? strtotime( $if_modified_since ) : false;

			// If-None-Match takes precedence over If-Modified-Since (RFC 9110).
			$not_modified = $if_none_match !== ''
				? strpos( $if_none_match, $etag ) !== false
				: $since !== false && $modified > 0 && $since >= $modified;

			if ( ! $not_modified ) {
				return;
			}

			if ( function_exists( 'status_header' ) ) {
				status_header( 304 );
			} else {
				http_response_code( 304 );
			}

			exit;
		}

		/**
		 *
		 * @since   45.1
		 *
		 * @param   string $message
		 * @param   int    $status
		 * @return  never
		 */
		private function deny_access( $message, $status = 403 ) {
			if ( function_exists( 'status_header' ) ) {
				status_header( $status );
			} else {
				http_response_code( $status );
			}

			exit( $message ); // phpcs:ignore
		}

		/**
		 * Validates the download cookie (expiry|token|hmac) against the given signing key. Runs before WordPress loads,
		 * so only plain PHP is available. Must match Secure_Download_Service::set_cookie().
		 *
		 * @since   45.1
		 *
		 * @param   string $key         The signing key from the cache file.
		 * @param   string $cookie_name
		 * @return  bool
		 */
		private function validate_cookie( $key, $cookie_name ) {

			if ( empty( $_COOKIE[ $cookie_name ] ) || empty( $key ) ) {
				return false;
			}

			$cookie_segments = explode( '|', $_COOKIE[ $cookie_name ] ); // phpcs:ignore

			if ( count( $cookie_segments ) !== 3 ) {
				return false;
			}

			list( $expiration, $token, $hmac ) = $cookie_segments;

			if ( ! ctype_digit( (string) $expiration ) || (int) $expiration < time() ) {
				return false;
			}

			$algo     = function_exists( 'hash' ) ? 'sha256' : 'sha1';
			$expected = hash_hmac( $algo, $expiration . '|' . $token, $key );

			return hash_equals( $expected, $hmac );
		}

		/**
		 * Reads the cache file that Secure_Download_Service writes to wp-content/wpo365/mlda-key-<blog id>.php: either
		 * "v1|basedir|baseurl|mode|key" or, for a site that has the feature off in dedicated multisite mode,
		 * "public|basedir". Returns array( key, basedir, mode, public ) or false. The payload sits in a comment behind
		 * "<?php exit;" and is read as text, never executed.
		 *
		 * @since   45.1
		 *
		 * @param   int $blog_id
		 * @return  false|array{key:string,basedir:string,mode:string,public:bool}
		 */
		private function read_cache_file( $blog_id ) {
			$path = self::cache_file_path( $blog_id );

			if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
				return false;
			}

			$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( $raw === false || ! preg_match( '#/\* ((?:v1|public)\|[^*]+) \*/#', $raw, $matches ) ) {
				return false;
			}

			$parts = explode( '|', $matches[1] );

			if ( $parts[0] === 'public' ) {
				$basedir = count( $parts ) === 2 ? rawurldecode( $parts[1] ) : '';

				return $basedir === '' ? false : array(
					'key'     => '',
					'basedir' => $basedir,
					'mode'    => 'php',
					'public'  => true,
				);
			}

			if ( count( $parts ) !== 5 ) {
				return false;
			}

			$basedir = rawurldecode( $parts[1] );
			$mode    = rawurldecode( $parts[3] );
			$key     = $parts[4];

			if ( $key === '' || $basedir === '' ) {
				return false;
			}

			return array(
				'key'     => $key,
				'basedir' => $basedir,
				'mode'    => $mode,
				'public'  => false,
			);
		}

		/**
		 *
		 * @since   45.1
		 *
		 * @return  void
		 */
		private function bootstrap_wp() {

			if ( ! defined( 'WP_USE_THEMES' ) ) {
				define( 'WP_USE_THEMES', false );
			}

			$wp_root = self::wp_root();

			// Fails closed, as require_once did before 45.5 for a missing wp-load.php.
			if ( $wp_root === false ) {
				$this->deny_access( 'The requested file could not be processed at this time. Please try again later or contact support for assistance.', 500 );
			}

			require_once $wp_root . '/wp-load.php';
		}

		/**
		 * Whether an uploads folder is the "sites/<id>" folder of the given site (WordPress' default layout for every
		 * site but the main site of the main network).
		 *
		 * @since   45.1
		 *
		 * @param   string $basedir
		 * @param   int    $blog_id
		 * @return  bool
		 */
		private static function is_site_folder( $basedir, $blog_id ) {
			return preg_match( '#[/\\\\]sites[/\\\\]' . (int) $blog_id . '$#', rtrim( (string) $basedir, '/\\' ) ) === 1;
		}

		/**
		 * Resolved from this file's physical location, like Secure_Download_Service::cache_dir().
		 *
		 * @since   45.1
		 *
		 * @return  string
		 */
		private static function cache_dir() {
			return dirname( __DIR__, 3 ) . '/wpo365';
		}

		/**
		 *
		 * @since   45.1
		 *
		 * @param   int $blog_id
		 * @return  string
		 */
		private static function cache_file_path( $blog_id ) {
			return self::cache_dir() . '/mlda-key-' . (int) $blog_id . '.php';
		}

		/**
		 * Whether the path names a file that the web server would run rather than serve (PHP), or a hidden file or
		 * folder (e.g. .htaccess, .user.ini). Served by this handler, their source would be returned.
		 *
		 * @since   45.1
		 *
		 * @param   string $path
		 * @return  bool
		 */
		private static function is_blocked_file( $path ) {

			if ( preg_match( '#(^|[/\\\\])\.#', $path ) === 1 ) {
				return true;
			}

			// Trailing dots and spaces, which Windows drops when it opens the file.
			$name = rtrim( strtolower( basename( $path ) ), '. ' );

			return preg_match( '/\.(php\d?|phtml|phar|pht|phps)$/', $name ) === 1;
		}

		/**
		 * Whether a rewrite rule routed a request for a Media Library item here. An internal rewrite keeps the URL the
		 * browser asked for in REQUEST_URI, and the rule passes the end of that URL's path as the file, wherever the
		 * uploads folder is. A request for the proxy URL itself has the proxy's URL there, and so does the browser's new
		 * request after a redirect to the proxy. Its path can only end with the proxy's own name, which is never served
		 * (is_blocked_file()). Anything not recognised as a rewritten request counts as such a direct request.
		 *
		 * @since   45.3
		 *
		 * @param   string $file The requested file, as the rewrite rule passed it.
		 * @return  bool
		 */
		private static function is_routed_request( $file ) {
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared, never output; sanitizing would change what is compared.
			$path_info   = isset( $_SERVER['PATH_INFO'] ) ? (string) $_SERVER['PATH_INFO'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared, never output.
			$script_name = isset( $_SERVER['SCRIPT_NAME'] ) ? (string) $_SERVER['SCRIPT_NAME'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared, never output.

			// Some IIS + PHP configurations put the script's own path in PATH_INFO (see wp_fix_server_vars()), which is no
			// path after its file name.
			if ( $path_info === $script_name ) {
				$path_info = '';
			}

			// A rewrite to the proxy never adds a path after its file name. A direct request can, to make its path end
			// with a Media Library item: ".../Secure_Download_Proxy.php/2026/10/x.jpg".
			if ( $request_uri === '' || $path_info !== '' ) {
				return false;
			}

			// The query string is just text the visitor typed. Both are read as the web server reads a path: decoded, in
			// UTF-8, with "\" as a separator on Windows and repeated slashes merged.
			$parts = explode( '?', $request_uri, 2 );
			$path  = preg_replace( '#/+#', '/', str_replace( '\\', '/', self::ansi_to_utf8( rawurldecode( $parts[0] ) ) ) );
			$tail  = preg_replace( '#/+#', '/', str_replace( '\\', '/', self::ansi_to_utf8( '/' . $file ) ) );

			if ( $tail === '/' ) {
				return false;
			}

			// Ends with the file, as a rewrite rule produced it. Not the proxy's name, in any case, because a
			// case-insensitive file system runs it in any case. No segment of only dots (and spaces, which Windows drops):
			// browsers never send one, and with it the server can run the proxy for a path that ends with a file.
			return substr( $path, -strlen( $tail ) ) === $tail
				&& stripos( $path, 'secure_download_proxy' ) === false
				&& preg_match( '#/[. ]+(/|$)#', $path ) !== 1;
		}

		/**
		 * Converts a string from the server's ANSI code page (e.g. Windows-1252) to UTF-8. IIS passes REQUEST_URI
		 * decoded and in that code page, whereas the requested file arrives in UTF-8. Valid UTF-8, and any string on
		 * another operating system, is returned unchanged. Only bytes above ASCII change, so the checks that rely on
		 * the proxy's (ASCII) name are not affected. The same as WordPress_Helpers::ansi_to_utf8(), which this proxy can't
		 * use because it runs before WordPress and the autoloader.
		 *
		 * @since   45.3
		 *
		 * @param   string $value
		 * @return  string
		 */
		private static function ansi_to_utf8( $value ) {

			if ( preg_match( '//u', $value ) === 1 || ! function_exists( 'sapi_windows_cp_conv' ) || ! function_exists( 'sapi_windows_cp_get' ) ) {
				return $value;
			}

			$converted = sapi_windows_cp_conv( sapi_windows_cp_get( 'ansi' ), 65001, $value );

			return is_string( $converted ) ? $converted : $value;
		}

		/**
		 * Answers a test request of Media_Library_Protection_Helpers::probe() with 204 and the request's token, which
		 * handle() has checked to be 32 hex characters. Never cached, so that every probe reaches the handler.
		 *
		 * @since   45.5
		 *
		 * @param   string $token
		 * @return  never
		 */
		private static function answer_probe( $token ) {
			http_response_code( 204 );
			header( 'Cache-Control: no-store' );
			header( self::PROBE_HEADER . ': ' . $token );
			exit;
		}

		/**
		 * The folder Media_Library_Protection_Helpers::remember_wp_root() recorded, when it still holds WordPress and the
		 * file was written for this cache folder. A copy of the file that came along with another website (e.g. from
		 * staging to production) therefore never loads that website's WordPress. Read as text, never executed.
		 *
		 * @since   45.5
		 *
		 * @return  string|false
		 */
		private static function read_wp_root_file() {
			$path = self::wp_root_file_path();

			if ( ! is_readable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
				return false;
			}

			$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( $raw === false || preg_match( '#/\* ([^|*\s]+)\|([^|*\s]+) \*/#', $raw, $matches ) !== 1 ) {
				return false;
			}

			$wp_root        = rawurldecode( $matches[1] );
			$recorded_cache = realpath( rawurldecode( $matches[2] ) );

			if ( $recorded_cache === false || $recorded_cache !== realpath( self::cache_dir() ) ) {
				return false;
			}

			return is_file( $wp_root . '/wp-load.php' ) && is_file( $wp_root . '/wp-settings.php' ) ? $wp_root : false;
		}

		/**
		 * Refuses the request with the handler's usual 404, which doesn't tell a missing file from a refused one.
		 *
		 * @since   45.5
		 *
		 * @return  never
		 */
		private function not_found() {
			$this->deny_access( 'The requested file could not be found. Please verify the link or contact support if you believe this is an error.', 404 );
		}

		/**
		 * Whether the owner site's scenario requires signing in, so that Media Library Protection actually protects its
		 * files. Only after WordPress has loaded. False when WPO365 | LOGIN isn't loaded, e.g. while it is inactive.
		 *
		 * @since   45.5
		 *
		 * @return  bool
		 */
		private static function protecting_scenario() {

			if ( ! class_exists( '\Wpo\Services\Options_Service' ) ) {
				return false;
			}

			$scenario = \Wpo\Services\Options_Service::get_global_string_var( 'auth_scenario' );

			return $scenario === 'intranet' || $scenario === 'intranetAuthOnly';
		}
	}
}
