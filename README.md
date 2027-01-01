# Heating schema management

This plugin supports Salus iT500 heating systems.

This WordPress plugin adds a standalone **Heating schema → Schema** admin screen and account settings under **Settings → Heating schema management**.

Users with the WordPress **Editor** role (**Redacteur**) can update heating schedules. Configuring account credentials and testing the connection remain administrator-only.

## Connection and weekly schema

1. Enter your heating system account username and password, then save them.
2. Select **Test connection** under **Settings → Heating schema management** to verify authentication.
3. Open **Heating schema → Schema**. If no schema is cached, the page loads the device programmes automatically and shows a loading indicator. Cached data is shown immediately; select **Refresh schema** to fetch the latest data at any time.
4. Use **Rename this zone** below a zone heading to set a custom title; it is saved for that heating system account and device. Each heating zone also opens directly in edit mode, with its Monday-to-Sunday schedule ready to change. Leave both fields empty to remove a point, then select **Save zone schedule**. Each zone is submitted separately.

When another user has the schema page open, a notice appears recommending that you coordinate before saving. Presence updates run every 30 seconds and expire after 75 seconds without a response; this is a heads-up, not an edit lock.

## Heating defaults

The **Heating defaults** tab under **Settings → Heating schema management** saves the time before the start and end in minutes, and optional default open and closed temperatures for each available zone. Existing default temperatures are treated as open temperatures. Times default to zero; temperatures may be left blank and use the thermostat's configured unit. Zone temperatures are stored separately per account and device. The tab loads the current zones from the heating system when the schema cache has expired.

Saving these settings does not change the thermostat. They are used by the Sync page and the nightly sync.

## Default time slots

Under **Heating schema → Default time slots**, Editors and administrators can add, edit, or delete recurring weekly slots by day, start time, end time, and zone. An end time earlier than the start time means the slot ends the next day. Slots are stored separately per heating account and device. Saving a slot does not change the thermostat; the slots are used by the Sync page and the nightly sync.

## Sync preview

**Heating schema → Sync** shows, for each zone, the programme currently on the thermostat for tomorrow's weekday. Below it, a calendar for the seven days starting tomorrow shows per day the values each zone should get. It is a preview only and does not change the thermostat. Select a date above the calendar to view a single day instead; the current programme then follows that date's weekday.

- The club is open during the default time slots of that zone and during every slot planned in Simple Booking System, booked or not (these apply to all zones, and only when the booking integration is enabled).
- Heating switches to the default open temperature the configured minutes before opening, and to the default closed temperature the configured minutes before closing. Overlapping or back-to-back openings are combined first.
- Both temperatures must be set for a zone. The thermostat accepts six points per day; when more are needed, the shortest closed periods are heated through and a note is shown.

## Nightly sync

Use **Sync today** or **Sync tomorrow** on the Sync page to write a day's values immediately, for example after a late booking. These buttons work even when the automatic sync is off; they replace the same programmes, send the same emails and update the last result.

Enable **Automatic sync** under **Settings → Heating schema management** (off by default) to write the next day's values to the thermostat every night at 23:45. It replaces the programme of that weekday for every zone, including manual changes; other weekdays are not touched. A zone without both temperatures is skipped and reported as failed.

The result of every run is shown on the Sync page. Enter addresses in **Email successful syncs to** and **Email failed syncs to** to receive it by email (separate multiple addresses with `;`). An empty field sends no email for that result.

WordPress cron only runs when the site is visited, so add a server cron job to run it on time, for example:

```
*/15 * * * * curl -s "https://example.com/wp-cron.php?doing_wp_cron" >/dev/null
```

With this interval the sync runs between 23:45 and 00:00. Set the WordPress timezone to the club's city (for example **Amsterdam**), not a fixed UTC offset.

## Simple Booking System integration

When [Simple Booking System](../simple-booking-system/) is installed, use the **Booking integration** checkbox on **Settings → Heating schema management** (`page=heating-schema-settings`) to enable or disable the integration. On the schema page, a heating period is highlighted red when a booked appointment today or in the future falls during that period and the heating target is 14°C or lower. Hover over the highlighted period for an explanation. Open slots and past bookings are ignored.

The connection uses the unofficial authentication flow implemented by [`pyit500`](https://github.com/RichyA/pyit500): HTTPS to the Arrayent heating system service and an MD5 password digest in the JSON login request. The digest is compatibility behavior required by that protocol, not a recommended password-storage mechanism. TLS certificate verification remains enabled.

Credentials are stored in the WordPress options database. Restrict WordPress administrator access and protect database backups accordingly. Saving a zone sends schedule changes to the heating system API; if a multi-request update fails partway through, refresh the schema to check the device's actual state. The displayed schema cache expires after five minutes. Temperatures are shown in the device's configured unit. Do not enter credentials for an account you are not authorized to use.

Schedule points support times from 00:00 to 23:59 and temperatures from 0 to 50 in 0.1-degree increments. Up to six points can be set per day.

## Translation

The plugin includes a Dutch (Netherlands) translation. Set the WordPress site language to **Nederlands** to use it. Translation files are in the `languages` directory.

## Manual

Under **Settings → Heating schema management → Manual**, the plugin offers a one-page PDF guide. WordPress sites using a Dutch locale receive the Dutch PDF; other locales receive the English PDF. The manuals are stored in `assets/manuals`.
