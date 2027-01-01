<?php
/**
 * Plugin Name: Heating schema management
 * Description: Manage weekly heating programmes.
 * Version: 0.1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Heating schema management
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: heating-schema-management
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Heating_Schema_Management {
	const OPTION_NAME        = 'heating_schema_credentials';
	const SCHEMA_CAPABILITY  = 'edit_pages';
	const SCHEMA_PAGE_SLUG   = 'heating-schema-schema';
	const SLOTS_PAGE_SLUG    = 'heating-schema-default-slots';
	const SETTINGS_PAGE_SLUG = 'heating-schema-settings';
	const SYNC_PAGE_SLUG     = 'heating-schema-sync';
	const NIGHTLY_OPTION     = 'heating_schema_nightly_sync';
	const NIGHTLY_HOOK       = 'heating_schema_nightly_sync_run';
	const LAST_SYNC_OPTION   = 'heating_schema_last_sync';
	const TEST_ACTION        = 'heating_schema_test_connection';
	const SCHEMA_ACTION      = 'heating_schema_refresh_schema';
	const AUTO_LOAD_ACTION   = 'heating_schema_load_schema';
	const PRESENCE_ACTION    = 'heating_schema_schema_presence';
	const UPDATE_ACTION      = 'heating_schema_update_zone_schedule';
	const RENAME_ZONE_ACTION = 'heating_schema_rename_zone';
	const ZONE_NAMES_OPTION  = 'heating_schema_zone_names';
	const DEFAULTS_OPTION    = 'heating_schema_defaults';
	const SLOTS_OPTION       = 'heating_schema_default_slots';
	const SLOTS_ACTION       = 'heating_schema_save_default_slot';
	const SYNC_ACTION        = 'heating_schema_sync_now';
	const API_HOST           = 'https://sal-emea-p01-api.arrayent.com';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_schema_styles' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( __CLASS__, 'test_connection' ) );
		add_action( 'admin_post_' . self::SCHEMA_ACTION, array( __CLASS__, 'refresh_schema' ) );
		add_action( 'wp_ajax_' . self::AUTO_LOAD_ACTION, array( __CLASS__, 'auto_load_schema' ) );
		add_action( 'wp_ajax_' . self::PRESENCE_ACTION, array( __CLASS__, 'update_schema_presence' ) );
		add_action( 'admin_post_' . self::UPDATE_ACTION, array( __CLASS__, 'update_zone_schedule' ) );
		add_action( 'admin_post_' . self::RENAME_ZONE_ACTION, array( __CLASS__, 'rename_zone' ) );
		add_action( 'admin_post_' . self::SLOTS_ACTION, array( __CLASS__, 'save_default_slot' ) );
		add_action( 'admin_post_' . self::SYNC_ACTION, array( __CLASS__, 'sync_now' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule_nightly_sync' ) );
		add_action( self::NIGHTLY_HOOK, array( __CLASS__, 'run_nightly_sync' ) );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::NIGHTLY_HOOK );
	}

	private static function get_nightly_settings() {
		$settings = get_option( self::NIGHTLY_OPTION, array() );
		return array(
			'enabled'        => is_array( $settings ) && ! empty( $settings['enabled'] ),
			'success_emails' => is_array( $settings ) && isset( $settings['success_emails'] ) ? (string) $settings['success_emails'] : '',
			'failure_emails' => is_array( $settings ) && isset( $settings['failure_emails'] ) ? (string) $settings['failure_emails'] : '',
		);
	}

	private static function split_emails( $emails ) {
		return array_values( array_filter( array_map( 'trim', explode( ';', $emails ) ), 'strlen' ) );
	}

	public static function sanitize_nightly_settings( $input ) {
		$input  = is_array( $input ) ? $input : array();
		$result = array( 'enabled' => ! empty( $input['enabled'] ) );
		foreach ( array( 'success_emails', 'failure_emails' ) as $key ) {
			$emails = self::split_emails( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : '' );
			foreach ( $emails as $email ) {
				if ( ! is_email( $email ) ) {
					add_settings_error( self::NIGHTLY_OPTION, 'invalid_email', __( 'The nightly sync settings were not saved. Enter valid email addresses, separated by a semicolon (;).', 'heating-schema-management' ) );
					return self::get_nightly_settings();
				}
			}
			$result[ $key ] = implode( '; ', $emails );
		}
		return $result;
	}

	public static function render_nightly_enabled_field() {
		$settings = self::get_nightly_settings();
		?>
<label>
    <input type="checkbox" name="<?php echo esc_attr( self::NIGHTLY_OPTION ); ?>[enabled]" value="1" <?php checked( $settings['enabled'] ); ?>>
    <?php esc_html_e( 'Every night at 23:45, write the values for the next day to the thermostat', 'heating-schema-management' ); ?>
</label>
<p class="description"><?php esc_html_e( 'This replaces the programme of that weekday for every zone, including manual changes. Check the preview on the Sync page first.', 'heating-schema-management' ); ?></p>
		<?php
	}

	public static function render_nightly_emails_field( $args ) {
		$settings = self::get_nightly_settings();
		?>
<input type="text" class="regular-text" name="<?php echo esc_attr( self::NIGHTLY_OPTION . '[' . $args['key'] . ']' ); ?>" value="<?php echo esc_attr( $settings[ $args['key'] ] ); ?>">
<p class="description"><?php esc_html_e( 'Separate multiple email addresses with a semicolon (;). Leave empty to send no email.', 'heating-schema-management' ); ?></p>
		<?php
	}

	private static function next_nightly_sync_time() {
		$now  = current_datetime();
		$next = $now->setTime( 23, 45, 0 );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' );
		}
		return $next->getTimestamp();
	}

	// Single events are rescheduled each time, so 23:45 stays correct across daylight saving changes.
	public static function maybe_schedule_nightly_sync() {
		$settings  = self::get_nightly_settings();
		$scheduled = wp_next_scheduled( self::NIGHTLY_HOOK );
		if ( $settings['enabled'] && ! $scheduled ) {
			wp_schedule_single_event( self::next_nightly_sync_time(), self::NIGHTLY_HOOK );
		} elseif ( ! $settings['enabled'] && $scheduled ) {
			wp_clear_scheduled_hook( self::NIGHTLY_HOOK );
		}
	}

	public static function run_nightly_sync() {
		$settings = self::get_nightly_settings();
		if ( ! $settings['enabled'] ) {
			return;
		}
		self::maybe_schedule_nightly_sync();

		// WP-Cron can run late. Twelve hours ahead still targets the intended day after midnight.
		self::run_sync( current_datetime()->modify( '+12 hours' )->setTime( 0, 0, 0 ) );
	}

	public static function sync_now() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to update heating schedules.', 'heating-schema-management' ) );
		}
		check_admin_referer( self::SYNC_ACTION );

		$day = isset( $_POST['day'] ) ? wp_unslash( $_POST['day'] ) : '';
		if ( in_array( $day, array( 'today', 'tomorrow' ), true ) ) {
			$date = current_datetime()->setTime( 0, 0, 0 );
			self::run_sync( 'today' === $day ? $date : $date->modify( '+1 day' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SYNC_PAGE_SLUG ) );
		exit;
	}

	private static function run_sync( $date ) {
		$settings = self::get_nightly_settings();
		$result   = self::sync_day( $date );

		$emails = self::split_emails( $settings[ $result['success'] ? 'success_emails' : 'failure_emails' ] );
		if ( ! empty( $emails ) ) {
			$subject = $result['success']
				/* translators: %s is a date. */
				? __( 'Heating sync for %s succeeded', 'heating-schema-management' )
				/* translators: %s is a date. */
				: __( 'Heating sync for %s failed', 'heating-schema-management' );
			if ( ! wp_mail( $emails, sprintf( $subject, $date->format( 'd-m-Y' ) ), implode( "\n", $result['lines'] ) ) ) {
				$result['lines'][] = __( 'The result email could not be sent.', 'heating-schema-management' );
			}
		}

		update_option(
			self::LAST_SYNC_OPTION,
			array(
				'ran_at'  => current_datetime()->format( 'd-m-Y H:i' ),
				'date'    => $date->format( 'd-m-Y' ),
				'success' => $result['success'],
				'lines'   => $result['lines'],
			),
			false
		);
	}

	private static function sync_day( $date ) {
		$fail      = static function ( $message ) {
			return array( 'success' => false, 'lines' => array( $message ) );
		};
		$account   = self::zone_names_account_key();
		$all_slots = get_option( self::SLOTS_OPTION, array() );
		if ( ! is_array( $all_slots ) || ( isset( $all_slots[ $account ] ) && ! is_array( $all_slots[ $account ] ) ) ) {
			return $fail( __( 'Could not read the saved time slots.', 'heating-schema-management' ) );
		}
		$bookings = self::get_booking_openings( $date );
		if ( is_wp_error( $bookings ) ) {
			return $fail( $bookings->get_error_message() );
		}
		$schema = self::retrieve_schema();
		if ( is_wp_error( $schema ) ) {
			return $fail( $schema->get_error_message() );
		}
		$auth = self::authenticate( self::get_credentials() );
		if ( is_wp_error( $auth ) ) {
			return $fail( $auth->get_error_message() );
		}

		$defaults = get_option( self::DEFAULTS_OPTION, array() );
		$defaults = is_array( $defaults ) ? $defaults : array();
		$slots    = isset( $all_slots[ $account ] ) ? $all_slots[ $account ] : array();
		$weekday  = (int) $date->format( 'N' ) - 1;
		$success  = true;
		$lines    = array();
		if ( ! self::is_booking_integration_enabled() ) {
			$lines[] = __( 'The booking integration is not active, so booking system slots are not included.', 'heating-schema-management' );
		}

		$zones = self::get_sync_zones( $schema, $defaults, $account );
		foreach ( $zones as $zone ) {
			$attribute = $zone['prefix'] . sprintf( '%02d', $weekday );
			$error     = null;
			$points    = array();
			$bridged   = 0;
			if ( 2 !== count( $zone['temperatures'] ) ) {
				$error = __( 'Temperatures not set.', 'heating-schema-management' );
			} elseif ( ! in_array( $attribute, array_column( $zone['days'], 'attribute' ), true ) ) {
				$error = __( 'The thermostat has no programme for this day.', 'heating-schema-management' );
			} else {
				$openings = array_merge( self::get_default_slot_openings( $slots, $zone['slot_key'], $weekday ), $bookings );
				$points   = self::build_heating_points( $openings, isset( $defaults['before_start'] ) ? (int) $defaults['before_start'] : 0, isset( $defaults['before_end'] ) ? (int) $defaults['before_end'] : 0, $zone['temperatures'][0], $zone['temperatures'][1], $bridged );
				$encoded  = self::encode_heating_program(
					array_map(
						static function ( $point ) {
							return array( 'time' => $point['time'], 'temperature' => (int) round( (float) $point['temperature'] * 10 ) );
						},
						$points
					)
				);
				// A point of 0° at 00:00 would end the programme, so verify it reads back unchanged.
				if ( self::decode_heating_program( $encoded ) !== $points ) {
					$error = __( 'These values cannot be stored on the thermostat.', 'heating-schema-management' );
				} else {
					$written = self::write_programs( $auth, $zone['device_id'], array( $attribute => $encoded ) );
					$error   = is_wp_error( $written ) ? $written->get_error_message() : null;
				}
			}

			if ( null !== $error ) {
				$success = false;
				$lines[] = $zone['name'] . ': ' . $error;
				continue;
			}
			$values = array();
			foreach ( $points as $point ) {
				$values[] = $point['time'] . ' ' . $point['temperature'] . '°';
			}
			$lines[] = $zone['name'] . ': ' . implode( ', ', $values ) . ( $bridged ? ' — ' . __( 'Short closed periods are heated through to fit six points.', 'heating-schema-management' ) : '' );
		}
		delete_transient( self::schema_cache_key() );

		if ( empty( $zones ) ) {
			return $fail( __( 'No heating zones are available for this account.', 'heating-schema-management' ) );
		}
		return array( 'success' => $success, 'lines' => $lines );
	}

	private static function get_sync_zones( $schema, $defaults, $account ) {
		$zones = array();
		foreach ( $schema['devices'] as $device ) {
			$device_key = hash( 'sha256', $device['id'] );
			foreach ( $device['zones'] as $zone ) {
				$temperatures = array();
				foreach ( array( 'temperatures', 'closed_temperatures' ) as $key ) {
					if ( isset( $defaults[ $key ][ $account ][ $device_key ][ $zone['prefix'] ] ) ) {
						$temperatures[] = $defaults[ $key ][ $account ][ $device_key ][ $zone['prefix'] ];
					}
				}
				$zones[] = array(
					'name'         => $device['name'] . ' — ' . self::get_zone_name( $device['id'], $zone['prefix'], $zone['name'] ),
					'device_id'    => $device['id'],
					'prefix'       => $zone['prefix'],
					'days'         => $zone['days'],
					'slot_key'     => $device_key . ':' . $zone['prefix'],
					'temperatures' => $temperatures,
				);
			}
		}
		return $zones;
	}

	private static function render_nightly_status() {
		$settings = self::get_nightly_settings();
		$next     = $settings['enabled'] ? wp_next_scheduled( self::NIGHTLY_HOOK ) : false;
		$last     = get_option( self::LAST_SYNC_OPTION, array() );
		echo '<p><strong>' . esc_html( $next ? sprintf( /* translators: %s is a date and time. */ __( 'Next automatic sync: %s', 'heating-schema-management' ), wp_date( 'd-m-Y H:i', $next ) ) : __( 'The automatic nightly sync is off. Turn it on under Settings → Heating schema.', 'heating-schema-management' ) ) . '</strong></p>';
		if ( ! is_array( $last ) || empty( $last['lines'] ) ) {
			return;
		}
		$title = $last['success']
			/* translators: 1: date that was synced, 2: date and time of the run. */
			? __( 'Last sync for %1$s succeeded (%2$s).', 'heating-schema-management' )
			/* translators: 1: date that was synced, 2: date and time of the run. */
			: __( 'Last sync for %1$s failed (%2$s).', 'heating-schema-management' );
		echo '<div class="notice inline ' . ( $last['success'] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( sprintf( $title, $last['date'], $last['ran_at'] ) ) . '<br>' . implode( '<br>', array_map( 'esc_html', $last['lines'] ) ) . '</p></div>';
	}

	public static function load_textdomain() {
		load_plugin_textdomain(
			'heating-schema-management',
			false,
			dirname( plugin_basename( __FILE__ ) ) . '/languages'
		);
	}

	public static function add_settings_page() {
		$heater_icon = 'data:image/svg+xml;base64,' . base64_encode(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" d="M3 2h2v3h2V2h2v3h2V2h2v3h2V2h2v3h1v12h-2v-3H4v3H2V5h1V2zm1 5v5h12V7H4zm2 1h2v3H6V8zm4 0h2v3h-2V8zm4 0h2v3h-2V8z"/></svg>'
		);
		add_menu_page(
			__( 'Heating schema', 'heating-schema-management' ),
			__( 'Heating schema', 'heating-schema-management' ),
			self::SCHEMA_CAPABILITY,
			self::SCHEMA_PAGE_SLUG,
			array( __CLASS__, 'render_schema_page' ),
			$heater_icon,
			58
		);
		add_submenu_page(
			self::SCHEMA_PAGE_SLUG,
			__( 'Schema', 'heating-schema-management' ),
			__( 'Schema', 'heating-schema-management' ),
			self::SCHEMA_CAPABILITY,
			self::SCHEMA_PAGE_SLUG,
			array( __CLASS__, 'render_schema_page' )
		);
		add_submenu_page(
			self::SCHEMA_PAGE_SLUG,
			__( 'Default time slots', 'heating-schema-management' ),
			__( 'Default time slots', 'heating-schema-management' ),
			self::SCHEMA_CAPABILITY,
			self::SLOTS_PAGE_SLUG,
			array( __CLASS__, 'render_default_slots_page' )
		);
		add_submenu_page(
			self::SCHEMA_PAGE_SLUG,
			__( 'Sync', 'heating-schema-management' ),
			__( 'Sync', 'heating-schema-management' ),
			self::SCHEMA_CAPABILITY,
			self::SYNC_PAGE_SLUG,
			array( __CLASS__, 'render_sync_page' )
		);

		add_options_page(
			__( 'Heating schema', 'heating-schema-management' ),
			__( 'Heating schema', 'heating-schema-management' ),
			'manage_options',
			self::SETTINGS_PAGE_SLUG,
			array( __CLASS__, 'render_settings_page' )
		);
	}

	public static function enqueue_schema_styles( $hook_suffix ) {
		if ( 'settings_page_' . self::SETTINGS_PAGE_SLUG === $hook_suffix ) {
			wp_register_style( 'heating-schema-defaults', false, array(), '0.1.0' );
			wp_enqueue_style( 'heating-schema-defaults' );
			wp_add_inline_style(
				'heating-schema-defaults',
				'.heating-schema-temperature-zone{margin:20px 0}.heating-schema-temperature-zone legend{font-weight:600}.heating-schema-temperature-row{display:grid;grid-template-columns:minmax(0,20rem) 6rem;align-items:center;gap:12px;max-width:28rem;margin:10px 0}.heating-schema-temperature-row input[type=number]{width:100%;min-width:0}@media(max-width:480px){.heating-schema-temperature-row{grid-template-columns:1fr;gap:4px}.heating-schema-temperature-row input[type=number]{width:6rem}}'
			);
			return;
		}
		// The submenu hook prefix is the translated parent menu title, so only match the end.
		$sync_suffix = '_page_' . self::SYNC_PAGE_SLUG;
		if ( substr( $hook_suffix, -strlen( $sync_suffix ) ) === $sync_suffix ) {
			wp_register_style( 'heating-schema-sync', false, array(), '0.1.0' );
			wp_enqueue_style( 'heating-schema-sync' );
			wp_add_inline_style(
				'heating-schema-sync',
				'.heating-schema-calendar{display:grid;grid-template-columns:repeat(7,minmax(150px,1fr));gap:8px;overflow-x:auto;align-items:start}.heating-schema-calendar-day{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:0 8px 8px}.heating-schema-calendar-day h3{margin:0 -8px;padding:8px;background:#f0f0f1;border-bottom:1px solid #c3c4c7;text-align:center}.heating-schema-calendar-day h3 span{font-weight:400;color:#50575e}.heating-schema-calendar-day h4{margin:12px 0 6px}.heating-schema-calendar-warning{color:#b32d2e}.heating-schema-calendar-single{grid-template-columns:minmax(0,49rem)}.heating-schema-current-zones,.heating-schema-calendar-single .heating-schema-calendar-zones{display:flex;flex-wrap:wrap;gap:0 16px;align-items:flex-start}.heating-schema-current-zones>div,.heating-schema-calendar-single .heating-schema-calendar-zones>div{flex:1 1 15rem;max-width:24rem}@media(max-width:782px){.heating-schema-calendar{grid-template-columns:1fr}}'
			);
			return;
		}
		if ( 'toplevel_page_' . self::SCHEMA_PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_register_style( 'heating-schema-schema', false, array(), '0.1.0' );
		wp_enqueue_style( 'heating-schema-schema' );
		wp_add_inline_style(
			'heating-schema-schema',
			'.heating-schema-intro{max-width:760px;color:#50575e}.heating-schema-presence{max-width:760px}.heating-schema-loading{display:flex;align-items:center;gap:6px;margin-top:16px}.heating-schema-progress-overlay{position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;background:rgba(255,255,255,.82)}.heating-schema-progress-message{display:flex;align-items:center;gap:8px;padding:16px 20px;background:#fff;border:1px solid #c3c4c7;border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.15);font-size:14px}.heating-schema-device{margin:28px 0 36px}.heating-schema-zone{margin:20px 0 28px}.heating-schema-days{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px;max-width:1100px}.heating-schema-day{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px 16px;box-shadow:0 1px 2px rgba(0,0,0,.04)}.heating-schema-day h4{margin:0 0 12px;font-size:14px}.heating-schema-raw{margin-top:12px;color:#646970}.heating-schema-raw code{white-space:normal;overflow-wrap:anywhere}.heating-schema-warning{color:#b32d2e}.heating-schema-editor{margin-top:16px;padding:12px 16px;border:1px solid #c3c4c7;background:#fff;max-width:1100px}.heating-schema-editor summary{cursor:pointer;font-weight:600}.heating-schema-editor .heating-schema-days{margin-top:12px}.heating-schema-edit-row{display:flex;align-items:center;gap:8px;margin:6px 0}.heating-schema-booking-warning{background:#fcf0f1;border-left:4px solid #d63638;padding:4px 8px;color:#8a2424}.heating-schema-edit-row label{display:flex;align-items:center;gap:4px}.heating-schema-edit-row input[type=time]{width:115px}.heating-schema-edit-row input[type=number]{width:90px}@media(max-width:600px){.heating-schema-days{grid-template-columns:1fr}.heating-schema-edit-row{flex-wrap:wrap}}'
		);

		wp_register_script( 'heating-schema-schema', false, array(), '0.1.0', true );
		wp_enqueue_script( 'heating-schema-schema' );
		wp_localize_script(
			'heating-schema-schema',
			'heatingSchemaSchema',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'action'    => self::AUTO_LOAD_ACTION,
				'nonce'     => wp_create_nonce( self::AUTO_LOAD_ACTION ),
				'loadError' => __( 'Could not load the heating schema. Use “Refresh schema” to try again.', 'heating-schema-management' ),
				'savingMessage' => __( 'Saving the heating schedule… Please wait.', 'heating-schema-management' ),
				'presenceAction' => self::PRESENCE_ACTION,
				'presenceNonce'  => wp_create_nonce( self::PRESENCE_ACTION ),
				'presenceMessage' => __( 'Another user is also on this page. Coordinate before saving changes to avoid overwriting their edits.', 'heating-schema-management' ),
				'presenceError'   => __( 'Could not check whether another user is on this page. Please reload the page to try again.', 'heating-schema-management' ),
			)
		);
		wp_add_inline_script(
			'heating-schema-schema',
			'(function() {
				document.addEventListener("DOMContentLoaded", function() {
					var panel = document.querySelector("[data-heating-auto-load]");
					if (!panel) {
						return;
					}

					var loading = panel.querySelector(".heating-schema-loading");
					var error = panel.querySelector(".heating-schema-warning");
					var body = new URLSearchParams({ action: heatingSchemaSchema.action, nonce: heatingSchemaSchema.nonce });

					fetch(heatingSchemaSchema.ajaxUrl, {
						method: "POST",
						credentials: "same-origin",
						headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
						body: body.toString()
					}).then(function(response) {
						return response.json().then(function(payload) {
							if (!response.ok || !payload.success) {
								throw new Error(payload.data && payload.data.message ? payload.data.message : heatingSchemaSchema.loadError);
							}
							return payload;
						});
					}).then(function() {
						window.location.reload();
					}).catch(function(exception) {
						loading.hidden = true;
						error.textContent = exception.message || heatingSchemaSchema.loadError;
						error.hidden = false;
					});
				});

				document.addEventListener("DOMContentLoaded", function() {
					var notice = document.querySelector("[data-heating-presence]");
					if (!notice) {
						return;
					}

					var message = notice.querySelector("p");
					var checking = false;
					var checkPresence = function() {
						if (checking) {
							return;
						}
						checking = true;

						var body = new URLSearchParams({
							action: heatingSchemaSchema.presenceAction,
							nonce: heatingSchemaSchema.presenceNonce
						});
						fetch(heatingSchemaSchema.ajaxUrl, {
							method: "POST",
							credentials: "same-origin",
							headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
							body: body.toString()
						}).then(function(response) {
							return response.json().then(function(payload) {
								if (!response.ok || !payload.success) {
									throw new Error(heatingSchemaSchema.presenceError);
								}
								return payload;
							});
						}).then(function(payload) {
							notice.hidden = !payload.data.otherUserActive;
							notice.classList.remove("notice-error");
							notice.classList.toggle("notice-warning", payload.data.otherUserActive);
							if (payload.data.otherUserActive) {
								message.textContent = heatingSchemaSchema.presenceMessage;
							}
						}).catch(function() {
							notice.hidden = false;
							notice.classList.remove("notice-warning");
							notice.classList.add("notice-error");
							message.textContent = heatingSchemaSchema.presenceError;
						}).then(function() {
							checking = false;
						});
					};

					checkPresence();
					window.setInterval(checkPresence, 30000);
				});

				document.addEventListener("submit", function(event) {
					var form = event.target;
					if (!form.matches("form[data-heating-progress]")) {
						return;
					}
					if (form.dataset.heatingSubmitting === "true") {
						event.preventDefault();
						return;
					}

					form.dataset.heatingSubmitting = "true";
					var overlay = document.createElement("div");
					overlay.className = "heating-schema-progress-overlay";
					overlay.setAttribute("role", "status");
					overlay.setAttribute("aria-live", "polite");
					var message = document.createElement("div");
					message.className = "heating-schema-progress-message";
					var spinner = document.createElement("span");
					spinner.className = "spinner is-active";
					spinner.setAttribute("aria-hidden", "true");
					var text = document.createElement("span");
					text.textContent = heatingSchemaSchema.savingMessage;
					message.appendChild(spinner);
					message.appendChild(text);
					overlay.appendChild(message);
					document.body.appendChild(overlay);
				});
			})();'
		);
	}

	public static function register_settings() {
		register_setting(
			'heating_schema_settings',
			self::OPTION_NAME,
			array( 'sanitize_callback' => array( __CLASS__, 'sanitize_credentials' ) )
		);
		register_setting(
			'heating_schema_settings',
			self::NIGHTLY_OPTION,
			array( 'sanitize_callback' => array( __CLASS__, 'sanitize_nightly_settings' ) )
		);
		register_setting(
			'heating_schema_defaults',
			self::DEFAULTS_OPTION,
			array( 'sanitize_callback' => array( __CLASS__, 'sanitize_defaults' ) )
		);

		add_settings_section(
			'heating_schema_account',
			__( 'Heating system account', 'heating-schema-management' ),
			array( __CLASS__, 'render_section_description' ),
			self::SETTINGS_PAGE_SLUG
		);

		add_settings_field(
			'heating_schema_username',
			__( 'Username', 'heating-schema-management' ),
			array( __CLASS__, 'render_username_field' ),
			self::SETTINGS_PAGE_SLUG,
			'heating_schema_account'
		);

		add_settings_field(
			'heating_schema_password',
			__( 'Password', 'heating-schema-management' ),
			array( __CLASS__, 'render_password_field' ),
			self::SETTINGS_PAGE_SLUG,
			'heating_schema_account'
		);

		add_settings_field(
			'heating_schema_booking_integration',
			__( 'Booking integration', 'heating-schema-management' ),
			array( __CLASS__, 'render_booking_integration_field' ),
			self::SETTINGS_PAGE_SLUG,
			'heating_schema_account'
		);

		add_settings_section(
			'heating_schema_nightly',
			__( 'Nightly sync', 'heating-schema-management' ),
			'__return_false',
			self::SETTINGS_PAGE_SLUG
		);
		add_settings_field(
			'heating_schema_nightly_enabled',
			__( 'Automatic sync', 'heating-schema-management' ),
			array( __CLASS__, 'render_nightly_enabled_field' ),
			self::SETTINGS_PAGE_SLUG,
			'heating_schema_nightly'
		);
		foreach (
			array(
				'success_emails' => __( 'Email successful syncs to', 'heating-schema-management' ),
				'failure_emails' => __( 'Email failed syncs to', 'heating-schema-management' ),
			) as $key => $label
		) {
			add_settings_field(
				'heating_schema_nightly_' . $key,
				$label,
				array( __CLASS__, 'render_nightly_emails_field' ),
				self::SETTINGS_PAGE_SLUG,
				'heating_schema_nightly',
				array( 'key' => $key )
			);
		}
	}

	public static function sanitize_defaults( $input ) {
		$old = get_option( self::DEFAULTS_OPTION, array() );
		if ( ! is_array( $old ) ) {
			$old = array();
		}
		if ( ! is_array( $input ) ) {
			add_settings_error( self::DEFAULTS_OPTION, 'invalid_defaults', __( 'The heating defaults could not be saved. Check the values and try again.', 'heating-schema-management' ) );
			return $old;
		}

		$defaults = $old;
		foreach ( array( 'before_start', 'before_end' ) as $key ) {
			$value = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
			$normalized = ltrim( $value, '0' );
			if ( ! preg_match( '/^\d+$/D', $value ) || strlen( $normalized ) > strlen( (string) PHP_INT_MAX ) || ( strlen( $normalized ) === strlen( (string) PHP_INT_MAX ) && strcmp( $normalized, (string) PHP_INT_MAX ) > 0 ) ) {
				add_settings_error( self::DEFAULTS_OPTION, 'invalid_time', __( 'Enter a non-negative whole number of minutes for both times.', 'heating-schema-management' ) );
				return $old;
			}
			$defaults[ $key ] = (int) $value;
		}

		foreach ( array( 'temperatures', 'closed_temperatures' ) as $temperature_key ) {
			if ( ! isset( $input[ $temperature_key ] ) ) {
				continue;
			}
			$account_key = self::zone_names_account_key();
			if ( ! is_array( $input[ $temperature_key ] ) || ! isset( $input[ $temperature_key ][ $account_key ] ) || ! is_array( $input[ $temperature_key ][ $account_key ] ) ) {
				add_settings_error( self::DEFAULTS_OPTION, 'invalid_temperature', __( 'Enter temperatures from 0 to 50 in increments of 0.1, or leave them blank.', 'heating-schema-management' ) );
				return $old;
			}
			if ( ! isset( $defaults[ $temperature_key ] ) || ! is_array( $defaults[ $temperature_key ] ) ) {
				$defaults[ $temperature_key ] = array();
			}
			if ( ! isset( $defaults[ $temperature_key ][ $account_key ] ) || ! is_array( $defaults[ $temperature_key ][ $account_key ] ) ) {
				$defaults[ $temperature_key ][ $account_key ] = array();
			}
			foreach ( $input[ $temperature_key ][ $account_key ] as $device_key => $zones ) {
				if ( ! is_string( $device_key ) || ! preg_match( '/^[a-f0-9]{64}$/D', $device_key ) || ! is_array( $zones ) ) {
					add_settings_error( self::DEFAULTS_OPTION, 'invalid_temperature', __( 'Enter temperatures from 0 to 50 in increments of 0.1, or leave them blank.', 'heating-schema-management' ) );
					return $old;
				}
				if ( ! isset( $defaults[ $temperature_key ][ $account_key ][ $device_key ] ) || ! is_array( $defaults[ $temperature_key ][ $account_key ][ $device_key ] ) ) {
					$defaults[ $temperature_key ][ $account_key ][ $device_key ] = array();
				}
				foreach ( $zones as $prefix => $temperature ) {
					if ( ! in_array( $prefix, array( 'A', 'B' ), true ) || ! is_scalar( $temperature ) || ( '' !== (string) $temperature && ( ! preg_match( '/^(?:\d{1,2})(?:\.\d)?$/D', (string) $temperature ) || (float) $temperature > 50 ) ) ) {
						add_settings_error( self::DEFAULTS_OPTION, 'invalid_temperature', __( 'Enter temperatures from 0 to 50 in increments of 0.1, or leave them blank.', 'heating-schema-management' ) );
						return $old;
					}
					if ( '' === (string) $temperature ) {
						unset( $defaults[ $temperature_key ][ $account_key ][ $device_key ][ $prefix ] );
					} else {
						$defaults[ $temperature_key ][ $account_key ][ $device_key ][ $prefix ] = number_format( (float) $temperature, 1, '.', '' );
					}
				}
			}
		}

		return $defaults;
	}

	public static function sanitize_credentials( $input ) {
		$old = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $old ) ) {
			$old = array();
		}
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$password = isset( $input['password'] ) ? (string) $input['password'] : '';
		if ( ! empty( $input['clear_password'] ) ) {
			$password = '';
		} elseif ( '' === $password && isset( $old['password'] ) ) {
			$password = (string) $old['password'];
		}

		$booking_integration = isset( $old['booking_integration'] ) && '1' === (string) $old['booking_integration'];
		if ( ! array_key_exists( 'booking_integration', $input ) && isset( $old['reminder_integration'] ) ) {
			$booking_integration = '1' === (string) $old['reminder_integration'];
		}
		if ( array_key_exists( 'booking_integration', $input ) ) {
			$booking_integration = '1' === (string) $input['booking_integration'];
		}

		return array(
			'username'             => isset( $input['username'] ) ? sanitize_text_field( $input['username'] ) : '',
			'password'             => $password,
			'booking_integration'  => $booking_integration ? '1' : '0',
		);
	}

	public static function render_section_description() {
		echo '<p>' . esc_html__( 'Credentials are stored in this WordPress site and sent to the Heating API only when you test the connection.', 'heating-schema-management' ) . '</p>';
		echo '<p>' . esc_html__( 'This uses the unofficial iT500 API authentication flow. The password is MD5-hashed as required by that protocol; this is not a general-purpose password security measure.', 'heating-schema-management' ) . '</p>';
	}

	public static function render_username_field() {
		$credentials = self::get_credentials();
		printf(
			'<input type="text" class="regular-text" autocomplete="username" name="%1$s[username]" value="%2$s">',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $credentials['username'] )
		);
	}

	public static function render_password_field() {
		$credentials = self::get_credentials();
		?>
<input type="password" class="regular-text" autocomplete="new-password"
    name="<?php echo esc_attr( self::OPTION_NAME ); ?>[password]" value="">
<p class="description">
    <?php
			echo ! empty( $credentials['password'] )
				? esc_html__( 'A password is saved. Leave this blank to keep it, or select the checkbox below to clear it.', 'heating-schema-management' )
				: esc_html__( 'No password is saved.', 'heating-schema-management' );
			?>
</p>
<label>
    <input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[clear_password]" value="1">
    <?php esc_html_e( 'Clear the saved password', 'heating-schema-management' ); ?>
</label>
<?php
	}

	public static function render_booking_integration_field() {
		$options = get_option( self::OPTION_NAME, array() );
		$enabled = is_array( $options ) && (
			! empty( $options['booking_integration'] )
			|| ( ! isset( $options['booking_integration'] ) && ! empty( $options['reminder_integration'] ) )
		);
		?>
<input type="hidden" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[booking_integration]" value="0">
<label>
    <input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[booking_integration]" value="1"
        <?php checked( $enabled ); ?>>
    <?php esc_html_e( 'Enable integration with Simple Booking System', 'heating-schema-management' ); ?>
</label>
<p class="description">
    <?php esc_html_e( 'Highlight schedule periods in red when a booked appointment falls within them and the heating target is 14°C or lower. Past bookings are ignored.', 'heating-schema-management' ); ?>
    <?php if ( ! self::is_booking_plugin_active() ) : ?>
        <br>
        <?php esc_html_e( 'Simple Booking System is not active, so this setting has no effect until it is activated.', 'heating-schema-management' ); ?>
    <?php endif; ?>
</p>
<?php
	}

	private static function get_manual_url() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$manual = 0 === strpos( $locale, 'nl' )
			? 'handleiding-heating-schema-management-nl.pdf'
			: 'heating-schema-management-manual-en.pdf';

		return plugins_url( 'assets/manuals/' . $manual, __FILE__ );
	}

	private static function render_manual_settings() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$is_dutch = 0 === strpos( $locale, 'nl' );
		?>
