<?php

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$device_key = hash( 'sha256', 'device-1' );
$account    = md5( 'account-one' );

// Tomorrow is Saturday 2 January 2027 (weekday 5).
$GLOBALS['options'] = array(
	'heating_schema_credentials'   => array( 'username' => 'account-one', 'password' => 'secret', 'booking_integration' => '1' ),
	'heating_schema_defaults'      => array(
		'before_start'        => 30,
		'before_end'          => 15,
		'temperatures'        => array( $account => array( $device_key => array( 'A' => '20.0', 'B' => '18.0' ) ) ),
		'closed_temperatures' => array( $account => array( $device_key => array( 'A' => '12.0' ) ) ),
	),
	'heating_schema_default_slots' => array(
		$account => array(
			// Friday overnight slot that ends on Saturday.
			'one'   => array( 'day' => '4', 'start' => '22:00', 'end' => '01:00', 'zone' => $device_key . ':A' ),
			'two'   => array( 'day' => '5', 'start' => '10:00', 'end' => '12:00', 'zone' => $device_key . ':A' ),
			// Starts just after midnight on Sunday, so pre-heating begins on Saturday.
			'three' => array( 'day' => '6', 'start' => '00:10', 'end' => '01:00', 'zone' => $device_key . ':A' ),
		),
	),
);

