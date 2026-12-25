<?php
/**
 * WordPress 7 integration smoke assertions, executed with `wp eval-file`.
 */

if (!defined('ABSPATH')) {
    exit(1);
}

$expected_wordpress = getenv('WP_CORE_VERSION') ?: '7.1.2';
$actual_wordpress = get_bloginfo('version');
if ($actual_wordpress !== $expected_wordpress) {
    throw new RuntimeException('Expected WordPress ' . $expected_wordpress . ', got ' . $actual_wordpress);
}

register_post_type('ajde_events', array('public' => false));
// The RSVP addon is proprietary, so the smoke supplies the two things the availability
// check looks for. Both must exist before rest_api_init, which is when RSVP routes register.
if (!class_exists('EventON_rsvp')) {
    class EventON_rsvp {}
}
register_post_type('evo-rsvp', array('public' => false));
register_taxonomy('event_type', 'ajde_events');
register_taxonomy('event_location', 'ajde_events');
register_taxonomy('event_organizer', 'ajde_events');

$administrator = get_user_by('login', 'admin');
if (!$administrator) {
    throw new RuntimeException('Integration administrator fixture is missing.');
}

wp_set_current_user(0);
$permission = eventon_apify_admin_only();
if ($permission !== false) {
    throw new RuntimeException('Anonymous requests must not pass API authorization.');
}

wp_set_current_user($administrator->ID);
if (!eventon_apify_admin_only()) {
    throw new RuntimeException('Administrator must pass API authorization.');
}

$server = rest_get_server();
do_action('rest_api_init', $server);
$routes = $server->get_routes();

foreach (array('/eventonapify/v1/mcp-schema', '/eventonapify/v1/events') as $route) {
    if (!isset($routes[$route])) {
        throw new RuntimeException('Missing REST route: ' . $route);
    }
}

$schema_endpoint = $routes['/eventonapify/v1/mcp-schema'][0];
wp_set_current_user(0);
if (call_user_func($schema_endpoint['permission_callback']) !== false) {
    throw new RuntimeException('Schema discovery must reject anonymous requests.');
}

$event_endpoints = $routes['/eventonapify/v1/events'];
$create_endpoint = null;
foreach ($event_endpoints as $endpoint) {
    if (!empty($endpoint['methods']['POST'])) {
        $create_endpoint = $endpoint;
        break;
    }
}

if (!$create_endpoint) {
    throw new RuntimeException('The events route must expose a create endpoint.');
}

/*
 * Create-required fields are deliberately NOT marked required at the arg layer:
 * a client may send title inside the fields/custom_fields wrapper, and an
 * arg-level requirement would reject that with a 400 before normalization runs.
 * The route publishes the fields; the requirement is asserted below by
 * dispatching real requests, which is where the behavior actually lives.
 */
foreach (array('title', 'start_date') as $field) {
    if (!isset($create_endpoint['args'][$field])) {
        throw new RuntimeException('Create-event REST schema must publish ' . $field . '.');
    }
}

$post_id = wp_insert_post(
    array(
        'post_type' => 'ajde_events',
        'post_status' => 'draft',
        'post_title' => 'Before rollback',
    )
);
update_post_meta($post_id, 'evcal_event_color', '112233');

$rollback_result = EventON_APIfy_Event_Write_Coordinator::persist(
    $post_id,
    array(
        'event_color' => 'abcdef',
        // event_faq is intentionally absent from this fixture, forcing the
        // taxonomy phase to fail after metadata has changed.
        'faq_items' => array(array('question' => 'Rollback?', 'answer' => 'Yes')),
    ),
    false,
    array('ID' => $post_id, 'post_title' => 'Must roll back')
);

if (!is_wp_error($rollback_result)) {
    throw new RuntimeException('Expected the integration write to fail during taxonomy persistence.');
}

if (get_post($post_id)->post_title !== 'Before rollback') {
    throw new RuntimeException('Post fields were not restored after a partial write failure.');
}

if (get_post_meta($post_id, 'evcal_event_color', true) !== '112233') {
    throw new RuntimeException('Post metadata was not restored after a partial write failure.');
}