<h2><?php echo $is_dutch ? esc_html__( 'Handleiding', 'heating-schema-management' ) : esc_html__( 'Manual', 'heating-schema-management' ); ?></h2>
<p><?php echo $is_dutch
	? esc_html__( 'Download of bekijk de handleiding voor deze WordPress-taal.', 'heating-schema-management' )
	: esc_html__( 'Download or view the manual for this WordPress language.', 'heating-schema-management' ); ?></p>
<p><a class="button button-primary" href="<?php echo esc_url( self::get_manual_url() ); ?>" target="_blank" rel="noopener">
    <?php echo $is_dutch ? esc_html__( 'Handleiding downloaden', 'heating-schema-management' ) : esc_html__( 'Download manual', 'heating-schema-management' ); ?>
</a></p>
		<?php
	}

	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) && in_array( $_GET['tab'], array( 'defaults', 'manual' ), true )
			? sanitize_key( $_GET['tab'] )
			: 'account';
		$manual_locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$is_dutch_manual = 0 === strpos( $manual_locale, 'nl' );
		?>
<div class="wrap">
    <h1><?php esc_html_e( 'Heating schema', 'heating-schema-management' ); ?></h1>
    <?php self::render_connection_notice(); ?>
    <nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Heating schema settings', 'heating-schema-management' ); ?>">
        <a class="nav-tab <?php echo 'account' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE_SLUG ) ); ?>" <?php echo 'account' === $tab ? 'aria-current="page"' : ''; ?>><?php esc_html_e( 'Account', 'heating-schema-management' ); ?></a>
        <a class="nav-tab <?php echo 'defaults' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE_SLUG . '&tab=defaults' ) ); ?>" <?php echo 'defaults' === $tab ? 'aria-current="page"' : ''; ?>><?php esc_html_e( 'Heating defaults', 'heating-schema-management' ); ?></a>
        <a class="nav-tab <?php echo 'manual' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE_SLUG . '&tab=manual' ) ); ?>" <?php echo 'manual' === $tab ? 'aria-current="page"' : ''; ?>><?php echo $is_dutch_manual ? esc_html__( 'Handleiding', 'heating-schema-management' ) : esc_html__( 'Manual', 'heating-schema-management' ); ?></a>
    </nav>
    <?php if ( 'manual' === $tab ) : ?>
        <?php self::render_manual_settings(); ?>
    <?php elseif ( 'defaults' === $tab ) : ?>
        <?php self::render_defaults_settings(); ?>
    <?php else : ?>
    <form action="options.php" method="post">
        <?php
				settings_fields( 'heating_schema_settings' );
				do_settings_sections( self::SETTINGS_PAGE_SLUG );
				submit_button( __( 'Save settings', 'heating-schema-management' ) );
				?>
    </form>
    <hr>
    <h2><?php esc_html_e( 'Connection test', 'heating-schema-management' ); ?></h2>
    <p><?php esc_html_e( 'Save your credentials before testing. This checks authentication only and does not change any heating settings.', 'heating-schema-management' ); ?>
    </p>
    <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
        <input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_ACTION ); ?>">
        <?php wp_nonce_field( self::TEST_ACTION ); ?>
        <?php submit_button( __( 'Test connection', 'heating-schema-management' ), 'secondary', 'submit', false ); ?>
    </form>
    <?php endif; ?>
