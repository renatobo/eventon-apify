=== EventON APIfy ===
Contributors: renatobo
Tags: eventon, api, rest-api, events
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 3.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Protected REST API endpoints for EventON events with administrator-only CRUD, RSVP delta sync, and optional wp/v2 compatibility.

== Description ==

EventON APIfy adds protected REST endpoints for working with EventON `ajde_events` posts from external systems.

Access control:
- Endpoint access is restricted to authenticated administrators.
- Endpoint availability can be enabled or disabled in plugin settings.
- Individual capabilities can be enabled or disabled for list, read, create, update, delete, RSVP summary, and RSVP attendee operations.

Routes:
- `GET /wp-json/eventonapify/v1/events`
- `GET /wp-json/eventonapify/v1/events/<id>`
- `GET /wp-json/eventonapify/v1/events/<id>/rsvps/summary`
- `GET /wp-json/eventonapify/v1/events/<id>/rsvps`
- `POST /wp-json/eventonapify/v1/events`
- `PUT/PATCH /wp-json/eventonapify/v1/events/<id>`
- `DELETE /wp-json/eventonapify/v1/events/<id>`

Features:
- Paginated event listing
- Search and status filtering
- Create, update, and delete EventON events
- Yes-only RSVP attendance summaries for EventON RSVP events
- RSVP attendee listing with normalized contact fields, custom RSVP form fields, and delta-sync checkpoints
- EventON date/time, status, virtual, repeat, RSVP, and taxonomy-backed location/organizer handling
- Event type taxonomy assignment
- Global API switch plus per-capability route controls
- Optional `wp/v2` compatibility mode for generic WordPress clients such as `mcp-wp`
- Read-only WordPress abilities (`eventon-apify/get-status`, `eventon-apify/search-events`, `eventon-apify/get-event`) for abilities-aware clients such as MCP adapters, administrator-only like the rest of the API
- Read-only MCP schema manifest for compatible MCP servers
- Compatible with WordPress Application Password authentication

Distribution and updates:
- GitHub Releases is the active distribution channel for packaged zip installs.
- WordPress.org is planned as a secondary directory channel once that build is in place.
- This plugin includes Git Updater metadata for GitHub-based installs and updates:
  https://github.com/afragen/git-updater

Privacy:
- EventON APIfy reads and writes EventON event data stored in standard WordPress/EventON post meta and taxonomy meta.
- Depending on the enabled features and payloads, that data can include organizer contact details, venue contact details, virtual event credentials/settings, and RSVP notification email recipients.
- The custom API and the `wp/v2` compatibility surface are intended for administrator-authenticated access only.
- This plugin does not create its own custom database tables.
- Site owners remain responsible for their EventON content retention, privacy disclosures, and any export/erasure workflows they require.

== Installation ==

1. Install the packaged zip from GitHub Releases, or upload the plugin folder to `/wp-content/plugins/`.
2. Activate the plugin from wp-admin -> Plugins.
3. Go to Settings -> EventON APIfy.
4. Enable "Event API".
5. Enable the capabilities you want to expose.
6. Install and activate EventON if it is not already active.
7. If you use a generic WordPress client such as `mcp-wp`, enable "WP v2 compatibility".
8. (Optional) Install Git Updater for one-click updates from GitHub release assets.

Upgrade note:
- Starting with `1.3.2`, the plugin keeps a backup copy of the API and `WP v2 compatibility` settings so upgrades can restore them if those options go missing during an update.

== Usage ==

List endpoint:
- `GET /wp-json/eventonapify/v1/events`

Example event reads:
- `curl -u your_username:your_app_password "https://yourwebsite.com/wp-json/eventonapify/v1/events?per_page=10&page=1"`
- `curl -u your_username:your_app_password "https://yourwebsite.com/wp-json/eventonapify/v1/events?search=ride&status=publish,draft"`
- `curl -u your_username:your_app_password "https://yourwebsite.com/wp-json/eventonapify/v1/events/123"`

Settings capability map:
- `List events`: `GET /events`
- `Read single event`: `GET /events/<id>`
- `Read RSVP summary`: `GET /events/<id>/rsvps/summary`
- `List RSVP attendees`: `GET /events/<id>/rsvps`
- `Create events`: `POST /events`
- `Update events`: `PUT/PATCH /events/<id>`
- `Delete events`: `DELETE /events/<id>`

If the global Event API switch is on but one of the capability switches is off, only that operation returns `403`.

RSVP cleanup on event delete (on by default): permanently deleting an event also permanently deletes its `evo-rsvp` records. It applies to every permanent delete path (wp-admin trash, WP-CLI, other plugins), runs even while the Event API switch is off, and is not triggered by API trashing. Turn it off under Settings -> EventON APIfy -> Event API.