/*
 * Rollback also has to restore taxonomy assignments and EventON's shared
 * evo_tax_meta option. WordPress gives no transaction across either, so these
 * are the two compensating writes most likely to regress unnoticed. Term
 * creation requires manage_options, so this runs as the administrator.
 */
wp_set_current_user($administrator->ID);

$baseline_type = term_exists('Baseline Type', 'event_type');
if (!$baseline_type) {
    $baseline_type = wp_insert_term('Baseline Type', 'event_type');
}
if (is_wp_error($baseline_type)) {
    throw new RuntimeException('Could not create the baseline event_type fixture.');
}
$baseline_type_id = (int) $baseline_type['term_id'];

$terms_post_id = wp_insert_post(
    array(
        'post_type' => 'ajde_events',
        'post_status' => 'draft',
        'post_title' => 'Terms before rollback',
    )
);
wp_set_object_terms($terms_post_id, array($baseline_type_id), 'event_type', false);

$baseline_tax_meta = array(
    'event_location' => array(
        4242 => array('location_address' => 'Baseline St'),
    ),
);
update_option('evo_tax_meta', $baseline_tax_meta);

// event_type and the location term both persist before faq_items reaches the
// unregistered event_faq taxonomy, so terms and evo_tax_meta have both already
// changed by the time the write fails.
$terms_rollback_result = EventON_APIfy_Event_Write_Coordinator::persist(
    $terms_post_id,
    array(
        'event_type' => array('Replacement Type'),
        'location_name' => 'Rollback Hall',
        'location_address' => '1 Rollback Way',
        'faq_items' => array(array('question' => 'Rollback?', 'answer' => 'Yes')),
    ),
    false,
    array('ID' => $terms_post_id)
);

if (!is_wp_error($terms_rollback_result)) {
    throw new RuntimeException('Expected the taxonomy-phase write to fail.');
}

$restored_types = wp_get_object_terms($terms_post_id, 'event_type', array('fields' => 'ids'));
if (is_wp_error($restored_types) || array_map('intval', $restored_types) !== array($baseline_type_id)) {
    throw new RuntimeException('Taxonomy assignments were not restored after a partial write failure.');
}

if (get_option('evo_tax_meta') !== $baseline_tax_meta) {
    throw new RuntimeException('EventON shared taxonomy metadata was not restored after a partial write failure.');
}

/*
 * Dispatch real requests through the REST server. Route args declare
 * sanitize_callback, validate_callback, and enum constraints that nothing else
 * in the suite exercises: a typo in a callback name registers cleanly and only
 * surfaces on a live request.
 */
update_option('eventon_apify_enable_api', true);

/**
 * Dispatch one eventonapify/v1 request and return its status code.
 *
 * @param array<string, mixed> $query_params Query parameters.
 */
function eventon_smoke_dispatch_status(WP_REST_Server $server, $method, $route, array $query_params = array()) {
    $request = new WP_REST_Request($method, $route);
    $request->set_query_params($query_params);

    return $server->dispatch($request)->get_status();
}

wp_set_current_user(0);
$anonymous_status = eventon_smoke_dispatch_status($server, 'GET', '/eventonapify/v1/events');
if ($anonymous_status !== 401) {
    throw new RuntimeException('Anonymous list requests must be rejected, got status ' . $anonymous_status . '.');
}

wp_set_current_user($administrator->ID);

// A search that matches nothing keeps the response off the EventON-dependent
// formatting path, so this asserts dispatch and arg wiring, nothing more.
$list_request = new WP_REST_Request('GET', '/eventonapify/v1/events');
$list_request->set_query_params(array('search' => '__no_such_event__'));
$list_response = $server->dispatch($list_request);

if ($list_response->get_status() !== 200) {
    throw new RuntimeException('Authorized list requests must succeed, got status ' . $list_response->get_status() . '.');
}

$list_data = $list_response->get_data();
if (!is_array($list_data) || !array_key_exists('events', $list_data) || $list_data['events'] !== array()) {
    throw new RuntimeException('List responses must carry an events collection.');
}

