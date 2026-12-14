<?php

namespace Wpo\Services;

use Wpo\Core\Permissions_Helpers;
use Wpo\Core\WordPress_Helpers;

use Wpo\Services\Log_Service;
use Wpo\Services\Options_Service;
use Wpo\Services\Request_Service;


// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( '\Wpo\Services\Access_Token_Service' ) ) {

	class Access_Token_Service {

		const SITE_META_ACCESS_TOKEN    = 'wpo_app_only_access_tokens';
		const USR_META_REFRESH_TOKEN    = 'wpo_refresh_token';
		const USR_META_ACCESS_TOKEN     = 'wpo_access_tokens';
		const USR_META_WPO365_AUTH_CODE = 'WPO365_AUTH_CODE';

		/**
		 * Written by older versions only (see Pkce_Service::save_personal_pkce_code_verifier()). Removed at sign-out.
		 */
		const USR_META_PKCE_CODE_VERIFIER = 'wpo365_pkce_code_verifier';

		/**
		 * AADSTS codes for a refresh token that can no longer be used: revoked (e.g. password changed or reset), expired
		 * due to inactivity (700082, and 70008 "authorization code or refresh token has expired"), or the session is
		 * invalid due to expiration or a recent password change.
		 */
		const REVOKED_GRANT_ERROR_CODES = array( 50173, 700082, 70008, 50133 );

		/**
		 * AADSTS codes for a problem with the requested scope or resource, not with the refresh token: no consent,
		 * consent declined, invalid scope, resource not found in the tenant.
		 */
		const SCOPE_ERROR_CODES = array( 65001, 65004, 70011, 500011 );

		/**
		 * Gets an access token in exchange for an authorization token that was received prior when getting
		 * an OpenId Connect token or for a fresh code in case available. This method is only compatible with
		 * AAD v2.0
		 *
		 * @since   5.2
		 * @since   46.0    Only ever returns a delegated token. A Power BI token with the website's own credentials
		 *                  is requested by get_power_bi_app_only_access_token() instead.
		 * @since   46.0    A refresh token Microsoft rejects is removed when it can no longer be used (see
		 *                  handle_rejected_refresh_token()), and an authorization code is only redeemed once, in the
		 *                  request it was received in. A PKCE code verifier is only sent when redeeming a code.
		 *
		 * @param string $scope Scope for AAD v2.0 e.g. https://graph.microsoft.com/user.read.
		 *
		 * @return mixed(stdClass|WP_Error) access token as object or WP_Error
		 */
		public static function get_access_token( $scope ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$request_service    = Request_Service::get_instance();
			$request            = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$current_user_id    = \get_current_user_id();
			$user_is_logging_in = ! empty( $request->get_item( 'id_token' ) ) || ! empty( $request->get_item( 'encoded_id_token' ) );

			/**
			 * @since 46.0  While a sign-in is being processed, only the tokens of that sign-in count: the current user, if
			 *              any, may be someone else who is still signed in to WordPress in the same browser (WordPress sets
			 *              no SameSite attribute, so their cookie is sent with Microsoft's cross-site POST). Their cached
			 *              tokens, refresh token and IdP entry must not be used, nor end up as the new user's.
			 */
			$token_user_id = $user_is_logging_in ? 0 : $current_user_id;

			// Non-null only when the signed-in user's own WPO_IDPS_<blog_id> entry (via their
			// wpo365_idp_id) differs from whatever ensure_aad_options() resolved for this
			// request - keeps a delegated/refresh token request on the same Entra ID app its
			// refresh token was actually issued by. See resolve_users_own_idp() for details.
			$idp_override = self::resolve_users_own_idp( $token_user_id );

			$tld                 = $idp_override !== null ? $idp_override['tld'] : Options_Service::get_aad_option( 'tld' );
			$tld                 = empty( $tld ) ? '.com' : $tld;
			$scope               = urldecode( $scope );
			$scope               = str_replace( '.com', $tld, $scope );
			$client_secret       = $idp_override !== null ? $idp_override['application_secret'] : Options_Service::get_aad_option( 'application_secret' );
			$application_id      = $idp_override !== null ? $idp_override['application_id'] : Options_Service::get_aad_option( 'application_id' );
			$access_token_errors = $request->get_item( 'access_token_errors' );
			$access_token_errors = empty( $access_token_errors ) ? array() : $access_token_errors;

			if ( ! empty( $access_token_errors ) ) {
				$scope_role = str_replace( "https://graph.microsoft$tld/", '', $scope );

				foreach ( $access_token_errors as $key => $access_token_error ) {

					if ( WordPress_Helpers::stripos( $access_token_error, $scope_role ) !== false ) {
						$warning = 'Cannot retrieve an access token for scope ' . $scope . ' [' . $access_token_error . ']';
						Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );
						return new \WP_Error( '1025', $warning );
					}
				}
			}

			if ( empty( $current_user_id ) && ! $user_is_logging_in ) {
				$warning = 'Cannot retrieve an access token for scope ' . $scope . ' when no logged-on user is detected and the use of an app-only access token has not been configured. See <a href="https://tutorials.wpo365.com/courses/integration-application-permissions/" target="_blank">https://tutorials.wpo365.com/courses/integration-application-permissions/</a> for more information.';
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );

				$access_token_errors   = $request->get_item( 'access_token_errors' );
				$access_token_errors   = empty( $access_token_errors ) ? array() : $access_token_errors;
				$access_token_errors[] = $warning;
				$request->set_item( 'access_token_errors', $access_token_errors );

				return new \WP_Error( '1020', $warning );
			}

			$cached_access_token = self::get_cached_access_token( $scope, $token_user_id );

			if ( ! empty( $cached_access_token ) ) {
				return $cached_access_token;
			}

			if ( empty( $client_secret ) ) {
				$warning = 'Cannot retrieve an access token for scope ' . $scope . ' because the Administrator 
                    has not configured a client secret. Please check the 
                    <a href="https://tutorials.wpo365.com/courses/integration-application-permissions/" target="_blank">documentation</a> 
                    for detailed step-by-step instructions on how to configure integration with Microsoft Graph and
                    other 365 services';
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );

				$access_token_errors   = $request->get_item( 'access_token_errors' );
				$access_token_errors   = empty( $access_token_errors ) ? array() : $access_token_errors;
				$access_token_errors[] = $warning;
				$request->set_item( 'access_token_errors', $access_token_errors );

				return new \WP_Error( '1025', $warning );
			}

			/**
			 * @since 24.0 Filters the AAD Redirect URI e.g. to set it dynamically to the current host.
			 */

			$redirect_uri = $idp_override !== null ? $idp_override['redirect_url'] : Options_Service::get_aad_option( 'redirect_url' );
			$redirect_uri = apply_filters( 'wpo365/aad/redirect_uri', $redirect_uri );

			$params = array(
				'client_id'     => $application_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => $redirect_uri,
				'scope'         => 'offline_access ' . $scope,
			);

			$directory_id   = $idp_override !== null ? $idp_override['tenant_id'] : Options_Service::get_aad_option( 'tenant_id' );
			$use_b2c        = $idp_override !== null ? $idp_override['use_b2c'] : Options_Service::get_global_boolean_var( 'use_b2c' );
			$use_ciam       = $idp_override !== null ? $idp_override['use_ciam'] : Options_Service::get_global_boolean_var( 'use_ciam' );
			$multi_tenanted = ( $idp_override !== null ? $idp_override['multi_tenanted'] : Options_Service::get_global_boolean_var( 'multi_tenanted' ) ) && ! $use_b2c;

			if ( $multi_tenanted === true ) {
				$directory_id = 'common';
			}

			if ( $use_ciam ) {
				$domain_name       = $idp_override !== null ? $idp_override['b2c_domain_name'] : Options_Service::get_aad_option( 'b2c_domain_name' );
				$host_name_portion = sprintf( '%s.ciamlogin', $domain_name );
			} else {
				$host_name_portion = 'login.microsoftonline';
			}

			$authorize_url = sprintf(
				'https://%s%s/%s/oauth2/v2.0/token',
				$host_name_portion,
				$tld,
				$directory_id
			);

			/**
			 * @since 46.0  A refresh token is used first. When Microsoft rejects it and it can no longer be used, it's
			 *              removed, and an authorization code received in this request is used instead, if any.
			 *              Microsoft's codes expire after about a minute, so a code is never stored for later.
			 */

			$refresh_token       = self::get_refresh_token( $token_user_id );
			$refresh_token_error = null;

			if ( ! empty( $refresh_token ) ) {
				$params['grant_type']    = 'refresh_token';
				$params['refresh_token'] = $refresh_token['token']->refresh_token;

				Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Requesting access token for ' . $scope . ' with a refresh token' );

				$access_token = self::request_access_token( $params, $application_id, $authorize_url );

				if ( ! is_wp_error( $access_token ) ) {
					return self::process_access_token( $access_token, $token_user_id, $scope );
				}

				if ( ! self::handle_rejected_refresh_token( $access_token, $refresh_token, $params, $application_id, $authorize_url, $scope, $tld, $token_user_id ) ) {
					return self::access_token_error( $access_token, $scope );
				}

				// Lets a caller tell the user to sign in again (see Graph\Request::delegated_fix_hint()).
				$error_data                          = $access_token->get_error_data();
				$error_data                          = is_array( $error_data ) ? $error_data : array();
				$error_data['refresh_token_removed'] = true;
				$access_token->add_data( $error_data );

				$refresh_token_error = $access_token;
				unset( $params['refresh_token'] );
			}

			$authorization_code = self::take_authorization_code();
			$pkce_code_verifier = $request->get_item( 'pkce_code_verifier' );

			if ( empty( $authorization_code ) ) {

				if ( $refresh_token_error !== null ) {
					return self::access_token_error( $refresh_token_error, $scope );
				}

				$warning = sprintf(
					'No authorization code and refresh token found when trying to get an access token for %s. The current user must sign out of the WordPress website and sign in with Microsoft again to retrieve a fresh authorization code that can be used in exchange for access tokens. If this error occurs regularly, then please check the <a href="https://tutorials.wpo365.com/courses/single-sign-on-openid-connect/" target="_blank">documentation</a> for detailed step-by-step instructions on how to configure OpenID Connect based SSO so that WPO365 can retrieve an access token on behalf of the signed-in user.',
					$scope
				);

				return self::access_token_error( new \WP_Error( '1030', $warning ) );
			}

			$params['grant_type'] = 'authorization_code';
			$params['code']       = $authorization_code;

			// @since 46.0 A PKCE code verifier belongs to redeeming the code it was created for, never to a refresh.
			if ( Options_Service::get_global_boolean_var( 'use_pkce' ) && class_exists( '\Wpo\Services\Pkce_Service' ) ) {

				if ( empty( $pkce_code_verifier ) ) {
					$warning = sprintf(
						'Cannot retrieve an access token for scope %s because the Administrator has configured the use of a Proof Key for Code Exchange but a code verifier for the current user cannot be found. See the <a href="https://docs.wpo365.com/article/149-require-proof-key-for-code-exchange-pkce" target="_blank">online documentation</a> for detailed step-by-step instructions on how to configure the WPO365 | LOGIN plugin to use a Proof Key for Code Exchange.',
						$scope
					);

					return self::access_token_error( new \WP_Error( '1026', $warning ) );
				}

				$params['code_verifier'] = $pkce_code_verifier;
			}

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Requesting access token for ' . $scope . ' with an authorization code' );

			$access_token = self::request_access_token( $params, $application_id, $authorize_url );

			if ( is_wp_error( $access_token ) ) {
				return self::access_token_error( $access_token, $scope );
			}

			return self::process_access_token( $access_token, $token_user_id, $scope );
		}

		/**
		 * Gets a Power BI access token with the website's own credentials (client credentials grant) of the app
		 * registration used for sign-in, or of the signed-in user's own entry in WPO_IDPS_<blog id>. Used by the
		 * Microsoft Graph proxy to embed Power BI content where the app owns the data on a website that was not
		 * configured for application-level access. For server-side use only: the token must never reach the browser.
		 *
		 * @since   46.0    Moved out of get_access_token(), with the same credentials. Unlike before, it doesn't require
		 *                  a signed-in user (like get_app_only_access_token(); the proxy only sends requests a Power BI
		 *                  configuration the user may use produces), it refuses an Azure AD B2C or Entra External ID app
		 *                  registration (neither can access Power BI), it always asks the configured tenant (also on a
		 *                  multi-tenant website; the client credentials grant doesn't support "common"), no PKCE code
		 *                  verifier is sent (it belongs to the authorization code flow), the token is not cached as one of
		 *                  the user's tokens, and wpo365_access_token_processed does not fire (it signals a token the user
		 *                  received).
		 *
		 * @param   string $scope  The Power BI scope, see is_power_bi_app_only_scope().
		 *
		 * @return  \stdClass|\WP_Error  The access token or a WP_Error.
		 */
		public static function get_power_bi_app_only_access_token( $scope ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			if ( ! self::is_power_bi_app_only_scope( $scope ) ) {
				$warning = sprintf( 'Cannot retrieve an access token with application-level permissions for scope %s, which is not a Power BI scope.', $scope );
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );
				return new \WP_Error( '1025', $warning );
			}

			// A signed-in user's own WPO_IDPS_<blog id> entry, if any; otherwise (also without a user) the default.
			$idp_override = self::resolve_users_own_idp( \get_current_user_id() );

			$tld            = $idp_override !== null ? $idp_override['tld'] : Options_Service::get_aad_option( 'tld' );
			$tld            = empty( $tld ) ? '.com' : $tld;
			$scope          = str_replace( '.com', $tld, urldecode( $scope ) );
			$client_secret  = $idp_override !== null ? $idp_override['application_secret'] : Options_Service::get_aad_option( 'application_secret' );
			$application_id = $idp_override !== null ? $idp_override['application_id'] : Options_Service::get_aad_option( 'application_id' );
			$directory_id   = $idp_override !== null ? $idp_override['tenant_id'] : Options_Service::get_aad_option( 'tenant_id' );
			$use_b2c        = $idp_override !== null ? $idp_override['use_b2c'] : Options_Service::get_global_boolean_var( 'use_b2c' );
			$use_ciam       = $idp_override !== null ? $idp_override['use_ciam'] : Options_Service::get_global_boolean_var( 'use_ciam' );

			// Power BI is not available in an Azure AD B2C or Entra External ID tenant, so no app registration there can embed it.
			if ( $use_b2c || $use_ciam ) {
				$warning = sprintf( 'Cannot retrieve an access token for scope %s because the app registration used for sign-in belongs to an Azure AD B2C or Entra External ID tenant, which cannot access Power BI. Configure application-level access with an app registration in your organization\'s tenant instead: go to WP Admin > WPO365 > Integration and review the settings in the section \'Application Access\'.', $scope );
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );
				return new \WP_Error( '1025', $warning );
			}

			// The client credentials grant requires the tenant itself; a multi-tenant endpoint such as "common" is not supported.
			if ( empty( $directory_id ) || in_array( strtolower( $directory_id ), array( 'common', 'organizations', 'consumers' ), true ) ) {
				$warning = sprintf( 'Cannot retrieve an access token for scope %s because no (tenant-specific) Directory ID has been configured.', $scope );
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );
				return new \WP_Error( '1025', $warning );
			}

			if ( empty( $client_secret ) ) {
				$warning = sprintf( 'Cannot retrieve an access token for scope %s because the Administrator has not configured a client secret.', $scope );
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );
				return new \WP_Error( '1025', $warning );
			}

			$params = array(
				'client_id'     => $application_id,
				'client_secret' => $client_secret,
				'client_info'   => 1,
				'scope'         => $scope,
				'grant_type'    => 'client_credentials',
			);

			// Like get_app_only_access_token(): the organization's own tenant, also on a multi-tenant website.
			$authorize_url = sprintf(
				'https://login.microsoftonline%s/%s/oauth2/v2.0/token',
				$tld,
				$directory_id
			);

			/**
			 * @since 33.x  Filters the params e.g. to support SNI based authentication.
			 */
			$params = apply_filters( 'wpo365/aad/params', $params, $application_id, $authorize_url );

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Requesting an access token with application-level permissions for ' . $scope );

			$response = wp_remote_post(
				$authorize_url,
				array(
					'body'      => $params,
					'sslverify' => ! Options_Service::get_global_boolean_var( 'skip_host_verification' ),
					'headers'   => array( 'Expect' => '' ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$warning = 'Error occured whilst getting an access token: ' . $response->get_error_message();
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );
				return new \WP_Error( '1040', $warning );
			}

			$access_token = self::validate_access_token( json_decode( wp_remote_retrieve_body( $response ) ) );

			if ( is_wp_error( $access_token ) ) {
				$warning = 'Access token for ' . $scope . ' (application-level) is not valid: ' . $access_token->get_error_message();
				Log_Service::write_log( 'WARN', __METHOD__ . " -> $warning" );
				return new \WP_Error( $access_token->get_error_code(), $warning );
			}

			$access_token->expiry = time() + intval( $access_token->expires_in );

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Successfully obtained a valid access token with application-level permissions for ' . $scope );

			return $access_token;
		}

		/**
		 * Returns $current_user_id's own WPO_IDPS_<blog id> entry (via their wpo365_idp_id
		 * user meta) when it differs from the default, so a delegated token always targets
		 * the Entra ID app the user's cached refresh token was issued by. Kept local here
		 * rather than in Wp_Config_Service::ensure_aad_options(), which is also used for
		 * app-only/no-user contexts where overriding by the current WP user would be wrong.
		 *
		 * Returns null (use the existing resolution as-is) when there's no logged-in user,
		 * no multi-IdP wp-config, no saved wpo365_idp_id, or no unambiguous match. A field
		 * missing on the matched entry falls back to the corresponding global option.
		 *
		 * @since 43.x
		 *
		 * @param int $current_user_id
		 * @return array|null
		 */
		private static function resolve_users_own_idp( $current_user_id ) {
			if ( empty( $current_user_id ) ) {
				return null;
			}

			$wpo_idps = Wp_Config_Service::get_multiple_idps();

			if ( empty( $wpo_idps ) ) {
				return null;
			}

			$idp_id = get_user_meta( $current_user_id, 'wpo365_idp_id', true );

			if ( empty( $idp_id ) ) {
				return null;
			}

			$filtered_idps = array_values(
				array_filter(
					$wpo_idps,
					function ( $idp ) use ( $idp_id ) {
						return ! empty( $idp['id'] ) && strcasecmp( $idp['id'], $idp_id ) === 0;
					}
				)
			);

			if ( count( $filtered_idps ) !== 1 ) {
				return null;
			}

			$idp = $filtered_idps[0];

			return array(
				'application_id'     => isset( $idp['application_id'] ) ? $idp['application_id'] : Options_Service::get_global_string_var( 'application_id' ),
				'application_secret' => isset( $idp['application_secret'] ) ? $idp['application_secret'] : Options_Service::get_global_string_var( 'application_secret' ),
				'redirect_url'       => isset( $idp['redirect_url'] ) ? $idp['redirect_url'] : Options_Service::get_global_string_var( 'redirect_url' ),
				'tenant_id'          => isset( $idp['tenant_id'] ) ? $idp['tenant_id'] : Options_Service::get_global_string_var( 'tenant_id' ),
				'tld'                => ! empty( $idp['tld'] ) ? $idp['tld'] : Options_Service::get_global_string_var( 'tld' ),
				'b2c_domain_name'    => isset( $idp['b2c_domain_name'] ) ? $idp['b2c_domain_name'] : Options_Service::get_global_string_var( 'b2c_domain_name' ),
				'use_b2c'            => isset( $idp['tenant_type'] ) ? ( $idp['tenant_type'] === 'b2c' ) : Options_Service::get_global_boolean_var( 'use_b2c' ),
				'use_ciam'           => isset( $idp['tenant_type'] ) ? ( $idp['tenant_type'] === 'ciam' ) : Options_Service::get_global_boolean_var( 'use_ciam' ),
				'multi_tenanted'     => isset( $idp['multi_tenanted'] ) ? (bool) $idp['multi_tenanted'] : Options_Service::get_global_boolean_var( 'multi_tenanted' ),
			);
		}

		/**
		 * @since 11.0
		 * @since 46.0  Reads the stored tokens of the user passed in (0 while a sign-in is being processed, see get_access_token()).
		 *
		 * @param string $scope
		 * @param int    $wp_usr_id ID of the user whose stored tokens may be used, or 0 for the tokens in the request only.
		 */
		private static function get_cached_access_token( $scope, $wp_usr_id ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$request_service = Request_Service::get_instance();
			$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$access_tokens   = $request->get_item( 'access_tokens' );

			if ( empty( $access_tokens ) ) {
				$access_tokens = array();
			}

			// Tokens are stored by default as user metadata
			$cached_access_tokens_json = get_user_meta(
				$wp_usr_id,
				self::USR_META_ACCESS_TOKEN,
				true
			);

			if ( ! empty( $cached_access_tokens_json ) ) {
				$cached_access_tokens = json_decode( $cached_access_tokens_json );

				// json_decode returns null or it isn't an array if an "old" token is found
				if ( empty( $cached_access_tokens ) || ! is_array( $cached_access_tokens ) ) {
					delete_user_meta( $wp_usr_id, self::USR_META_ACCESS_TOKEN );
					Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an access token that is no longer supported.' );
					Log_Service::write_log( 'DEBUG', $cached_access_tokens );
					$cached_access_tokens = array();
				}

				foreach ( $cached_access_tokens as $key => $cached_access_token ) {

					if ( isset( $cached_access_token->expiry ) && intval( $cached_access_token->expiry ) < time() ) {
						unset( $cached_access_tokens[ $key ] );
						update_user_meta(
							$wp_usr_id,
							self::USR_META_ACCESS_TOKEN,
							wp_json_encode( $cached_access_tokens )
						);
						Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an expired access token.' );
					}
				}

				$access_tokens = array_merge( $access_tokens, $cached_access_tokens );
			}

			foreach ( $access_tokens as $key => $access_token ) {

				if ( ! isset( $access_token->scope ) || empty( $scope ) ) {
					continue;
				}

				if ( WordPress_Helpers::stripos( $access_token->scope, $scope ) !== false ) {
					Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Found a previously saved access token for ( ' . $scope . ' ) ' . $access_token->scope . ' that is still valid' );
					return $access_token;
				}
			}

			return null;
		}

		/**
		 * @since 11.0
		 *
		 * @param array $access_tokens
		 */
		public static function save_access_tokens( $access_tokens ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$wp_usr_id = get_current_user_id();

			if ( empty( $wp_usr_id ) ) {
				Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Cannot save access tokens for user that is not logged in.' );
				return;
			}

			// Tokens are stored by default as user metadata
			$cached_access_tokens_json = get_user_meta(
				$wp_usr_id,
				self::USR_META_ACCESS_TOKEN,
				true
			);

			$cached_access_tokens = array();

			if ( ! empty( $cached_access_tokens_json ) ) {
				$cached_access_tokens = json_decode( $cached_access_tokens_json );

				// json_decode returns null or it isn't an array if an "old" token is found
				if ( empty( $cached_access_tokens ) || ! is_array( $cached_access_tokens ) ) {
					delete_user_meta( $wp_usr_id, self::USR_META_ACCESS_TOKEN );
					Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an access token that is no longer supported.' );
					$cached_access_tokens = array();
				}

				foreach ( $cached_access_tokens as $key => $cached_access_token ) {

					if ( isset( $cached_access_token->expiry ) && intval( $cached_access_token->expiry ) < time() ) {
						unset( $cached_access_tokens[ $key ] );
						update_user_meta(
							$wp_usr_id,
							self::USR_META_ACCESS_TOKEN,
							wp_json_encode( $cached_access_tokens )
						);
						Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an expired access token.' );
					}
				}
			}

			$cached_access_tokens = array_merge( $cached_access_tokens, $access_tokens );
			$unique_access_tokens = array();

			// From the newest to the oldest
			for ( $i = count( $cached_access_tokens ) - 1; $i >= 0; $i-- ) {
				$scope = isset( $cached_access_tokens[ $i ]->scope ) ? $cached_access_tokens[ $i ]->scope : '';

				if ( empty( $scope ) ) {
					continue;
				}

				$is_unique = true;

				foreach ( $unique_access_tokens as $key => $unique_access_token ) {

					if ( strlen( $unique_access_token->scope ) === strlen( $scope ) ) {
						$is_unique = false;
						break;
					}
				}

				if ( $is_unique ) {
					array_unshift( $unique_access_tokens, $cached_access_tokens[ $i ] );
				}
			}

			update_user_meta(
				$wp_usr_id,
				self::USR_META_ACCESS_TOKEN,
				wp_json_encode( $unique_access_tokens )
			);

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Successfully saved access tokens' );
		}

		/**
		 * Gets an app only access token. This method is only compatible with AAD v2.0
		 *
		 * @since   10.0
		 *
		 * @param   string $scope  Scope e.g. https://graph.microsoft.com/.default.
		 * @param   string $role   Role e.g. Mail.Send (or as scope e.g. https://graph.microsoft.com/Mail.Send).
		 *
		 * @return mixed(stdClass|WP_Error) access token as object or WP_Error
		 */
		public static function get_app_only_access_token( $scope = 'https://graph.microsoft.com/.default', $role = null, $use_mail_config = false, $level = 'WARN' ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$tld   = $use_mail_config ? Options_Service::get_mail_option( 'mail_tld' ) : Options_Service::get_aad_option( 'tld' );
			$tld   = empty( $tld ) ? '.com' : $tld;
			$scope = str_replace( '.com', $tld, $scope );

			// Avoids "possibly undefined" below; always assigned first when actually used.
			$mail_directory_id       = null;
			$mail_application_id     = null;
			$mail_application_secret = null;

			// Mail credentials only when explicitly requested, never inferred from a caller-supplied role.
			if ( $use_mail_config ) {
				$mail_directory_id       = Options_Service::get_mail_option( 'mail_tenant_id' );
				$mail_application_id     = Options_Service::get_mail_option( 'mail_application_id' );
				$mail_application_secret = Options_Service::get_mail_option( 'mail_application_secret' );

				if ( ! empty( $mail_directory_id ) && ! empty( $mail_application_id ) && ! empty( $mail_application_secret ) ) {
					$use_mail_config = true;
				}
			}

			$directory_id       = $use_mail_config ? $mail_directory_id : Options_Service::get_aad_option( 'tenant_id' );
			$application_id     = $use_mail_config ? $mail_application_id : Options_Service::get_aad_option( 'app_only_application_id' );
			$application_secret = $use_mail_config ? $mail_application_secret : Options_Service::get_aad_option( 'app_only_application_secret' );

			// Tokens are stored by default as user metadata
			$cached_access_tokens_json = get_option( self::SITE_META_ACCESS_TOKEN );

			// Valid access token was saved previously
			if ( ! empty( $cached_access_tokens_json ) ) {
				$cached_access_tokens = json_decode( $cached_access_tokens_json );

				// json_decode returns NULL or it isn't an array if an "old" token is found
				if ( empty( $cached_access_tokens ) || ! is_array( $cached_access_tokens ) ) {
					delete_option( self::SITE_META_ACCESS_TOKEN );
					Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an invalid app-only access token.' );
				} else {
					$cached_access_token_result = null;

					foreach ( $cached_access_tokens as $key => $cached_access_token ) {
						if ( ! \property_exists( $cached_access_token, 'audience' ) ) {
							unset( $cached_access_tokens[ $key ] );
							Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an app-only access token without an audience.' );
							continue;
						}

						if ( strcasecmp( $cached_access_token->audience, $application_id ) !== 0 ) {
							Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> App-only access token for a different audience.' );
							continue;
						}

						// Valid app only token is expired
						if ( isset( $cached_access_token->expiry ) && intval( $cached_access_token->expiry ) < time() ) {
							unset( $cached_access_tokens[ $key ] );
							Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an expired app-only access token.' );
							continue;
						}

						// Ensure we can test against scope member
						if ( empty( $cached_access_token->scope ) ) {
							unset( $cached_access_tokens[ $key ] );
							Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an app-only access token without scope' );
							continue;
						}

						if ( WordPress_Helpers::stripos( $cached_access_token->scope, $scope ) !== false ) {

							if ( ! empty( $role ) ) {

								if ( self::token_has_role( $cached_access_token, $role ) ) {
									$cached_access_token_result = $cached_access_token;
								}
							} else {
								$cached_access_token_result = $cached_access_token;
							}
						}
					}

					update_option(
						self::SITE_META_ACCESS_TOKEN,
						wp_json_encode( $cached_access_tokens )
					);

					if ( ! empty( $cached_access_token_result ) ) {
						Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Found cached app-only access token for ' . $scope );
						return $cached_access_token_result;
					}
				}
			}

			$params = array(
				'client_id'     => $application_id,
				'client_secret' => $application_secret,
				'grant_type'    => 'client_credentials',
				'scope'         => $scope,
			);

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Requesting app-only access token' );

			$authorize_url   = sprintf(
				'https://login.microsoftonline%s/%s/oauth2/v2.0/token',
				$tld,
				$directory_id
			);
			$skip_ssl_verify = ! Options_Service::get_global_boolean_var( 'skip_host_verification' );

			/**
			 * @since 33.x  Filters the params e.g. to support SNI based authentication.
			 */
			$params = apply_filters( 'wpo365/aad/params', $params, $application_id, $authorize_url );

			$response = wp_remote_post(
				$authorize_url,
				array(
					'body'      => $params,
					'sslverify' => $skip_ssl_verify,
					'headers'   => array( 'Expect' => '' ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$warning = 'Error occured whilst getting an app-only access token: ' . $response->get_error_message();
				Log_Service::write_log( $level, __METHOD__ . " -> $warning" );
				return new \WP_Error( '1040', $warning );
			}

			$body = wp_remote_retrieve_body( $response );

			// Validate the access token and return it
			$access_token = json_decode( $body );
			$access_token = self::validate_access_token( $access_token );

			if ( is_wp_error( $access_token ) ) {
				$warning = 'App-only access token is not valid: ' . $access_token->get_error_message();
				Log_Service::write_log( $level, __METHOD__ . " -> $warning" );
				return new \WP_Error( $access_token->get_error_code(), $warning );
			}

			// Store the new token as a site option with the shorter ttl of both auth and token
			$access_token->audience      = $application_id;
			$access_token->expiry        = time() + intval( $access_token->expires_in );
			$access_token->scope         = $scope;
			$access_token->roles         = self::get_application_roles( $access_token->access_token );
			$mail_authorization_scenario = Options_Service::get_global_string_var( 'mail_authorization_scenario' );
			$skip_role_check             = $use_mail_config && strcasecmp( $mail_authorization_scenario, 'rbac' ) === 0;

			if ( ! empty( $role ) && ! $skip_role_check ) {

				if ( ! self::token_has_role( $access_token, $role ) ) {
					return new \WP_Error( '1041', sprintf( 'Access token with application level permissions for scope %s does not has the role requested (%s)', $scope, $role ) );
				}
			}

			$cached_access_tokens_json = get_option( self::SITE_META_ACCESS_TOKEN, '[]' );
			$cached_access_tokens      = json_decode( $cached_access_tokens_json );

			if ( ! is_array( $cached_access_tokens ) ) {
				$cached_access_tokens = array();
			}

			$cached_access_tokens[] = $access_token;

			update_option(
				self::SITE_META_ACCESS_TOKEN,
				wp_json_encode( $cached_access_tokens )
			);

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Successfully obtained a valid app-only access token' );

			return $access_token;
		}

		/**
		 * Whether the scope provided is the one for which WPO365 requests a Power BI token with the website's own
		 * credentials (see get_power_bi_app_only_access_token()). The routes that hand a token to the browser refuse it.
		 *
		 * @since   46.0
		 *
		 * @param   string $scope  E.g. https://analysis.windows.net/powerbi/api/.default.
		 *
		 * @return  bool
		 */
		public static function is_power_bi_app_only_scope( $scope ) {
			return WordPress_Helpers::stripos( urldecode( strval( $scope ) ), 'https://analysis.windows.net/powerbi/api/.default' ) === 0;
		}

		/**
		 * Whether the access token provided carries application-level permissions. A delegated (user) token always
		 * has an "scp" claim and an app-only token never has one, whether or not an administrator assigned it
		 * application roles. A token that is not a JWT is not considered app-only.
		 *
		 * @since   46.0
		 *
		 * @param   string $access_token  The (bearer) access token.
		 *
		 * @return  bool
		 */
		public static function is_app_only_token( $access_token ) {
			$segments = explode( '.', strval( $access_token ) );

			if ( count( $segments ) !== 3 ) {
				return false;
			}

			$claims = json_decode( WordPress_Helpers::base64_url_decode( $segments[1] ) );

			if ( json_last_error() !== JSON_ERROR_NONE || ! is_object( $claims ) ) {
				return false;
			}

			return empty( $claims->scp );
		}

		/**
		 * Tries to retrieve the application roles for the token provided.
		 *
		 * @since   18.0
		 *
		 * @param   mixed $token  Access token.
		 * @return  array   Array with applications roles
		 */
		public static function get_application_roles( $token ) {

			$roles = array();

			if ( empty( $token ) || ! is_string( $token ) ) {
				return $roles;
			}

			$token_arr = explode( '.', $token );

			if ( count( $token_arr ) !== 3 ) {
				return $roles;
			}

			$claims     = \json_decode( WordPress_Helpers::base64_url_decode( $token_arr[1] ) );
			$json_error = json_last_error();

			if ( $json_error === JSON_ERROR_NONE ) {

				if ( property_exists( $claims, 'roles' ) ) {
					return $claims->roles;
				}
			}

			return $roles;
		}

		/**
		 * Simple helper to search the roles of an access token with application level permissions
		 * for the role provided.
		 *
		 * @since   18.0
		 *
		 * @param   mixed $access_token
		 * @param   mixed $role
		 * @return  bool
		 */
		public static function token_has_role( $access_token, $role ) {
			if ( empty( $access_token ) ) {
				return false;
			}

			if ( ! is_wp_error( $access_token ) && ! property_exists( $access_token, 'roles' ) ) {
				$access_token->roles = self::get_application_roles( $access_token->access_token );
			}

			foreach ( $access_token->roles as $key => $access_token_role ) {

				if ( strcasecmp( $access_token_role, $role ) === 0 ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Simple helper to delete all access and refresh tokens.
		 *
		 * @param mixed $wp_usr The user requesting to delete the tokens.
		 * @return int|bool The result of $wpdb->query
		 */
		public static function delete_tokens( $wp_usr ) {

			if ( Permissions_Helpers::user_is_admin( $wp_usr ) === false ) {
				Log_Service::write_log( 'ERROR', __METHOD__ . ' -> User has no permission to delete all Microsoft access and refresh tokens' );
				return false;
			}

			global $wpdb;

			delete_option( self::SITE_META_ACCESS_TOKEN );

			$query_result = $wpdb->query( // phpcs:ignore
				$wpdb->prepare(
					'DELETE FROM %i WHERE `meta_key` like %s OR `meta_key` like %s',
					$wpdb->usermeta,
					'wpo_access%',
					'wpo_refresh%'
				)
			);

			return $query_result;
		}

		/**
		 * Helper to check if the current user has delegated permissions to access Microsoft
		 * Service such as Microsoft Graph.
		 *
		 * @since   18.0
		 * @since   46.0    A stored authorization code no longer counts: codes are only redeemed in the request they
		 *                  were received in.
		 *
		 * @param   mixed $wp_usr_id
		 * @return  bool
		 */
		public static function user_has_delegated_access( $wp_usr_id ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$request_service = Request_Service::get_instance();
			$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );

			if ( ! empty( $request->get_item( 'refresh_token' ) ) ) {
				return true;
			} elseif ( ! empty( $request->get_item( 'access_tokens' ) ) ) {
				return true;
			} elseif ( ! empty( $request->get_item( 'code' ) ) ) {
				return true;
			} elseif ( ! empty(
				get_user_meta(
					$wp_usr_id,
					self::USR_META_REFRESH_TOKEN,
					true
				)
			) ) {
				return true;
			} elseif ( ! empty(
				get_user_meta(
					$wp_usr_id,
					self::USR_META_ACCESS_TOKEN,
					true
				)
			) ) {
				return true;
			}
			return false;
		}

		/**
		 * Helper to validate an oauth access token
		 *
		 * @since   5.0
		 * @since   46.0    The WP_Error for an error response carries Microsoft's error, error_codes, suberror and
		 *                  correlation_id as its data.
		 *
		 * @param   object $access_token_obj access token as PHP std object.
		 *
		 * @return  mixed(stdClass|WP_Error) Access token as standard object or WP_Error when invalid
		 * @todo    make by reference instead by value
		 */
		public static function validate_access_token( $access_token_obj ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			if ( isset( $access_token_obj->error ) ) {
				$error_data = array(
					'error'          => $access_token_obj->error,
					'error_codes'    => isset( $access_token_obj->error_codes ) && is_array( $access_token_obj->error_codes ) ? array_map( 'intval', $access_token_obj->error_codes ) : array(),
					'suberror'       => isset( $access_token_obj->suberror ) ? $access_token_obj->suberror : '',
					'correlation_id' => isset( $access_token_obj->correlation_id ) ? $access_token_obj->correlation_id : '',
				);

				return new \WP_Error(
					'ValidationException',
					isset( $access_token_obj->error_description ) ? $access_token_obj->error_description : $access_token_obj->error,
					$error_data
				);
			}

			if (
				empty( $access_token_obj )
				|| $access_token_obj === false
				|| ! isset( $access_token_obj->access_token )
				|| ! isset( $access_token_obj->expires_in )
				|| ! isset( $access_token_obj->token_type )
				|| strtolower( $access_token_obj->token_type ) !== 'bearer'
			) {

				Log_Service::write_log( 'DEBUG', $access_token_obj );
				return new \WP_Error( '0', 'Unknown error occurred' );
			}

			return $access_token_obj;
		}

		/**
		 * Tries and find a refresh token for an AAD resource stored as user meta in the form "expiration,token"
		 * In case an expired token is found it will be deleted
		 *
		 * @since   5.2
		 * @since   46.0    Returns the stored value as well, so that exactly that value can be removed.
		 * @since   46.0    Reads the stored refresh token of the user passed in (0 while a sign-in is being processed).
		 *
		 * @param   int $wp_usr_id  ID of the user whose stored refresh token may be used, or 0 for the request only.
		 *
		 * @return  array|null  Array with "token" (\stdClass) and "raw" (the value stored as user meta, or null when the
		 *                      refresh token was obtained in the current request), or null if not found or expired.
		 */
		private static function get_refresh_token( $wp_usr_id ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$request_service = Request_Service::get_instance();
			$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$refresh_token   = $request->get_item( 'refresh_token' );
			$raw             = null;

			if ( empty( $refresh_token ) ) {
				$raw = get_user_meta(
					$wp_usr_id,
					self::USR_META_REFRESH_TOKEN,
					true
				);

				if ( empty( $raw ) ) {
					Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Could not find a refresh token for user with ID ' . $wp_usr_id );
					return null;
				}

				$refresh_token = json_decode( $raw );

				if ( empty( $refresh_token ) ) {
					Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Could not parse cached refresh token for user with ID ' . $wp_usr_id );
					return null;
				}
			}

			if ( ! is_object( $refresh_token ) || ! \property_exists( $refresh_token, 'refresh_token' ) ) {
				Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an invalid refresh token' );

				if ( $raw !== null ) {
					delete_user_meta( $wp_usr_id, self::USR_META_REFRESH_TOKEN );
				}

				return null;
			}

			if ( isset( $refresh_token->expiry ) && intval( $refresh_token->expiry ) < time() ) {
				Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Deleted an expired refresh token' );
				delete_user_meta( $wp_usr_id, self::USR_META_REFRESH_TOKEN );
				return null;
			}

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Found a previously saved valid refresh token' );

			return array(
				'token' => $refresh_token,
				'raw'   => $raw,
			);
		}

		/**
		 * Helper method to persist a refresh token as user meta.
		 *
		 * @since 5.1
		 *
		 * @param \stdClass $refresh_token Access token as standard object (from json).
		 * @return void
		 */
		public static function save_refresh_token( $refresh_token ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$wp_usr_id = get_current_user_id();

			if ( empty( $wp_usr_id ) ) {
				Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Cannot save refresh token for user that is not logged in.' );
				return;
			}

			update_user_meta(
				$wp_usr_id,
				self::USR_META_REFRESH_TOKEN,
				wp_json_encode( $refresh_token )
			);

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Successfully saved refresh token' );
		}

		/**
		 * Returns the authorization code received in the current request, if any.
		 *
		 * @since 5.2
		 * @since 46.0  Returns only the code received in the current request: codes are no longer stored.
		 *
		 * @return string|null
		 */
		public static function get_authorization_code() {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$request_service    = Request_Service::get_instance();
			$request            = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$authorization_code = $request->get_item( 'code' );

			return ! empty( $authorization_code ) ? $authorization_code : null;
		}

		/**
		 * Returns the authorization code received in the current request and removes it from the request, so that it is
		 * redeemed only once and not stored at shutdown. Call it right before redeeming the code.
		 *
		 * @since 46.0
		 *
		 * @return string|null
		 */
		public static function take_authorization_code() {
			$request_service    = Request_Service::get_instance();
			$request            = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$authorization_code = $request->get_item( 'code' );

			if ( empty( $authorization_code ) ) {
				return null;
			}

			$request->remove_item( 'code' );

			return $authorization_code;
		}

		/**
		 * Stored an authorization code as user meta, to be redeemed later.
		 *
		 * @since 5.1
		 * @deprecated 46.0 Does nothing. Microsoft's authorization codes expire after about a minute, so a code is only
		 *                  redeemed in the request it was received in (see Id_Token_Service::process_openidconnect_token()
		 *                  for the Hybrid Flow).
		 *
		 * @param string $authorization_code The authorization code (ignored).
		 *
		 * @return void
		 */
		public static function save_authorization_code( $authorization_code ) {

			if ( ! empty( $authorization_code ) ) {
				Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Ignored an authorization code: codes are no longer stored' );
			}
		}

		/**
		 * Removes the user's Microsoft tokens and the artefacts used to obtain them, so that none of them outlives the
		 * user's session.
		 *
		 * @since 46.0
		 *
		 * @param int $wp_usr_id ID of the WordPress user.
		 *
		 * @return void
		 */
		public static function delete_user_tokens( $wp_usr_id ) {
			$wp_usr_id = intval( $wp_usr_id );

			if ( $wp_usr_id <= 0 ) {
				return;
			}

			delete_user_meta( $wp_usr_id, self::USR_META_REFRESH_TOKEN );
			delete_user_meta( $wp_usr_id, self::USR_META_ACCESS_TOKEN );
			delete_user_meta( $wp_usr_id, self::USR_META_WPO365_AUTH_CODE );
			delete_user_meta( $wp_usr_id, self::USR_META_PKCE_CODE_VERIFIER );

			Log_Service::write_log( 'DEBUG', sprintf( '%s -> Removed the Microsoft tokens of user %d', __METHOD__, $wp_usr_id ) );
		}

		/**
		 * Requests an access token from Microsoft's token endpoint.
		 *
		 * @since 46.0
		 *
		 * @param array  $params         The body of the token request.
		 * @param string $application_id The application (client) ID, for the wpo365/aad/params filter.
		 * @param string $authorize_url  The token endpoint.
		 *
		 * @return \stdClass|\WP_Error The access token, or a WP_Error: code 1040 when Microsoft could not be reached,
		 *                             otherwise see validate_access_token().
		 */
		private static function request_access_token( $params, $application_id, $authorize_url ) {

			/**
			 * @since 33.x  Filters the params e.g. to support SNI based authentication.
			 */
			$params = apply_filters( 'wpo365/aad/params', $params, $application_id, $authorize_url );

			$response = wp_remote_post(
				$authorize_url,
				array(
					'body'      => $params,
					'sslverify' => ! Options_Service::get_global_boolean_var( 'skip_host_verification' ),
					'headers'   => array( 'Expect' => '' ),
				)
			);

			if ( is_wp_error( $response ) ) {
				return new \WP_Error( '1040', 'Error occured whilst getting an access token: ' . $response->get_error_message() );
			}

			return self::validate_access_token( json_decode( wp_remote_retrieve_body( $response ) ) );
		}

		/**
		 * Keeps a delegated access token, and the refresh token that came with it, in the request; both are saved at
		 * shutdown.
		 *
		 * @since 46.0  Moved out of get_access_token().
		 *
		 * @param \stdClass $access_token    The access token.
		 * @param int       $current_user_id ID of the WordPress user (0 while signing in).
		 * @param string    $scope           The scope the access token was requested for.
		 *
		 * @return \stdClass The access token.
		 */
		private static function process_access_token( $access_token, $current_user_id, $scope ) {
			$request_service = Request_Service::get_instance();
			$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );

			$access_token->expiry = time() + intval( $access_token->expires_in );
			$access_tokens        = $request->get_item( 'access_tokens' );

			if ( empty( $access_tokens ) ) {
				$access_tokens = array();
			}

			// Save access token as request variable -> will be saved on shutdown
			$access_tokens[] = $access_token;
			$request->set_item( 'access_tokens', $access_tokens );

			// Save refresh token as request variable -> will be saved on shutdown
			if ( property_exists( $access_token, 'refresh_token' ) ) {
				$refresh_token                = new \stdClass();
				$refresh_token->refresh_token = $access_token->refresh_token;
				$refresh_token->scope         = $access_token->scope;
				$refresh_token->expiry        = time() + 1209600;
				$request->set_item( 'refresh_token', $refresh_token );
			}

			/**
			 * @since 10.6
			 *
			 * The wpo365_access_token_processed action hook signals to its subscribers
			 * that a user has just received a fresh access token. As arguments
			 * it provides the WordPress user ID and the (bearer) access token.
			 */

			do_action( 'wpo365_access_token_processed', $current_user_id, $access_token->access_token );

			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Successfully obtained a valid access token for ' . $scope );

			return $access_token;
		}

		/**
		 * Logs a failed delegated token request, remembers it for the rest of the request and returns it.
		 *
		 * @since 46.0
		 *
		 * @param \WP_Error   $error The error.
		 * @param string|null $scope The scope, to describe an error response from Microsoft; null to use the message as is.
		 *
		 * @return \WP_Error With the data of $error, e.g. Microsoft's error codes and whether the refresh token was removed.
		 */
		private static function access_token_error( $error, $scope = null ) {
			$warning = $scope !== null && strval( $error->get_error_code() ) !== '1040'
				? sprintf( 'Access token for %s (delegated) is not valid: %s', $scope, $error->get_error_message() )
				: $error->get_error_message();

			Log_Service::write_log( 'WARN', sprintf( '%s::get_access_token -> %s', __CLASS__, $warning ) );

			$request_service       = Request_Service::get_instance();
			$request               = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$access_token_errors   = $request->get_item( 'access_token_errors' );
			$access_token_errors   = empty( $access_token_errors ) ? array() : $access_token_errors;
			$access_token_errors[] = $warning;
			$request->set_item( 'access_token_errors', $access_token_errors );

			// The data (e.g. Microsoft's error codes) lets a caller say how to fix it.
			return new \WP_Error( $error->get_error_code(), $warning, $error->get_error_data() );
		}

		/**
		 * Decides what happens to a refresh token that Microsoft rejected, and logs why. A refresh token that can no longer
		 * be used is removed; one that was rejected only for the requested scope or resource is kept. When Microsoft's
		 * response doesn't tell, the same refresh token is tried once for User.Read.
		 *
		 * @since 46.0
		 *
		 * @param \WP_Error $error           Returned by request_access_token().
		 * @param array     $refresh_token   Returned by get_refresh_token().
		 * @param array     $params          The body of the rejected token request.
		 * @param string    $application_id  The application (client) ID.
		 * @param string    $authorize_url   The token endpoint.
		 * @param string    $scope           The scope that was requested.
		 * @param string    $tld             The top-level domain of the (national) cloud e.g. ".com".
		 * @param int       $current_user_id ID of the WordPress user.
		 *
		 * @return bool True when the refresh token was removed.
		 */
		private static function handle_rejected_refresh_token( $error, $refresh_token, $params, $application_id, $authorize_url, $scope, $tld, $current_user_id ) {

			// Without a response from Microsoft, nothing is known about the refresh token.
			if ( strval( $error->get_error_code() ) === '1040' ) {
				return false;
			}

			$error_data = $error->get_error_data();
			$error_data = is_array( $error_data ) ? $error_data : array();
			$decision   = self::classify_refresh_token_error( $error_data );
			$outcome    = $decision === 'remove' ? 'removed' : 'kept';

			if ( $decision === 'retry' ) {
				$retry_scope = sprintf( 'https://graph.microsoft%s/User.Read', $tld );

				if ( strcasecmp( $scope, $retry_scope ) === 0 ) {
					$decision = 'remove';
					$outcome  = 'removed';
				} else {
					$params['scope'] = 'offline_access ' . $retry_scope;
					$retry           = self::request_access_token( $params, $application_id, $authorize_url );

					if ( ! is_wp_error( $retry ) ) {
						self::process_access_token( $retry, $current_user_id, $retry_scope );
						$decision = 'keep';
						$outcome  = 'kept, because it still works for User.Read';
					} elseif ( strval( $retry->get_error_code() ) !== '1040' && self::classify_refresh_token_error( (array) $retry->get_error_data() ) !== 'keep' ) {
						$decision = 'remove';
						$outcome  = 'removed, because it doesn\'t work for User.Read either';
					} else {
						$decision = 'keep';
						$outcome  = 'kept, because the retry for User.Read failed for another reason';
					}
				}
			}

			if ( $decision === 'remove' ) {
				self::remove_refresh_token( $refresh_token, $current_user_id );
			}

			Log_Service::write_log(
				'WARN',
				sprintf(
					'%s -> Microsoft rejected the refresh token of user %d for scope %s [error: %s] [error_codes: %s] [suberror: %s] [correlation_id: %s]. The refresh token was %s.',
					__METHOD__,
					$current_user_id,
					$scope,
					isset( $error_data['error'] ) ? $error_data['error'] : '',
					isset( $error_data['error_codes'] ) && is_array( $error_data['error_codes'] ) ? implode( ',', $error_data['error_codes'] ) : '',
					isset( $error_data['suberror'] ) ? $error_data['suberror'] : '',
					isset( $error_data['correlation_id'] ) ? $error_data['correlation_id'] : '',
					$outcome
				)
			);

			return $decision === 'remove';
		}

		/**
		 * Classifies Microsoft's response to a refresh token request: the listed AADSTS codes decide first, whatever error
		 * accompanies them; an error other than invalid_grant or interaction_required (e.g. invalid_client for an expired
		 * client secret) is not about the user's refresh token.
		 *
		 * @since 46.0
		 *
		 * @param array $error_data The data of the WP_Error returned by validate_access_token().
		 *
		 * @return string "remove", "keep" or "retry".
		 */
		private static function classify_refresh_token_error( $error_data ) {
			$error_codes = isset( $error_data['error_codes'] ) && is_array( $error_data['error_codes'] ) ? array_map( 'intval', $error_data['error_codes'] ) : array();

			if ( ! empty( array_intersect( $error_codes, self::REVOKED_GRANT_ERROR_CODES ) ) ) {
				return 'remove';
			}

			if ( ! empty( array_intersect( $error_codes, self::SCOPE_ERROR_CODES ) ) ) {
				return 'keep';
			}

			$error = isset( $error_data['error'] ) ? strtolower( strval( $error_data['error'] ) ) : '';

			return in_array( $error, array( 'invalid_grant', 'interaction_required' ), true ) ? 'retry' : 'keep';
		}

		/**
		 * Removes a refresh token that can no longer be used.
		 *
		 * @since 46.0
		 *
		 * @param array $refresh_token   Returned by get_refresh_token().
		 * @param int   $current_user_id ID of the WordPress user.
		 *
		 * @return void
		 */
		private static function remove_refresh_token( $refresh_token, $current_user_id ) {

			if ( $refresh_token['raw'] === null ) {
				$request_service = Request_Service::get_instance();
				$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
				$request->remove_item( 'refresh_token' );
				return;
			}

			// Only the value that was read, so that a refresh token a parallel request saved in the meantime survives.
			delete_user_meta( $current_user_id, self::USR_META_REFRESH_TOKEN, wp_slash( $refresh_token['raw'] ) );
		}
	}
}