MCP / wp/v2 compatibility:
- Enable "WP v2 compatibility" in Settings -> EventON APIfy.
- Use `ajde_events` as the content type in generic WordPress clients.
- Standard routes become available at `/wp-json/wp/v2/ajde_events` and related taxonomy routes.
- EventON-specific fields can be sent either at the top level or through wrapper objects such as `custom_fields` / `fields`, using keys like `featured_media`, `start_date`, `start_time`, `timezone`, `event_status`, `location`, `organizers`, `flags`, `virtual`, `repeat`, and `rsvp`.
- The EventON fields added to `wp/v2` are administrator-only. Routes that compatibility mode adds are administrator-only too; routes EventON already registers on `wp/v2` (EventON 5 and later) keep EventON's own access rules.
- Compatibility responses redact sensitive fields such as virtual access secrets and notification email metadata.

MCP schema manifest:
- `GET /wp-json/eventonapify/v1/mcp-schema`
- `GET /wp-json/eventonapify/v1/mcp-schema/ajde_events`
- `GET /wp-json/eventonapify/v1/mcp-schema/event_rsvps` when the RSVP addon is active
- The manifest publishes an executable EventON content contract with `preferred_endpoint`, `preferred_write_mode`, normalized `fields`, executable `validation_rules`, and `examples.create` / `examples.update`.
- `ajde_events` advertises `supported_operations` `list`, `get`, `create`, `update`, and `delete`. Create requires `title` plus one of `start_date` or `start_at`, published as `required_for_create: ["title"]` and `one_of_required_for_create: [["start_date", "start_at"]]`.
- `related_endpoints` lists the single-event route `eventonapify/v1/events/{id}` and, as a secondary route, `wp/v2/ajde_events` for WP v2 compatibility mode.
- When the RSVP addon is active, the manifest also publishes a read-only `event_rsvps` contract for `/events/{event_id}/rsvps`, including the related yes-only summary endpoint.
- The manifest is discovery-only. Compatible MCP servers should follow the advertised `preferred_endpoint`, which for `ajde_events` is `/wp-json/eventonapify/v1/events`.

Query parameters:
- `per_page` (integer): page size, default `20`, max `100`
- `page` (integer): page number, default `1`
- `search` (string): search term
- `status` (string): comma-separated statuses like `publish,draft`

RSVP summary endpoint:
- `GET /wp-json/eventonapify/v1/events/<id>/rsvps/summary`
- Available only when the `EventON - RSVP Events` addon is active.
- Counts only RSVP responses normalized to `yes`.
- Returns `yes_submissions`, `yes_attendees_total`, and `yes_additional_attendees`.
- Example:
  - `curl -u your_username:your_app_password "https://yourwebsite.com/wp-json/eventonapify/v1/events/123/rsvps/summary"`

RSVP attendee list endpoint:
- `GET /wp-json/eventonapify/v1/events/<id>/rsvps`
- Available only when the `EventON - RSVP Events` addon is active.
- Query parameters:
  - `per_page` default `50`, max `100`
  - `page` default `1`
  - `search`
  - `rsvp`: `all`, `yes`, `no`, `maybe`
  - `status`: exact attendee-status filter
  - `updated_after`: ISO 8601 UTC checkpoint for delta sync
  - `updated_after_id`: RSVP ID tie-breaker used with `updated_after`
- Each attendee item includes `created_at`, `updated_at`, `first_name`, `last_name`, `full_name`, `email`, `phone`, `email_updates`, `rsvp`, `status`, `rsvp_type`, `count`, `event_time`, `other_attendees`, and `custom_fields`.
- Delta responses are ordered by `updated_at ASC, id ASC` and add `has_more` plus `sync_checkpoint.updated_at` / `sync_checkpoint.id`.
- `updated_after` cannot be combined with `rsvp`, `status`, or `search`; those combinations return `400`.
- Example full attendee read:
  - `curl -u your_username:your_app_password "https://yourwebsite.com/wp-json/eventonapify/v1/events/123/rsvps?per_page=100&page=1"`
- Example delta attendee read:
  - `curl -u your_username:your_app_password "https://yourwebsite.com/wp-json/eventonapify/v1/events/123/rsvps?updated_after=2026-04-08T18:00:00Z&updated_after_id=980&per_page=100&page=1"`