// Args carrying an explicit validate_callback reject. Note that WordPress does
// not apply rest_validate_request_arg to hand-registered args, so an arg with
// only a schema and a sanitize_callback never rejects; see the pagination
// assertions below for the ones that clamp instead.
foreach (
    array(
        'an unknown orderby' => array('orderby' => 'not_a_field'),
        'an unknown order direction' => array('order' => 'sideways'),
        'a malformed date filter' => array('starts_on_or_after' => 'not-a-date'),
        'a malformed upper date bound' => array('starts_before' => 'not-a-date'),
    ) as $label => $query_params
) {
    $status = eventon_smoke_dispatch_status($server, 'GET', '/eventonapify/v1/events', $query_params);
    if ($status !== 400) {
        throw new RuntimeException('Expected 400 for ' . $label . ', got status ' . $status . '.');
    }
}

// per_page and page declare minimum/maximum for documentation but carry no
// validate_callback, so out-of-range values are clamped by their sanitizers
// rather than rejected. Pinning the clamp keeps that contract honest.
foreach (
    array(
        array('query' => array('per_page' => 101), 'key' => 'per_page', 'expected' => 100),
        array('query' => array('per_page' => 0), 'key' => 'per_page', 'expected' => 20),
        array('query' => array('page' => 0), 'key' => 'page', 'expected' => 1),
    ) as $case
) {
    $request = new WP_REST_Request('GET', '/eventonapify/v1/events');
    $request->set_query_params(array_merge(array('search' => '__no_such_event__'), $case['query']));
    $response = $server->dispatch($request);

    if ($response->get_status() !== 200) {
        throw new RuntimeException('Out-of-range pagination must be clamped, not rejected.');
    }

    $data = $response->get_data();
    if (($data[$case['key']] ?? null) !== $case['expected']) {
        throw new RuntimeException(
            'Expected ' . $case['key'] . ' to clamp to ' . $case['expected']
            . ', got ' . var_export($data[$case['key']] ?? null, true) . '.'
        );
    }
}

/*
 * Create-required fields are enforced after wrapper normalization, so both
 * shapes have to be exercised: a bare payload missing title must fail, and the
 * same title supplied inside the fields wrapper must succeed.
 */
$missing_title = new WP_REST_Request('POST', '/eventonapify/v1/events');
$missing_title->set_header('content-type', 'application/json');
$missing_title->set_body(wp_json_encode(array('start_date' => '2030-01-01')));
$missing_title_response = $server->dispatch($missing_title);

if ($missing_title_response->get_status() !== 400) {
    throw new RuntimeException('Creating an event without a title must fail, got status ' . $missing_title_response->get_status() . '.');
}

$missing_title_data = $missing_title_response->get_data();
if (($missing_title_data['code'] ?? '') !== 'eventon_apify_missing_title') {
    throw new RuntimeException('Expected eventon_apify_missing_title, got ' . var_export($missing_title_data['code'] ?? null, true) . '.');
}

$wrapped_create = new WP_REST_Request('POST', '/eventonapify/v1/events');
$wrapped_create->set_header('content-type', 'application/json');
$wrapped_create->set_body(wp_json_encode(array(
    'fields' => array('title' => 'Wrapper Create', 'start_date' => '2030-01-01'),
)));
$wrapped_create_response = $server->dispatch($wrapped_create);

if ($wrapped_create_response->get_status() !== 201) {
    throw new RuntimeException('A fields-wrapper create must succeed, got status ' . $wrapped_create_response->get_status() . '.');
}

/*
 * A published create is inserted as a draft and only transitions to publish
 * once meta and terms are saved, so publish listeners always see a complete
 * event. Record what a publish listener can read at that moment.
 */
$publish_saw_start = null;
$publish_listener = static function ($new_status, $old_status, $post) use (&$publish_saw_start) {
    // Only the transition into publish: a publish -> publish re-save after
    // meta is written would otherwise overwrite what the first one saw.
    if ($new_status === 'publish' && $old_status !== 'publish' && $post->post_type === 'ajde_events') {
        $publish_saw_start = get_post_meta($post->ID, 'evcal_srow', true);
    }
};
add_action('transition_post_status', $publish_listener, 10, 3);

