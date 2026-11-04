<?php

namespace Wpo\Services;

use WP_Error;
use Wpo\Core\Compatibility_Helpers;
use Wpo\Core\Url_Helpers;
use Wpo\Core\WordPress_Helpers;
use Wpo\Services\Authentication_Service;
use Wpo\Services\Error_Service;
use Wpo\Services\Log_Service;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( '\Wpo\Services\Saml2_Service' ) ) {

	class Saml2_Service {

		/**
		 * Set to true once the table of used SAML assertions has been confirmed to exist in the current request.
		 *
		 * @var bool
		 */
		private static $assertions_table_ready = false;

		/**
		 * Iniates a SAML 2.0 request and redirects the user to the IdP.
		 *
		 * @since 11.0
		 *
		 * @return void
		 */
		public static function initiate_request( $params = array() ) {
			Log_Service::write_log( 'DEBUG', '##### -> ' . __METHOD__ );

			$request_service = Request_Service::get_instance();
			$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );

			// do not continue if the user didn't select an IdP and multiple IdPs have been configured
			if ( empty( $request->get_item( 'wpo_aad' ) ) ) {

				if ( is_array( Wp_Config_Service::get_multiple_idps() ) ) {
					Log_Service::write_log(
						'ERROR',
						sprintf(
							'%s ->  Multiple IdPs have been configured and the user has not selected one and therefore he / she is redirected to the login page instead',
							__METHOD__
						)
					);
					Authentication_Service::goodbye( 'NO_IDP_SELECTED' );
				}

				Log_Service::write_log(
					'ERROR',
					sprintf(
						'%s ->  Cannot continue sending the user to Microsoft to authenticate [Error: Entra ID options not cached]',
						__METHOD__
					)
				);
				Authentication_Service::goodbye( 'CHECK_LOG' );
			}

			if ( ! empty( $_REQUEST['domain_hint'] ) ) { // phpcs:ignore
				$params['whr'] = sanitize_text_field( \strtolower( \trim( sanitize_text_field( wp_unslash( $_REQUEST['domain_hint'] ) ) ) ) ); // phpcs:ignore
			}

			$redirect_to = ! empty( $_REQUEST['redirect_to'] ) // phpcs:ignore
				? wp_sanitize_redirect( $_REQUEST['redirect_to'] ) // phpcs:ignore
				: null;

			require_once $GLOBALS['WPO_CONFIG']['plugin_dir'] . '/OneLogin/_toolkit_loader.php';

			$query_args = array();

			if ( ! empty( $_REQUEST['wpo_embedded'] ) ) { // phpcs:ignore
				$query_args['mode'] = sanitize_key( $_REQUEST['wpo_embedded'] ) === 'teams' ? 'wpoEmbeddedTeams' : 'wpoEmbeddedIframe'; // phpcs:ignore 
			}

			$state_url     = Url_Helpers::get_state_url( '', $query_args );
			$force_authn   = Options_Service::get_global_boolean_var( 'saml_force_authn' );
			$saml_settings = self::saml_settings();
			$auth          = new \OneLogin_Saml2_Auth( $saml_settings );
			$auth->login( $state_url, $params, $force_authn );
		}

		/**
		 * Gets an attribute / claim from the SAML 2.0 response.
		 *
		 * @since   11.0
		 *
		 * @param   string $claim  WPO365 User field name (looked up in the claim mappings setting).
		 * @param   array  $saml_attributes   Attributes received as part of the SAML response.
		 * @param   bool   $to_lower  True if the attribute value returned should be converted to lower case.
		 * @param   string $type  Enumeration: string, array.
		 *
		 * @param bool   $return_null
		 *
		 * @return  string  Attribute's value as string or null if the claim was not found
		 */
		public static function get_attribute( $claim, $saml_attributes, $to_lower = false, $type = 'string', $return_null = false ) {

			$claim_mappings = array(
				'preferred_username' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
				'email'              => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
				'first_name'         => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname',
				'last_name'          => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname',
				'full_name'          => 'http://schemas.microsoft.com/identity/claims/displayname',
				'tid'                => 'http://schemas.microsoft.com/identity/claims/tenantid',
				'objectidentifier'   => 'http://schemas.microsoft.com/identity/claims/objectidentifier',
			);

			$claim_value = '';

			if ( isset( $claim_mappings[ $claim ] ) && isset( $saml_attributes[ $claim_mappings[ $claim ] ] ) ) {
				$claim_value = $saml_attributes[ $claim_mappings[ $claim ] ];
			} elseif ( isset( $saml_attributes[ $claim ] ) ) {
				$claim_value = $saml_attributes[ $claim ];
			} elseif ( $return_null ) {
				return null;
			}

			if ( $type === 'string' ) {

				if ( is_array( $claim_value ) && count( $claim_value ) > 0 ) {
					$claim_value = $claim_value[0];
				}

				if ( is_string( $claim_value ) ) {
					return $to_lower ? \strtolower( $claim_value ) : $claim_value;
				}
			} elseif ( $type === 'array' ) {

				if ( is_array( $claim_value ) ) {
					return $claim_value;
				}
			}

			if ( $type === 'string' ) {
				return '';
			}

			if ( $type === 'array' ) {
				return array();
			}

			return null;
		}

		/**
		 * Creates a OneLogin settings object with the settings configured through the WPO365 wizard.
		 *
		 * @since   11.0
		 *
		 * @return  mixed(array|boolean)   Array with OneLogin (non-advanced) settings or true / false when validating.
		 */
		public static function saml_settings( $validate = false ) {
			$base_url      = Options_Service::get_aad_option( 'saml_base_url' );
			$sp_entity_id  = Options_Service::get_aad_option( 'saml_sp_entity_id' );
			$sp_sls_url    = self::repair_query_string( Options_Service::get_aad_option( 'saml_sp_sls_url' ) );
			$idp_entity_id = Options_Service::get_aad_option( 'saml_idp_entity_id' );
			$idp_ssos_url  = Options_Service::get_aad_option( 'saml_idp_ssos_url' );
			$idp_sls_url   = Options_Service::get_aad_option( 'saml_idp_sls_url' );
			$x509cert      = Options_Service::get_aad_option( 'saml_x509_cert' );
			$sp_acs_url    = Options_Service::get_aad_option( 'saml_sp_acs_url' );

			/**
			 * @since 24.0 Filters the AAD Redirect URI e.g. to set it dynamically to the current host.
			 */
			$sp_acs_url = apply_filters( 'wpo365/aad/redirect_uri', $sp_acs_url );

			$log_level  = $validate ? 'WARN' : 'ERROR';
			$has_errors = false;

			$exit_on_error = function () use ( $validate ) {

				if ( ! $validate ) {
					Authentication_Service::goodbye( Error_Service::SAML2_ERROR );
				}
			};

			if ( empty( $base_url ) ) {
				Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (Base URL cannot be empty)' );
				$exit_on_error();
				$has_errors = true;
			}

			if ( empty( $sp_entity_id ) ) {
				Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (Service Provider Entity ID cannot be empty)' );
				$exit_on_error();
				$has_errors = true;
			}

			if ( empty( $sp_acs_url ) ) {
				Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (Service Provider Assertion Consumer Service URL cannot be empty)' );
				$exit_on_error();
				$has_errors = true;
			}

			if ( empty( $sp_sls_url ) ) {
				Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (Service Provider Single Logout Service URL cannot be empty)' );
				$exit_on_error();
				$has_errors = true;
			}

			if ( empty( $idp_entity_id ) ) {
				Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (Identity Provider Entity ID cannot be empty)' );
				$exit_on_error();
				$has_errors = true;
			}

			if ( empty( $idp_ssos_url ) ) {
				Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (Identity Provider Single Sign-on Service URL cannot be empty)' );
				$exit_on_error();
				$has_errors = true;
			}

			if ( empty( $idp_sls_url ) ) {
				Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (Identity Provider Single Logout Service URL cannot be empty)' );
				$exit_on_error();
				$has_errors = true;
			}

			if ( empty( $x509cert ) ) {

				if ( ! empty( Options_Service::get_aad_option( 'saml_idp_meta_data_url' ) ) ) {
					$x509cert = 'X509 CERTIFICATE PLACEHOLDER';
				} else {
					Log_Service::write_log( $log_level, __METHOD__ . ' -> SAML 2.0 error (X509 Certificate cannot be empty)' );
					$exit_on_error();
					$has_errors = true;
				}
			}

			if ( $validate === true ) {
				return ! $has_errors;
			}

			$settings = array(
				'strict'  => true,
				'debug'   => false,
				'baseurl' => $base_url,
				'sp'      => array(
					'entityId'                 => $sp_entity_id,
					'assertionConsumerService' => array(
						'url'     => $sp_acs_url,
						'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
					),
					'singleLogoutService'      => array(
						'url'     => $sp_sls_url,
						'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
					),
					'NameIDFormat'             => 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
					'x509cert'                 => '',
					'privateKey'               => '',
				),
				'idp'     => array(
					'entityId'            => $idp_entity_id,
					'singleSignOnService' => array(
						'url'     => $idp_ssos_url,
						'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
					),
					'singleLogoutService' => array(
						'url'         => $idp_sls_url,
						'responseUrl' => '',
						'binding'     => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
					),
					'x509cert'            => $x509cert,
				),
			);

			/**
			 * @since 25.0 By default we disable the requested authentication context.
			 */
			if ( ! Options_Service::get_global_boolean_var( 'saml_enable_requested_authn_context' ) ) {
				$settings['security'] = array(
					'requestedAuthnContext' => false,
				);
			}

			/**
			 * @since 11.14
			 *
			 * Example:
			 *
			 * define( 'WPO_SAML2_ADVANCED_SETTINGS',
			 *  array(
			 *    'security' => array(
			 *      'requestedAuthnContext' => array (
			 *        'urn:federation:authentication:windows'
			 *      )
			 *    )
			 *  )
			 * );
			 */

			if ( defined( 'WPO_SAML2_ADVANCED_SETTINGS' ) && is_array( constant( 'WPO_SAML2_ADVANCED_SETTINGS' ) ) ) {
				return array_merge( $settings, constant( 'WPO_SAML2_ADVANCED_SETTINGS' ) );
			}

			return $settings;
		}

		/**
		 * Records the assertion of a SAML response that OneLogin has validated, so that the response cannot be used again.
		 * Writes directly to the database, bypassing any persistent object cache, and lets the primary key decide, so that
		 * of two requests with the same response only one succeeds.
		 *
		 * The assertion's ID is recorded rather than the response's, because an IdP may sign only the assertion, and then
		 * the response's ID can be changed without breaking the signature.
		 *
		 * Approximately once per 100 calls, records of assertions that have expired are purged from the table.
		 *
		 * @since   45.2    Replaces check_message_id().
		 *
		 * @param   \OneLogin_Saml2_Auth $auth  After a successful processResponse().
		 *
		 * @return  true|WP_Error   True when the assertion is used for the first time, otherwise a WP_Error with the code
		 *                          replayed, missing_id or db_error. The reason has already been logged.
		 */
		public static function record_assertion( $auth ) {
			global $wpdb;

			$assertion_id = $auth->getLastAssertionId();

			if ( empty( $assertion_id ) ) {
				Log_Service::write_log( 'ERROR', sprintf( '%s -> The SAML response has no assertion ID', __METHOD__ ) );
				return new WP_Error( 'missing_id', 'The SAML response has no assertion ID' );
			}

			self::maybe_create_assertions_table();

			$table_name     = self::assertions_table_name();
			$assertion_hash = hash( 'sha256', $assertion_id );

			// At least as long as OneLogin would accept the assertion (NotOnOrAfter plus the clock drift it allows).
			$not_on_or_after = intval( $auth->getLastAssertionNotOnOrAfter() );
			$expires_at      = gmdate( 'Y-m-d H:i:s', max( time() + DAY_IN_SECONDS, $not_on_or_after + \OneLogin_Saml2_Constants::ALLOWED_CLOCK_DRIFT ) );

			// Returns the number of rows inserted: 0 when the primary key already exists.
			$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"INSERT IGNORE INTO `{$table_name}` (assertion_hash, expires_at) VALUES (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$assertion_hash,
					$expires_at
				)
			);

			if ( $inserted === false ) {
				Compatibility_Helpers::compat_warning(
					sprintf(
						'%s -> Could not record a SAML response as used and therefore the user could not be signed in [Error: %s]',
						__METHOD__,
						$wpdb->last_error
					)
				);
				return new WP_Error( 'db_error', sprintf( 'The SAML response could not be recorded as used [Error: %s]', $wpdb->last_error ) );
			}

			if ( $inserted === 0 ) {
				$fingerprint = substr( $assertion_hash, 0, 8 );
				// The NameID can be trusted here, because OneLogin has already verified the signature.
				$name_id = $auth->getNameId();

				Log_Service::write_log(
					'WARN',
					sprintf(
						'%s -> A SAML response has been used before [fp=%s name_id=%s]. If it happens once, the user probably went back in the browser to the page that posted it. If it happens repeatedly, someone may be replaying a captured SAML response for that user.',
						__METHOD__,
						$fingerprint,
						$name_id
					)
				);

				// Added to the failed sign-in that Insights records.
				$request_service = Request_Service::get_instance();
				$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
				$request->set_item(
					'loggedin_fail_data',
					array(
						'fp'      => $fingerprint,
						'name_id' => $name_id,
					)
				);

				return new WP_Error( 'replayed', sprintf( 'The SAML response has been used before [fp=%s]', $fingerprint ) );
			}

			// Delete records of assertions that have expired.
			if ( wp_rand( 1, 100 ) === 1 ) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->prepare(
						"DELETE FROM `{$table_name}` WHERE expires_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						gmdate( 'Y-m-d H:i:s' )
					)
				);
			}

			return true;
		}

		/**
		 * Attempts to read the IdP metadata from the App Federation Metadata URL entered by the administrator and
		 * configure WPO365 accordingly.
		 *
		 * @since 25.0
		 *
		 * @return bool|WP_Error Returns true if the import was successful otherwise an error.
		 */
		public static function import_idp_meta() {
			$saml_idp_meta_data_url = Options_Service::get_aad_option( 'saml_idp_meta_data_url' );

			if ( empty( $saml_idp_meta_data_url ) ) {
				return new WP_Error( 'ConfigurationException', sprintf( '%s -> The App Federation Metadata URL is not configured', __METHOD__ ) );
			}

			$response = wp_remote_get(
				$saml_idp_meta_data_url,
				array(
					'method'    => 'GET',
					'headers'   => array(
						'Expect' => '',
					),
					'sslverify' => ! Options_Service::get_global_boolean_var( 'skip_host_verification' ),
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$idp_meta = wp_remote_retrieve_body( $response );

			if ( empty( $idp_meta ) ) {
				return new WP_Error( 'BodyParseError', sprintf( '%s -> No body was detected in the response retrieved from %s', __METHOD__, $saml_idp_meta_data_url ) );
			}

			$idp_meta_xml = simplexml_load_string( $idp_meta );

			if ( $idp_meta_xml === false ) {
				return new WP_Error( 'XmlParseError', sprintf( '%s -> Body retrieved from %s cannot be loaded as an XML document', __METHOD__, $saml_idp_meta_data_url ) );
			}

			$imported_idp_values = array(
				'saml_idp_entity_id' => $idp_meta_xml->attributes()->entityID->__toString(),
				'saml_x509_cert'     => $idp_meta_xml->IDPSSODescriptor->KeyDescriptor->KeyInfo->X509Data->X509Certificate->__toString(), // phpcs:ignore
				'saml_idp_ssos_url'  => $idp_meta_xml->IDPSSODescriptor->SingleSignOnService->attributes()->Location->__toString(), // phpcs:ignore
				'saml_idp_sls_url'   => $idp_meta_xml->IDPSSODescriptor->SingleLogoutService->attributes()->Location->__toString(), // phpcs:ignore
			);

			foreach ( $imported_idp_values as $option_key => $value ) {

				if ( ! empty( $value ) ) {

					if ( strcasecmp( $option_key, 'saml_x509_cert' ) === 0 ) {
						$value = self::format_x509_certificate( $value );
					}

					if ( strcasecmp( $option_key, 'saml_idp_entity_id' ) === 0 ) {
						$tenant_id = self::get_tenant_id_from_entity_id( $value );

						if ( ! empty( $tenant_id ) ) {
							Options_Service::add_update_option( 'tenant_id', $tenant_id );
							Log_Service::write_log( 'DEBUG', sprintf( '%s -> Derived tenant ID with value "%s" from SAML IdP Entity ID "%s"', __METHOD__, $tenant_id, $value ) );
						}
					}

					Options_Service::add_update_option( $option_key, $value );
					Log_Service::write_log( 'DEBUG', sprintf( '%s -> Imported SAML option "%s" with value "%s" from %s', __METHOD__, $option_key, $value, $saml_idp_meta_data_url ) );
				} else {
					Log_Service::write_log( 'ERROR', sprintf( '%s -> Failed to import SAML option "%s" with value "%s" from %s', __METHOD__, $option_key, $value, $saml_idp_meta_data_url ) );
				}
			}

			return true;
		}


		/**
		 *
		 * @return WP_Error|string
		 */
		public static function export_sp_meta() {
			$base_url = Options_Service::get_aad_option( 'saml_base_url' );

			if ( empty( $base_url ) ) {
				$base_url = get_option( 'home' );

				if ( empty( $base_url ) ) {
					return new WP_Error( 'ConfigurationException', sprintf( '%s -> The SAML 2.0 Base URL is not configured', __METHOD__ ) );
				}

				Options_Service::add_update_option( 'saml_base_url', $base_url );
			}

			$base_url     = trailingslashit( $base_url );
			$sp_entity_id = Options_Service::get_aad_option( 'saml_sp_entity_id' );

			if ( empty( $sp_entity_id ) ) {
				$sp_entity_id = sprintf( '%s%s', $base_url, uniqid() );
				Options_Service::add_update_option( 'saml_sp_entity_id', $sp_entity_id );
			}

			$sp_sls_url = self::repair_query_string( Options_Service::get_aad_option( 'saml_sp_sls_url' ) );

			if ( empty( $sp_sls_url ) ) {
				$sp_sls_url = sprintf( '%swp-login.php?action=loggedout', $base_url );
				Options_Service::add_update_option( 'saml_sp_sls_url', $sp_sls_url );
			}

			$sp_acs_url = Options_Service::get_aad_option( 'saml_sp_acs_url' );

			if ( empty( $sp_acs_url ) ) {
				$sp_acs_url = $base_url;
				Options_Service::add_update_option( 'saml_sp_acs_url', $sp_acs_url );
			}

			// Long enough for the identity provider's admin to import the file days or weeks later.
			$sp_metadata_valid_until = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '+1 month', time() ) );

			/**
			 * @since 45.0  The metadata now states what WPO365 actually does: it only signs its requests - and only
			 *              then publishes the certificate to verify them - if WPO_SAML2_ADVANCED_SETTINGS configures it.
			 */

			$advanced_settings = defined( 'WPO_SAML2_ADVANCED_SETTINGS' ) && is_array( constant( 'WPO_SAML2_ADVANCED_SETTINGS' ) ) ? constant( 'WPO_SAML2_ADVANCED_SETTINGS' ) : array();
			$sp_x509_cert      = ! empty( $advanced_settings['sp']['x509cert'] ) && is_string( $advanced_settings['sp']['x509cert'] )
				? preg_replace( '/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $advanced_settings['sp']['x509cert'] )
				: '';
			$requests_signed   = ! empty( $advanced_settings['security']['authnRequestsSigned'] ) && ! empty( $sp_x509_cert );

			// The format saml_settings() asks the identity provider for.
			$name_id_format = ! empty( $advanced_settings['sp']['NameIDFormat'] ) && is_string( $advanced_settings['sp']['NameIDFormat'] )
				? $advanced_settings['sp']['NameIDFormat']
				: 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified';

			$xml_chunks = array(
				'<?xml version="1.0"?>',
				'<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" validUntil="__##sp_metadata_valid_until##__" entityID="__##sp_entity_id##__">',
				'  <md:SPSSODescriptor AuthnRequestsSigned="__##authn_requests_signed##__" WantAssertionsSigned="true" protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">',
			);

			if ( $requests_signed ) {
				$xml_chunks[] = '    <md:KeyDescriptor use="signing">';
				$xml_chunks[] = '      <ds:KeyInfo xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:X509Data><ds:X509Certificate>__##sp_x509_cert##__</ds:X509Certificate></ds:X509Data></ds:KeyInfo>';
				$xml_chunks[] = '    </md:KeyDescriptor>';
			}

			$xml_chunks[] = '    <md:SingleLogoutService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="__##sp_sls_url##__" />';
			$xml_chunks[] = '    <md:NameIDFormat>__##name_id_format##__</md:NameIDFormat>';
			$xml_chunks[] = '    <md:AssertionConsumerService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST" Location="__##sp_acs_url##__" index="1" isDefault="true" />';
			$xml_chunks[] = '  </md:SPSSODescriptor>';
			$xml_chunks[] = '</md:EntityDescriptor>';

			$xml = implode( PHP_EOL, $xml_chunks );

			$xml = str_replace( '__##sp_metadata_valid_until##__', $sp_metadata_valid_until, $xml );
			$xml = str_replace( '__##authn_requests_signed##__', $requests_signed ? 'true' : 'false', $xml );
			$xml = str_replace( '__##sp_x509_cert##__', $sp_x509_cert, $xml );
			$xml = str_replace( '__##name_id_format##__', esc_xml( $name_id_format ), $xml );
			$xml = str_replace( '__##sp_entity_id##__', esc_xml( $sp_entity_id ), $xml );
			$xml = str_replace( '__##sp_sls_url##__', esc_xml( $sp_sls_url ), $xml );
			$xml = str_replace( '__##sp_acs_url##__', esc_xml( $sp_acs_url ), $xml );

			return $xml;
		}

		/**
		 * From version 25.0 until 40.3 the default SAML 2.0 Single Logout Service URL was saved as
		 * ".../wp-login.php&action=loggedout". Repairs a URL whose query string starts with "&" instead of "?".
		 *
		 * @since   45.0
		 *
		 * @param   mixed $url
		 *
		 * @return  mixed The repaired URL, or $url unchanged.
		 */
		public static function repair_query_string( $url ) {

			if ( ! is_string( $url ) || $url === '' || WordPress_Helpers::strpos( $url, '?' ) !== false ) {
				return $url;
			}

			$pos = WordPress_Helpers::strpos( $url, '&' );

			return $pos === false ? $url : substr_replace( $url, '?', $pos, 1 );
		}

		/**
		 * To support multi-tenancy.
		 *
		 * @param array $issuers
		 * @return array
		 */
		public static function merge_allowed_issuers( $issuers ) {
			$_issuers  = Options_Service::get_global_list_var( 'allowed_tenants' );
			$_issuers  = array_map(
				function ( $tenant_id ) {
					return sprintf( 'https://sts.windows.net/%s/', $tenant_id );
				},
				$_issuers
			);
			$__issuers = array_merge( $_issuers, $issuers );
			return array_unique( $__issuers );
		}

		/**
		 * Attempts to read the signing certificate from the IdP metadata / App Federation Metadata URL
		 *
		 * @since 26.1
		 *
		 * @return bool|WP_Error Returns true if the import was successful otherwise an error.
		 */
		public static function get_signing_certificate_for_tenant( $tenant_id, $force = false ) {
			if ( empty( $tenant_id ) ) {
				return new WP_Error( 'MissingArgumentException', sprintf( '%s -> Tenant ID cannot be empty', __METHOD__ ) );
			}

			/**
			 * 3 scenarios:
			 *   1. Single tenant > Take saml_idp_meta_data_url (ours)
			 *   2. Multi tenancy > Retrieve from default meta data URL (theirs) when issuer is not us
			 *   3. Multiple IdPs > Take saml_idp_meta_data_url (ours)
			 */

			if ( Options_Service::get_global_boolean_var( 'multi_tenanted' ) ) {
				$idp_entity_id    = Options_Service::get_aad_option( 'saml_idp_entity_id' );
				$idp_tentant_id   = self::get_tenant_id_from_entity_id( $idp_entity_id );
				$use_their_config = strcasecmp( $idp_tentant_id, $tenant_id ) !== 0;
			}

			if ( ! $force && empty( $use_their_config ) ) {
				$_x509_cert = Options_Service::get_aad_option( 'saml_x509_cert' );

				if ( ! empty( $_x509_cert ) ) {
					return $_x509_cert;
				}
			}

			$certificates = get_site_option( 'wpo365_x509_certificates', array() );

			$request_service = Request_Service::get_instance();
			$request         = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$idp_id          = $request->get_item( 'idp_id' );

			if ( empty( $idp_id ) ) {
				$idp_id = 'default'; // Not to be confused with 'default' => true for an IdP Config
			}

			$cert_storage_key = sprintf( '%s_%s', $tenant_id, $idp_id );

			if ( ! $force ) {

				foreach ( $certificates as $key => $certificate ) {

					if ( strcasecmp( $key, $cert_storage_key ) === 0 ) {
						return self::format_x509_certificate( $certificate );
					}
				}
			}

			if ( empty( $use_their_config ) ) {
				$federation_metadata_url = Options_Service::get_aad_option( 'saml_idp_meta_data_url' );
			}

			if ( empty( $federation_metadata_url ) ) {
				$tld                     = Options_Service::get_aad_option( 'tld' );
				$tld                     = ! empty( $tld ) ? $tld : '.com';
				$federation_metadata_url = sprintf(
					'https://login.microsoftonline%s/%s/FederationMetadata/2007-06/FederationMetadata.xml',
					$tld,
					$tenant_id
				);
			}

			$response = wp_remote_get(
				$federation_metadata_url,
				array(
					'method'    => 'GET',
					'headers'   => array(
						'Expect' => '',
					),
					'sslverify' => ! Options_Service::get_global_boolean_var( 'skip_host_verification' ),
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$idp_meta = wp_remote_retrieve_body( $response );

			if ( empty( $idp_meta ) ) {
				return new WP_Error( 'BodyParseError', sprintf( '%s -> No body was detected in the response retrieved from %s', __METHOD__, $federation_metadata_url ) );
			}

			$idp_meta_xml = simplexml_load_string( $idp_meta );

			if ( $idp_meta_xml === false ) {
				return new WP_Error( 'XmlParseError', sprintf( '%s -> Body retrieved from %s cannot be loaded as an XML document', __METHOD__, $federation_metadata_url ) );
			}

			$x509_cert = $idp_meta_xml->IDPSSODescriptor->KeyDescriptor->KeyInfo->X509Data->X509Certificate->__toString(); // phpcs:ignore

			$certificates[ $cert_storage_key ] = $x509_cert;
			update_site_option( 'wpo365_x509_certificates', $certificates );

			return self::format_x509_certificate( $x509_cert );
		}

		/**
		 * Gets the tenant / directory ID from the SAML entity ID
		 *
		 * @param mixed $entity_id
		 * @return string Tenant ID or empty string
		 */
		public static function get_tenant_id_from_entity_id( $entity_id ) {
			if ( empty( $entity_id ) ) {
				return '';
			}

			$segments = explode( '/', $entity_id );

			foreach ( $segments as $segment ) {

				if ( ! empty( $segment ) && strlen( $segment ) === 36 ) {
					return $segment;
				}
			}

			return '';
		}

		/**
		 * Rewrites the X509 string into the required format.
		 *
		 * @since 25.0
		 *
		 * @param mixed $certificate
		 * @return string
		 */
		private static function format_x509_certificate( $certificate ) {
			if ( empty( $certificate ) ) {
				return '';
			}

			$chunks = str_split( $certificate, 64 );
			array_unshift( $chunks, '-----BEGIN CERTIFICATE-----' );
			$chunks[] = '-----END CERTIFICATE-----' . PHP_EOL;

			return implode( PHP_EOL, $chunks );
		}

		/**
		 * Returns the name of the table of used SAML assertions. Note that we are using base_prefix instead of prefix and
		 * thus expect one table per installation and not per subsite in a WPMU network.
		 *
		 * @since   45.2
		 *
		 * @return  string
		 */
		private static function assertions_table_name() {
			global $wpdb;
			return $wpdb->base_prefix . 'wpo365_saml_assertions';
		}

		/**
		 * Creates the table of used SAML assertions if it does not already exist. Checked at most once per request once
		 * it does. Column types are lowercase, because dbDelta() in WordPress 5.x and 6.0 compares them case-sensitively.
		 *
		 * @since   45.2
		 *
		 * @return  void
		 */
		private static function maybe_create_assertions_table() {

			if ( self::$assertions_table_ready ) {
				return;
			}

			global $wpdb;
			$table_name = self::assertions_table_name();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
				$charset_collate = $wpdb->get_charset_collate();
				$sql             = "CREATE TABLE {$table_name} (
					assertion_hash varchar(64) NOT NULL,
					expires_at datetime NOT NULL,
					PRIMARY KEY  (assertion_hash)
				) {$charset_collate};";

				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				dbDelta( $sql );
			}

			self::$assertions_table_ready = true;
		}
	}
}