Create/update fields:
- `title` (string)
- `slug` (string; sanitized to a WordPress `post_name`)
- `description` (string)
- `excerpt` (string)
- `featured_media` (integer image attachment ID; upload media first, then send the attachment ID, or use `0` to clear)
- `status` (string)
- `start_date` (string, `YYYY-MM-DD`)
- `start_time` (string)
- `end_date` (string, `YYYY-MM-DD`)
- `end_time` (string)
- `start_at` / `end_at` (ISO datetime aliases)
- `timezone` or `timezone_key`
- `event_status`, `status_reason`, `attendance_mode`
- `location` (object for the `event_location` term)
- `organizers` (array for `event_organizer` terms)
- `event_color` / `event_color_secondary` (hex color)
- `event_type` (array or comma-separated string)
- `flags` (object)
- `virtual` (object)
- `repeat` (object)
- `rsvp` (object)

Preferred payloads use nested `location`, `organizers`, `virtual`, `repeat`, `rsvp`, and `flags` objects. Legacy flat aliases such as `location_name`, `location_address`, `map_url`, and `organizer` are still accepted for backward compatibility.

Example write request:
- `curl -u your_username:your_app_password -X POST "https://yourwebsite.com/wp-json/eventonapify/v1/events" -H "Content-Type: application/json" -d '{"title":"Ride to Big Bear","start_date":"2026-04-01","start_time":"09:00","status":"publish"}'`

== Authentication ==

Use WordPress Application Passwords.

Setup:
1. Go to Users -> Profile.
2. In Application Passwords, create a new password.
3. Use your username + application password with Basic Auth.

Example curl:
`curl -u your_username:your_app_password "https://yourwebsite.com/wp-json/eventonapify/v1/events?per_page=10&page=1"`

== Frequently Asked Questions ==

= Who can access the endpoint? =
Only authenticated users with the `manage_options` capability.

= Does this work without EventON? =
No. EventON must be active so the `ajde_events` post type exists.

= Can I disable the API without deactivating the plugin? =
Yes. Go to Settings -> EventON APIfy and uncheck "Event API".

= Can I disable only writes and leave reads enabled? =
Yes. Leave "Event API" enabled and turn off only the `Create events`, `Update events`, or `Delete events` capabilities.

= How do I use this with mcp-wp or another generic WordPress MCP server? =
Use `ajde_events` as the content type and follow the MCP schema manifest. The manifest advertises `/wp-json/eventonapify/v1/events` as the preferred endpoint for EventON event reads and writes, while the optional WP v2 compatibility toggle separately exposes `/wp-json/wp/v2/ajde_events` and the related taxonomy routes for clients that specifically need the standard WordPress namespace.

= Can wp/v2 clients send EventON fields inside custom_fields or fields? =
Yes. The plugin accepts EventON field payloads either directly on the request body or nested under `custom_fields` / `fields`.

= Does the plugin publish a machine-readable schema for MCP servers? =
Yes. Fetch `/wp-json/eventonapify/v1/mcp-schema` or `/wp-json/eventonapify/v1/mcp-schema/ajde_events` to discover the executable EventON contract, including `preferred_endpoint: eventonapify/v1/events`, `preferred_write_mode: fields`, normalized field definitions, and create/update examples.

= How do I assign event types? =
Send `event_type` as an array or a comma-separated string in create or update requests.

= What happens if a date is invalid? =
The API responds with a `400` error explaining which date/time combination could not be parsed.

== Changelog ==

= 3.6.0 =
* Requires WordPress 7.2 and PHP 8.4. Sites on older versions keep the previous release.
* Process RSVP summaries, filtered lists, sync and deletion in batches of 100. Return a generic HTTP 500 on detected RSVP read errors.
* Declare WordPress 7.2 compatibility.
* Refresh development tooling and run the REST integration smoke suite on WordPress 7.2 in CI.
* Keep reading when an RSVP is created during a list or summary request, instead of returning HTTP 500.
* Cover RSVP lists, summaries and the delete cascade in the WordPress integration smoke.

= 3.5.4 =
* The stable-tag workflow now starts the release packaging workflow after creating a tag, so GitHub Releases receive the installable plugin zip automatically.

= 3.5.3 =
* Location payloads accept one or two image attachment IDs in `location.image_ids`; an empty array clears them. Invalid or non-image attachments return a 400 error.
* Event reads return `location.image_ids` and full-size URLs in `location.images`. The MCP manifest, OpenAPI document, and Postman example describe the new fields.

