<?php

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['last_http_request_url'] = null;

class WP_Error {}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function register_deactivation_hook( $file, $callback ) {}

function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['last_http_request_url'] = $url;
	return array(
		'status' => 200,
		'body'   => '{"userId":"test-user","securityToken":"test-token"}',
	);
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['status'];
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

require dirname( __DIR__ ) . '/heating-schema-management.php';

$authenticate = new ReflectionMethod( 'Heating_Schema_Management', 'authenticate' );
$authenticate->setAccessible( true );
$authenticate->invoke(
	null,
	array(
		'username' => 'test-user',
		'password' => 'test-password',
	)
);

$expected_url = 'https://sal-emea-p01-api.arrayent.com/acc/applications/SalusService/sessions';
if ( $expected_url !== $GLOBALS['last_http_request_url'] ) {
	fwrite( STDERR, 'Authentication used an unexpected URL: ' . $GLOBALS['last_http_request_url'] . PHP_EOL );
	exit( 1 );
}

echo "Authentication endpoint check passed.\n";
