<?php

/** Native attachment reads/search. Request-local fixtures only; no persistent writes. */

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';
if (!defined('WP_CLI') || !WP_CLI || 'development' !== wp_get_environment_type()) {
    throw new RuntimeException('Run with WP-CLI on a development site only.');
}
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$ok = static function ($result) use ($assert): array {
    $assert(!is_wp_error($result), is_wp_error($result) ? $result->get_error_message() : 'Call succeeded.');
    return $result;
};
$initial_user = get_current_user_id();
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
$attachments = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 2]);
$assert(
    [] !== $admins && 2 === count($attachments),
    'An administrator and two existing attachments are required.',
);
wp_set_current_user((int) $admins[0]);
$id = $attachments[0]->ID;
$before_post = get_post($id)->to_array();
$before_meta = get_post_meta($id);
$read = wp_get_ability('on-my-behalf/get-media');
$search = wp_get_ability('on-my-behalf/search-media');
$assert($read instanceof WP_Ability && $search instanceof WP_Ability, 'Both media abilities are registered.');
$assert('on-my-behalf-wordpress' === $read->get_category(), 'Media belongs to WordPress.');
$server = rest_get_server();
$routes_before = $server->get_routes();
$additional_before = $GLOBALS['wp_rest_additional_fields'] ?? [];
$hooks_before = isset($GLOBALS['wp_filter']['post_password_required'])
    ? serialize($GLOBALS['wp_filter']['post_password_required'])
    : null;
$native = static function (int $id) use ($server): array {
    $request = new WP_REST_Request('GET', '/wp/v2/media/' . $id);
    $request->set_param('context', 'edit');
    $controller = new WP_REST_Attachments_Controller('attachment');
    return $server->response_to_data($controller->prepare_item_for_response(get_post($id), $request), false);
};
// REST bodies can contain equivalent distinct stdClass instances (for example empty native metadata).
// Compare complete native JSON values, not PHP object identity, without projecting or sorting fields.
$native_json = static function (array $value): string {
    $json = wp_json_encode($value);
    if (false === $json) {
        throw new RuntimeException('Expected an encodable complete native REST body.');
    }
    return $json;
};
$baseline = $native($id);
$result = $ok($read->execute(['id' => $id]));
$assert(
    $native_json($baseline) === $native_json($result['media']),
    'Return the complete native attachment REST body, including links.',
);
$assert(
    isset($result['media']['source_url'], $result['media']['mime_type'], $result['media']['_links']),
    'Native URLs, MIME type, and links are present.',
);
$assert(
    array_key_exists('alt_text', $result['media']) && array_key_exists('media_details', $result['media']),
    'Native alt text and metadata are present without a custom projection.',
);
$headers = $server->get_routes();
$assert($routes_before === $headers, 'Media reads add no routes.');
foreach (
    [['id' => 0], ['id' => '1'], ['id' => PHP_INT_MAX], ['id' => $id, 'url' => 'https://example.org/a.jpg']] as $input
) {
    $assert(is_wp_error($read->execute($input)), 'Invalid or unsupported media selectors are rejected.');
}
$pages = get_posts(['post_type' => 'page', 'numberposts' => 1]);
$assert(
    [] !== $pages && is_wp_error($read->execute(['id' => $pages[0]->ID])),
    'Non-attachments are not media records.',
);
$collection = $ok($search->execute(['per_page' => 1]));
$assert(
    1 === count($collection['media']) && 1 === $collection['page'],
    'Media search uses native collection pagination.',
);
$first_id = $collection['media'][0]['id'];
$assert(
    $native_json($native($first_id)) === $native_json($collection['media'][0]),
    'Search returns the same complete native records as lookup.',
);
$query = new WP_Query([
    'post_type' => 'attachment',
    'post_status' => 'inherit',
    'perm' => 'readable',
    'posts_per_page' => 1,
    'paged' => 1,
    'fields' => 'ids',
]);
$assert(
    (int) $query->posts[0] === $first_id && (int) $query->max_num_pages === $collection['max_num_pages'],
    'Native query ordering and page counts are retained.',
);
$second_page = $ok($search->execute(['page' => '2', 'per_page' => 1]));
$assert(
    2 === $second_page['page'] && $second_page['media'][0]['id'] !== $first_id,
    'Pagination advances native results.',
);
$mime = $collection['media'][0]['mime_type'];
$mime_result = $ok($search->execute(['mime_type' => $mime, 'per_page' => 3]));
foreach ($mime_result['media'] as $item) {
    $assert($mime === $item['mime_type'], 'MIME filtering uses the native attachment MIME type.');
}
$term = $attachments[0]->post_title;
if ('' !== $term) {
    $matches = $ok($search->execute(['search' => $term]));
    $assert(
        in_array($id, array_column($matches['media'], 'id'), true),
        'Search resolves an existing title without an ID.',
    );
}
$bigger = $ok($search->execute(['per_page' => 101]));
$assert(
    $bigger['max_num_pages'] === 1 && count($bigger['media']) >= 2,
    'An explicit native page size is not restricted by a separate MCP cap.',
);
$empty = $ok($search->execute(['search' => 'mcp-no-such-attachment-842170317']));
$assert([] === $empty['media'], 'No matches is an empty native collection, not invented media.');
foreach (
    [
        ['page' => 0],
        ['per_page' => 0],
        ['search' => ''],
        ['mime_type' => ''],
        ['ids' => [$id]],
        ['url' => 'https://example.org/a.jpg'],
    ] as $input
) {
    $assert(is_wp_error($search->execute($input)), 'Search rejects unsupported and invalid contract inputs.');
}