</div>
<?php
	}

	private static function render_defaults_settings() {
		$defaults = get_option( self::DEFAULTS_OPTION, array() );
		if ( ! is_array( $defaults ) ) {
			$defaults = array();
		}
		$schema = get_transient( self::schema_cache_key() );
		if ( ! is_array( $schema ) || ! isset( $schema['devices'] ) || ! is_array( $schema['devices'] ) ) {
			$schema = self::retrieve_schema();
		}
		$account_key = self::zone_names_account_key();
		?>
    <p><?php esc_html_e( 'Saving here does not change the thermostat. These values are used by the Sync page and the automatic nightly sync.', 'heating-schema-management' ); ?></p>
    <form action="options.php" method="post">
        <?php settings_fields( 'heating_schema_defaults' ); ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="heating-before-start"><?php esc_html_e( 'Time before start time (minutes)', 'heating-schema-management' ); ?></label></th>
                <td><input id="heating-before-start" type="number" min="0" step="1" required name="<?php echo esc_attr( self::DEFAULTS_OPTION ); ?>[before_start]" value="<?php echo esc_attr( isset( $defaults['before_start'] ) ? $defaults['before_start'] : 0 ); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="heating-before-end"><?php esc_html_e( 'Time before end time (minutes)', 'heating-schema-management' ); ?></label></th>
                <td><input id="heating-before-end" type="number" min="0" step="1" required name="<?php echo esc_attr( self::DEFAULTS_OPTION ); ?>[before_end]" value="<?php echo esc_attr( isset( $defaults['before_end'] ) ? $defaults['before_end'] : 0 ); ?>"></td>
            </tr>
        </table>
        <h2><?php esc_html_e( 'Default open and closed temperatures', 'heating-schema-management' ); ?></h2>
        <p><?php esc_html_e( 'Use the unit configured on your thermostat. Leave a temperature blank if it is not set.', 'heating-schema-management' ); ?></p>
        <?php if ( is_wp_error( $schema ) ) : ?>
            <div class="notice notice-error inline"><p><?php echo esc_html( $schema->get_error_message() ); ?></p></div>
        <?php else : ?>
            <?php $has_zones = false; ?>
            <?php foreach ( $schema['devices'] as $device ) : ?>
                <?php foreach ( $device['zones'] as $zone ) : ?>
                    <?php
					$has_zones  = true;
					$device_key = hash( 'sha256', $device['id'] );
					$prefix     = $zone['prefix'];
					?>
                    <fieldset class="heating-schema-temperature-zone">
                        <legend><?php echo esc_html( $device['name'] . ' — ' . self::get_zone_name( $device['id'], $prefix, $zone['name'] ) ); ?></legend>
                        <?php
						foreach ( array(
							'temperatures'        => __( 'Default open temperature', 'heating-schema-management' ),
							'closed_temperatures' => __( 'Default closed temperature', 'heating-schema-management' ),
						) as $temperature_key => $label ) :
							$temperature = isset( $defaults[ $temperature_key ][ $account_key ][ $device_key ][ $prefix ] ) ? $defaults[ $temperature_key ][ $account_key ][ $device_key ][ $prefix ] : '';
							$field_id    = 'heating-' . $temperature_key . '-' . $device_key . '-' . $prefix;
							?>
                        <p class="heating-schema-temperature-row">
                            <label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label>
                            <input id="<?php echo esc_attr( $field_id ); ?>" type="number" min="0" max="50" step="0.1" name="<?php echo esc_attr( self::DEFAULTS_OPTION ); ?>[<?php echo esc_attr( $temperature_key ); ?>][<?php echo esc_attr( $account_key ); ?>][<?php echo esc_attr( $device_key ); ?>][<?php echo esc_attr( $prefix ); ?>]" value="<?php echo esc_attr( $temperature ); ?>">
                        </p>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <?php if ( ! $has_zones ) : ?>
                <p><?php esc_html_e( 'No heating zones are available for this account.', 'heating-schema-management' ); ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php submit_button( __( 'Save settings', 'heating-schema-management' ) ); ?>
    </form>
<?php
	}

	private static function is_booking_plugin_active() {
		return class_exists( 'Simple_Booking_System' );
	}

	private static function is_booking_integration_enabled() {
		$options = get_option( self::OPTION_NAME, array() );
		return self::is_booking_plugin_active()
			&& is_array( $options )
			&& (
				! empty( $options['booking_integration'] )
				|| ( ! isset( $options['booking_integration'] ) && ! empty( $options['reminder_integration'] ) )
			);
	}

	private static function get_enabled_bookings() {
		if ( ! self::is_booking_integration_enabled() ) {
			return array();
		}

		global $wpdb;
		$today     = current_datetime()->setTime( 0, 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$slots_table = $wpdb->prefix . 'sbs_slots';
		$bookings_table = $wpdb->prefix . 'sbs_bookings';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT s.starts_at
				FROM {$slots_table} s
				INNER JOIN {$bookings_table} b ON b.slot_id = s.id
				WHERE s.starts_at >= %s
				ORDER BY s.starts_at ASC",
				$today
			)
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$bookings = array();
		foreach ( $rows as $row ) {
			$timestamp = strtotime( (string) $row->starts_at . ' UTC' );
			if ( false === $timestamp ) {
				continue;
			}
			$date = wp_date( 'Y-m-d', $timestamp );
			$time = wp_date( 'H:i', $timestamp );
			$bookings[] = array(
				'weekday' => (int) wp_date( 'N', $timestamp ) - 1,
				'time'    => $time,
			);
		}
		return $bookings;
	}

	private static function get_booking_highlights( $zone, $bookings ) {
		$slots_by_day = array();
		foreach ( $zone['days'] as $day ) {
			$day_index = (int) substr( $day['attribute'], -2 );
			$slots     = self::decode_heating_program( $day['value'] );
			if ( $day_index < 0 || $day_index > 6 || is_wp_error( $slots ) ) {
				continue;
			}
			$slots_by_day[ $day_index ] = $slots;
		}

		$highlights = array();
		foreach ( $bookings as $booking ) {
			$weekday       = $booking['weekday'];
			$booking_time  = $booking['time'];
			for ( $offset = 0; $offset < 7; $offset++ ) {
				$day_index = ( $weekday - $offset + 7 ) % 7;
				if ( empty( $slots_by_day[ $day_index ] ) ) {
					continue;
				}

				$slot_index = null;
				if ( 0 === $offset ) {
					foreach ( $slots_by_day[ $day_index ] as $index => $slot ) {
						if ( $slot['time'] <= $booking_time ) {
							$slot_index = $index;
						}
					}
					if ( null === $slot_index ) {
						continue;
					}
				} else {
					$slot_index = count( $slots_by_day[ $day_index ] ) - 1;
				}

				if ( (float) $slots_by_day[ $day_index ][ $slot_index ]['temperature'] <= 14 ) {
					$highlights[ $day_index ][ $slot_index ] = true;
				}
				break;
			}
		}

		return $highlights;
	}

	private static function default_slot_days() {
		return array(
			__( 'Monday', 'heating-schema-management' ),
			__( 'Tuesday', 'heating-schema-management' ),
			__( 'Wednesday', 'heating-schema-management' ),
			__( 'Thursday', 'heating-schema-management' ),
			__( 'Friday', 'heating-schema-management' ),
			__( 'Saturday', 'heating-schema-management' ),
			__( 'Sunday', 'heating-schema-management' ),
		);
	}

	private static function default_slot_zones() {
		$schema = get_transient( self::schema_cache_key() );
		if ( ! is_array( $schema ) || ! isset( $schema['devices'] ) || ! is_array( $schema['devices'] ) ) {
			$schema = self::retrieve_schema();
		}
		if ( is_wp_error( $schema ) ) {
			return $schema;
		}
		$zones = array();
		foreach ( $schema['devices'] as $device ) {
			foreach ( $device['zones'] as $zone ) {
				$key = hash( 'sha256', $device['id'] ) . ':' . $zone['prefix'];
				$zones[ $key ] = $device['name'] . ' — ' . self::get_zone_name( $device['id'], $zone['prefix'], $zone['name'] );
			}
		}
		return $zones;
	}

	public static function render_default_slots_page() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			return;
		}
		$all_slots = get_option( self::SLOTS_OPTION, array() );
		$account   = self::zone_names_account_key();
		if ( ! is_array( $all_slots ) || ( isset( $all_slots[ $account ] ) && ! is_array( $all_slots[ $account ] ) ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Default time slots', 'heating-schema-management' ) . '</h1><div class="notice notice-error"><p>' . esc_html__( 'Could not read the saved time slots.', 'heating-schema-management' ) . '</p></div></div>';
			return;
		}
		$slots     = isset( $all_slots[ $account ] ) ? $all_slots[ $account ] : array();
		$zones     = self::default_slot_zones();
		?>
<div class="wrap">
    <h1><?php esc_html_e( 'Default time slots', 'heating-schema-management' ); ?></h1>
    <p><?php esc_html_e( 'Saving a time slot does not change the thermostat. The time slots are used by the Sync page and the automatic nightly sync.', 'heating-schema-management' ); ?></p>
    <p><?php esc_html_e( 'An end time earlier than the start time means the slot ends the next day.', 'heating-schema-management' ); ?></p>
    <?php self::render_connection_notice(); ?>
    <?php if ( is_wp_error( $zones ) ) : ?>
        <div class="notice notice-error inline"><p><?php echo esc_html( $zones->get_error_message() ); ?></p></div>
        <?php $zones = array(); ?>
    <?php elseif ( empty( $zones ) ) : ?>
        <p><?php esc_html_e( 'No heating zones are available for this account.', 'heating-schema-management' ); ?></p>
    <?php endif; ?>
    <?php if ( ! empty( $zones ) ) : ?>
        <h2><?php esc_html_e( 'Add a time slot', 'heating-schema-management' ); ?></h2>
        <?php self::render_default_slot_form( '', array( 'day' => '0', 'start' => '', 'end' => '', 'zone' => '' ), $zones ); ?>
    <?php endif; ?>
    <h2><?php esc_html_e( 'Saved time slots', 'heating-schema-management' ); ?></h2>
    <?php if ( empty( $slots ) ) : ?>
        <p><?php esc_html_e( 'No default time slots have been saved.', 'heating-schema-management' ); ?></p>
    <?php else : ?>
        <?php foreach ( $slots as $id => $slot ) : ?>
            <?php self::render_default_slot_form( $id, $slot, $zones ); ?>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
		<?php
	}

	private static function render_default_slot_form( $id, $slot, $zones ) {
		$field_id = '' === $id ? 'new' : $id;
		?>
<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
    <input type="hidden" name="action" value="<?php echo esc_attr( self::SLOTS_ACTION ); ?>">
    <input type="hidden" name="slot_id" value="<?php echo esc_attr( $id ); ?>">
    <?php wp_nonce_field( self::SLOTS_ACTION ); ?>
    <p>
        <label for="<?php echo esc_attr( 'slot-day-' . $field_id ); ?>"><?php esc_html_e( 'Day', 'heating-schema-management' ); ?></label>
        <select id="<?php echo esc_attr( 'slot-day-' . $field_id ); ?>" name="day">
            <?php foreach ( self::default_slot_days() as $index => $day ) : ?>
                <option value="<?php echo esc_attr( $index ); ?>" <?php selected( (string) $slot['day'], (string) $index ); ?>><?php echo esc_html( $day ); ?></option>
            <?php endforeach; ?>
        </select>
        <label for="<?php echo esc_attr( 'slot-start-' . $field_id ); ?>"><?php esc_html_e( 'Start time', 'heating-schema-management' ); ?></label>
        <input id="<?php echo esc_attr( 'slot-start-' . $field_id ); ?>" type="time" name="start" required value="<?php echo esc_attr( $slot['start'] ); ?>">
        <label for="<?php echo esc_attr( 'slot-end-' . $field_id ); ?>"><?php esc_html_e( 'End time', 'heating-schema-management' ); ?></label>
        <input id="<?php echo esc_attr( 'slot-end-' . $field_id ); ?>" type="time" name="end" required value="<?php echo esc_attr( $slot['end'] ); ?>">
        <label for="<?php echo esc_attr( 'slot-zone-' . $field_id ); ?>"><?php esc_html_e( 'Zone', 'heating-schema-management' ); ?></label>
        <select id="<?php echo esc_attr( 'slot-zone-' . $field_id ); ?>" name="zone" required>
            <option value=""><?php esc_html_e( 'Select a zone', 'heating-schema-management' ); ?></option>
            <?php if ( '' !== $slot['zone'] && ! isset( $zones[ $slot['zone'] ] ) ) : ?>
                <option value="<?php echo esc_attr( $slot['zone'] ); ?>" selected><?php esc_html_e( 'Previously selected zone is unavailable', 'heating-schema-management' ); ?></option>
            <?php endif; ?>
            <?php foreach ( $zones as $key => $name ) : ?>
                <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $slot['zone'], $key ); ?>><?php echo esc_html( $name ); ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ( ! empty( $zones ) ) : ?>
            <button type="submit" class="button button-primary" name="operation" value="save"><?php echo esc_html( '' === $id ? __( 'Add time slot', 'heating-schema-management' ) : __( 'Save time slot', 'heating-schema-management' ) ); ?></button>
        <?php endif; ?>
        <?php if ( '' !== $id ) : ?>
            <button type="submit" class="button" name="operation" value="delete" formnovalidate><?php esc_html_e( 'Delete time slot', 'heating-schema-management' ); ?></button>
        <?php endif; ?>
    </p>
