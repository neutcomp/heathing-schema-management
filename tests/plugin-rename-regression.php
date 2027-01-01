<?php

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['options'] = array(
	'salus_i500_credentials' => array(
		'username'             => 'legacy-user',
		'password'             => 'legacy-password',
		'reminder_integration' => '1',
	),
	'salus_i500_zone_names'  => array(
		'account' => array(
			'device' => array( 'A' => 'Kitchen' ),
		),
	),
);
$GLOBALS['hooks']              = array();
$GLOBALS['last_http_request']  = null;

class WP_Error {}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['hooks'][ $hook ][] = $callback;
}

function get_option( $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['options'] )
		? $GLOBALS['options'][ $option ]
		: $default;
}

function add_option( $option, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $option, $GLOBALS['options'] ) ) {
		return false;
	}
	$GLOBALS['options'][ $option ] = $value;
	return true;
}

function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['last_http_request'] = array(
		'url'  => $url,
		'args' => $args,
	);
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

foreach ( $GLOBALS['hooks']['plugins_loaded'] ?? array() as $callback ) {
	call_user_func( $callback );
}

$failures = array();

if ( get_option( 'heating_schema_credentials' ) !== $GLOBALS['options']['salus_i500_credentials'] ) {
	$failures[] = 'Legacy credentials and reminder settings were not migrated.';
}

if ( get_option( 'heating_schema_zone_names' ) !== $GLOBALS['options']['salus_i500_zone_names'] ) {
	$failures[] = 'Legacy custom zone names were not migrated.';
}

$current_credentials = array( 'username' => 'newer-user', 'password' => 'newer-password' );
$current_zone_names  = array( 'new-account' => array( 'device' => array( 'A' => 'Living room' ) ) );
$GLOBALS['options']['heating_schema_credentials'] = $current_credentials;
$GLOBALS['options']['heating_schema_zone_names']  = $current_zone_names;
Heating_Schema_Management::migrate_legacy_options();

if ( $current_credentials !== get_option( 'heating_schema_credentials' ) ) {
	$failures[] = 'Migration overwrote existing credentials.';
}

if ( $current_zone_names !== get_option( 'heating_schema_zone_names' ) ) {
	$failures[] = 'Migration overwrote existing custom zone names.';
}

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
if ( $expected_url !== $GLOBALS['last_http_request']['url'] ) {
	$failures[] = 'Authentication used an unexpected URL: ' . $GLOBALS['last_http_request']['url'];
}

if ( $failures ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

echo "Plugin rename regression checks passed.\n";