// A request-local non-image record; no attachment is inserted or changed in the database.
$fixture_id = PHP_INT_MAX - 100;
$assert(!wp_using_ext_object_cache(), 'Synthetic attachment requires a request-local object cache.');
foreach (['posts', 'post_meta'] as $group) {
    wp_cache_get($fixture_id, $group, false, $found);
    $assert(!$found, 'Synthetic attachment cache slot must be unused.');
}
$assert(
    null === get_post($fixture_id) && [] === get_post_meta($fixture_id),
    'Synthetic attachment ID has no native post or metadata.',
);
try {
    $fixture = clone get_post($id);
    $fixture->ID = $fixture_id;
    $fixture->post_parent = 0;
    $fixture->post_mime_type = 'application/pdf';
    $fixture->post_title = 'Request-local PDF';
    wp_cache_set($fixture_id, $fixture, 'posts');
    $no_meta = static function ($value, $post_id) use ($fixture_id) {
        if ($post_id === $fixture_id) {
            return false;
        }
        return $value;
    };
    add_filter('get_post_metadata', $no_meta, 10, 2);
    $document = $ok($read->execute(['id' => $fixture_id]));
    $assert(
        wp_json_encode($native($fixture_id)) === wp_json_encode($document['media'])
            && 'application/pdf' === $document['media']['mime_type'],
        'Non-image and absent-metadata records retain native output.',
    );
    $assert(
        $document['media']['media_details'] instanceof stdClass,
        'Missing native metadata remains an empty object.',
    );
} finally {
    if (isset($no_meta)) {
        remove_filter('get_post_metadata', $no_meta, 10);
    }
    wp_cache_delete($fixture_id, 'posts');
    wp_cache_delete($fixture_id, 'post_meta');
}