</form>
		<?php
	}

	public static function save_default_slot() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage default time slots.', 'heating-schema-management' ) );
		}
		check_admin_referer( self::SLOTS_ACTION );
		$input = wp_unslash( $_POST );
		$id = isset( $input['slot_id'] ) && is_string( $input['slot_id'] ) ? $input['slot_id'] : '';
		$operation = isset( $input['operation'] ) && is_string( $input['operation'] ) ? $input['operation'] : '';
		$all_slots = get_option( self::SLOTS_OPTION, array() );
		$account = self::zone_names_account_key();
		if ( ! is_array( $all_slots ) || ( isset( $all_slots[ $account ] ) && ! is_array( $all_slots[ $account ] ) ) ) {
			self::default_slot_result( 'error', __( 'Could not read the saved time slots.', 'heating-schema-management' ) );
		}
		$slots = isset( $all_slots[ $account ] ) ? $all_slots[ $account ] : array();
		if ( ! isset( $input['slot_id'] ) || ! is_string( $input['slot_id'] ) || ! in_array( $operation, array( 'save', 'delete' ), true ) || ( '' !== $id && ! isset( $slots[ $id ] ) ) || ( 'delete' === $operation && '' === $id ) ) {
			self::default_slot_result( 'error', __( 'This time slot is no longer available. Reload the page and try again.', 'heating-schema-management' ) );
		}

		if ( 'delete' === $operation ) {
			unset( $slots[ $id ] );
		} else {
			$zones = self::default_slot_zones();
			if ( is_wp_error( $zones ) ) {
				self::default_slot_result( 'error', $zones->get_error_message() );
			}
			$day = isset( $input['day'] ) && is_string( $input['day'] ) ? $input['day'] : '';
			$start = isset( $input['start'] ) && is_string( $input['start'] ) ? $input['start'] : '';
			$end = isset( $input['end'] ) && is_string( $input['end'] ) ? $input['end'] : '';
			$zone = isset( $input['zone'] ) && is_string( $input['zone'] ) ? $input['zone'] : '';
			if ( ! preg_match( '/^[0-6]$/D', $day ) || ! preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start ) || ! preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $end ) || $start === $end || ! isset( $zones[ $zone ] ) ) {
				self::default_slot_result( 'error', __( 'Select an available zone and day, and enter two different valid times.', 'heating-schema-management' ) );
			}
			if ( '' === $id ) {
				$id = wp_generate_uuid4();
			}
			$slots[ $id ] = array( 'day' => $day, 'start' => $start, 'end' => $end, 'zone' => $zone );
		}
		$updated = $all_slots;
		$updated[ $account ] = $slots;
		if ( $updated !== $all_slots && ! update_option( self::SLOTS_OPTION, $updated, false ) ) {
			self::default_slot_result( 'error', __( 'Could not save the default time slot. Please try again.', 'heating-schema-management' ) );
		}
		self::default_slot_result( 'success', 'delete' === $operation ? __( 'Default time slot deleted.', 'heating-schema-management' ) : __( 'Default time slot saved.', 'heating-schema-management' ) );
	}

	private static function default_slot_result( $type, $message ) {
		self::store_connection_result( $type, $message );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLOTS_PAGE_SLUG ) );
		exit;
	}

	public static function render_sync_page() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			return;
		}

		$tomorrow  = current_datetime()->setTime( 0, 0, 0 )->modify( '+1 day' );
		$requested = isset( $_GET['sync_date'] ) ? wp_unslash( $_GET['sync_date'] ) : '';
		$selected  = is_string( $requested ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $requested, $tomorrow->getTimezone() ) : false;
		// Reject dates that PHP would silently roll over, such as 31 February.
		if ( false !== $selected && $selected->format( 'Y-m-d' ) !== $requested ) {
			$selected = false;
		}
		$first     = false === $selected ? $tomorrow : $selected;
		$day_count = false === $selected ? 7 : 1;
		$weekday   = (int) $first->format( 'N' ) - 1;
		$days      = self::default_slot_days();
		$account   = self::zone_names_account_key();
		$all_slots = get_option( self::SLOTS_OPTION, array() );
		$defaults  = get_option( self::DEFAULTS_OPTION, array() );
		$defaults  = is_array( $defaults ) ? $defaults : array();
		$schema    = self::retrieve_schema();

		$error    = null;
		$week     = array();
		$bookings = array();
		for ( $offset = 0; $offset < $day_count; $offset++ ) {
			$week[ $offset ]     = $first->modify( "+{$offset} days" );
			$bookings[ $offset ] = self::get_booking_openings( $week[ $offset ] );
			if ( is_wp_error( $bookings[ $offset ] ) ) {
				$error = $bookings[ $offset ]->get_error_message();
				break;
			}
		}

		if ( is_wp_error( $schema ) ) {
			$error = $schema->get_error_message();
		} elseif ( ! is_array( $all_slots ) || ( isset( $all_slots[ $account ] ) && ! is_array( $all_slots[ $account ] ) ) ) {
			$error = __( 'Could not read the saved time slots.', 'heating-schema-management' );
		}

		$before_start = isset( $defaults['before_start'] ) ? (int) $defaults['before_start'] : 0;
		$before_end   = isset( $defaults['before_end'] ) ? (int) $defaults['before_end'] : 0;
		?>
