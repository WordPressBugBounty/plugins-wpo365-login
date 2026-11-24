<?php

namespace Wpo\Services;

// Read the rewrite-generated 'file' parameter from the raw QUERY_STRING.
// Both Apache [QSA] and Nginx append the original query string AFTER the
// rewrite params, so a user-supplied 'file=' would appear as a second
// entry. PHP $_GET['file'] gives the last value (injection risk). We take
// the first value instead.
$raw_qs = isset( $_SERVER['QUERY_STRING'] ) ? $_SERVER['QUERY_STRING'] : ''; // phpcs:ignore
$file   = '';

foreach ( explode( '&', $raw_qs ) as $qs_pair ) {
	if ( strncmp( $qs_pair, 'file=', 5 ) === 0 ) {
		$file = urldecode( substr( $qs_pair, 5 ) );
		break;
	}
}

// Lets the page-level check that runs while WordPress loads recognise a request for a Media Library item.
if ( ! defined( 'WPO365_SECURE_DOWNLOAD' ) ) {
	define( 'WPO365_SECURE_DOWNLOAD', true );
}

require_once dirname( __DIR__ ) . '/Core/Secure_Download_Handler.php';

try {
	$handler = new \Wpo\Core\Secure_Download_Handler();
	$handler->handle( $file );
} catch ( \Exception $ex ) { // phpcs:ignore
	if ( function_exists( 'status_header' ) ) {
		status_header( 500 );
	} else {
		http_response_code( 500 );
	}

	exit( sprintf( 'An error occurred. Please try again or contact support for assistance. [Error: %s]', $ex->getMessage() ) ); // phpcs:ignore
}
