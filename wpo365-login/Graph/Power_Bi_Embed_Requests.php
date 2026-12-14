<?php

namespace Wpo\Graph;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

use Wpo\Core\Shortcode_Helpers;
use Wpo\Core\WordPress_Helpers;
use Wpo\Graph\Apps_Db;
use Wpo\Services\Log_Service;

if ( ! class_exists( '\Wpo\Graph\Power_Bi_Embed_Requests' ) ) {

	/**
	 * Builds the Power BI requests that a Power BI configuration on this website produces - a saved app or a
	 * [pintra] shortcode - so that a request that carries the website's own (app-only) Power BI token is never
	 * built from the URL and body that the browser sent.
	 *
	 * @since 46.0
	 */
	class Power_Bi_Embed_Requests {

		/**
		 * Post meta with the [pintra] Power BI configurations recorded when the post was rendered.
		 */
		const POST_META_KEY = '_wpo365_pbi_pintra';

		const MAX_RECORDED_PER_POST = 10;

		const API_BASE_URL = 'https://api.powerbi.com/v1.0/myorg';

		/**
		 * The token types for which the app owns the data, i.e. for which the website's own token is used.
		 */
		const APP_OWNS_DATA_TOKEN_TYPES = array( 'reportInGroup', 'dashboardInGroup', 'tileInGroup' );

		/**
		 * Resolves the request to send to Power BI for a request that an app sent to the proxy. Only a request
		 * that a Power BI configuration (that the user may use) produces is accepted, and only that configuration's
		 * URL and body are sent. Configurations are never merged.
		 *
		 * @param array|null $app_instance  The (saved) app instance that sent the request, if it identified itself.
		 * @param mixed      $app_id        The appId as sent by the app.
		 * @param string     $method        The HTTP method as sent by the app (upper case).
		 * @param string     $url           The URL as sent by the app.
		 * @param mixed      $data          The (decoded) body as sent by the app.
		 *
		 * @return array|\WP_Error  Array with the "url" and the "data" (an array, or an empty string for a GET
		 *                          request) to send and the "source" ("app" or "pintra") of the configuration, or a
		 *                          WP_Error that explains why the request is refused.
		 */
		public static function resolve( $app_instance, $app_id, $method, $url, $data ) {
			$configs = self::get_configs( $app_instance, $app_id );

			if ( is_wp_error( $configs ) ) {
				return $configs;
			}

			$is_multi_item = is_array( $data )
				&& ( array_key_exists( 'targetWorkspaces', $data ) || array_key_exists( 'reports', $data ) || array_key_exists( 'datasets', $data ) );
			$candidates    = array();

			foreach ( $configs as $entry ) {

				foreach ( self::get_requests( $entry['config'] ) as $candidate ) {

					if ( $candidate['method'] !== $method || ! self::urls_equal( $candidate['url'], $url ) ) {
						continue;
					}

					if ( $method === 'POST' && $candidate['multi'] !== $is_multi_item ) {
						continue;
					}

					$candidate['source'] = $entry['source'];
					$candidates[]        = $candidate;
				}
			}

			/**
			 * Configurations that send the same request with different bodies - every multi-item token request goes to
			 * the same URL - are narrowed down by what the app sent: its identities, then the reports and datasets it
			 * asks for, then its whole body. A step that would leave none is skipped: an app may build its body
			 * differently from the server (older apps did), and every candidate is a configuration the user may use.
			 */

			$criteria = array(
				function ( $value ) {
					return self::canonical_json( self::identities_of( $value ) );
				},
				function ( $value ) {
					return self::canonical_json( self::resources_of( $value ) );
				},
				function ( $value ) {
					return self::canonical_json( is_array( $value ) ? $value : null );
				},
			);

			foreach ( $criteria as $criterion ) {

				if ( count( self::unique_bodies( $candidates ) ) <= 1 ) {
					break;
				}

				$wanted   = $criterion( $data );
				$narrowed = array_values(
					array_filter(
						$candidates,
						function ( $candidate ) use ( $criterion, $wanted ) {
							return $criterion( $candidate['data'] ) === $wanted;
						}
					)
				);

				if ( ! empty( $narrowed ) ) {
					$candidates = $narrowed;
				}
			}

			if ( empty( $candidates ) ) {
				$hint = $app_instance === null && self::post_id_from_app_id( $app_id ) === 0
					? ' If the app is on a page that a page cache has served since WPO365 was updated, purging the cache may help.'
					: '';

				return new \WP_Error(
					'not_authorized',
					sprintf( 'The request "%s %s" is not one that a Power BI configuration on this website produces.%s', $method, $url, $hint )
				);
			}

			if ( count( self::unique_bodies( $candidates ) ) > 1 ) {
				return new \WP_Error(
					'not_authorized',
					sprintf( 'The request "%s %s" matches more than one Power BI configuration on this website.', $method, $url )
				);
			}

			return array(
				'url'    => $candidates[0]['url'],
				'data'   => $candidates[0]['data'],
				'source' => $candidates[0]['source'],
			);
		}

		/**
		 * Records the configuration of a [pintra] Power BI shortcode for the (published or private) post it is
		 * rendered on. A post can have several. They are kept separately, keyed by a hash of the configuration.
		 *
		 * @param \WP_Post|null $post   The post that is being rendered.
		 * @param array         $props  The shortcode's props.
		 *
		 * @return void
		 */
		public static function record( $post, $props ) {

			if ( ! ( $post instanceof \WP_Post ) || is_preview() ) {
				return;
			}

			// Never for a draft, which a contributor could otherwise use to record a forged configuration.
			$status = get_post_status( $post );

			if ( $status !== 'publish' && $status !== 'private' ) {
				return;
			}

			$config = self::config_from_props( $props );

			if ( $config === null || empty( self::get_requests( $config ) ) ) {
				return;
			}

			$hash     = self::hash( $config );
			$recorded = get_post_meta( $post->ID, self::POST_META_KEY, true );
			$recorded = is_array( $recorded ) ? $recorded : array();

			if ( array_key_exists( $hash, $recorded ) ) {
				return;
			}

			$recorded[ $hash ] = $config;

			// Keep the most recently added configurations (and their keys).
			$recorded = array_slice( $recorded, -self::MAX_RECORDED_PER_POST, null, true );

			update_post_meta( $post->ID, self::POST_META_KEY, wp_slash( $recorded ) );
		}

		/**
		 * Forgets the recorded [pintra] Power BI configurations of a post when it is saved, so that removed or changed
		 * shortcodes don't linger. They are recorded again when the post is rendered.
		 *
		 * @param int $post_id  The ID of the post that is saved.
		 *
		 * @return void
		 */
		public static function forget_recorded( $post_id ) {

			if ( metadata_exists( 'post', $post_id, self::POST_META_KEY ) ) {
				delete_post_meta( $post_id, self::POST_META_KEY );
			}
		}

		/**
		 * Returns the ID of the post a [pintra] app identified itself with (appId "post-<ID>") or 0.
		 *
		 * @param mixed $app_id  The appId as sent by the app.
		 *
		 * @return int
		 */
		public static function post_id_from_app_id( $app_id ) {

			if ( is_string( $app_id ) && preg_match( '/^post-(\d+)$/', $app_id, $matches ) ) {
				return intval( $matches[1] );
			}

			return 0;
		}

		/**
		 * Returns the configurations that a request may use, keyed by their hash, each with its source: "app" for a
		 * saved app and "pintra" for a [pintra] shortcode.
		 *
		 * @param array|null $app_instance
		 * @param mixed      $app_id
		 *
		 * @return array|\WP_Error  Array of array( 'source' => string, 'config' => array ), or a WP_Error.
		 */
		private static function get_configs( $app_instance, $app_id ) {

			// A [wpo365-app] app that identified itself.
			if ( $app_instance !== null ) {

				if ( ! isset( $app_instance['appType'] ) || $app_instance['appType'] !== 'pbi' ) {
					return new \WP_Error( 'not_authorized', sprintf( 'The app with ID %s is not a Power BI app.', is_scalar( $app_id ) ? $app_id : '' ) );
				}

				$config = self::normalize_config( isset( $app_instance['config'] ) ? $app_instance['config'] : array() );

				return self::with_source( array( self::hash( $config ) => $config ), 'app' );
			}

			$post_id = self::post_id_from_app_id( $app_id );

			// A [pintra] app that identified the post it is on.
			if ( $post_id > 0 ) {
				$post   = get_post( $post_id );
				$access = self::post_access( $post );

				if ( $access === false ) {
					return new \WP_Error( 'not_authorized', sprintf( 'The post with ID %d does not exist, or the current user may not use it.', $post_id ) );
				}

				$configs = self::configs_from_content( $post );

				if ( $access === 'published' ) {
					$configs = array_merge( $configs, self::recorded_configs( $post->ID ) );
				}

				return self::with_source( $configs, 'pintra' );
			}

			// An app that did not identify itself, e.g. one provided by a premium plugin older than 45.0.
			$pintra_configs = array();

			foreach ( self::posts_with_recorded_configs() as $post ) {

				if ( self::post_access( $post ) === 'published' ) {
					$pintra_configs = array_merge( $pintra_configs, self::recorded_configs( $post->ID ) );
				}
			}

			return array_merge(
				self::with_source( self::configs_from_saved_apps(), 'app' ),
				self::with_source( $pintra_configs, 'pintra' )
			);
		}

		/**
		 * @param array  $configs  Configurations keyed by their hash.
		 * @param string $source   "app" or "pintra".
		 *
		 * @return array
		 */
		private static function with_source( $configs, $source ) {
			$result = array();

			foreach ( $configs as $hash => $config ) {
				$result[ $hash ] = array(
					'source' => $source,
					'config' => $config,
				);
			}

			return $result;
		}

		/**
		 * Whether the current user may use the post's Power BI configurations: "published" for a public post or a
		 * private post the user may read, "preview" for an unpublished post the user may publish (its content only,
		 * since previews are never recorded) or false.
		 *
		 * @param mixed $post
		 *
		 * @return string|false
		 */
		private static function post_access( $post ) {

			if ( ! ( $post instanceof \WP_Post ) || post_password_required( $post ) ) {
				return false;
			}

			$status = get_post_status( $post );

			if ( $status === 'publish' || $status === 'private' ) {
				return self::is_public_post( $post ) || current_user_can( 'read_post', $post->ID ) ? 'published' : false;
			}

			if ( current_user_can( 'edit_post', $post->ID ) && current_user_can( 'publish_post', $post->ID ) ) {
				return 'preview';
			}

			return false;
		}

		/**
		 * @param \WP_Post $post
		 *
		 * @return bool
		 */
		private static function is_public_post( $post ) {

			if ( function_exists( 'is_post_publicly_viewable' ) ) {
				return is_post_publicly_viewable( $post );
			}

			return get_post_status( $post ) === 'publish' && is_post_type_viewable( $post->post_type );
		}

		/**
		 * The [pintra] Power BI configurations in the post's own content.
		 *
		 * @param \WP_Post $post
		 *
		 * @return array
		 */
		private static function configs_from_content( $post ) {
			$configs = array();

			if ( WordPress_Helpers::stripos( $post->post_content, '[pintra' ) === false ) {
				return $configs;
			}

			if ( ! preg_match_all( '/' . get_shortcode_regex( array( 'pintra' ) ) . '/', $post->post_content, $matches, PREG_SET_ORDER ) ) {
				return $configs;
			}

			foreach ( $matches as $match ) {

				// An escaped shortcode ([[pintra …]]) is shown as text and never rendered.
				if ( $match[1] === '[' && $match[6] === ']' ) {
					continue;
				}

				$atts = shortcode_parse_atts( $match[3] );

				if ( ! is_array( $atts ) ) {
					continue;
				}

				$atts       = array_change_key_case( $atts, CASE_LOWER );
				$script_url = isset( $atts['script_url'] ) ? html_entity_decode( $atts['script_url'] ) : '';

				if ( WordPress_Helpers::stripos( $script_url, 'pbi.js' ) === false || empty( $atts['props'] ) ) {
					continue;
				}

				$config = self::config_from_props( Shortcode_Helpers::parse_pintra_props( $atts['props'] ) );

				if ( $config !== null ) {
					$configs[ self::hash( $config ) ] = $config;
				}
			}

			return $configs;
		}

		/**
		 * The [pintra] Power BI configurations recorded when the post was rendered.
		 *
		 * @param int $post_id
		 *
		 * @return array
		 */
		private static function recorded_configs( $post_id ) {
			$configs  = array();
			$recorded = get_post_meta( $post_id, self::POST_META_KEY, true );

			if ( ! is_array( $recorded ) ) {
				return $configs;
			}

			foreach ( $recorded as $config ) {

				if ( is_array( $config ) ) {
					$config                           = self::normalize_config( $config );
					$configs[ self::hash( $config ) ] = $config;
				}
			}

			return $configs;
		}

		/**
		 * The (published and private) posts with recorded [pintra] Power BI configurations.
		 *
		 * @return array
		 */
		private static function posts_with_recorded_configs() {
			$posts = get_posts(
				array(
					'post_type'   => array_values( get_post_types( array( 'public' => true ) ) ),
					'post_status' => array( 'publish', 'private' ),
					'meta_key'    => self::POST_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed key, only posts with a recorded Power BI shortcode
					'numberposts' => 100,
				)
			);

			return is_array( $posts ) ? $posts : array();
		}

		/**
		 * The configurations of the saved Power BI apps.
		 *
		 * @return array
		 */
		private static function configs_from_saved_apps() {
			$configs       = array();
			$app_instances = Apps_Db::get_app_instances();

			if ( is_wp_error( $app_instances ) || ! is_array( $app_instances ) ) {
				return $configs;
			}

			foreach ( $app_instances as $app_instance ) {
				// Continue with an associative array to avoid tripping the WordPress sniff for camelCase members.
				$app_instance = json_decode( wp_json_encode( $app_instance ), true );

				if ( ! is_array( $app_instance ) || ! isset( $app_instance['appType'] ) || $app_instance['appType'] !== 'pbi' ) {
					continue;
				}

				$config                           = self::normalize_config( isset( $app_instance['config'] ) ? $app_instance['config'] : array() );
				$configs[ self::hash( $config ) ] = $config;
			}

			return $configs;
		}

		/**
		 * Turns the props of a [pintra] Power BI shortcode into a configuration, as the app's ConfigurationParser
		 * does. Returns null unless the app owns the data.
		 *
		 * @param mixed $props
		 *
		 * @return array|null
		 */
		private static function config_from_props( $props ) {

			if ( ! is_array( $props ) ) {
				return null;
			}

			$token_request = array();

			if ( ! empty( $props['srcGenerateToken'] ) && is_string( $props['srcGenerateToken'] ) ) {
				$decoded       = json_decode( WordPress_Helpers::base64_url_decode( $props['srcGenerateToken'] ), true );
				$token_request = is_array( $decoded ) ? $decoded : array();
			}

			$config = self::normalize_config(
				array(
					'contentType'           => isset( $props['contentType'] ) ? $props['contentType'] : '',
					'dashboardId'           => isset( $props['dashboardId'] ) ? $props['dashboardId'] : '',
					'datasetIds'            => ! empty( $props['datasetId'] ) ? array( $props['datasetId'] ) : array(),
					'datasetXmlaPermission' => ! empty( $props['datasetXmlaPermission'] ) ? $props['datasetXmlaPermission'] : 'Off',
					'groupId'               => isset( $props['groupId'] ) ? $props['groupId'] : '',
					'reportAllowEdit'       => isset( $props['reportAllowEdit'] ) ? $props['reportAllowEdit'] : false,
					'reportId'              => isset( $props['reportId'] ) ? $props['reportId'] : '',
					'tileId'                => isset( $props['tileId'] ) ? $props['tileId'] : '',
					'tokenRequest'          => $token_request,
					'tokenRequestUrl'       => ! empty( $props['tokenRequestUrl'] ) && is_string( $props['tokenRequestUrl'] ) ? rawurldecode( $props['tokenRequestUrl'] ) : '',
					'tokenType'             => isset( $props['tokenType'] ) ? $props['tokenType'] : '',
				)
			);

			return in_array( $config['tokenType'], self::APP_OWNS_DATA_TOKEN_TYPES, true ) ? $config : null;
		}

		/**
		 * Keeps only what is needed to build the requests, with consistent types, so that the same configuration
		 * always has the same hash.
		 *
		 * @param mixed $raw  A saved app's config, or a configuration built from a [pintra] shortcode's props.
		 *
		 * @return array
		 */
		private static function normalize_config( $raw ) {
			$raw           = is_array( $raw ) ? $raw : array();
			$token_request = isset( $raw['tokenRequest'] ) ? $raw['tokenRequest'] : array();

			if ( is_string( $token_request ) ) {
				$token_request = json_decode( $token_request, true );
			}

			$dataset_ids = array();

			if ( isset( $raw['datasetIds'] ) && is_array( $raw['datasetIds'] ) ) {

				foreach ( $raw['datasetIds'] as $dataset_id ) {

					if ( self::is_guid( $dataset_id ) ) {
						$dataset_ids[] = WordPress_Helpers::trim( strval( $dataset_id ) );
					}
				}
			}

			return array(
				'contentType'           => self::string_value( $raw, 'contentType' ),
				'dashboardId'           => self::string_value( $raw, 'dashboardId' ),
				'datasetIds'            => $dataset_ids,
				'datasetXmlaPermission' => self::string_value( $raw, 'datasetXmlaPermission' ),
				'groupId'               => self::string_value( $raw, 'groupId' ),
				'reportAllowEdit'       => isset( $raw['reportAllowEdit'] ) && self::as_bool( $raw['reportAllowEdit'] ),
				'reportId'              => self::string_value( $raw, 'reportId' ),
				'tileId'                => self::string_value( $raw, 'tileId' ),
				'tokenRequest'          => is_array( $token_request ) ? $token_request : array(),
				'tokenRequestUrl'       => self::string_value( $raw, 'tokenRequestUrl' ),
				'tokenType'             => self::string_value( $raw, 'tokenType' ),
			);
		}

		/**
		 * The requests a configuration produces, as the app's TokenServiceV2.getEmbedToken() and
		 * EmbedV2.getEmbedUrl() build them. Both token requests for a report are kept: older apps use the
		 * single-item URL, newer ones choose by datasetXmlaPermission.
		 *
		 * @param array $config  A normalized configuration.
		 *
		 * @return array
		 */
		private static function get_requests( $config ) {
			$token_type = $config['tokenType'];

			if ( ! in_array( $token_type, self::APP_OWNS_DATA_TOKEN_TYPES, true ) || ! self::is_guid( $config['groupId'] ) ) {
				return array();
			}

			$custom_url = $config['tokenRequestUrl'];

			if ( ! empty( $custom_url ) && ! self::is_generate_token_url( $custom_url ) ) {
				Log_Service::write_log( 'WARN', sprintf( '%s -> Ignored a Power BI configuration with the unsupported token request URL %s. It must be an https URL that ends with /GenerateToken.', __METHOD__, $custom_url ) );
				return array();
			}

			$group_url = sprintf( '%s/groups/%s', self::API_BASE_URL, $config['groupId'] );
			$requests  = array();

			if ( $token_type === 'reportInGroup' && self::is_guid( $config['reportId'] ) ) {
				$report_url = sprintf( '%s/reports/%s', $group_url, $config['reportId'] );
				$requests[] = self::request( 'GET', $report_url, false, '' );
				$requests[] = self::request( 'POST', ! empty( $custom_url ) ? $custom_url : $report_url . '/GenerateToken', false, self::single_item_body( $config ) );
				$requests[] = self::request( 'POST', ! empty( $custom_url ) ? $custom_url : self::API_BASE_URL . '/GenerateToken', true, self::multi_item_body( $config ) );
			} elseif ( $token_type === 'dashboardInGroup' && self::is_guid( $config['dashboardId'] ) ) {
				$dashboard_url = sprintf( '%s/dashboards/%s', $group_url, $config['dashboardId'] );
				$requests[]    = self::request( 'POST', ! empty( $custom_url ) ? $custom_url : $dashboard_url . '/GenerateToken', false, self::single_item_body( $config ) );
			} elseif ( $token_type === 'tileInGroup' && self::is_guid( $config['dashboardId'] ) && self::is_guid( $config['tileId'] ) ) {
				$tile_url   = sprintf( '%s/dashboards/%s/tiles/%s', $group_url, $config['dashboardId'], $config['tileId'] );
				$requests[] = self::request( 'POST', ! empty( $custom_url ) ? $custom_url : $tile_url . '/GenerateToken', false, self::single_item_body( $config ) );
			}

			return $requests;
		}

		/**
		 * @param string       $method
		 * @param string       $url
		 * @param bool         $multi  Whether the body is a multi-item (V2) GenerateToken body.
		 * @param array|string $data
		 *
		 * @return array
		 */
		private static function request( $method, $url, $multi, $data ) {
			return array(
				'method' => $method,
				'url'    => $url,
				'multi'  => $multi,
				'data'   => $data,
			);
		}

		/**
		 * The body of a GenerateToken request for a single item in a workspace.
		 *
		 * @param array $config
		 *
		 * @return array
		 */
		private static function single_item_body( $config ) {
			return ! empty( $config['tokenRequest'] ) ? $config['tokenRequest'] : array( 'accessLevel' => 'View' );
		}

		/**
		 * The body of a multi-item (V2) GenerateToken request. A custom token request is used as is, but reports and
		 * datasets it lacks are added from the configuration, as older versions of the app did.
		 *
		 * @param array $config
		 *
		 * @return array
		 */
		private static function multi_item_body( $config ) {
			$body = ! empty( $config['tokenRequest'] ) ? $config['tokenRequest'] : array();

			if ( empty( $config['tokenRequest'] ) ) {
				$body['targetWorkspaces'] = array( array( 'id' => $config['groupId'] ) );
			}

			if ( ! array_key_exists( 'reports', $body ) && ! empty( $config['reportId'] ) ) {
				$report = array( 'id' => $config['reportId'] );

				// Otherwise requires Report.ReadWrite.All, and a paginated report cannot be edited.
				if ( $config['reportAllowEdit'] && $config['contentType'] !== 'paginatedReport' ) {
					$report['allowEdit'] = true;
				}

				$body['reports'] = array( $report );
			}

			if ( ! array_key_exists( 'datasets', $body ) && ! empty( $config['datasetIds'] ) ) {
				$body['datasets'] = array();

				foreach ( $config['datasetIds'] as $dataset_id ) {
					$dataset = array( 'id' => $dataset_id );

					if ( ! empty( $config['datasetXmlaPermission'] ) ) {
						$dataset['xmlaPermissions'] = $config['datasetXmlaPermission'];
					}

					$body['datasets'][] = $dataset;
				}
			}

			return $body;
		}

		/**
		 * @param mixed $data
		 *
		 * @return mixed  The identities of a GenerateToken body or null.
		 */
		private static function identities_of( $data ) {
			return is_array( $data ) && array_key_exists( 'identities', $data ) ? $data['identities'] : null;
		}

		/**
		 * The reports and datasets a multi-item GenerateToken body asks for, sorted, or null.
		 *
		 * @param mixed $data
		 *
		 * @return array|null
		 */
		private static function resources_of( $data ) {

			if ( ! is_array( $data ) ) {
				return null;
			}

			$resources = array();

			foreach ( array( 'reports', 'datasets' ) as $member ) {

				if ( empty( $data[ $member ] ) || ! is_array( $data[ $member ] ) ) {
					continue;
				}

				foreach ( $data[ $member ] as $item ) {

					if ( is_array( $item ) && isset( $item['id'] ) && is_scalar( $item['id'] ) ) {
						$resources[] = $member . ':' . strtolower( WordPress_Helpers::trim( strval( $item['id'] ) ) );
					}
				}
			}

			sort( $resources );

			return empty( $resources ) ? null : $resources;
		}

		/**
		 * @param array $candidates
		 *
		 * @return array  The distinct bodies of the candidates (as canonical JSON).
		 */
		private static function unique_bodies( $candidates ) {
			$bodies = array();

			foreach ( $candidates as $candidate ) {
				$bodies[ self::canonical_json( is_array( $candidate['data'] ) ? $candidate['data'] : null ) ] = true;
			}

			return array_keys( $bodies );
		}

		/**
		 * @param array $config
		 *
		 * @return string
		 */
		private static function hash( $config ) {
			return md5( self::canonical_json( $config ) );
		}

		/**
		 * JSON in which the members of every object are sorted, so that equal values always compare equal.
		 *
		 * @param mixed $value
		 *
		 * @return string
		 */
		private static function canonical_json( $value ) {
			return strval( wp_json_encode( self::canonical( $value ) ) );
		}

		/**
		 * @param mixed $value
		 *
		 * @return mixed
		 */
		private static function canonical( $value ) {

			if ( ! is_array( $value ) ) {
				return $value;
			}

			if ( ! empty( $value ) && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
				ksort( $value );
			}

			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::canonical( $item );
			}

			return $value;
		}

		/**
		 * @param string $a
		 * @param string $b
		 *
		 * @return bool
		 */
		private static function urls_equal( $a, $b ) {
			return strcasecmp(
				untrailingslashit( WordPress_Helpers::trim( strval( $a ) ) ),
				untrailingslashit( WordPress_Helpers::trim( strval( $b ) ) )
			) === 0;
		}

		/**
		 * Whether a custom token request URL is an https URL whose path ends with /GenerateToken.
		 *
		 * @param string $url
		 *
		 * @return bool
		 */
		private static function is_generate_token_url( $url ) {
			$parts = wp_parse_url( $url );

			if (
				! is_array( $parts )
				|| empty( $parts['scheme'] )
				|| strtolower( $parts['scheme'] ) !== 'https'
				|| empty( $parts['host'] )
				|| empty( $parts['path'] )
				|| ! empty( $parts['query'] )
				|| ! empty( $parts['fragment'] )
				|| strpos( $parts['path'], '/..' ) !== false
			) {
				return false;
			}

			$path   = untrailingslashit( $parts['path'] );
			$suffix = '/GenerateToken';

			return strlen( $path ) > strlen( $suffix ) && strcasecmp( substr( $path, -strlen( $suffix ) ), $suffix ) === 0;
		}

		/**
		 * @param mixed $value
		 *
		 * @return bool
		 */
		private static function is_guid( $value ) {
			return is_scalar( $value )
				&& preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', WordPress_Helpers::trim( strval( $value ) ) ) === 1;
		}

		/**
		 * As the app's asBool(): true for true, "1", "true" and "yes".
		 *
		 * @param mixed $value
		 *
		 * @return bool
		 */
		private static function as_bool( $value ) {

			if ( is_bool( $value ) ) {
				return $value;
			}

			return is_scalar( $value ) && in_array( strtolower( WordPress_Helpers::trim( strval( $value ) ) ), array( '1', 'true', 'yes' ), true );
		}

		/**
		 * @param array  $raw
		 * @param string $key
		 *
		 * @return string
		 */
		private static function string_value( $raw, $key ) {
			return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? WordPress_Helpers::trim( strval( $raw[ $key ] ) ) : '';
		}
	}
}