<div class="wrap">
    <h1><?php esc_html_e( 'Sync', 'heating-schema-management' ); ?></h1>
    <?php if ( false === $selected ) : ?>
        <p><?php echo esc_html( sprintf( /* translators: 1: first date, 2: last date. */ __( 'Preview for %1$s to %2$s, starting tomorrow. This preview does not change the thermostat.', 'heating-schema-management' ), $first->format( 'd-m-Y' ), $first->modify( '+6 days' )->format( 'd-m-Y' ) ) ); ?></p>
    <?php else : ?>
        <p><?php echo esc_html( sprintf( /* translators: 1: weekday name, 2: date. */ __( 'Preview for %1$s %2$s. This preview does not change the thermostat.', 'heating-schema-management' ), $days[ $weekday ], $first->format( 'd-m-Y' ) ) ); ?></p>
    <?php endif; ?>
    <?php self::render_nightly_status(); ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'This replaces the programme of that weekday for every zone, including manual changes. Continue?', 'heating-schema-management' ) ); ?>');">
        <input type="hidden" name="action" value="<?php echo esc_attr( self::SYNC_ACTION ); ?>">
        <?php wp_nonce_field( self::SYNC_ACTION ); ?>
        <button type="submit" class="button button-primary" name="day" value="today"><?php esc_html_e( 'Sync today', 'heating-schema-management' ); ?></button>
        <button type="submit" class="button" name="day" value="tomorrow"><?php esc_html_e( 'Sync tomorrow', 'heating-schema-management' ); ?></button>
    </form>
    <p><?php echo esc_html( sprintf( /* translators: 1: minutes before opening, 2: minutes before closing. */ __( 'The club is open during default time slots and all slots planned in the booking system, booked or not. Heating switches to the open temperature %1$d minutes before opening and to the closed temperature %2$d minutes before closing.', 'heating-schema-management' ), $before_start, $before_end ) ); ?></p>
    <?php if ( ! self::is_booking_integration_enabled() ) : ?>
        <div class="notice notice-warning inline"><p><?php esc_html_e( 'The booking integration is not active, so booking system slots are not included.', 'heating-schema-management' ); ?></p></div>
    <?php endif; ?>
    <?php if ( null !== $error ) : ?>
        <div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
    <?php else : ?>
        <?php
			$slots = isset( $all_slots[ $account ] ) ? $all_slots[ $account ] : array();
			$zones = self::get_sync_zones( $schema, $defaults, $account );
			foreach ( $zones as $index => $zone ) {
				$zones[ $index ]['current'] = null;
				foreach ( $zone['days'] as $day ) {
					if ( $zone['prefix'] . sprintf( '%02d', $weekday ) === $day['attribute'] ) {
						$zones[ $index ]['current'] = self::decode_heating_program( $day['value'] );
					}
				}
			}
			?>
        <?php if ( empty( $zones ) ) : ?>
            <p><?php esc_html_e( 'No heating zones are available for this account.', 'heating-schema-management' ); ?></p>
        <?php else : ?>
            <h2><?php echo esc_html( sprintf( /* translators: %s is a weekday name. */ __( 'Current values (%s)', 'heating-schema-management' ), $days[ $weekday ] ) ); ?></h2>
            <div class="heating-schema-current-zones">
                <?php foreach ( $zones as $zone ) : ?>
                    <div>
                        <h3><?php echo esc_html( $zone['name'] ); ?></h3>
                        <?php if ( null === $zone['current'] || is_wp_error( $zone['current'] ) ) : ?>
                            <p><?php esc_html_e( 'The current programme for this day could not be read.', 'heating-schema-management' ); ?></p>
                        <?php else : ?>
                            <?php self::render_sync_points( $zone['current'] ); ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <h2><?php esc_html_e( 'New values', 'heating-schema-management' ); ?></h2>
            <form action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::SYNC_PAGE_SLUG ); ?>">
                <p>
                    <label for="heating-sync-date"><?php esc_html_e( 'Date', 'heating-schema-management' ); ?></label>
                    <input type="date" id="heating-sync-date" name="sync_date" required value="<?php echo esc_attr( false === $selected ? '' : $first->format( 'Y-m-d' ) ); ?>">
                    <button type="submit" class="button"><?php esc_html_e( 'Show date', 'heating-schema-management' ); ?></button>
                    <?php if ( false !== $selected ) : ?>
                        <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SYNC_PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Show week', 'heating-schema-management' ); ?></a>
                    <?php endif; ?>
                </p>
            </form>
            <?php foreach ( $zones as $zone ) : ?>
                <?php if ( 2 !== count( $zone['temperatures'] ) ) : ?>
                    <div class="notice notice-warning inline"><p><?php echo esc_html( $zone['name'] . ': ' . __( 'Set the default open and closed temperatures for this zone under Settings → Heating schema → Heating defaults.', 'heating-schema-management' ) ); ?></p></div>
                <?php endif; ?>
            <?php endforeach; ?>
            <div class="heating-schema-calendar<?php echo 1 === $day_count ? ' heating-schema-calendar-single' : ''; ?>">
                <?php foreach ( $week as $offset => $date ) : ?>
                    <?php $day_index = (int) $date->format( 'N' ) - 1; ?>
                    <section class="heating-schema-calendar-day">
                        <h3><?php echo esc_html( $days[ $day_index ] ); ?><br><span><?php echo esc_html( $date->format( 'd-m' ) ); ?></span></h3>
                        <div class="heating-schema-calendar-zones">
                        <?php foreach ( $zones as $zone ) : ?>
                            <div>
                            <?php $openings = array_merge( self::get_default_slot_openings( $slots, $zone['slot_key'], $day_index ), $bookings[ $offset ] ); ?>
                            <h4><?php echo esc_html( $zone['name'] ); ?></h4>
                            <?php if ( 2 !== count( $zone['temperatures'] ) ) : ?>
                                <p><?php esc_html_e( 'Temperatures not set.', 'heating-schema-management' ); ?></p>
                            <?php else : ?>
                                <?php $bridged = 0; ?>
                                <?php $points = self::build_heating_points( $openings, $before_start, $before_end, $zone['temperatures'][0], $zone['temperatures'][1], $bridged ); ?>
                                <?php self::render_sync_points( $points ); ?>
                                <?php if ( $bridged ) : ?>
                                    <p class="heating-schema-calendar-warning"><?php esc_html_e( 'Short closed periods are heated through to fit six points.', 'heating-schema-management' ); ?></p>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php self::render_sync_openings( $openings ); ?>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
		<?php
	}

	private static function render_sync_points( $points ) {
		if ( empty( $points ) ) {
			echo '<p>' . esc_html__( 'No schedule points are set.', 'heating-schema-management' ) . '</p>';
			return;
		}
		?>
<table class="widefat striped" style="max-width:24rem">
    <thead>
        <tr>
            <th scope="col"><?php esc_html_e( 'Time', 'heating-schema-management' ); ?></th>
            <th scope="col"><?php esc_html_e( 'Temperature', 'heating-schema-management' ); ?></th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ( $points as $point ) : ?>
            <tr>
                <td><?php echo esc_html( $point['time'] ); ?></td>
                <td><?php echo esc_html( $point['temperature'] ); ?>&deg;</td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
		<?php
	}

	private static function render_sync_openings( $openings ) {
		$labels = array();
		foreach ( $openings as $opening ) {
			if ( $opening['from'] >= 1440 || $opening['to'] <= 0 ) {
				continue;
			}
			$labels[] = self::format_minutes( $opening['from'] ) . '–' . self::format_minutes( $opening['to'] ) . ' (' . ( 'booking' === $opening['source'] ? __( 'booking system', 'heating-schema-management' ) : __( 'default time slot', 'heating-schema-management' ) ) . ')';
		}
		echo '<p class="description">' . esc_html( empty( $labels ) ? __( 'The club is closed all day.', 'heating-schema-management' ) : sprintf( /* translators: %s is a list of opening times. */ __( 'Open: %s', 'heating-schema-management' ), implode( ', ', $labels ) ) ) . '</p>';
	}

	private static function format_minutes( $minutes ) {
		$minutes = ( $minutes % 1440 + 1440 ) % 1440;
		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
	}

	// Opening times are minutes relative to midnight at the start of the previewed day.
	// The surrounding days are included for overnight openings and early pre-heating.
	private static function get_default_slot_openings( $slots, $zone_key, $weekday ) {
		$openings = array();
		foreach ( array( -1, 0, 1 ) as $offset ) {
			foreach ( $slots as $slot ) {
				if ( $slot['zone'] !== $zone_key || (int) $slot['day'] !== ( $weekday + $offset + 7 ) % 7 ) {
					continue;
				}
				$from = (int) substr( $slot['start'], 0, 2 ) * 60 + (int) substr( $slot['start'], 3, 2 );
				$to   = (int) substr( $slot['end'], 0, 2 ) * 60 + (int) substr( $slot['end'], 3, 2 );
				if ( $to <= $from ) {
					$to += 1440;
				}
				$openings[] = array(
					'from'   => $offset * 1440 + $from,
					'to'     => $offset * 1440 + $to,
					'source' => 'slot',
				);
			}
		}
		return $openings;
	}

	private static function get_booking_openings( $date ) {
		if ( ! self::is_booking_integration_enabled() ) {
			return array();
		}

		global $wpdb;
		$utc         = new DateTimeZone( 'UTC' );
		$slots_table = $wpdb->prefix . 'sbs_slots';
		$rows        = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT starts_at, ends_at
				FROM {$slots_table}
				WHERE starts_at >= %s AND starts_at < %s
				ORDER BY starts_at ASC",
				$date->modify( '-1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
				$date->modify( '+2 days' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' )
			)
		);
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return new WP_Error( 'heating_bookings_unreadable', __( 'Could not read the booking system slots.', 'heating-schema-management' ) );
		}

		// Wall-clock minutes, so a daylight saving change does not shift the times.
		$to_minutes = static function ( $time ) use ( $date, $utc ) {
			$local = $time->setTimezone( $date->getTimezone() );
			$days  = (int) ( new DateTimeImmutable( $date->format( 'Y-m-d' ), $utc ) )->diff( new DateTimeImmutable( $local->format( 'Y-m-d' ), $utc ) )->format( '%r%a' );
			return $days * 1440 + (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		};

		$openings = array();
		foreach ( $rows as $row ) {
			$start      = new DateTimeImmutable( $row->starts_at, $utc );
			$end        = empty( $row->ends_at ) ? $start->modify( '+1 hour' ) : new DateTimeImmutable( $row->ends_at, $utc );
			$openings[] = array(
				'from'   => $to_minutes( $start ),
				'to'     => $to_minutes( $end ),
				'source' => 'booking',
			);
		}
		return $openings;
	}

	private static function merge_intervals( $intervals ) {
		sort( $intervals );
		$merged = array();
		foreach ( $intervals as $interval ) {
			$last = count( $merged ) - 1;
			if ( $last >= 0 && $interval[0] <= $merged[ $last ][1] ) {
				$merged[ $last ][1] = max( $merged[ $last ][1], $interval[1] );
			} else {
				$merged[] = $interval;
			}
		}
		return $merged;
	}

	private static function build_heating_points( $openings, $before_start, $before_end, $open_temperature, $closed_temperature, &$bridged = 0 ) {
		$intervals = array();
		foreach ( $openings as $opening ) {
			$intervals[] = array( $opening['from'], $opening['to'] );
		}

		// Merge before applying the offsets so the heating stays on between back-to-back openings.
		$heating = array();
		foreach ( self::merge_intervals( $intervals ) as $interval ) {
			$on  = $interval[0] - $before_start;
			$off = $interval[1] - $before_end;
			if ( $on < $off ) {
				$heating[] = array( $on, $off );
			}
		}
		$heating = array_values(
			array_filter(
				self::merge_intervals( $heating ),
				static function ( $interval ) {
					return $interval[1] > 0 && $interval[0] < 1440;
				}
			)
		);

		$bridged = 0;
		while ( true ) {
			$points = array( 0 => $closed_temperature );
			foreach ( $heating as $interval ) {
				list( $on, $off ) = $interval;
				$points[ max( 0, $on ) ] = $open_temperature;
				if ( $off < 1440 ) {
					$points[ $off ] = $closed_temperature;
				}
			}
			// The thermostat stores six points per day: stay warm through the shortest closed gap.
			if ( count( $points ) <= 6 ) {
				break;
			}
			$shortest = 1;
			for ( $index = 2; $index < count( $heating ); $index++ ) {
				if ( $heating[ $index ][0] - $heating[ $index - 1 ][1] < $heating[ $shortest ][0] - $heating[ $shortest - 1 ][1] ) {
					$shortest = $index;
				}
			}
			$heating[ $shortest - 1 ][1] = $heating[ $shortest ][1];
			array_splice( $heating, $shortest, 1 );
			++$bridged;
		}

		$result = array();
		foreach ( $points as $minutes => $temperature ) {
			$result[] = array(
				'time'        => self::format_minutes( $minutes ),
				'temperature' => $temperature,
			);
		}
		return $result;
	}

	public static function render_schema_page() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			return;
		}

		$schema   = get_transient( self::schema_cache_key() );
		$bookings = self::get_enabled_bookings();
		?>