$published_create = new WP_REST_Request('POST', '/eventonapify/v1/events');
$published_create->set_header('content-type', 'application/json');
$published_create->set_body(wp_json_encode(array('title' => 'Published Create', 'start_date' => '2030-02-01', 'status' => 'publish')));
$published_create_response = $server->dispatch($published_create);
remove_action('transition_post_status', $publish_listener, 10);

if ($published_create_response->get_status() !== 201 || ($published_create_response->get_data()['status'] ?? '') !== 'publish') {
    throw new RuntimeException('A create with status publish must return 201 and a published event.');
}

if ((string) $publish_saw_start === '') {
    throw new RuntimeException('The publish transition ran before the event start meta was saved.');
}

// The format filter reaches real REST output.
$format_marker = static function ($event) {
    $event['smoke_marker'] = true;
    return $event;
};
add_filter('eventon_apify_format_event', $format_marker);
$filtered_read = $server->dispatch(new WP_REST_Request('GET', '/eventonapify/v1/events/' . (int) $published_create_response->get_data()['id']));
remove_filter('eventon_apify_format_event', $format_marker);

if (empty($filtered_read->get_data()['smoke_marker'])) {
    throw new RuntimeException('eventon_apify_format_event must filter single-event responses.');
}

/*
 * WordPress abilities. Core validates input against the schema, checks the
 * permission callback, and validates output, so these run through the real
 * WP_Ability::execute() and the real /wp-abilities/v1 controllers.
 */
$published_id = (int) $published_create_response->get_data()['id'];
$search_ability = wp_get_ability('eventon-apify/search-events');
$get_ability = wp_get_ability('eventon-apify/get-event');
$status_ability = wp_get_ability('eventon-apify/get-status');
if (!$search_ability || !$get_ability || !$status_ability) {
    throw new RuntimeException('The three EventON APIfy abilities must be registered.');
}

wp_set_current_user($administrator->ID);
$ability_search = $search_ability->execute(array('search' => 'Published Create', 'per_page' => 5));
if (is_wp_error($ability_search)) {
    throw new RuntimeException('search-events failed: ' . $ability_search->get_error_message());
}
$rest_search = $server->dispatch((static function () {
    $request = new WP_REST_Request('GET', '/eventonapify/v1/events');
    $request->set_query_params(array('search' => 'Published Create', 'per_page' => 5));
    return $request;
})())->get_data();
if (wp_list_pluck($ability_search['events'], 'id') !== wp_list_pluck($rest_search['events'], 'id') || $ability_search['total'] !== $rest_search['total']) {
    throw new RuntimeException('search-events must return the same events and total as GET /events.');
}
$rest_event = $rest_search['events'][0];
$expected_summary = array(
    'id' => $rest_event['id'],
    'title' => $rest_event['title'],
    'start_at' => $rest_event['start_at'],
    'timezone' => $rest_event['timezone']['key'],
    'event_status' => $rest_event['event_status'],
);
if (array_intersect_key($ability_search['events'][0], $expected_summary) != $expected_summary) {
    throw new RuntimeException('search-events summary fields must match the REST event: ' . wp_json_encode($ability_search['events'][0]));
}

$ability_event = $get_ability->execute(array('id' => $published_id));
if (is_wp_error($ability_event) || ($ability_event['title'] ?? '') !== 'Published Create') {
    throw new RuntimeException('get-event must return the event GET /events/<id> returns.');
}

foreach (array(array('per_page' => 500), array('unexpected' => true), array('status' => array('trash'))) as $bad_input) {
    $invalid = $search_ability->execute($bad_input);
    if (!is_wp_error($invalid) || $invalid->get_error_code() !== 'ability_invalid_input') {
        throw new RuntimeException('search-events must reject input outside its schema: ' . wp_json_encode($bad_input));
    }
}
if (!is_wp_error($get_ability->execute(array()))) {
    throw new RuntimeException('get-event must require an id.');
}

