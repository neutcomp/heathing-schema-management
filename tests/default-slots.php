<?php

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['options'] = array(
	'heating_schema_credentials' => array( 'username' => 'account-one', 'password' => 'secret' ),
);
$GLOBALS['schema'] = array(
	'devices' => array(
		array(
			'id' => 'device-1',
			'name' => 'House',
			'zones' => array(
				array( 'prefix' => 'A', 'name' => 'Zone 1' ),
				array( 'prefix' => 'B', 'name' => 'Zone 2' ),
			),
		),
	),
);
$GLOBALS['notice'] = null;
$GLOBALS['can_edit'] = true;
$GLOBALS['fail_update'] = false;

class WP_Error {
	private $message;
	public function __construct( $code, $message ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
class Redirected extends Exception {}
class Forbidden extends Exception {}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function register_deactivation_hook( $file, $callback ) {}
function get_option( $name, $default = false ) { return isset( $GLOBALS['options'][ $name ] ) ? $GLOBALS['options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) {
	if ( $GLOBALS['fail_update'] ) { return false; }
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function get_transient( $key ) { return 0 === strpos( $key, 'heating_schema_schema_' ) ? $GLOBALS['schema'] : $GLOBALS['notice']; }
function set_transient( $key, $value, $expiration ) { $GLOBALS['notice'] = $value; }
function delete_transient( $key ) { $GLOBALS['notice'] = null; }
function current_user_can( $capability ) { return $GLOBALS['can_edit']; }
function get_current_user_id() { return 1; }
function check_admin_referer( $action ) { $GLOBALS['nonce_checked'] = $action; }
function wp_unslash( $value ) { return $value; }
function wp_generate_uuid4() { static $id = 0; return 'slot-' . ++$id; }
function wp_safe_redirect( $url ) { $GLOBALS['redirect'] = $url; throw new Redirected(); }
function wp_die( $message ) { throw new Forbidden( $message ); }
function admin_url( $path ) { return '/wp-admin/' . $path; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $message, $domain = null ) { return $message; }
function esc_html__( $message, $domain = null ) { return esc_html( $message ); }
function esc_html_e( $message, $domain = null ) { echo esc_html( $message ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_attr( $value ); }
function wp_nonce_field( $action ) { echo '<input type="hidden" name="nonce">'; }
function selected( $value, $expected ) { if ( $value === $expected ) { echo 'selected="selected"'; } }

require dirname( __DIR__ ) . '/heating-schema-management.php';

function expect( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
}
function submit_slot( $input ) {
	$_POST = $input;
	try {
		Heating_Schema_Management::save_default_slot();
	} catch ( Redirected $redirect ) {
		return;
	}
	throw new Exception( 'Expected a redirect.' );
}

$account = md5( 'account-one' );
$zone = hash( 'sha256', 'device-1' ) . ':A';
$input = array( 'operation' => 'save', 'slot_id' => '', 'day' => '0', 'start' => '20:00', 'end' => '23:00', 'zone' => $zone );
submit_slot( $input );
$slots = $GLOBALS['options']['heating_schema_default_slots'];
expect( $slots[ $account ]['slot-1'] === array( 'day' => '0', 'start' => '20:00', 'end' => '23:00', 'zone' => $zone ), 'Weekly slot was not saved.' );
expect( 'heating_schema_save_default_slot' === $GLOBALS['nonce_checked'], 'Save must check the nonce.' );
expect( false !== strpos( $GLOBALS['redirect'], 'page=heating-schema-default-slots' ), 'Save must return to the slots page.' );

$input['slot_id'] = 'slot-1';
$input['day'] = '6';
$input['end'] = '01:00';
$input['zone'] = hash( 'sha256', 'device-1' ) . ':B';
submit_slot( $input );
$saved = $GLOBALS['options']['heating_schema_default_slots'];
expect( '6' === $saved[ $account ]['slot-1']['day'] && '01:00' === $saved[ $account ]['slot-1']['end'], 'Editing and overnight slots must be saved.' );

foreach ( array(
	array( 'start' => '24:00' ),
	array( 'end' => '20:00' ),
	array( 'day' => '7' ),
	array( 'zone' => hash( 'sha256', 'other-device' ) . ':B' ),
	array( 'start' => array( '20:00' ) ),
	array( 'slot_id' => 'missing' ),
	array( 'slot_id' => array() ),
) as $invalid ) {
	submit_slot( array_merge( $input, $invalid ) );
	expect( 'error' === $GLOBALS['notice']['type'] && $saved === $GLOBALS['options']['heating_schema_default_slots'], 'Invalid input must not change saved slots.' );
}

$GLOBALS['options']['heating_schema_credentials']['username'] = 'account-two';
$input['slot_id'] = '';
submit_slot( $input );
expect( isset( $GLOBALS['options']['heating_schema_default_slots'][ md5( 'account-two' ) ]['slot-2'] ), 'Accounts must have separate slots.' );
expect( $saved[ $account ] === $GLOBALS['options']['heating_schema_default_slots'][ $account ], 'Saving another account must preserve existing slots.' );

$GLOBALS['options']['heating_schema_credentials']['username'] = 'account-one';
$input['slot_id'] = '';
submit_slot( $input );
expect( isset( $GLOBALS['options']['heating_schema_default_slots'][ $account ]['slot-1'], $GLOBALS['options']['heating_schema_default_slots'][ $account ]['slot-3'] ), 'An account must support multiple time slots.' );
$GLOBALS['options']['heating_schema_zone_names'] = array( $account => array( 'device-1' => array( 'B' => 'Living room' ) ) );
ob_start();
Heating_Schema_Management::render_default_slots_page();
$html = ob_get_clean();
expect( false !== strpos( $html, 'House — Living room' ) && false !== strpos( $html, 'value="01:00"' ) && false !== strpos( $html, 'Delete time slot' ), 'The page must display saved slots and custom zone names.' );
expect( false !== strpos( $html, 'Saving a time slot does not change the thermostat' ), 'The page must explain that saving slots does not control the thermostat.' );
expect( false !== strpos( $html, '<h2>Add a time slot</h2>' ) && false !== strpos( $html, '<h2>Saved time slots</h2>' ) && strpos( $html, '<h2>Add a time slot</h2>' ) < strpos( $html, '<h2>Saved time slots</h2>' ), 'The add form must appear above the saved slots.' );

$GLOBALS['fail_update'] = true;
submit_slot( array( 'operation' => 'delete', 'slot_id' => 'slot-1' ) );
expect( 'error' === $GLOBALS['notice']['type'] && isset( $GLOBALS['options']['heating_schema_default_slots'][ $account ]['slot-1'] ), 'Storage errors must be reported without removing the slot.' );
$GLOBALS['fail_update'] = false;
$GLOBALS['schema'] = false;
$GLOBALS['options']['heating_schema_credentials']['password'] = '';
ob_start();
Heating_Schema_Management::render_default_slots_page();
$html = ob_get_clean();
expect( false !== strpos( $html, 'Enter and save your Heating system username and password' ) && false !== strpos( $html, 'Delete time slot' ), 'Zone loading failures must be visible and saved slots remain removable.' );
submit_slot( array( 'operation' => 'delete', 'slot_id' => 'slot-1' ) );
expect( ! isset( $GLOBALS['options']['heating_schema_default_slots'][ $account ]['slot-1'] ) && isset( $GLOBALS['options']['heating_schema_default_slots'][ $account ]['slot-3'], $GLOBALS['options']['heating_schema_default_slots'][ md5( 'account-two' ) ]['slot-2'] ), 'Deleting must preserve other slots and accounts and work without the device.' );

$GLOBALS['options']['heating_schema_default_slots'] = 'invalid';
ob_start();
Heating_Schema_Management::render_default_slots_page();
$html = ob_get_clean();
expect( false !== strpos( $html, 'Could not read the saved time slots.' ), 'Invalid storage must not look like an empty list.' );

$GLOBALS['can_edit'] = false;
try {
	submit_slot( $input );
	expect( false, 'Users without permission must not save slots.' );
} catch ( Forbidden $error ) {}

echo "Default time slot checks passed.\n";