<div class="wrap">
    <h1><?php esc_html_e( 'Heating schema', 'heating-schema-management' ); ?></h1>
    <p class="heating-schema-intro">
        <?php esc_html_e( 'Edit times and target temperatures directly for each heating zone. Leave both fields empty to remove a point. Temperatures use the unit configured on your thermostat; save each zone separately.', 'heating-schema-management' ); ?>
    </p>
    <div class="notice notice-warning heating-schema-presence" data-heating-presence role="status" aria-live="polite"
        hidden>
        <p></p>
    </div>
    <?php self::render_connection_notice(); ?>
    <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
        <input type="hidden" name="action" value="<?php echo esc_attr( self::SCHEMA_ACTION ); ?>">
        <?php wp_nonce_field( self::SCHEMA_ACTION ); ?>
        <?php submit_button( __( 'Refresh schema', 'heating-schema-management' ), 'secondary', 'submit', false ); ?>
    </form>
    <?php
			if ( is_array( $schema ) && ! empty( $schema['devices'] ) ) {
				foreach ( $schema['devices'] as $device ) {
					self::render_device_schema( $device, $bookings );
				}
			} elseif ( is_array( $schema ) && isset( $schema['devices'] ) ) {
				echo '<p>' . esc_html__( 'No devices were returned for this account.', 'heating-schema-management' ) . '</p>';
			} else {
				?>
    <div data-heating-auto-load>
        <p class="heating-schema-loading" role="status" aria-live="polite">
            <span class="spinner is-active" aria-hidden="true"></span>
            <?php esc_html_e( 'Loading heating schema from Heating system…', 'heating-schema-management' ); ?>
        </p>
        <p class="heating-schema-warning" role="alert" hidden></p>
        <noscript>
            <p><?php esc_html_e( 'Automatic loading requires JavaScript. Select “Refresh schema” to read it from Heating system.', 'heating-schema-management' ); ?>
            </p>
        </noscript>
    </div>
    <?php
			}
			?>
</div>
<?php
	}

	private static function render_device_schema( $device, $bookings ) {
		?>
<section class="heating-schema-device">
    <h2><?php echo esc_html( $device['name'] ); ?></h2>
    <?php
		foreach ( $device['zones'] as $zone ) {
			$zone_name = self::get_zone_name( $device['id'], $zone['prefix'], $zone['name'] );
			?>
    <section class="heating-schema-zone">
        <h3><?php echo esc_html( $zone_name ); ?></h3>
        <details class="heating-schema-rename">
            <summary><?php esc_html_e( 'Rename this zone', 'heating-schema-management' ); ?></summary>
            <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::RENAME_ZONE_ACTION ); ?>">
                <input type="hidden" name="device_id" value="<?php echo esc_attr( $device['id'] ); ?>">
                <input type="hidden" name="zone_prefix" value="<?php echo esc_attr( $zone['prefix'] ); ?>">
                <?php wp_nonce_field( self::RENAME_ZONE_ACTION ); ?>
                <label>
                    <span
                        class="screen-reader-text"><?php esc_html_e( 'Zone title', 'heating-schema-management' ); ?></span>
                    <input type="text" name="zone_name" value="<?php echo esc_attr( $zone_name ); ?>" maxlength="80"
                        required>
                </label>
                <?php submit_button( __( 'Save zone title', 'heating-schema-management' ), 'secondary', 'submit', false ); ?>
            </form>
        </details>
        <?php self::render_zone_editor( $device, $zone, $bookings ); ?>
    </section>
    <?php
		}
		?>