// The per-operation toggle and the master switch reach abilities through the route.
update_option('eventon_apify_api_capabilities', array_merge(eventon_apify_get_api_capabilities(), array('list' => false)));
$toggled = $search_ability->execute(array());
if (!is_wp_error($toggled) || $toggled->get_error_code() !== 'eventon_apify_capability_disabled') {
    throw new RuntimeException('search-events must honor the List events toggle.');
}
update_option('eventon_apify_api_capabilities', array_merge(eventon_apify_get_api_capabilities(), array('list' => true)));

update_option('eventon_apify_enable_api', false);
$disabled = $get_ability->execute(array('id' => $published_id));
if (!is_wp_error($disabled) || $disabled->get_error_code() !== 'eventon_apify_disabled') {
    throw new RuntimeException('get-event must honor the API master switch.');
}
$status_while_disabled = $status_ability->execute();
if (is_wp_error($status_while_disabled) || $status_while_disabled['custom_event_api_enabled'] !== false) {
    throw new RuntimeException('get-status must report a disabled API rather than fail.');
}
update_option('eventon_apify_enable_api', true);

// Administrators discover and run the abilities over core's REST API.
$ability_names = static function ($server) {
    $response = $server->dispatch(new WP_REST_Request('GET', '/wp-abilities/v1/abilities'));
    return array_values(array_filter(wp_list_pluck((array) $response->get_data(), 'name'), 'eventon_apify_is_own_ability_name'));
};
if ($ability_names($server) !== array('eventon-apify/get-status', 'eventon-apify/search-events', 'eventon-apify/get-event')) {
    throw new RuntimeException('Administrators must discover the three abilities over REST.');
}
$run = new WP_REST_Request('GET', '/wp-abilities/v1/abilities/eventon-apify/get-event/run');
$run->set_query_params(array('input' => array('id' => $published_id)));
$run_response = $server->dispatch($run);
if ($run_response->get_status() !== 200 || ($run_response->get_data()['id'] ?? 0) !== $published_id) {
    throw new RuntimeException('get-event must run over REST for administrators, got ' . $run_response->get_status() . '.');
}

// Subscribers can list core's abilities but must not discover or run these.
$subscriber_id = username_exists('smoke-subscriber') ?: wp_insert_user(array('user_login' => 'smoke-subscriber', 'user_pass' => wp_generate_password(), 'role' => 'subscriber'));
if (is_wp_error($subscriber_id)) {
    throw new RuntimeException('Could not create the subscriber fixture: ' . $subscriber_id->get_error_message());
}
wp_set_current_user($subscriber_id);
if ($ability_names($server) !== array()) {
    throw new RuntimeException('Subscribers must not discover EventON APIfy abilities.');
}
if (array_filter(array_keys(wp_get_abilities()), 'eventon_apify_is_own_ability_name')) {
    throw new RuntimeException('wp_get_abilities() must hide EventON APIfy abilities from subscribers.');
}
foreach (array('/wp-abilities/v1/abilities/eventon-apify/get-event', '/wp-abilities/v1/abilities/eventon-apify/get-status/run') as $route) {
    $status = $server->dispatch(new WP_REST_Request('GET', $route))->get_status();
    if ($status !== 403) {
        throw new RuntimeException($route . ' must be refused for subscribers, got ' . $status . '.');
    }
}
$denied = $search_ability->execute(array());
if (!is_wp_error($denied) || $denied->get_error_code() !== 'ability_invalid_permissions') {
    throw new RuntimeException('search-events must refuse subscribers.');
}
wp_set_current_user($administrator->ID);

// RSVP reads and the delete cascade against real queries.
foreach (array('/eventonapify/v1/events/(?P<id>\\d+)/rsvps', '/eventonapify/v1/events/(?P<id>\\d+)/rsvps/summary') as $route) {
    if (!isset($routes[$route])) {
        throw new RuntimeException('Missing REST route: ' . $route);
    }
}
$capabilities_before_rsvp = eventon_apify_get_api_capabilities();
update_option('eventon_apify_api_capabilities', array_merge($capabilities_before_rsvp, array('rsvp_attendees' => true, 'rsvp_counts' => true)));
update_option(EVENTON_APIFY_OPTION_CASCADE_DELETE_RSVPS, true);