= 3.5.2 =
* The `ajde_events` MCP manifest advertises `preferred_endpoint: eventonapify/v1/events` instead of `wp/v2/ajde_events`, so clients write through the transactional route. `wp/v2/ajde_events` moves to `related_endpoints` as a secondary route.
* The manifest create rule is `required_for_create: ["title"]` plus the new `one_of_required_for_create: [["start_date", "start_at"]]`, matching the REST write, which accepts `start_at` in place of `start_date`. `start_date` no longer claims `required_on: create`.
* `supported_operations` for `ajde_events` now includes `delete`.
* `location.lat` and `location.lon` are typed `["string", "number"]` in the manifest and in the `wp/v2` field schema, so numeric coordinates pass `wp/v2` validation.
* The `repeat.intervals` item shape now lists `start_timestamp`, `end_timestamp`, `start_date`, `start_time`, `end_date`, and `end_time` alongside `start_at` and `end_at`.
* `event_type` and `tags` descriptions now say that string items are exact term names and numeric values are term IDs.
* Field definitions in the manifest now publish `also_accepts`, so clients accept the comma-separated form of `event_type` and `tags`. Their items are typed `["string", "integer"]` for numeric term IDs.
* The manifest `schema_version` stays `1.0.0`; every change is additive or a value change.

= 3.5.1 =
* `repeat.intervals` items with no readable start and end now return `400 eventon_apify_invalid_repeat_interval` naming the item's index, instead of being dropped silently.

= 3.5.0 =
* New read-only WordPress abilities: `eventon-apify/get-status`, `eventon-apify/search-events`, `eventon-apify/get-event`, administrator-only in execution and discovery.
* Uses the WordPress 7.1 abilities `public` flag and `wp_get_abilities_item_include` filter.
* Requires WordPress 7.1; tested up to 7.1.2. PHP 8.0+ unchanged.

= 3.4.0 =
* Database errors on event create/update no longer leak SQL error text in the response.
* `wp/v2` compatibility mode leaves routes EventON registers itself (EventON 5) with EventON's own access rules; only routes it adds are administrator-only.
* A missing EventON returns `503` instead of `500`.
* Repeat input is bounded (count 500, gap 365, 500 intervals), filterable with `eventon_apify_repeat_limits`.
* Unfiltered RSVP lists are paged in SQL, and the RSVP summary no longer builds full attendee payloads.
* Created events are published only after their meta and terms are saved.
* Rollback restores only what the failed write changed, including a scoped `evo_tax_meta` restore.
* New "RSVP cleanup on event delete" setting (on by default) for the existing cascade.
* New developer hooks: `eventon_apify_event_saved`, `eventon_apify_event_deleted`, `eventon_apify_format_event`, `eventon_apify_format_rsvp_attendee`, `eventon_apify_validate_event_payload`.
* Multisite-aware uninstall.

= 3.3.2 =
* Removed the textdomain loader that triggered `_load_textdomain_just_in_time` notices on WordPress 6.7+; the plugin ships no translations.
* `build.sh` now writes release zips into `dist/`.

= 3.3.1 =
* Extended the REST readiness test so every endpoint is pinned to its own capability toggle, not just the API master switch.
* Corrected the documented return type of the events list response builder. No behavior change.

= 3.3.0 =
* Raised the minimum supported WordPress version to 7.0 across the plugin header, readme, PHPCS deprecation baseline, and README.
* Removed the PHP 7 fallback path and its admin notice; `Requires PHP: 8.0` in the plugin header is the enforcement point.
* Tightened the `php-stubs/wordpress-stubs` development requirement to `^7.0`.

= 3.0.0 =
* Refactored plugin startup and event persistence into documented architectural boundaries with compensating rollback for partial writes.
* Extracted RSVP attendee access and formatting behind compatibility-preserving repository and formatter classes.
* Added release-blocking PHPCS, PHPStan, coverage, and RSVP performance gates, with immutable GitHub Actions pins.
* Corrected settings guidance so MCP schema routes are consistently documented as administrator-authenticated.

= 2.2.1 =
* Corrected the bundled OpenAPI spec version, which still read 2.1.1 in the 2.2.0 build; the release script now bumps and verifies it.

