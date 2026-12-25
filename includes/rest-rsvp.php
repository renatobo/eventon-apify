<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Record a canonical change timestamp whenever an RSVP post itself is saved.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Saved post object.
 * @param bool    $update  Whether this is an update.
 */
function eventon_apify_touch_rsvp_post_on_save($post_id, $post) {

    if (!($post instanceof WP_Post) || $post->post_type !== 'evo-rsvp') {
        return;
    }

    if (wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
        return;
    }

    eventon_apify_queue_rsvp_touch($post_id);
}

/**
 * Record a canonical change timestamp whenever RSVP meta is added, updated, or deleted.
 *
 * @param int|string $meta_id    Meta row ID.
 * @param int|string $post_id    Post ID.
 * @param string     $meta_key   Meta key.
 * @param mixed      $meta_value Meta value.
 */
function eventon_apify_touch_rsvp_post_on_meta_change($_meta_id, $post_id, $meta_key) {

    $post_id = absint($post_id);
    if ($post_id < 1 || $meta_key === EVENTON_APIFY_RSVP_UPDATED_AT_META) {
        return;
    }

    if (get_post_type($post_id) !== 'evo-rsvp') {
        return;
    }

    eventon_apify_queue_rsvp_touch($post_id);
}

/**
 * Queue an RSVP for one change-timestamp write at the end of the request.
 *
 * One EventON save touches a dozen or more meta keys. Writing at the end
 * rather than at the first change keeps delta sync correct: a timestamp taken
 * before the last change could equal a checkpoint a client read mid-request,
 * and the later changes would never sort after it.
 */
function eventon_apify_queue_rsvp_touch($post_id) {
    $GLOBALS['eventon_apify_pending_rsvp_touches'][absint($post_id)] = true;
}

/**
 * Return the RSVP IDs waiting for a change-timestamp write.
 *
 * @return array<int, int>
 */
function eventon_apify_get_pending_rsvp_touches() {
    return array_keys($GLOBALS['eventon_apify_pending_rsvp_touches'] ?? array());
}

/**
 * Write one change timestamp per queued RSVP. Hooked on shutdown.
 */
function eventon_apify_flush_rsvp_touches() {
    $pending = eventon_apify_get_pending_rsvp_touches();
    $GLOBALS['eventon_apify_pending_rsvp_touches'] = array();

    foreach ($pending as $post_id) {
        eventon_apify_touch_rsvp_post($post_id);
    }
}

/**
 * Persist the canonical RSVP change timestamp in GMT.
 */
function eventon_apify_touch_rsvp_post($post_id) {
    $now = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true)), new DateTimeZone('UTC'));
    if (!$now instanceof DateTimeImmutable) {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    update_post_meta($post_id, EVENTON_APIFY_RSVP_UPDATED_AT_META, $now->format('Y-m-d H:i:s.u'));
}

/**
 * Whether permanently deleting an event also deletes its RSVP records.
 *
 * Defaults on when the option is missing, matching the seeded value.
 */
function eventon_apify_is_rsvp_cascade_delete_enabled() {
    return (bool) get_option(EVENTON_APIFY_OPTION_CASCADE_DELETE_RSVPS, true);
}

/**
 * Permanently delete RSVP records tied to an EventON event being deleted.
 *
 * Runs on before_delete_post so evo-rsvp posts are not orphaned when an
 * ajde_events post is erased permanently. This fires for every deletion path
 * (wp-admin, WP-CLI, other plugins), not only the API, so it is gated by its
 * own setting and read at call time rather than at registration.
 *
 * @param int $post_id Post ID being deleted.
 */