</section>
<?php
	}

	private static function render_zone_editor( $device, $zone, $bookings ) {
		$booking_highlights = self::get_booking_highlights( $zone, $bookings );
		$has_invalid_program = false;
		foreach ( $zone['days'] as $day ) {
			if ( ! self::is_editable_heating_program( $day['value'] ) ) {
				$has_invalid_program = true;
				break;
			}
		}
		?>
<details class="heating-schema-editor" open>
    <summary><?php esc_html_e( 'Edit this heating zone', 'heating-schema-management' ); ?></summary>
    <p><?php esc_html_e( 'Change up to six time and temperature points per day. Leave both fields empty to remove a point. Saving submits the full weekly schedule for this zone.', 'heating-schema-management' ); ?>
    </p>
    <?php if ( $has_invalid_program ) : ?>
    <p class="heating-schema-warning">
        <?php esc_html_e( 'This zone contains an unsupported programme value and cannot be edited safely. Refresh the schema before trying again.', 'heating-schema-management' ); ?>
    </p>
    <?php else : ?>
    <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-heating-progress>
        <input type="hidden" name="action" value="<?php echo esc_attr( self::UPDATE_ACTION ); ?>">
        <input type="hidden" name="device_id" value="<?php echo esc_attr( $device['id'] ); ?>">
        <input type="hidden" name="zone_prefix" value="<?php echo esc_attr( $zone['prefix'] ); ?>">
        <?php wp_nonce_field( self::UPDATE_ACTION ); ?>
        <div class="heating-schema-days">
            <?php foreach ( $zone['days'] as $day ) : ?>
            <?php $slots = self::decode_heating_program( $day['value'] ); ?>
            <?php $day_index = (int) substr( $day['attribute'], -2 ); ?>
            <article class="heating-schema-day">
                <h4><?php echo esc_html( $day['name'] ); ?></h4>
                <?php for ( $slot_index = 0; $slot_index < 6; $slot_index++ ) : ?>
                <?php $slot = isset( $slots[ $slot_index ] ) ? $slots[ $slot_index ] : array( 'time' => '', 'temperature' => '' ); ?>
                <?php $has_booking = isset( $booking_highlights[ $day_index ][ $slot_index ] ); ?>
                <div class="heating-schema-edit-row<?php echo $has_booking ? ' heating-schema-booking-warning' : ''; ?>"
                    <?php if ( $has_booking ) : ?>
                    title="<?php esc_attr_e( 'A booking is set, but the heating is not set higher than 14°C.', 'heating-schema-management' ); ?>"
                    <?php endif; ?>>
                    <span><?php echo esc_html( sprintf( /* translators: %d is the schedule point number. */ __( 'Point %d', 'heating-schema-management' ), $slot_index + 1 ) ); ?></span>
                    <label>
                        <span
                            class="screen-reader-text"><?php esc_html_e( 'Time', 'heating-schema-management' ); ?></span>
                        <input type="time"
                            name="programs[<?php echo esc_attr( $day['attribute'] ); ?>][<?php echo esc_attr( $slot_index ); ?>][time]"
                            value="<?php echo esc_attr( $slot['time'] ); ?>">
                    </label>
                    <label>
                        <span
                            class="screen-reader-text"><?php esc_html_e( 'Temperature', 'heating-schema-management' ); ?></span>
                        <input type="number" min="0" max="50" step="0.1"
                            name="programs[<?php echo esc_attr( $day['attribute'] ); ?>][<?php echo esc_attr( $slot_index ); ?>][temperature]"
                            value="<?php echo esc_attr( $slot['temperature'] ); ?>"
                            placeholder="<?php esc_attr_e( 'Temperature', 'heating-schema-management' ); ?>">
                        <span aria-hidden="true">&deg;</span>
                    </label>
                </div>
                <?php endfor; ?>
            </article>
            <?php endforeach; ?>
        </div>
        <?php submit_button( __( 'Save zone schedule', 'heating-schema-management' ) ); ?>
    </form>
    <?php endif; ?>
</details>
<?php
	}

	public static function rename_zone() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to rename heating zones.', 'heating-schema-management' ) );
		}
		check_admin_referer( self::RENAME_ZONE_ACTION );

		$device_id   = isset( $_POST['device_id'] ) ? sanitize_text_field( wp_unslash( $_POST['device_id'] ) ) : '';
		$zone_prefix = isset( $_POST['zone_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['zone_prefix'] ) ) : '';
		$zone_name   = isset( $_POST['zone_name'] ) ? sanitize_text_field( wp_unslash( $_POST['zone_name'] ) ) : '';
		if ( '' === $zone_name ) {
			self::store_connection_result( 'error', __( 'Enter a title for this heating zone.', 'heating-schema-management' ) );
			self::redirect_to_schema();
		}

		$schema = get_transient( self::schema_cache_key() );
		$zone_exists = false;
		if ( is_array( $schema ) && ! empty( $schema['devices'] ) ) {
			foreach ( $schema['devices'] as $device ) {
				if ( ! isset( $device['id'] ) || (string) $device['id'] !== $device_id ) {
					continue;
				}
				foreach ( $device['zones'] as $zone ) {
					if ( isset( $zone['prefix'] ) && $zone['prefix'] === $zone_prefix ) {
						$zone_exists = true;
						break 2;
					}
				}
			}
		}

		if ( ! $zone_exists || ! in_array( $zone_prefix, array( 'A', 'B' ), true ) ) {
			self::store_connection_result( 'error', __( 'The selected heating zone is no longer available. Refresh the schema and try again.', 'heating-schema-management' ) );
			self::redirect_to_schema();
		}

		$zone_names = get_option( self::ZONE_NAMES_OPTION, array() );
		if ( ! is_array( $zone_names ) ) {
			$zone_names = array();
		}
		$account_key = self::zone_names_account_key();
		if ( ! isset( $zone_names[ $account_key ] ) || ! is_array( $zone_names[ $account_key ] ) ) {
			$zone_names[ $account_key ] = array();
		}
		if ( ! isset( $zone_names[ $account_key ][ $device_id ] ) || ! is_array( $zone_names[ $account_key ][ $device_id ] ) ) {
			$zone_names[ $account_key ][ $device_id ] = array();
		}
		if ( isset( $zone_names[ $account_key ][ $device_id ][ $zone_prefix ] ) && $zone_names[ $account_key ][ $device_id ][ $zone_prefix ] === $zone_name ) {
			self::store_connection_result( 'success', __( 'Heating zone title saved.', 'heating-schema-management' ) );
			self::redirect_to_schema();
		}
		$zone_names[ $account_key ][ $device_id ][ $zone_prefix ] = $zone_name;
		if ( ! update_option( self::ZONE_NAMES_OPTION, $zone_names, false ) ) {
			self::store_connection_result( 'error', __( 'Could not save the heating zone title. Please try again.', 'heating-schema-management' ) );
			self::redirect_to_schema();
		}

		self::store_connection_result( 'success', __( 'Heating zone title saved.', 'heating-schema-management' ) );
		self::redirect_to_schema();
	}

	public static function refresh_schema() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to refresh the heating schema.', 'heating-schema-management' ) );
		}
		check_admin_referer( self::SCHEMA_ACTION );

		$schema = self::retrieve_schema();
		if ( is_wp_error( $schema ) ) {
			self::store_connection_result( 'error', $schema->get_error_message() );
		} else {
			self::store_connection_result( 'success', __( 'Heating schema refreshed from Heating system.', 'heating-schema-management' ) );
		}
		self::redirect_to_schema();
	}

	public static function auto_load_schema() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to load the heating schema.', 'heating-schema-management' ) ),
				403
			);
		}
		if ( false === check_ajax_referer( self::AUTO_LOAD_ACTION, 'nonce', false ) ) {
			wp_send_json_error(
				array( 'message' => __( 'The automatic schema request could not be verified. Reload the page and try again.', 'heating-schema-management' ) ),
				403
			);
		}

		$schema = get_transient( self::schema_cache_key() );
		if ( ! is_array( $schema ) || ! isset( $schema['devices'] ) || ! is_array( $schema['devices'] ) ) {
			$schema = self::retrieve_schema();
		}
		if ( is_wp_error( $schema ) ) {
			wp_send_json_error( array( 'message' => $schema->get_error_message() ), 500 );
		}

		wp_send_json_success();
	}

	public static function update_schema_presence() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to check schema page presence.', 'heating-schema-management' ) ),
				403
			);
		}
		if ( false === check_ajax_referer( self::PRESENCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error(
				array( 'message' => __( 'The schema presence request could not be verified. Reload the page and try again.', 'heating-schema-management' ) ),
				403
			);
		}

		$user_id   = get_current_user_id();
		$meta_key  = self::schema_presence_meta_key();
		$last_seen = time();
		update_user_meta( $user_id, $meta_key, $last_seen );

		$active_users = get_users(
			array(
				'fields'     => 'ID',
				'number'     => 1,
				'exclude'    => array( $user_id ),
				'meta_query' => array(
					array(
						'key'     => $meta_key,
						'value'   => $last_seen - 75,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		wp_send_json_success( array( 'otherUserActive' => ! empty( $active_users ) ) );
	}

	private static function retrieve_schema() {
		$credentials = self::get_credentials();
		if ( '' === $credentials['username'] || '' === $credentials['password'] ) {
			return new WP_Error(
				'heating_credentials_missing',
				__( 'Enter and save your Heating system username and password in Settings > Heating schema first.', 'heating-schema-management' )
			);
		}

		$auth = self::authenticate( $credentials );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$device_list = self::api_post(
			'getDeviceList',
			array(
				'userId'   => $auth['userId'],
				'secToken' => $auth['securityToken'],
			)
		);
		if ( is_wp_error( $device_list ) ) {
			return $device_list;
		}

		$devices_xml = self::parse_api_xml( $device_list, 'getDeviceListResponse' );
		if ( is_wp_error( $devices_xml ) ) {
			return $devices_xml;
		}

		$device_nodes = $devices_xml->xpath( '//*[local-name()="devList"]' );
		if ( false === $device_nodes ) {
			return new WP_Error( 'heating_device_list_invalid', __( 'Could not read the Heating system device list.', 'heating-schema-management' ) );
		}

		$devices = array();
		foreach ( $device_nodes as $device_node ) {
			$device_id = self::xml_child_value( $device_node, 'devId' );
			if ( '' === $device_id ) {
				continue;
			}

			$attributes_response = self::api_post(
				'getDeviceAttributesWithValues',
				array(
					'userId'   => $auth['userId'],
					'secToken' => $auth['securityToken'],
					'devId'    => $device_id,
				)
			);
			if ( is_wp_error( $attributes_response ) ) {
				return $attributes_response;
			}

			$attributes_xml = self::parse_api_xml( $attributes_response, 'getDeviceAttributesWithValuesResponse' );
			if ( is_wp_error( $attributes_xml ) ) {
				return $attributes_xml;
			}

			$attributes = self::extract_device_attributes( $attributes_xml );
			if ( is_wp_error( $attributes ) ) {
				return $attributes;
			}

			$zones = array();
			foreach ( array( 'A' => __( 'Heating zone 1', 'heating-schema-management' ), 'B' => __( 'Heating zone 2', 'heating-schema-management' ) ) as $prefix => $zone_name ) {
				$days = array();
				$day_names = array(
					__( 'Monday', 'heating-schema-management' ),
					__( 'Tuesday', 'heating-schema-management' ),
					__( 'Wednesday', 'heating-schema-management' ),
					__( 'Thursday', 'heating-schema-management' ),
					__( 'Friday', 'heating-schema-management' ),
					__( 'Saturday', 'heating-schema-management' ),
					__( 'Sunday', 'heating-schema-management' ),
				);
				foreach ( $day_names as $day_index => $day_name ) {
					$attribute_name = $prefix . sprintf( '%02d', $day_index );
					if ( ! array_key_exists( $attribute_name, $attributes ) ) {
						continue;
					}
					$days[] = array(
						'name'      => $day_name,
						'attribute' => $attribute_name,
						'value'     => $attributes[ $attribute_name ],
					);
				}

				if ( ! empty( $days ) ) {
					$zones[] = array(
						'name'   => $zone_name,
						'prefix' => $prefix,
						'days'   => $days,
					);
				}
			}

			$devices[] = array(
				'id'     => $device_id,
				'name'   => self::xml_child_value( $device_node, 'devName' ),
				'zones'  => $zones,
			);
		}

		set_transient(
			self::schema_cache_key(),
			array( 'devices' => $devices ),
			5 * MINUTE_IN_SECONDS
		);
		return array( 'devices' => $devices );
	}

	public static function update_zone_schedule() {
		if ( ! current_user_can( self::SCHEMA_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to update heating schedules.', 'heating-schema-management' ) );
		}
		check_admin_referer( self::UPDATE_ACTION );

		$device_id  = isset( $_POST['device_id'] ) ? sanitize_text_field( wp_unslash( $_POST['device_id'] ) ) : '';
		$zone_prefix = isset( $_POST['zone_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['zone_prefix'] ) ) : '';
		$schema      = get_transient( self::schema_cache_key() );
		$zone        = null;
		$device      = null;

		if ( is_array( $schema ) && ! empty( $schema['devices'] ) ) {
			foreach ( $schema['devices'] as $candidate_device ) {
				if ( ! isset( $candidate_device['id'] ) || (string) $candidate_device['id'] !== $device_id ) {
					continue;
				}
				foreach ( $candidate_device['zones'] as $candidate_zone ) {
					if ( isset( $candidate_zone['prefix'] ) && $candidate_zone['prefix'] === $zone_prefix ) {
						$device = $candidate_device;
						$zone   = $candidate_zone;
						break 2;
					}
				}
			}
		}

		if ( null === $zone || ! in_array( $zone_prefix, array( 'A', 'B' ), true ) ) {
			self::store_connection_result( 'error', __( 'The selected heating zone is no longer available. Refresh the schema and try again.', 'heating-schema-management' ) );
			self::redirect_to_schema();
		}

		$programs = isset( $_POST['programs'] ) && is_array( $_POST['programs'] ) ? wp_unslash( $_POST['programs'] ) : array();
		$values   = self::validate_zone_programs( $programs, $zone );
		if ( is_wp_error( $values ) ) {
			self::store_connection_result( 'error', $values->get_error_message() );
			self::redirect_to_schema();
		}

		$credentials = self::get_credentials();
		if ( '' === $credentials['username'] || '' === $credentials['password'] ) {
			self::store_connection_result( 'error', __( 'Enter and save your Heating system username and password in Settings > Heating schema first.', 'heating-schema-management' ) );
			self::redirect_to_schema();
		}

		$auth = self::authenticate( $credentials );
		if ( is_wp_error( $auth ) ) {
			self::store_connection_result( 'error', $auth->get_error_message() );
			self::redirect_to_schema();
		}

		$written = self::write_programs( $auth, $device['id'], $values );
		if ( is_wp_error( $written ) ) {
			self::store_connection_result( 'error', $written->get_error_message() );
			self::redirect_to_schema();
		}

		foreach ( $schema['devices'] as &$cached_device ) {
			if ( (string) $cached_device['id'] !== $device_id ) {
				continue;
			}
			foreach ( $cached_device['zones'] as &$cached_zone ) {
				if ( $cached_zone['prefix'] !== $zone_prefix ) {
					continue;
				}
				foreach ( $cached_zone['days'] as &$day ) {
					if ( isset( $values[ $day['attribute'] ] ) ) {
						$day['value'] = $values[ $day['attribute'] ];
					}
				}
				unset( $day );
			}
			unset( $cached_zone );
		}
		unset( $cached_device );
		set_transient( self::schema_cache_key(), $schema, 5 * MINUTE_IN_SECONDS );

		self::store_connection_result( 'success', __( 'Heating schedule saved for this zone.', 'heating-schema-management' ) );
		self::redirect_to_schema();
	}

	public static function test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to test this connection.', 'heating-schema-management' ) );
		}
		check_admin_referer( self::TEST_ACTION );

		$credentials = self::get_credentials();
		if ( '' === $credentials['username'] || '' === $credentials['password'] ) {
			self::store_connection_result(
				'error',
				__( 'Enter and save both a username and password before testing.', 'heating-schema-management' )
			);
			self::redirect_to_settings();
		}

		$auth = self::authenticate( $credentials );
		if ( is_wp_error( $auth ) ) {
			self::store_connection_result( 'error', $auth->get_error_message() );
			self::redirect_to_settings();
		}
		self::store_connection_result( 'success', __( 'Authentication succeeded. The session token was not saved.', 'heating-schema-management' ) );
		self::redirect_to_settings();
	}

	private static function authenticate( $credentials ) {
		$response = wp_remote_post(
			self::API_HOST . '/acc/applications/SalusService/sessions',
			array(
				'timeout'   => 15,
				'sslverify' => true,
				'headers'   => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json; charset=utf-8',
				),
				'body'      => wp_json_encode(
					array(
						'username' => $credentials['username'],
						'password' => md5( $credentials['password'] ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'heating_connection_failed', $response->get_error_message() );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'heating_auth_http_error',
				sprintf(
					/* translators: %d is the HTTP status code returned by the Heating API. */
					__( 'The Heating API returned HTTP %d during authentication.', 'heating-schema-management' ),
					(int) $status
				)
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['userId'] ) || empty( $body['securityToken'] ) ) {
			return new WP_Error(
				'heating_auth_invalid_response',
				__( 'The response did not include the expected authentication details. Check the credentials and API compatibility.', 'heating-schema-management' )
			);
		}

		return $body;
	}

	private static function api_post( $path, $data ) {
		$response = wp_remote_post(
			self::API_HOST . '/zdk/services/zamapi/' . $path,
			array(
				'timeout'   => 15,
				'sslverify' => true,
				'headers'   => array( 'Accept' => 'application/xml, text/xml' ),
				'body'      => $data,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'heating_api_request_failed', $response->get_error_message() );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'heating_api_http_error',
				sprintf(
					/* translators: %d is the HTTP status code returned by the Heating API. */
					__( 'The Heating API returned HTTP %d while reading the heating schema.', 'heating-schema-management' ),
					(int) $status
				)
			);
		}

		return wp_remote_retrieve_body( $response );
	}

	private static function api_get( $path, $data ) {
		$response = wp_remote_get(
			add_query_arg( $data, self::API_HOST . '/zdk/services/zamapi/' . $path ),
			array(
				'timeout'   => 15,
				'sslverify' => true,
				'headers'   => array( 'Accept' => 'application/xml, text/xml' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'heating_api_request_failed', $response->get_error_message() );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'heating_api_http_error',
				sprintf(
					/* translators: %d is the HTTP status code returned by the Heating API. */
					__( 'The Heating API returned HTTP %d while updating the heating schedule.', 'heating-schema-management' ),
					(int) $status
				)
			);
		}

		return wp_remote_retrieve_body( $response );
	}

	private static function write_programs( $auth, $device_id, $values ) {
		foreach ( array_chunk( $values, 3, true ) as $batch ) {
			$request = array(
				'userId'   => $auth['userId'],
				'secToken' => $auth['securityToken'],
				'devId'    => $device_id,
			);
			$index   = 1;
			foreach ( $batch as $attribute_name => $attribute_value ) {
				$request[ 'name' . $index ]  = $attribute_name;
				$request[ 'value' . $index ] = $attribute_value;
				++$index;
			}

			$response = self::api_get( 'setMultiDeviceAttributes2', $request );
			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'heating_update_failed',
					sprintf(
						/* translators: %s is the error returned by the Heating API. */
						__( 'The schedule update stopped: %s. Earlier batches may already have been applied; refresh the schema to check the device.', 'heating-schema-management' ),
						$response->get_error_message()
					)
				);
			}

			$response_xml = self::parse_api_xml( $response, 'setMultiDeviceAttributes2Response' );
			if ( is_wp_error( $response_xml ) ) {
				return new WP_Error(
					'heating_update_unverified',
					sprintf(
						/* translators: %s is the error returned by the Heating API. */
						__( 'The schedule update response could not be verified: %s. Earlier batches may already have been applied; refresh the schema to check the device.', 'heating-schema-management' ),
						$response_xml->get_error_message()
					)
				);
			}

			$return_code = self::xml_child_value( $response_xml, 'retCode' );
			if ( ! ctype_digit( $return_code ) || '0' !== $return_code ) {
				return new WP_Error( 'heating_update_rejected', __( 'Heating system rejected a schedule update. Earlier batches may already have been applied; refresh the schema to check the device.', 'heating-schema-management' ) );
			}
		}
		return true;
	}

	private static function validate_zone_programs( $programs, $zone ) {
		$expected_attributes = array();
		foreach ( $zone['days'] as $day ) {
			$expected_attributes[] = $day['attribute'];
			if ( ! self::is_editable_heating_program( $day['value'] ) ) {
				return new WP_Error( 'heating_schedule_not_editable', __( 'This zone contains an unsupported programme value. Refresh the schema before editing it.', 'heating-schema-management' ) );
			}
		}

		if ( array_diff( array_keys( $programs ), $expected_attributes ) || array_diff( $expected_attributes, array_keys( $programs ) ) ) {
			return new WP_Error( 'heating_schedule_invalid_days', __( 'The submitted schedule does not match the loaded zone. Refresh the schema and try again.', 'heating-schema-management' ) );
		}

		$values = array();
		foreach ( $zone['days'] as $day ) {
			$submitted_slots = $programs[ $day['attribute'] ];
			if ( ! is_array( $submitted_slots ) ) {
				return new WP_Error( 'heating_schedule_invalid_day', __( 'A day in the submitted schedule has an invalid format.', 'heating-schema-management' ) );
			}
			if ( array_diff( array_keys( $submitted_slots ), range( 0, 5 ) ) ) {
				return new WP_Error( 'heating_schedule_invalid_slots', __( 'A day in the submitted schedule has an invalid format.', 'heating-schema-management' ) );
			}

			$slots     = array();
			$last_time = '';
			for ( $slot_index = 0; $slot_index < 6; $slot_index++ ) {
				$slot = isset( $submitted_slots[ $slot_index ] ) && is_array( $submitted_slots[ $slot_index ] ) ? $submitted_slots[ $slot_index ] : array();
				$time = isset( $slot['time'] ) && is_scalar( $slot['time'] ) ? sanitize_text_field( (string) $slot['time'] ) : '';
				$temp = isset( $slot['temperature'] ) && is_scalar( $slot['temperature'] ) ? sanitize_text_field( (string) $slot['temperature'] ) : '';

				if ( '' === $time && '' === $temp ) {
					continue;
				}
				if ( ! preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $time ) || ! preg_match( '/^(?:[0-9]|[1-4][0-9]|50)(?:\.[0-9])?$/', $temp ) ) {
					return new WP_Error( 'heating_schedule_invalid_value', __( 'Enter a valid time and a temperature from 0 to 50 for every schedule point.', 'heating-schema-management' ) );
				}
				if ( '' !== $last_time && strcmp( $time, $last_time ) <= 0 ) {
					return new WP_Error( 'heating_schedule_time_order', __( 'Schedule times must be in ascending order and cannot repeat within a day.', 'heating-schema-management' ) );
				}

				$slots[]  = array(
					'time'        => $time,
					'temperature' => (int) round( (float) $temp * 10 ),
				);
				$last_time = $time;
			}

			if ( count( $submitted_slots ) > 6 ) {
				return new WP_Error( 'heating_schedule_too_many_points', __( 'A day can contain no more than six schedule points.', 'heating-schema-management' ) );
			}
			$values[ $day['attribute'] ] = self::encode_heating_program( $slots );
		}

		return $values;
	}

	private static function is_editable_heating_program( $program ) {
		$slots = self::decode_heating_program( $program );
		return ! is_wp_error( $slots )
			&& count( $slots ) <= 6
			&& strlen( trim( (string) $program ) ) <= 24;
	}

	private static function encode_heating_program( $slots ) {
		$program = '';
		foreach ( $slots as $slot ) {
			$time_parts = explode( ':', $slot['time'] );
			$degrees    = $slot['temperature'];
			$values     = array(
				(int) $time_parts[0],
				(int) $time_parts[1],
				(int) floor( $degrees / 10 ),
				$degrees % 10,
			);
			foreach ( $values as $value ) {
				$program .= chr( $value + 48 );
			}
		}

		return str_pad( $program, 24, '0', STR_PAD_RIGHT );
	}

	private static function parse_api_xml( $body, $expected_response ) {
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return new WP_Error( 'heating_xml_unavailable', __( 'PHP SimpleXML is required to read Heating API responses.', 'heating-schema-management' ) );
		}

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $xml ) {
			return new WP_Error( 'heating_xml_invalid', __( 'The Heating API returned invalid XML while reading the heating schema.', 'heating-schema-management' ) );
		}

		$matches = $xml->xpath( '//*[local-name()="' . $expected_response . '"]' );
		if ( false === $matches || empty( $matches ) ) {
			return new WP_Error( 'heating_xml_unexpected', __( 'The Heating API response did not contain the expected schema data.', 'heating-schema-management' ) );
		}

		return $matches[0];
	}

	private static function extract_device_attributes( $xml ) {
		$attribute_nodes = $xml->xpath( './/*[local-name()="attrList"]' );
		if ( false === $attribute_nodes ) {
			return new WP_Error( 'heating_attributes_invalid', __( 'Could not read device attributes from the heating system response.', 'heating-schema-management' ) );
		}

		$attributes = array();
		foreach ( $attribute_nodes as $attribute_node ) {
			$name = self::xml_child_value( $attribute_node, 'name' );
			if ( '' !== $name ) {
				$attributes[ $name ] = self::xml_child_value( $attribute_node, 'value' );
			}
		}

		return $attributes;
	}

	private static function decode_heating_program( $program ) {
		$program = trim( (string) $program );
		if ( '' === $program ) {
			return array();
		}
		if ( 0 !== strlen( $program ) % 4 ) {
			return new WP_Error( 'heating_schedule_invalid_length', __( 'The programme value has an unsupported format.', 'heating-schema-management' ) );
		}

		$slots = array();
		for ( $offset = 0; $offset < strlen( $program ); $offset += 4 ) {
			$group  = substr( $program, $offset, 4 );
			$values = array();
			for ( $index = 0; $index < 4; $index++ ) {
				$value = ord( $group[ $index ] ) - 48;
				if ( $value < 0 || $value > 74 ) {
					return new WP_Error( 'heating_schedule_invalid_character', __( 'The programme contains characters that cannot be decoded.', 'heating-schema-management' ) );
				}
				$values[] = $value;
			}

			list( $hour, $minute, $whole_degrees, $tenths ) = $values;
			if ( 0 === $hour && 0 === $minute && 0 === $whole_degrees && 0 === $tenths ) {
				break;
			}
			if ( $hour > 23 || $minute > 59 || $whole_degrees > 50 || $tenths > 9 ) {
				return new WP_Error( 'heating_schedule_invalid_entry', __( 'The programme contains an invalid time or temperature.', 'heating-schema-management' ) );
			}

			$slots[] = array(
				'time'        => sprintf( '%02d:%02d', $hour, $minute ),
				'temperature' => number_format( $whole_degrees + ( $tenths / 10 ), 1, '.', '' ),
			);
		}

		return $slots;
	}

	private static function xml_child_value( $node, $child_name ) {
		$matches = $node->xpath( './*[local-name()="' . $child_name . '"]' );
		if ( false === $matches || empty( $matches ) ) {
			return '';
		}

		return (string) $matches[0];
	}

	private static function schema_cache_key() {
		$credentials = self::get_credentials();
		return 'heating_schema_schema_' . md5( $credentials['username'] );
	}

	private static function zone_names_account_key() {
		$credentials = self::get_credentials();
		return md5( $credentials['username'] );
	}

	private static function get_zone_name( $device_id, $zone_prefix, $default_name ) {
		$zone_names = get_option( self::ZONE_NAMES_OPTION, array() );
		$account_key = self::zone_names_account_key();
		if (
			is_array( $zone_names )
			&& isset( $zone_names[ $account_key ] )
			&& is_array( $zone_names[ $account_key ] )
			&& isset( $zone_names[ $account_key ][ $device_id ] )
			&& is_array( $zone_names[ $account_key ][ $device_id ] )
			&& isset( $zone_names[ $account_key ][ $device_id ][ $zone_prefix ] )
			&& is_string( $zone_names[ $account_key ][ $device_id ][ $zone_prefix ] )
			&& '' !== $zone_names[ $account_key ][ $device_id ][ $zone_prefix ]
		) {
			return $zone_names[ $account_key ][ $device_id ][ $zone_prefix ];
		}

		return $default_name;
	}

	private static function schema_presence_meta_key() {
		return 'heating_schema_schema_presence_' . get_current_blog_id();
	}

	private static function get_credentials() {
		$credentials = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $credentials ) ) {
			$credentials = array();
		}

		return array(
			'username' => isset( $credentials['username'] ) ? (string) $credentials['username'] : '',
			'password' => isset( $credentials['password'] ) ? (string) $credentials['password'] : '',
		);
	}

	private static function store_connection_result( $type, $message ) {
		set_transient(
			'heating_schema_connection_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
	}

	private static function render_connection_notice() {
		$key    = 'heating_schema_connection_' . get_current_user_id();
		$result = get_transient( $key );
		if ( ! is_array( $result ) || empty( $result['message'] ) ) {
			return;
		}

		delete_transient( $key );
		$type  = isset( $result['type'] ) && 'success' === $result['type'] ? 'success' : 'error';
		$class = 'success' === $type ? 'notice-success' : 'notice-error';
		printf(
			'<div class="notice %1$s"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $result['message'] )
		);
	}

	private static function redirect_to_settings() {
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE_SLUG ) );
		exit;
	}

	private static function redirect_to_schema() {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SCHEMA_PAGE_SLUG ) );
		exit;
	}
}

Heating_Schema_Management::init();
register_deactivation_hook( __FILE__, array( 'Heating_Schema_Management', 'deactivate' ) );