$rsvp_event_id = wp_insert_post(array('post_type' => 'ajde_events', 'post_status' => 'publish', 'post_title' => 'Smoke RSVP event'));
$neighbour_event_id = wp_insert_post(array('post_type' => 'ajde_events', 'post_status' => 'publish', 'post_title' => 'Smoke RSVP neighbour'));
$make_rsvp = static function ($event_id, $index) {
    $id = wp_insert_post(array('post_type' => 'evo-rsvp', 'post_status' => 'publish', 'post_title' => 'Smoke rider ' . $index));
    $meta = array(
        'e_id' => (string) $event_id,
        'first_name' => 'Smoke',
        'last_name' => 'Rider ' . $index,
        'email' => 'rider' . $index . '@example.test',
        'rsvp' => $index % 2 === 0 ? 'y' : 'n',
        'count' => (string) (1 + $index % 3),
        'status' => 'check-in',
    );
    foreach ($meta as $key => $value) {
        update_post_meta($id, $key, $value);
    }
    return $id;
};

// 205 rows span three batches of 100, so both batch boundaries are crossed.
$rsvp_ids = array();
$expected_yes = 0;
$expected_yes_total = 0;
for ($index = 0; $index < 205; $index++) {
    $rsvp_ids[] = $make_rsvp($rsvp_event_id, $index);
    if ($index % 2 === 0) {
        $expected_yes++;
        $expected_yes_total += 1 + $index % 3;
    }
}
$neighbour_ids = array($make_rsvp($neighbour_event_id, 900), $make_rsvp($neighbour_event_id, 901), $make_rsvp($neighbour_event_id, 902));

$rsvp_route = '/eventonapify/v1/events/' . $rsvp_event_id . '/rsvps';
$expected_page = array_slice(array_reverse($rsvp_ids), 60, 60);
foreach (array('SQL-paged' => array(), 'batched' => array('search' => 'smoke')) as $label => $extra) {
    $request = new WP_REST_Request('GET', $rsvp_route);
    $request->set_query_params(array('page' => 2, 'per_page' => 60) + $extra);
    $response = $server->dispatch($request);
    $data = $response->get_data();
    if ($response->get_status() !== 200 || ($data['total'] ?? null) !== 205 || array_column($data['attendees'] ?? array(), 'id') !== $expected_page) {
        throw new RuntimeException('The ' . $label . ' RSVP list must return page 2 of 205 attendees in ID order, got status ' . $response->get_status() . ' and total ' . wp_json_encode($data['total'] ?? null) . '.');
    }
}

$summary_response = $server->dispatch(new WP_REST_Request('GET', $rsvp_route . '/summary'));
$summary = $summary_response->get_data();
if ($summary_response->get_status() !== 200 || ($summary['yes_submissions'] ?? null) !== $expected_yes || ($summary['yes_attendees_total'] ?? null) !== $expected_yes_total) {
    throw new RuntimeException('The RSVP summary must count every batch and only this event, got ' . wp_json_encode($summary) . '.');
}

// Permanently deleting the event removes its RSVPs across all pages and nothing else.
wp_delete_post($rsvp_event_id, true);
$surviving = get_posts(array('post_type' => 'evo-rsvp', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC'));
if (array_intersect($rsvp_ids, $surviving)) {
    throw new RuntimeException('The delete cascade left ' . count(array_intersect($rsvp_ids, $surviving)) . ' RSVPs behind.');
}
if (array_values(array_intersect($surviving, $neighbour_ids)) !== $neighbour_ids) {
    throw new RuntimeException('The delete cascade removed RSVPs that belong to another event.');
}
wp_delete_post($neighbour_event_id, true);
update_option('eventon_apify_api_capabilities', $capabilities_before_rsvp);

// The master switch has to close the route for an otherwise authorized caller.
update_option('eventon_apify_enable_api', false);
$disabled_status = eventon_smoke_dispatch_status($server, 'GET', '/eventonapify/v1/events');
if ($disabled_status !== 403) {
    throw new RuntimeException('A disabled API must refuse authorized requests, got status ' . $disabled_status . '.');
}
update_option('eventon_apify_enable_api', true);

echo "WordPress $actual_wordpress REST integration smoke passed.\n";