class Simple_Booking_System {}
class WP_Error {
	private $message;
	public function __construct( $code, $message ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
class Fake_WPDB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $rows = array();
	public $arguments = array();
	public $sql = '';
	public function prepare( $sql, ...$arguments ) { $this->sql = $sql; $this->arguments = $arguments; return $sql; }
	public function get_results( $sql ) { return $this->rows; }
}

function add_action( $hook, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['scheduled'][ $hook ] ) ? $GLOBALS['scheduled'][ $hook ] : false; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['scheduled'][ $hook ] = $time; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['scheduled'][ $hook ] ); }
function wp_date( $format, $timestamp ) { return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new DateTimeZone( 'Europe/Amsterdam' ) )->format( $format ); }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; return true; }
function delete_transient( $key ) {}
function is_email( $email ) { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function sanitize_text_field( $value ) { return trim( $value ); }
function add_settings_error( $setting, $code, $message ) { $GLOBALS['settings_errors'][] = $code; }
function wp_mail( $to, $subject, $message ) { $GLOBALS['mails'][] = compact( 'to', 'subject', 'message' ); return true; }
function add_query_arg( $data, $url ) { return $url . '?' . http_build_query( $data ); }
function wp_remote_get( $url, $args ) {
	parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
	$GLOBALS['writes'][] = array( $query['name1'], $query['value1'] );
	return array( 'body' => '<r><setMultiDeviceAttributes2Response><retCode>' . $GLOBALS['return_code'] . '</retCode></setMultiDeviceAttributes2Response></r>' );
}
function get_option( $name, $default = false ) { return isset( $GLOBALS['options'][ $name ] ) ? $GLOBALS['options'][ $name ] : $default; }
function set_transient( $key, $value, $expiration ) {}
function current_user_can( $capability ) { return empty( $GLOBALS['forbidden'] ); }
function check_admin_referer( $action ) { $GLOBALS['nonce_checked'] = $action; }
function wp_safe_redirect( $url ) { throw new RuntimeException( $url ); }
function wp_die( $message ) { throw new LogicException( $message ); }
function wp_nonce_field( $action ) {}
function esc_js( $value ) { return addslashes( $value ); }
function current_datetime() { return new DateTimeImmutable( '2027-01-01 14:00', new DateTimeZone( 'Europe/Amsterdam' ) ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $message, $domain = null ) { return $message; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $message, $domain = null ) { return esc_html( $message ); }
function esc_html_e( $message, $domain = null ) { echo esc_html( $message ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_html( $value ); }
function admin_url( $path ) { return '/wp-admin/' . $path; }
function wp_unslash( $value ) { return $value; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_remote_post( $url, $args ) {
	if ( false !== strpos( $url, '/sessions' ) ) {
		return array( 'body' => '{"userId":"1","securityToken":"token"}' );
	}
	if ( false !== strpos( $url, 'getDeviceList' ) ) {
		return array( 'body' => '<r><getDeviceListResponse><devList><devId>device-1</devId><devName>House</devName></devList></getDeviceListResponse></r>' );
	}
	// Saturday zone A: 07:00 at 19.5 degrees.
	$program = '7' . '0' . chr( 19 + 48 ) . '5';
	return array( 'body' => '<r><getDeviceAttributesWithValuesResponse><attrList><name>A04</name><value></value></attrList><attrList><name>A05</name><value>' . $program . '</value></attrList><attrList><name>B05</name><value></value></attrList></getDeviceAttributesWithValuesResponse></r>' );
}
function wp_remote_retrieve_response_code( $response ) { return 200; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function get_transient( $key ) { return false; }

require dirname( __DIR__ ) . '/heating-schema-management.php';

function expect( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
}
function sync_page() {
	ob_start();
	Heating_Schema_Management::render_sync_page();
	return ob_get_clean();
}
function tables( $html ) {
	preg_match_all( '/<tbody>(.*?)<\/tbody>/s', $html, $bodies );
	return array_map(
		static function ( $body ) {
			preg_match_all( '/<td>(.*?)<\/td>\s*<td>(.*?)&deg;<\/td>/s', $body, $cells );
			return array_map( null, $cells[1], $cells[2] );
		},
		$bodies[1]
	);
}

$GLOBALS['wpdb'] = new Fake_WPDB();
// 11:00–14:00 UTC is 12:00–15:00 local time, directly after the default slot.
$GLOBALS['wpdb']->rows = array( (object) array( 'starts_at' => '2027-01-02 11:00:00', 'ends_at' => '2027-01-02 14:00:00' ) );

$html   = sync_page();
$tables = tables( $html );
expect( array( array( '07:00', '19.5' ) ) === $tables[0], 'The current programme for tomorrow must be shown first.' );
expect(
	array( array( '00:00', '20.0' ), array( '00:45', '12.0' ), array( '09:30', '20.0' ), array( '14:45', '12.0' ), array( '23:40', '20.0' ) ) === $tables[1],
	'New values must combine default slots and bookings and apply the offsets: ' . json_encode( $tables[1] )
);
expect( 8 === count( $tables ) && false !== strpos( $html, 'Set the default open and closed temperatures' ), 'A zone without both temperatures must not get a proposal.' );
expect( 7 === substr_count( $html, 'class="heating-schema-calendar-day"' ) && strpos( $html, '02-01' ) < strpos( $html, '08-01' ), 'The calendar must show seven days starting tomorrow.' );
// Friday 8 January only has the overnight default slot, which belongs to that weekday.
expect( array( array( '00:00', '12.0' ), array( '21:30', '20.0' ) ) === $tables[7], 'Each day must use its own default slots: ' . json_encode( $tables[7] ) );
expect( false !== strpos( $html, '12:00–15:00 (booking system)' ), 'Booking system slots must be shown in local time for every zone.' );
expect( false === strpos( $GLOBALS['wpdb']->sql, 'sbs_bookings' ), 'Slots without a booking must count too.' );
// The last query is for the seventh day.
expect( array( '2027-01-06 23:00:00', '2027-01-09 23:00:00' ) === $GLOBALS['wpdb']->arguments, 'Bookings must be queried by UTC boundaries for each day.' );

$GLOBALS['options']['heating_schema_credentials']['booking_integration'] = '0';
$html = sync_page();
expect( false === strpos( $html, '(booking system)' ) && false !== strpos( $html, 'booking system slots are not included' ), 'A disabled integration must ignore the booking system and say so.' );

$GLOBALS['options']['heating_schema_credentials']['booking_integration'] = '1';

// Friday 15 January: one day only, with that weekday's default slot.
$_GET['sync_date'] = '2027-01-15';
$html = sync_page();
expect( 1 === substr_count( $html, 'class="heating-schema-calendar-day"' ) && false !== strpos( $html, 'Current values (Friday)' ), 'A selected date must show only that day and compare its weekday.' );
expect( array( array( array( '00:00', '12.0' ), array( '21:30', '20.0' ) ) ) === tables( $html ), 'A selected date must use that date.' );
foreach ( array( '2027-02-31', 'tomorrow', array( '2027-01-15' ) ) as $invalid ) {
	$_GET['sync_date'] = $invalid;
	expect( 7 === substr_count( sync_page(), 'class="heating-schema-calendar-day"' ), 'An invalid date must fall back to the week.' );
}
unset( $_GET['sync_date'] );

$GLOBALS['wpdb']->last_error = 'broken';
$html = sync_page();
expect( false !== strpos( $html, 'Could not read the booking system slots.' ) && array() === tables( $html ), 'A database error must not look like a closed day.' );

$GLOBALS['wpdb']->last_error = '';
$GLOBALS['wpdb']->rows       = array();
$hook                        = 'heating_schema_nightly_sync_run';
$GLOBALS['writes']           = array();
$GLOBALS['mails']            = array();
$GLOBALS['return_code']      = '0';

Heating_Schema_Management::run_nightly_sync();
expect( array() === $GLOBALS['writes'], 'A disabled sync must not write to the thermostat.' );

$settings = Heating_Schema_Management::sanitize_nightly_settings( array( 'enabled' => '1', 'success_emails' => ' a@example.com;b@example.com; ', 'failure_emails' => 'c@example.com' ) );
expect( 'a@example.com; b@example.com' === $settings['success_emails'], 'Multiple addresses must be accepted.' );
$GLOBALS['options']['heating_schema_nightly_sync'] = $settings;
expect( $settings === Heating_Schema_Management::sanitize_nightly_settings( array( 'failure_emails' => 'not-an-address' ) ), 'An invalid address must keep the old settings.' );

Heating_Schema_Management::maybe_schedule_nightly_sync();
expect( '2027-01-01 23:45' === wp_date( 'Y-m-d H:i', $GLOBALS['scheduled'][ $hook ] ), 'The sync must be scheduled at 23:45 local time.' );

// Zone A can be written; zone B has no closed temperature.
Heating_Schema_Management::run_nightly_sync();
$encode = static function ( $points ) {
	$program = '';
	foreach ( $points as $point ) {
		foreach ( $point as $value ) {
			$program .= chr( $value + 48 );
		}
	}
	return str_pad( $program, 24, '0' );
};
// Saturday 2 January: overnight slot until 00:45, 09:30–11:45 and pre-heating for Sunday at 23:40.
$expected = $encode( array( array( 0, 0, 20, 0 ), array( 0, 45, 12, 0 ), array( 9, 30, 20, 0 ), array( 11, 45, 12, 0 ), array( 23, 40, 20, 0 ) ) );
expect( array( array( 'A05', $expected ) ) === $GLOBALS['writes'], 'Only tomorrow of the complete zone must be written.' );
$mail = $GLOBALS['mails'][0];
expect( array( 'c@example.com' ) === $mail['to'] && false !== strpos( $mail['subject'], 'failed' ) && false !== strpos( $mail['message'], 'Temperatures not set.' ), 'A skipped zone must be reported to the failure addresses.' );

$GLOBALS['options']['heating_schema_defaults']['closed_temperatures'][ $account ][ $device_key ]['B'] = '12.0';
Heating_Schema_Management::run_nightly_sync();
expect( array( 'a@example.com', 'b@example.com' ) === $GLOBALS['mails'][1]['to'] && false !== strpos( $GLOBALS['mails'][1]['subject'], 'succeeded' ) && $GLOBALS['options']['heating_schema_last_sync']['success'], 'A complete sync must report success to the success addresses.' );

$GLOBALS['return_code'] = '1';
Heating_Schema_Management::run_nightly_sync();
expect( false !== strpos( $GLOBALS['mails'][2]['message'], 'rejected' ), 'A rejected write must be reported.' );
$GLOBALS['return_code'] = '0';

$GLOBALS['options']['heating_schema_nightly_sync']['success_emails'] = '';
Heating_Schema_Management::run_nightly_sync();
expect( 3 === count( $GLOBALS['mails'] ), 'An empty success field must send no success email.' );

// Four openings need nine points, so the shortest gaps are bridged.
$GLOBALS['options']['heating_schema_default_slots'][ $account ] = array();
foreach ( array( array( '08:00', '09:00' ), array( '10:00', '11:00' ), array( '15:00', '16:00' ), array( '20:00', '21:00' ) ) as $index => $times ) {
	$GLOBALS['options']['heating_schema_default_slots'][ $account ][ $index ] = array( 'day' => '5', 'start' => $times[0], 'end' => $times[1], 'zone' => $device_key . ':A' );
}
$GLOBALS['writes'] = array();
Heating_Schema_Management::run_nightly_sync();
$expected = $encode( array( array( 0, 0, 12, 0 ), array( 7, 30, 20, 0 ), array( 15, 45, 12, 0 ), array( 19, 30, 20, 0 ), array( 20, 45, 12, 0 ) ) );
expect( array( 'A05', $expected ) === $GLOBALS['writes'][0], 'More than six points must bridge the shortest gaps.' );

// Manual sync works with the nightly sync off.
$GLOBALS['options']['heating_schema_nightly_sync']['enabled'] = false;
$sync_now = static function ( $day ) {
	$_POST['day']      = $day;
	$GLOBALS['writes'] = array();
	try {
		Heating_Schema_Management::sync_now();
	} catch ( RuntimeException $redirect ) {
		return array_column( $GLOBALS['writes'], 0 );
	}
};
expect( in_array( 'A04', $sync_now( 'today' ), true ), 'Sync today must write today\'s programme.' );
expect( 'heating_schema_sync_now' === $GLOBALS['nonce_checked'], 'Manual sync must verify the nonce.' );
expect( in_array( 'A05', $sync_now( 'tomorrow' ), true ), 'Sync tomorrow must write tomorrow\'s programme.' );
expect( array() === $sync_now( 'yesterday' ), 'An unknown day must not write.' );
$GLOBALS['forbidden'] = true;
try {
	$sync_now( 'today' );
	expect( false, 'Users without permission must be refused.' );
} catch ( LogicException $refused ) {
	expect( array() === $GLOBALS['writes'], 'Refused users must not write.' );
}
$GLOBALS['forbidden']                                         = false;
$GLOBALS['options']['heating_schema_nightly_sync']['enabled'] = true;

$GLOBALS['wpdb']->last_error = 'broken';
expect( array() === $GLOBALS['writes'], 'Nothing may be written when the booking system cannot be read.' );

echo "Sync preview checks passed.\n";