function eventon_apify_delete_event_rsvps_on_event_delete($post_id) {
    if (!eventon_apify_is_rsvp_cascade_delete_enabled()) {
        return;
    }

    $post_id = absint($post_id);

    if ($post_id < 1 || get_post_type($post_id) !== 'ajde_events' || !post_type_exists('evo-rsvp')) {
        return;
    }

    // Always read the first remaining page. Offset paging skips rows after deletion.
    $failed = array();
    $previous_first = null;
    do {
        $ids = get_posts(array(
            'post_type' => 'evo-rsvp',
            'post_status' => 'any',
            'numberposts' => 100,
            'orderby' => 'ID',
            'order' => 'ASC',
            'post__not_in' => $failed,
            'cache_results' => false,
            'fields' => 'ids',
            'meta_key' => 'e_id',
            'meta_value' => (string) $post_id,
        ));
        if (\EventON_APIfy\RSVP_Attendee_Repository::query_failed() || ($ids && $ids[0] === $previous_first)) {
            do_action('eventon_apify_rsvp_cleanup_failed', $post_id, 0);
            return;
        }
        $previous_first = $ids[0] ?? null;
        foreach ($ids as $id) {
            if (!wp_delete_post((int) $id, true)) {
                $failed[] = (int) $id;
                do_action('eventon_apify_rsvp_cleanup_failed', $post_id, (int) $id);
            }
        }
    } while (count($ids) === 100);
}

/**
 * Return the RSVP summary (yes and waitlist buckets) for an EventON event.
 */
function eventon_apify_get_event_rsvp_summary(WP_REST_Request $request) {
    $ready = eventon_apify_assert_rsvp_api_capability_is_ready('rsvp_counts');
    if (is_wp_error($ready)) {
        return $ready;
    }

    $event = eventon_apify_get_event_post((int) $request->get_param('id'));
    if (is_wp_error($event)) {
        return $event;
    }

    $repeat_interval = eventon_apify_parse_rsvp_repeat_interval_filter($request->get_param('repeat_interval'));
    $totals = eventon_apify_summarize_rsvp_attendees(array());
    $error = eventon_apify_get_rsvp_repository()->each_batch($event->ID, true, static function (array $rows) use ($repeat_interval, &$totals) {
        $filtered = eventon_apify_filter_rsvp_attendees($rows, 'all', '', '', $repeat_interval);
        foreach (eventon_apify_summarize_rsvp_attendees($filtered) as $key => $value) {
            $totals[$key] += $value;
        }
    });
    if (is_wp_error($error)) {
        return $error;
    }

    return rest_ensure_response(
        array_merge(
            array(
                'event_id' => $event->ID,
                'event_title' => $event->post_title,
            ),
            $totals
        )
    );
}

/**
 * Compute EventON-aligned RSVP summary totals.
 *
 * Mirrors the RSVP addon's count sync: only rows with a positive stored
 * headcount are counted, and waitlisted rows are bucketed separately from the
 * yes totals instead of inflating them.
 *
 * @param array<int, array<string, mixed>> $attendees Attendee records.
 * @return array<string, int>
 */
function eventon_apify_summarize_rsvp_attendees(array $attendees) {
    $yes_submissions = 0;
    $yes_attendees_total = 0;
    $waitlist_records = 0;
    $waitlist_attendees_total = 0;

    foreach ($attendees as $attendee) {
        $headcount = absint($attendee['headcount'] ?? 0);
        if ($headcount < 1) {
            continue;
        }

        if (eventon_apify_rsvp_attendee_is_waitlisted($attendee)) {
            $waitlist_records++;
            $waitlist_attendees_total += $headcount;
            continue;
        }

        if (($attendee['rsvp'] ?? '') !== 'yes') {
            continue;
        }

        $yes_submissions++;
        $yes_attendees_total += $headcount;
    }

    return array(
        'yes_submissions' => $yes_submissions,
        'yes_attendees_total' => $yes_attendees_total,
        'yes_additional_attendees' => max(0, $yes_attendees_total - $yes_submissions),
        'waitlist_records' => $waitlist_records,
        'waitlist_attendees_total' => $waitlist_attendees_total,
    );
}

/**
 * Return true when an RSVP attendee row belongs in the waitlist bucket.
 *
 * EventON prioritizes checkin_status='waitlist' over the rsvp value when
 * bucketing counts, and waitlist-only submissions store rsvp='w'.
 */
function eventon_apify_rsvp_attendee_is_waitlisted(array $attendee) {
    return ($attendee['rsvp'] ?? '') === 'waitlist'
        || strtolower((string) ($attendee['status'] ?? '')) === 'waitlist';
}

/**
 * Apply the rsvp / status / search list filters to RSVP attendees.
 *
 * @param array<int, array<string, mixed>> $attendees       Attendee records.
 * @param string                           $rsvp_filter     'all', 'waitlist', or an exact rsvp value.
 * @param string                           $status_filter   '', 'all', or a lowercased status.
 * @param string                           $search          Lowercased search term, or ''.
 * @param int|null                         $repeat_interval Repeat instance to match, or null for all.
 * @return array<int, array<string, mixed>>
 */