register_rest_field('attachment', 'mcp_request_fixture', [
    'get_callback' => static fn() => ['native_additional_field' => true],
    'schema' => ['type' => 'object', 'context' => ['edit']],
]);
$extended = $ok($read->execute(['id' => $id]));
$assert(
    ['native_additional_field' => true] === $extended['media']['mcp_request_fixture'],
    'Native registered additional REST fields remain available.',
);
$assert(
    $native_json($native($id)) === $native_json($extended['media']),
    'Additional fields are not projected away.',
);
$GLOBALS['wp_rest_additional_fields'] = $additional_before;
$prepare_filter = static function ($response) {
    $data = $response->get_data();
    $data['project_native'] = true;
    $response->set_data($data);
    return $response;
};
add_filter('rest_prepare_attachment', $prepare_filter);
$assert(
    true === $ok($read->execute(['id' => $id]))['media']['project_native'],
    'Native preparation filters remain active.',
);
remove_filter('rest_prepare_attachment', $prepare_filter);
$invalid = static function ($response) {
    $data = $response->get_data();
    $data['unencodable'] = INF;
    $response->set_data($data);
    return $response;
};
add_filter('rest_prepare_attachment', $invalid);
$error = $read->execute(['id' => $id]);
$assert(
    is_wp_error($error) && 'on_my_behalf_json_error' === $error->get_error_code(),
    'Reject unencodable native records.',
);
$error = $search->execute(['per_page' => 1]);
$assert(
    is_wp_error($error) && 'on_my_behalf_json_error' === $error->get_error_code(),
    'Search has no partial/raw fallback.',
);
remove_filter('rest_prepare_attachment', $invalid);
$throws = static function () {
    throw new RuntimeException('Fixture native filter failure.');
};
add_filter('rest_prepare_attachment', $throws);
$error = $read->execute(['id' => $id]);
$assert(
    is_wp_error($error) && 'on_my_behalf_media_error' === $error->get_error_code(),
    'Report native preparation exceptions.',
);
remove_filter('rest_prepare_attachment', $throws);

$prepared = [];
$track = static function ($response, $post) use (&$prepared) {
    $prepared[] = $post->ID;
    return $response;
};
$deny = static function ($caps, $cap, $user_id, $args) use ($first_id) {
    if ('edit_post' === $cap && ($args[0] ?? null) === $first_id) {
        return ['do_not_allow'];
    }
    return $caps;
};
add_filter('rest_prepare_attachment', $track, 10, 2);
add_filter('map_meta_cap', $deny, 10, 4);
$assert(
    is_wp_error($read->execute(['id' => $first_id])),
    'Per-object denial applies even to administrators.',
);
$filtered = $ok($search->execute(['per_page' => 1]));
$assert([] === $filtered['media'] && [] === $prepared, 'Denied media is never prepared or exported.');
$assert(
    $collection['max_num_pages'] === $filtered['max_num_pages'],
    'Page counts describe the underlying query.',
);
$assert(
    is_wp_error(OnMyBehalf\Abilities\WordPress\GetMedia::execute(['id' => $first_id])),
    'Direct PHP invocation also enforces per-object denial.',
);
remove_filter('map_meta_cap', $deny, 10);
remove_filter('rest_prepare_attachment', $track, 10);
$deny_upload = static function ($caps, $cap) {
    if ('upload_files' === $cap) {
        return ['do_not_allow'];
    }
    return $caps;
};
add_filter('map_meta_cap', $deny_upload, 10, 2);
$assert(
    !is_wp_error($read->execute(['id' => $id])),
    'Reading existing media does not require upload permission.',
);
remove_filter('map_meta_cap', $deny_upload, 10);
wp_set_current_user(0);
$assert(
    is_wp_error($read->execute(['id' => $id])) && is_wp_error($search->execute([])),
    'Anonymous media access is denied.',
);
$assert(
    is_wp_error(OnMyBehalf\Abilities\WordPress\SearchMedia::execute([])),
    'Direct search also denies anonymous callers.',
);
wp_set_current_user((int) $admins[0]);
$assert(
    $native_json($baseline) === $native_json($native($id)),
    'Ordinary native attachment output remains unchanged.',
);
$assert(
    $before_post === get_post($id)->to_array() && $before_meta === get_post_meta($id),
    'No post or metadata was modified.',
);
$assert(
    $routes_before === $server->get_routes()
        && $additional_before === ($GLOBALS['wp_rest_additional_fields'] ?? []),
    'Routes and additional field registrations remain unchanged.',
);
$hooks_after = isset($GLOBALS['wp_filter']['post_password_required'])
    ? serialize($GLOBALS['wp_filter']['post_password_required'])
    : null;
$assert($hooks_before === $hooks_after, 'No native edit-permission password filter is left behind.');
wp_set_current_user($initial_user);
WP_CLI::success(
    sprintf('%d native media assertions passed. No content, files, or metadata written.', $count),
);