= 2.2.0 =
* Added support for a top-level `slug` on event create/update, sanitized and stored as the WordPress `post_name` (fixes #4).
* Restricted the public MCP schema manifest so the granular capability matrix and per-capability RSVP flags are returned only to authenticated administrators; anonymous callers receive coarse availability booleans only.
* Capped the events `slug` filter at 100 values and applied `sanitize_title` to every value to keep the `post_name__in` query bounded.
* Moved the settings-page styles and scripts into enqueued asset files so they are cacheable and no longer rendered inline.
* Restructured the plugin internals into focused modules and added a PHP unit test suite; no change to API behavior.
* Removed the orphaned RSVP delta-sync post meta (`_eventon_apify_updated_at_gmt`) during plugin uninstall.

= 2.1.1 =
* Fixed the `slug` filter dropping array input (`slug[]=a&slug[]=b`) by sanitizing each value while preserving both the comma-separated string and array forms.

= 2.1.0 =
* Added an exact `slug` filter to the `eventonapify/v1/events` list endpoint (accepts a single slug, a comma-separated list, or an array) so events can be resolved by slug or public URL without scanning the full collection.
* Added identifier-bearing `event_type_terms` and `tag_terms` arrays (`term_id`, `name`, `slug`) to event payloads alongside the existing label-only `event_type`/`tags` arrays, which remain unchanged for backward compatibility.

= 2.0.0 =
* Added native event date-range filtering to the `eventonapify/v1/events` list endpoint with `starts_on_or_after`, `starts_before`, `order`, and `orderby`.
* Published MCP read-contract metadata for `ajde_events`, including the read endpoint, list/get support, and filter mappings for bounded event reads.
* Kept event collection pagination and totals SQL-backed when filtering by date bounds for better performance on larger catalogs.
* Split the plugin bootstrap, admin UI, MCP manifest, and REST/event handlers into dedicated `includes/` modules.

= 1.8.0 =
* Added RSVP attendee delta sync with canonical `updated_at` timestamps plus `updated_after` and `updated_after_id` checkpoint parameters.

= 1.6.0 =
* Corrected the `ajde_events` MCP manifest contract so `preferred_endpoint` now advertises `/wp-json/eventonapify/v1/events`, matching the working EventON APIfy events routes.
* Updated the settings-page manifest guidance plus the packaged and repository documentation to direct MCP clients to the advertised custom events endpoint instead of the dead `wp/v2/ajde_events` route.

= 1.3.4 =
* Hardened the optional `wp/v2` compatibility layer so EventON compatibility routes stay administrator-only.
* Added translation bootstrapping and localized the primary admin/settings UI strings.
* Added privacy documentation, improved the security reporting policy, and completed uninstall cleanup for plugin-owned options.

= 1.3.2 =
* Preserved the Event API toggle, capability map, and `WP v2 compatibility` toggle across future upgrades by keeping and restoring a backup snapshot of those settings.
* Added activation and runtime bootstrap safeguards so missing settings are recreated from the backup instead of silently falling back to disabled defaults.

= 1.3.1 =
* Accepted EventON `wp/v2` write payloads nested under `custom_fields` and `fields`, matching the documented MCP compatibility formats.
* Clarified MCP and `wp/v2` documentation around wrapped EventON field payloads for date/time writes.

 = 1.2.0 =
* Reworked the MCP manifest into the executable contract shape expected by `mcp-wp-cpt`.
* Added `preferred_endpoint`, `preferred_write_mode`, normalized `fields`, executable `validation_rules`, and `examples.create` / `examples.update`.
* Published additional runtime validation notes for checks that are enforced by the plugin but not by the generic contract interpreter.

= 1.1.0 =
* Added a read-only MCP schema manifest at `/wp-json/eventonapify/v1/mcp-schema`.
* Published shared EventON field definitions, validation rules, and example payloads for `ajde_events`.
* Documented manifest discovery in settings and packaged docs.

= 1.0.0 =
* Initial stable release.
* Protected CRUD endpoints for EventON events.
* Settings toggle for endpoint enable/disable, plus per-capability route controls.
* Optional `wp/v2` compatibility mode for generic WordPress clients and MCP tools.
* EventON metadata handling for dates, times, locations, organizer, and color.
* Git Updater compatibility metadata and packaging docs for GitHub release assets.

== Upgrade Notice ==

= 3.6.0 =
Declares WordPress 7.2 compatibility. Requires WordPress 7.2 and PHP 8.4.

= 3.5.0 =
Requires WordPress 7.1 or higher. Sites on WordPress 7.0 should stay on 3.4.0 until they upgrade WordPress.

= 3.3.0 =
Requires WordPress 7.0 or higher. Sites on an earlier version should stay on 3.2.3 until they upgrade WordPress.

= 1.6.0 =
Corrects the MCP manifest so contract-driven clients route `ajde_events` operations to the working EventON APIfy events endpoint.

= 1.3.4 =
Improves `wp/v2` compatibility hardening, localization readiness, privacy documentation, and uninstall cleanup.

= 1.3.2 =
Prevents future upgrades from silently disabling the Event API or `WP v2 compatibility` when the saved options go missing.

= 1.3.1 =
Fixes `wp/v2` compatibility writes for EventON date and other field payloads sent inside `custom_fields` or `fields`.

= 1.2.0 =
Aligns the MCP manifest with the executable plugin contract used by `mcp-wp-cpt`.