function eventon_apify_filter_rsvp_attendees(array $attendees, $rsvp_filter, $status_filter, $search, $repeat_interval = null) {
    if ($repeat_interval !== null) {
        $attendees = array_values(
            array_filter(
                $attendees,
                static function (array $attendee) use ($repeat_interval) {
                    return absint($attendee['repeat_interval'] ?? 0) === $repeat_interval;
                }
            )
        );
    }

    if ($rsvp_filter === 'waitlist') {
        $attendees = array_values(array_filter($attendees, 'eventon_apify_rsvp_attendee_is_waitlisted'));
    } elseif ($rsvp_filter !== 'all') {
        $attendees = array_values(
            array_filter(
                $attendees,
                static function (array $attendee) use ($rsvp_filter) {
                    return ($attendee['rsvp'] ?? '') === $rsvp_filter;
                }
            )
        );
    }

    if ($status_filter !== '' && $status_filter !== 'all') {
        $attendees = array_values(
            array_filter(
                $attendees,
                static function (array $attendee) use ($status_filter) {
                    return strtolower((string) ($attendee['status'] ?? '')) === $status_filter;
                }
            )
        );
    }

    if ($search !== '') {
        $attendees = array_values(
            array_filter(
                $attendees,
                static function (array $attendee) use ($search) {
                    return eventon_apify_rsvp_attendee_matches_search($attendee, $search);
                }
            )
        );
    }

    return $attendees;
}

/**
 * Paginate a list, returning the requested page slice plus collection metadata.
 *
 * @param array<int, mixed> $items    Items to paginate.
 * @param int               $page     1-based page number.
 * @param int               $per_page Page size.
 * @return array<string, mixed>
 */
function eventon_apify_paginate_list(array $items, $page, $per_page) {
    $total = count($items);
    $pages = $total > 0 ? (int) ceil($total / $per_page) : 0;
    $offset = max(0, ($page - 1) * $per_page);

    return array(
        'total' => $total,
        'pages' => $pages,
        'page' => $page,
        'per_page' => $per_page,
        'items' => array_slice($items, $offset, $per_page),
    );
}

/**
 * List RSVP attendee records for an EventON event.
 */
