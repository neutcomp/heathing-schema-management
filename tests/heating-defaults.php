<?php

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['options'] = array(
	'heating_schema_credentials' => array( 'username' => 'account-one', 'password' => 'secret' ),
);
$GLOBALS['settings_errors'] = array();
$GLOBALS['schema'] = array(
	'devices' => array(
		array(
			'id'    => 'device-1',
			'name'  => 'House',
			'zones' => array(
				array( 'prefix' => 'A', 'name' => 'Zone 1' ),
				array( 'prefix' => 'B', 'name' => 'Zone 2' ),
			),
		),
	),
);

class WP_Error {
	private $message;
	public function __construct( $code, $message ) {
		$this->message = $message;
	}
	public function get_error_message() {
		return $this->message;
	}
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function register_deactivation_hook( $file, $callback ) {}
function get_option( $name, $default = false ) {
	return isset( $GLOBALS['options'][ $name ] ) ? $GLOBALS['options'][ $name ] : $default;
}
function get_transient( $key ) {
	return 0 === strpos( $key, 'heating_schema_schema_' ) ? $GLOBALS['schema'] : false;
}
function add_settings_error( $setting, $code, $message ) {
	$GLOBALS['settings_errors'][] = $code;
}
function __( $message, $domain = null ) { return $message; }
function esc_html__( $message, $domain = null ) { return esc_html( $message ); }
function esc_html_e( $message, $domain = null ) { echo esc_html( $message ); }
function esc_attr_e( $message, $domain = null ) { echo esc_attr( $message ); }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return esc_attr( $value ); }
function current_user_can( $capability ) { return true; }
function get_current_user_id() { return 1; }
function admin_url( $path ) { return '/wp-admin/' . $path; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function settings_fields( $group ) { echo '<input name="option_page" value="' . esc_attr( $group ) . '">'; }
function submit_button( $label ) { echo '<button>' . esc_html( $label ) . '</button>'; }
function wp_register_style( $handle, $src, $deps, $version ) {}
function wp_enqueue_style( $handle ) { $GLOBALS['enqueued_styles'][] = $handle; }
function wp_add_inline_style( $handle, $css ) { $GLOBALS['inline_styles'][ $handle ] = $css; }

require dirname( __DIR__ ) . '/heating-schema-management.php';

function expect( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
}

$account = md5( 'account-one' );
$device  = hash( 'sha256', 'device-1' );
$input   = array(
	'before_start' => '30',
	'before_end'   => '15',
	'temperatures' => array(
		$account => array(
			$device => array( 'A' => '20.5', 'B' => '0' ),
		),
	),
);
$saved = Heating_Schema_Management::sanitize_defaults( $input );
expect( 30 === $saved['before_start'] && 15 === $saved['before_end'], 'Offsets were not saved in minutes.' );
expect( '20.5' === $saved['temperatures'][ $account ][ $device ]['A'] && '0.0' === $saved['temperatures'][ $account ][ $device ]['B'], 'Zone temperatures were not saved.' );
expect( $saved === Heating_Schema_Management::sanitize_defaults( $saved ), 'Initial option save must tolerate being sanitized twice.' );

$GLOBALS['options']['heating_schema_defaults'] = $saved;
$input['temperatures'][ $account ][ $device ] = array( 'A' => '' );
$cleared = Heating_Schema_Management::sanitize_defaults( $input );
expect( ! isset( $cleared['temperatures'][ $account ][ $device ]['A'] ) && '0.0' === $cleared['temperatures'][ $account ][ $device ]['B'], 'Clearing a zone must preserve other zones.' );
$offsets_only = Heating_Schema_Management::sanitize_defaults( array( 'before_start' => '0', 'before_end' => '5' ) );
expect( $saved['temperatures'] === $offsets_only['temperatures'], 'Saving without available zones must preserve temperatures.' );

foreach ( array( '-1', '1.5', (string) PHP_INT_MAX . '0', '', array() ) as $invalid ) {
	$bad = $input;
	$bad['before_start'] = $invalid;
	expect( $saved === Heating_Schema_Management::sanitize_defaults( $bad ), 'Invalid minutes changed saved settings.' );
}
foreach ( array( '50.1', '-1', '20.55', 'abc', array() ) as $invalid ) {
	$bad = $input;
	$bad['temperatures'][ $account ][ $device ]['A'] = $invalid;
	expect( $saved === Heating_Schema_Management::sanitize_defaults( $bad ), 'Invalid temperature changed saved settings.' );
}
expect( count( $GLOBALS['settings_errors'] ) >= 10, 'Invalid inputs must report errors.' );

$GLOBALS['options']['heating_schema_credentials']['username'] = 'account-two';
$other_account = md5( 'account-two' );
$input['temperatures'] = array( $other_account => array( $device => array( 'A' => '18' ) ) );
$separate = Heating_Schema_Management::sanitize_defaults( $input );
expect( '20.5' === $separate['temperatures'][ $account ][ $device ]['A'] && '18.0' === $separate['temperatures'][ $other_account ][ $device ]['A'], 'Account temperatures must remain separate.' );

$GLOBALS['options']['heating_schema_credentials']['username'] = 'account-one';
$closed_input = array(
	'before_start'        => '30',
	'before_end'          => '15',
	'temperatures'        => array( $account => array( $device => array( 'A' => '20.5', 'B' => '0' ) ) ),
	'closed_temperatures' => array( $account => array( $device => array( 'A' => '14.5', 'B' => '0' ) ) ),
);
$with_closed = Heating_Schema_Management::sanitize_defaults( $closed_input );
expect( $saved['temperatures'] === $with_closed['temperatures'], 'Existing open temperatures must be preserved.' );
expect( '14.5' === $with_closed['closed_temperatures'][ $account ][ $device ]['A'] && '0.0' === $with_closed['closed_temperatures'][ $account ][ $device ]['B'], 'Closed temperatures must be saved independently.' );
expect( $with_closed === Heating_Schema_Management::sanitize_defaults( $with_closed ), 'Saving both temperatures must tolerate being sanitized twice.' );
$GLOBALS['options']['heating_schema_defaults'] = $with_closed;
$closed_input['closed_temperatures'][ $account ][ $device ]['A'] = '';
$cleared_closed = Heating_Schema_Management::sanitize_defaults( $closed_input );
expect( ! isset( $cleared_closed['closed_temperatures'][ $account ][ $device ]['A'] ) && '20.5' === $cleared_closed['temperatures'][ $account ][ $device ]['A'] && '0.0' === $cleared_closed['closed_temperatures'][ $account ][ $device ]['B'], 'Clearing a closed temperature must preserve the open temperature and other zones.' );
$closed_input['closed_temperatures'][ $account ][ $device ]['A'] = '50.1';
$error_count = count( $GLOBALS['settings_errors'] );
expect( $with_closed === Heating_Schema_Management::sanitize_defaults( $closed_input ) && count( $GLOBALS['settings_errors'] ) > $error_count, 'Invalid closed temperatures must be rejected with an error.' );
$offsets_only = Heating_Schema_Management::sanitize_defaults( array( 'before_start' => '0', 'before_end' => '5' ) );
expect( $with_closed['closed_temperatures'] === $offsets_only['closed_temperatures'], 'Saving without available zones must preserve closed temperatures.' );

$GLOBALS['options']['heating_schema_credentials']['username'] = 'account-two';
$closed_input['closed_temperatures'] = array( $other_account => array( $device => array( 'A' => '12' ) ) );
unset( $closed_input['temperatures'] );
$separate_closed = Heating_Schema_Management::sanitize_defaults( $closed_input );
expect( '14.5' === $separate_closed['closed_temperatures'][ $account ][ $device ]['A'] && '12.0' === $separate_closed['closed_temperatures'][ $other_account ][ $device ]['A'], 'Closed temperatures must remain separate per account.' );

$GLOBALS['options']['heating_schema_credentials']['username'] = 'account-one';
$GLOBALS['options']['heating_schema_zone_names'] = array( $account => array( 'device-1' => array( 'A' => 'Living room' ) ) );
$_GET['tab'] = 'defaults';
ob_start();
Heating_Schema_Management::render_settings_page();
$html = ob_get_clean();
expect( false !== strpos( $html, 'House — Living room' ) && false !== strpos( $html, 'House — Zone 2' ), 'All available zones must be displayed with their saved names.' );
expect( false !== strpos( $html, '[temperatures][' . $account . '][' . $device . '][A]" value="20.5"' ), 'The saved zone temperature must be displayed.' );
expect( false !== strpos( $html, '[closed_temperatures][' . $account . '][' . $device . '][A]" value="14.5"' ), 'The saved closed temperature must be displayed.' );
expect( 2 === substr_count( $html, 'Default open temperature</label>' ) && 2 === substr_count( $html, 'Default closed temperature</label>' ), 'Both temperatures must be labelled for each zone.' );
expect( 2 === substr_count( $html, 'class="heating-schema-temperature-zone"' ) && 4 === substr_count( $html, 'class="heating-schema-temperature-row"' ), 'All zone temperature fields must use the aligned layout.' );
expect( false === strpos( $html, 'Test connection' ), 'The defaults tab must not display the account form.' );

Heating_Schema_Management::enqueue_schema_styles( 'settings_page_heating-schema-settings' );
expect( in_array( 'heating-schema-defaults', $GLOBALS['enqueued_styles'], true ) && isset( $GLOBALS['inline_styles']['heating-schema-defaults'] ), 'The defaults layout styles must load on the settings page.' );

$GLOBALS['schema'] = false;
$GLOBALS['options']['heating_schema_credentials']['password'] = '';
ob_start();
Heating_Schema_Management::render_settings_page();
$html = ob_get_clean();
expect( false !== strpos( $html, 'Enter and save your Heating system username and password' ), 'Zone loading failures must be visible.' );

echo "Heating defaults checks passed.\n";