function eventon_apify_get_event_rsvps(WP_REST_Request $request) {
    $ready = eventon_apify_assert_rsvp_api_capability_is_ready('rsvp_attendees');
    if (is_wp_error($ready)) {
        return $ready;
    }

    $event = eventon_apify_get_event_post((int) $request->get_param('id'));
    if (is_wp_error($event)) {
        return $event;
    }

    $rsvp_filter = eventon_apify_sanitize_rsvp_response_filter($request->get_param('rsvp'));
    $status_filter = strtolower(trim((string) $request->get_param('status')));
    $search = strtolower(trim((string) $request->get_param('search')));
    $repeat_interval = eventon_apify_parse_rsvp_repeat_interval_filter($request->get_param('repeat_interval'));
    $updated_after = eventon_apify_parse_rsvp_checkpoint_datetime($request->get_param('updated_after'));
    $updated_after_id = absint($request->get_param('updated_after_id'));

    if (false === $updated_after) {
        return new WP_Error(
            'eventon_apify_invalid_updated_after',
            'The updated_after parameter must be a valid ISO 8601 datetime.',
            array('status' => 400)
        );
    }

    if ($updated_after instanceof DateTimeImmutable && eventon_apify_rsvp_delta_filters_conflict($rsvp_filter, $status_filter, $search)) {
        return new WP_Error(
            'eventon_apify_invalid_rsvp_delta_filters',
            'The updated_after parameter cannot be combined with rsvp, status, or search filters.',
            array('status' => 400)
        );
    }

    $page = (int) $request->get_param('page');
    $per_page = (int) $request->get_param('per_page');

    if (eventon_apify_rsvp_list_can_page_in_sql($rsvp_filter, $status_filter, $search, $repeat_interval, $updated_after)) {
        $sql_page = eventon_apify_get_rsvp_repository()->find_page_by_event($event->ID, $page, $per_page);
        if (is_wp_error($sql_page)) {
            return $sql_page;
        }

        return rest_ensure_response(
            array(
                'total' => $sql_page['total'],
                'pages' => $sql_page['total'] > 0 ? (int) ceil($sql_page['total'] / $per_page) : 0,
                'page' => $page,
                'per_page' => $per_page,
                'attendees' => $sql_page['items'],
            )
        );
    }

    $checkpoint = $updated_after instanceof DateTimeImmutable ? eventon_apify_get_rsvp_datetime_sort_key($updated_after) : null;
    $offset = max(0, ($page - 1) * $per_page);
    $total = 0;
    $items = array();
    $candidates = new SplPriorityQueue();
    $error = eventon_apify_get_rsvp_repository()->each_batch($event->ID, false, static function (array $batch) use (
        $rsvp_filter, $status_filter, $search, $repeat_interval, $checkpoint, $updated_after_id, $offset, $per_page, $candidates, &$total, &$items
    ) {
        $matches = eventon_apify_filter_rsvp_attendees($batch, $rsvp_filter, $status_filter, $search, $repeat_interval);
        foreach ($matches as $row) {
            if ($checkpoint === null) {
                if ($total >= $offset && count($items) < $per_page) {
                    $items[] = $row;
                }
                $total++;
            } elseif (eventon_apify_rsvp_attendee_is_after_checkpoint($row, $checkpoint, $updated_after_id)) {
                // Evict the newest row beyond this page, including ties by ID.
                $candidates->insert($row, array(eventon_apify_get_rsvp_datetime_sort_key($row['updated_at'] ?? ''), (int) ($row['id'] ?? 0)));
                if ($candidates->count() > $offset + $per_page) {
                    $candidates->extract();
                }
                $total++;
            }
        }
    });
    if (is_wp_error($error)) {
        return $error;
    }
    while ($candidates->count() > $offset) {
        $items[] = $candidates->extract();
    }
    $paged_attendees = $checkpoint === null ? $items : array_reverse($items);
    $pages = (int) ceil($total / $per_page);
    $response = array(
        'total' => $total,
        'pages' => $pages,
        'page' => $page,
        'per_page' => $per_page,
        'attendees' => $paged_attendees,
    );

    if ($updated_after instanceof DateTimeImmutable) {
        $response['has_more'] = $page < $pages;
        $response['sync_checkpoint'] = eventon_apify_get_rsvp_sync_checkpoint(
            $paged_attendees,
            $updated_after->format('c'),
            $updated_after_id
        );
    }

    return rest_ensure_response(
        $response
    );
}

/**
 * Whether an RSVP list request can be paged in SQL.
 *
 * Every filter except the page itself runs in PHP over formatted attendees,
 * so SQL paging is only equivalent when none is set.
 *
 * @param string                 $rsvp_filter     Sanitized rsvp filter.
 * @param string                 $status_filter   Lowercased status filter.
 * @param string                 $search          Lowercased search term.
 * @param int|null               $repeat_interval Repeat instance filter.
 * @param DateTimeImmutable|null $updated_after   Delta-sync checkpoint.
 */
function eventon_apify_rsvp_list_can_page_in_sql($rsvp_filter, $status_filter, $search, $repeat_interval, $updated_after) {
    return $rsvp_filter === 'all'
        && ($status_filter === '' || $status_filter === 'all')
        && $search === ''
        && $repeat_interval === null
        && !($updated_after instanceof DateTimeImmutable);
}

/**
 * Return the RSVP attendee repository.
 */
function eventon_apify_get_rsvp_repository() {
    return new \EventON_APIfy\RSVP_Attendee_Repository(
        new \EventON_APIfy\RSVP_Attendee_Formatter()
    );
}

/**
 * Return normalized RSVP attendee records for an EventON event.
 *
 * @return array<int, array<string, mixed>>|WP_Error
 */
function eventon_apify_get_event_rsvp_attendees($event_id) {
    return eventon_apify_get_rsvp_repository()->find_by_event($event_id);
}

/**
 * Format an RSVP attendee record into a stable API payload.
 *
 * @return array<string, mixed>
 */
function eventon_apify_format_rsvp_attendee(WP_Post $post) {
    $formatter = new \EventON_APIfy\RSVP_Attendee_Formatter();
    return $formatter->format($post);
}

/**
 * Read a normalized RSVP field from the addon object or raw post meta.
 *
 * @param object|null                      $rsvp_object RSVP addon object.
 * @param array<string, array<int, mixed>> $meta        Raw post meta.
 * @param array<int, string>               $methods     Candidate method names.
 * @param array<int, string>               $keys        Candidate property/meta keys.
 * @return mixed
 */
function eventon_apify_get_rsvp_field_value($rsvp_object, array $meta, array $methods, array $keys) {
    if (is_object($rsvp_object)) {
        foreach ($methods as $method) {
            if (!method_exists($rsvp_object, $method)) {
                continue;
            }

            $value = $rsvp_object->{$method}();
            if ($value !== null && $value !== '' && $value !== array()) {
                return $value;
            }
        }

        foreach ($keys as $key) {
            if (method_exists($rsvp_object, 'get_prop')) {
                $value = $rsvp_object->get_prop($key);
                if ($value !== null && $value !== '' && $value !== array()) {
                    return $value;
                }
            }

            if (method_exists($rsvp_object, 'get_prop_')) {
                $value = $rsvp_object->get_prop_($key);
                if ($value !== null && $value !== '' && $value !== array()) {
                    return $value;
                }
            }
        }
    }

    foreach ($keys as $key) {
        if (!isset($meta[$key][0])) {
            continue;
        }

        $value = maybe_unserialize($meta[$key][0]);
        if ($value !== null && $value !== '' && $value !== array()) {
            return $value;
        }
    }

    return '';
}

/**
 * Parse an RSVP delta-sync datetime parameter.
 *
 * @param mixed $value Raw request value.
 * @return DateTimeImmutable|false|null
 */
function eventon_apify_parse_rsvp_checkpoint_datetime($value) {
    if (!is_string($value) || trim($value) === '') {
        return null;
    }

    $value = trim($value);
    $formats = array(
        'Y-m-d\TH:i:s\Z',
        'Y-m-d\TH:i:sP',
        'Y-m-d\TH:i:s.u\Z',
        'Y-m-d\TH:i:s.uP',
    );

    foreach ($formats as $format) {
        $datetime = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        if (!$datetime instanceof DateTimeImmutable) {
            continue;
        }

        $last_errors = DateTimeImmutable::getLastErrors();
        if (
            is_array($last_errors)
            && ((int) ($last_errors['warning_count'] ?? 0) > 0 || (int) ($last_errors['error_count'] ?? 0) > 0)
        ) {
            continue;
        }

        return $datetime->setTimezone(new DateTimeZone('UTC'));
    }

    return false;
}

/**
 * Return true when RSVP delta sync is combined with stateful filters.
 */
function eventon_apify_rsvp_delta_filters_conflict($rsvp_filter, $status_filter, $search) {
    return $rsvp_filter !== 'all'
        || ($status_filter !== '' && $status_filter !== 'all')
        || $search !== '';
}

/**
 * Wrap a Unix timestamp in a UTC DateTimeImmutable.
 */
function eventon_apify_timestamp_to_utc_datetime(int $timestamp) {
    return (new DateTimeImmutable())->setTimestamp($timestamp)->setTimezone(new DateTimeZone('UTC'));
}

/**
 * Return the RSVP creation timestamp in ISO 8601 UTC.
 */
function eventon_apify_get_post_created_at_iso8601(WP_Post $post) {
    $timestamp = (int) get_post_time('U', true, $post);

    if ($timestamp < 1) {
        $timestamp = (int) strtotime((string) $post->post_date_gmt . ' UTC');
    }

    if ($timestamp < 1) {
        return '';
    }

    return eventon_apify_format_datetime_iso8601_utc(eventon_apify_timestamp_to_utc_datetime($timestamp));
}

/**
 * Return the canonical RSVP updated timestamp in ISO 8601 UTC.
 */
function eventon_apify_get_rsvp_updated_at_iso8601(WP_Post $post) {
    $stored = get_post_meta($post->ID, EVENTON_APIFY_RSVP_UPDATED_AT_META, true);
    $stored_datetime = eventon_apify_parse_datetime_to_utc($stored);

    if ($stored_datetime instanceof DateTimeImmutable) {
        return eventon_apify_format_datetime_iso8601_utc($stored_datetime);
    }

    $timestamp = (int) get_post_modified_time('U', true, $post);

    if ($timestamp < 1) {
        $timestamp = (int) get_post_time('U', true, $post);
    }

    if ($timestamp < 1) {
        return '';
    }

    return eventon_apify_format_datetime_iso8601_utc(eventon_apify_timestamp_to_utc_datetime($timestamp));
}

/**
 * Return true when an RSVP attendee sorts after the stored checkpoint pair.
 *
 * @param string $checkpoint_timestamp Pre-computed sort key from eventon_apify_get_rsvp_datetime_sort_key.
 */
function eventon_apify_rsvp_attendee_is_after_checkpoint(array $attendee, string $checkpoint_timestamp, $updated_after_id) {
    $attendee_timestamp = eventon_apify_get_rsvp_datetime_sort_key($attendee['updated_at'] ?? '');
    if ($attendee_timestamp === '') {
        return false;
    }

    if ($attendee_timestamp > $checkpoint_timestamp) {
        return true;
    }

    if ($attendee_timestamp < $checkpoint_timestamp) {
        return false;
    }

    return (int) ($attendee['id'] ?? 0) > absint($updated_after_id);
}

/**
 * Return the checkpoint pair for the current RSVP page.
 *
 * @param array<int, array<string, mixed>> $attendees Paginated attendee slice.
 * @return array<string, mixed>
 */
function eventon_apify_get_rsvp_sync_checkpoint(array $attendees, $fallback_updated_at, $fallback_id) {
    $last_attendee = !empty($attendees) ? end($attendees) : null;

    if (is_array($last_attendee) && !empty($last_attendee['updated_at'])) {
        return array(
            'updated_at' => (string) $last_attendee['updated_at'],
            'id' => (int) ($last_attendee['id'] ?? 0),
        );
    }

    return array(
        'updated_at' => (string) $fallback_updated_at,
        'id' => absint($fallback_id),
    );
}

/**
 * Parse a supported datetime value and normalize it to UTC.
 *
 * @param mixed $value Raw datetime value.
 * @return DateTimeImmutable|null
 */
function eventon_apify_parse_datetime_to_utc($value) {
    if ($value instanceof DateTimeImmutable) {
        return $value->setTimezone(new DateTimeZone('UTC'));
    }

    if ($value instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
    }

    if (!is_string($value) || trim($value) === '') {
        return null;
    }

    try {
        return (new DateTimeImmutable(trim($value)))->setTimezone(new DateTimeZone('UTC'));
    } catch (Exception) {
        return null;
    }
}

/**
 * Format a UTC datetime for API responses and sync checkpoints.
 */
function eventon_apify_format_datetime_iso8601_utc(DateTimeImmutable $datetime) {
    return $datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}

/**
 * Return a lexicographically sortable UTC datetime key with microsecond precision.
 *
 * @param mixed $value Raw datetime value.
 */
function eventon_apify_get_rsvp_datetime_sort_key($value) {
    $datetime = eventon_apify_parse_datetime_to_utc($value);
    return $datetime instanceof DateTimeImmutable ? $datetime->format('Y-m-d H:i:s.u') : '';
}

/**
 * Return the formatted event time string shown by the RSVP CSV export.
 */
function eventon_apify_get_rsvp_event_time($event_id, $repeat_interval) {
    // Per-request cache: attendee lists build one EVORS_Event per
    // (event, repeat interval) pair instead of one per attendee row.
    static $cache = array();

    if (!$event_id || !class_exists('EVORS_Event')) {
        return '';
    }

    $cache_key = $event_id . ':' . $repeat_interval;
    if (array_key_exists($cache_key, $cache)) {
        return $cache[$cache_key];
    }

    $event = new EVORS_Event($event_id, $repeat_interval);

    if (!isset($event->event) || !is_object($event->event) || !method_exists($event->event, 'get_formatted_smart_time')) {
        $cache[$cache_key] = '';
        return '';
    }

    $cache[$cache_key] = (string) $event->event->get_formatted_smart_time($repeat_interval);

    return $cache[$cache_key];
}

/**
 * Normalize EventON RSVP values to yes/no/maybe/waitlist.
 */
function eventon_apify_normalize_rsvp_response($value) {
    $value = strtolower(trim((string) $value));

    if (in_array($value, array('y', 'yes'), true)) {
        return 'yes';
    }

    if (in_array($value, array('n', 'no'), true)) {
        return 'no';
    }

    if (in_array($value, array('m', 'maybe'), true)) {
        return 'maybe';
    }

    if (in_array($value, array('w', 'waitlist'), true)) {
        return 'waitlist';
    }

    return $value;
}

/**
 * Sanitize the RSVP list filter parameter, including the waitlist bucket.
 *
 * @param mixed $value Request parameter.
 */
function eventon_apify_sanitize_rsvp_response_filter($value) {
    $value = eventon_apify_normalize_rsvp_response(sanitize_text_field((string) $value));

    if (!in_array($value, array('all', 'yes', 'no', 'maybe', 'waitlist'), true)) {
        return 'all';
    }

    return $value;
}

/**
 * Parse the optional repeat_interval filter parameter.
 *
 * @param mixed $value Raw request value.
 * @return int|null Null when the parameter was not provided.
 */
function eventon_apify_parse_rsvp_repeat_interval_filter($value) {
    if ($value === null || $value === '') {
        return null;
    }

    return absint($value);
}

/**
 * Normalize stored other-attendee values into a flat string array.
 *
 * @param mixed $value Raw stored value.
 * @return array<int, string>
 */
function eventon_apify_normalize_rsvp_other_attendees($value) {
    if (is_string($value)) {
        $parts = preg_split('/[\r\n,]+/', $value);
    } elseif (is_array($value)) {
        $parts = $value;
    } else {
        $parts = array();
    }

    $items = array();
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part !== '') {
            $items[] = $part;
        }
    }

    return array_values(array_unique($items));
}

/**
 * Return additional RSVP form fields without exposing internal system keys.
 *
 * @param array<string, array<int, mixed>> $meta Raw post meta array.
 * @return array<string, mixed>
 */
function eventon_apify_get_rsvp_custom_fields(array $meta) {
    $custom_fields = array();
    $excluded_keys = array(
        'e_id',
        'event_id',
        'evors_event_id',
        'count',
        'qty',
        'rsvp',
        'evors_rsvp',
        'response',
        'status',
        'checkin_status',
        'evors_status',
        'type',
        'rsvp_type',
        'repeat_interval',
        'uid',
        'lang',
        'names',
        'other_attendees',
        'attendees',
        'fname',
        'first_name',
        'firstname',
        'lname',
        'last_name',
        'lastname',
        'email',
        'evors_email',
        'email_address',
        'phone',
        'evors_phone',
        'updates',
        'email_updates',
        'optin',
        'subscribe',
    );

    foreach ($meta as $key => $values) {
        if (str_starts_with((string) $key, '_') || in_array($key, $excluded_keys, true)) {
            continue;
        }

        if (!isset($values[0])) {
            continue;
        }

        $value = maybe_unserialize($values[0]);

        if (is_array($value)) {
            $custom_fields[$key] = array_values(
                array_map(
                    static function ($item) {
                        return is_scalar($item) ? sanitize_text_field((string) $item) : wp_json_encode($item);
                    },
                    $value
                )
            );
            continue;
        }

        if (is_scalar($value) && trim((string) $value) !== '') {
            $custom_fields[$key] = sanitize_text_field((string) $value);
        }
    }

    ksort($custom_fields);

    return $custom_fields;
}

/**
 * Determine whether an RSVP attendee row matches a text search.
 */
function eventon_apify_rsvp_attendee_matches_search(array $attendee, $search) {
    $haystacks = array(
        $attendee['first_name'] ?? '',
        $attendee['last_name'] ?? '',
        $attendee['full_name'] ?? '',
        $attendee['email'] ?? '',
        $attendee['phone'] ?? '',
        $attendee['rsvp'] ?? '',
        $attendee['status'] ?? '',
        $attendee['rsvp_type'] ?? '',
        implode(' ', is_array($attendee['other_attendees'] ?? null) ? $attendee['other_attendees'] : array()),
    );

    if (!empty($attendee['custom_fields']) && is_array($attendee['custom_fields'])) {
        foreach ($attendee['custom_fields'] as $value) {
            if (is_array($value)) {
                $haystacks[] = implode(' ', array_map('strval', $value));
            } else {
                $haystacks[] = (string) $value;
            }
        }
    }

    $combined = strtolower(implode(' ', $haystacks));

    return $combined !== '' && str_contains($combined, $search);
}
