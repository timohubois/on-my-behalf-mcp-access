<?php

/** Native attachment writes on an explicitly owned disposable development site. */

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';
if (!defined('WP_CLI') || !WP_CLI || !current_user_can('manage_options')) {
    throw new RuntimeException('Use an owned disposable development site and administrator.');
}
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
// Independent core controller/serializer in the native attachment editor context.
$native_record = static function (int $id) use ($assert): array {
    $saved = [];
    foreach (['current_screen', 'typenow', 'taxnow', 'post'] as $name) {
        $saved[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
    }
    // phpcs:ignore WordPress.Security.NonceVerification -- Snapshot the exact request globals to check native context restoration.
    $request_globals = [$_GET, $_POST, $_REQUEST];
    $controller = new WP_REST_Attachments_Controller('attachment');
    try {
        $GLOBALS['current_screen'] = WP_Screen::get('attachment');
        $GLOBALS['typenow'] = 'attachment';
        $GLOBALS['taxnow'] = '';
        unset($GLOBALS['post']);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $request = new WP_REST_Request('GET', '/wp/v2/media/' . $id);
        $request->set_query_params(['id' => $id, 'context' => 'edit']);
        $assert(
            true === $controller->get_item_permissions_check($request),
            'Independent native edit-context read is authorized.',
        );
        $response = $controller->get_item($request);
        $assert(
            $response instanceof WP_REST_Response,
            'Independent native controller prepares an attachment response.',
        );
        return rest_get_server()->response_to_data($response, false);
    } finally {
        remove_filter('post_password_required', [$controller, 'check_password_required'], 10);
        remove_filter('protected_title_format', [$controller, 'protected_title_format'], 10);
        remove_filter('private_title_format', [$controller, 'protected_title_format'], 10);
        [$_GET, $_POST, $_REQUEST] = $request_globals;
        foreach ($saved as $name => [$existed, $value]) {
            if ($existed) {
                $GLOBALS[$name] = $value;
            } else {
                unset($GLOBALS[$name]);
            }
        }
    }
};
$same_record = static function (array $actual, array $expected): bool {
    // Core's image optimization counters may change only these IMG attributes between renders.
    // Keep class_list, complete description keys/raw/HTML and every other native property.
    $records = [&$actual, &$expected];
    foreach ($records as &$record) {
        if (!isset($record['description']['rendered'])) {
            continue;
        }
        $html = new WP_HTML_Tag_Processor($record['description']['rendered']);
        while ($html->next_tag('IMG')) {
            $html->remove_attribute('loading');
            $html->remove_attribute('fetchpriority');
        }
        $record['description']['rendered'] = $html->get_updated_html();
    }
    unset($record);
    $actual_json = wp_json_encode($actual);
    $expected_json = wp_json_encode($expected);
    return false !== $actual_json && false !== $expected_json && $actual_json === $expected_json;
};
$uploads = wp_get_upload_dir();
$upload_root = realpath($uploads['basedir']);
$assert(
    is_string($upload_root) && str_starts_with($upload_root . '/', $ownedRoot . '/sites/'),
    'Create writable disposable uploads inside the selected fixture before running media writes.',
);
$actor = get_current_user_id();
$ids = [];
$users = [];
$capture = static function ($id) use (&$ids): void {
    $ids[] = (int) $id;
};
add_action('add_attachment', $capture, PHP_INT_MIN);
$upload = wp_get_ability('on-my-behalf/upload-media');
$update = wp_get_ability('on-my-behalf/update-media');
$png = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aPioAAAAASUVORK5CYII=',
);
$input = [
    'filename' => 'owned-mcp-media.png',
    'mime_type' => 'image/png',
    'data_base64' => base64_encode($png),
    'title' => 'Owned MCP upload',
    'alt_text' => 'A test pixel',
    'caption' => 'Original caption',
    'description' => 'Original description',
];
$native_before = get_posts([
    'post_type' => 'any',
    'post_status' => 'any',
    'numberposts' => -1,
    'fields' => 'ids',
]);
$parent = 0;
$navigation = 0;
$hook = null;
try {
    $assert((bool) $upload && (bool) $update, 'Both native write abilities registered.');
    $assert(
        false !== wp_json_encode($upload->get_input_schema()),
        'Upload schema is JSON data, not callbacks.',
    );
    $assert(
        false !== wp_json_encode($update->get_input_schema()),
        'Update schema is JSON data, not callbacks.',
    );
    $site_file = [
        'filename' => 'owned-mcp-media.ombtxt',
        'mime_type' => 'text/plain',
        'data_base64' => base64_encode('An owned plain text fixture.'),
    ];
    $before_ids = $ids;
    $assert(
        is_wp_error($upload->execute($site_file)) && $ids === $before_ids,
        'WordPress rejects an extension that the site does not allow.',
    );
    $extra_mimes = static fn(array $mimes): array => ['ombtxt' => 'text/plain'] + $mimes;
    add_filter('upload_mimes', $extra_mimes);
    try {
        $result = $upload->execute($site_file);
        $assert(
            !is_wp_error($result) && $result['media']['mime_type'] === 'text/plain',
            'The same file succeeds when the site allows its extension.',
        );
    } finally {
        remove_filter('upload_mimes', $extra_mimes);
    }

    $small_limit = static fn(): int => 8;
    add_filter('upload_size_limit', $small_limit);
    try {
        $before_ids = $ids;
        $result = $upload->execute($input);
        $assert(
            is_wp_error($result) && $result->get_error_code() === 'on_my_behalf_upload_size' && $ids === $before_ids,
            'The configured WordPress upload limit applies to decoded MCP file bytes.',
        );
    } finally {
        remove_filter('upload_size_limit', $small_limit);
    }

    $r = $upload->execute($input);
    $assert(
        !is_wp_error($r),
        'Native PNG upload succeeds: ' . (is_wp_error($r) ? $r->get_error_message() : ''),
    );
    $id = $r['media']['id'];
    $file = get_attached_file($id);
    $assert(file_exists($file), 'Native uploaded file exists.');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read an owned fixture file without the WordPress filesystem transport.
    $assert(file_get_contents($file) === $png, 'Native file bytes preserved.');
    $assert($r['media']['alt_text'] === 'A test pixel', 'Upload applies alt text.');
    $assert(
        get_post_meta($id, '_wp_attachment_image_alt', true) === 'A test pixel',
        'Native alt metadata persisted.',
    );
    $assert($r['media']['title']['raw'] === 'Owned MCP upload', 'Native title persisted.');
    $assert($r['media']['caption']['raw'] === 'Original caption', 'Native caption persisted.');
    $assert($r['media']['description']['raw'] === 'Original description', 'Native description persisted.');
    $assert(
        $same_record($r['media'], $native_record($id)),
        'Upload equals independent complete native controller serialization, apart from IMG optimization attributes.',
    );
    $hash = hash_file('sha256', $file);
    $parent = wp_insert_post([
        'post_type' => 'page',
        'post_title' => 'Owned media parent',
        'post_status' => 'draft',
    ]);
    $r = $update->execute(['id' => $id, 'alt_text' => '<b>New alt</b>', 'post' => $parent]);
    $assert(!is_wp_error($r), 'Update succeeds.');
    $assert($r['media']['alt_text'] === 'New alt', 'Native alt sanitation applies.');
    $assert($r['media']['post'] === $parent, 'Native parent assignment applies.');
    $assert($r['media']['caption']['raw'] === 'Original caption', 'Omitted caption unchanged.');
    $assert(hash_file('sha256', $file) === $hash, 'Metadata update leaves file unchanged.');
    $assert(
        $same_record($r['media'], $native_record($id)),
        'Update equals independent complete native controller serialization, apart from IMG optimization attributes.',
    );
    $r = $update->execute(['id' => $id, 'alt_text' => '']);
    $assert(!is_wp_error($r) && $r['media']['alt_text'] === '', 'Explicit empty alt clears it.');
    $hook = static function ($post, $request, $creating) use ($id): void {
        if ($post->ID === $id && !$creating) {
            wp_update_post(['ID' => $id, 'post_excerpt' => 'Native hook caption']);
        }
    };
    add_action('rest_after_insert_attachment', $hook, 10, 3);
    $r = $update->execute(['id' => $id, 'caption' => 'Submitted caption']);
    remove_action('rest_after_insert_attachment', $hook, 10);
    $assert(
        !is_wp_error($r) && $r['media']['caption']['raw'] === 'Native hook caption',
        'Fresh read preserves and reports native hook effects.',
    );
    $poison_readback = static function ($response, $post, $request) use ($id) {
        if ($post->ID === $id && 'GET' === $request->get_method()) {
            $response->set_data($response->get_data() + ['owned_unencodable' => INF]);
        }
        return $response;
    };
    add_filter('rest_prepare_attachment', $poison_readback, 10, 3);
    try {
        $error = $update->execute(['id' => $id, 'caption' => 'Persisted despite encoding failure']);
    } finally {
        remove_filter('rest_prepare_attachment', $poison_readback, 10);
    }
    $assert(
        is_wp_error($error)
            && 'on_my_behalf_json_error' === $error->get_error_code()
            && $id === $error->get_error_data()['attachment_id']
            && true === $error->get_error_data()['may_be_partial']
            && str_contains($error->get_error_message(), 'Attachment ID: ' . $id . '.')
            && str_contains($error->get_error_message(), 'do not automatically retry')
            && 'Persisted despite encoding failure' === get_post($id)->post_excerpt,
        'Unencodable read-back preserves the saved attachment ID and reports possible persistence.',
    );
    $assert(is_wp_error($update->execute(['id' => $id])), 'No-op update rejected by schema.');
    $assert(is_wp_error($update->execute(['id' => $parent, 'alt_text' => 'no'])), 'Non-attachment denied.');
    $navigation = wp_insert_post(['post_type' => 'wp_navigation', 'post_status' => 'draft']);
    $assert($navigation > 0 && current_user_can('edit_post', $navigation), 'Own an editable navigation record.');
    $before = get_post($id)->to_array();
    $before_ids = $ids;
    $denied = [
        $update->execute(['id' => $id, 'post' => $navigation]),
        $upload->execute($input + ['post' => $navigation]),
    ];
    foreach ($denied as $error) {
        $assert(
            is_wp_error($error) && 'on_my_behalf_media_parent' === $error->get_error_code(),
            'Media cannot be attached to a non-editorial record.',
        );
    }
    $assert(
        $before === get_post($id)->to_array() && $before_ids === $ids,
        'Denied actions leave attachments unchanged.',
    );
    wp_update_post(['ID' => $id, 'post_parent' => $navigation]);
    $assert(
        is_wp_error(wp_get_ability('on-my-behalf/get-media')->execute(['id' => $id]))
            && is_wp_error($update->execute(['id' => $id, 'alt_text' => 'Do not persist'])),
        'Existing attachments of non-editorial records are outside the ability scope.',
    );
    wp_update_post(['ID' => $id, 'post_parent' => $parent]);
    $assert(
        is_wp_error($upload->execute($input + ['url' => 'https://example.invalid/private'])),
        'Remote URL rejected.',
    );
    $assert(is_wp_error($upload->execute($input + ['path' => '/etc/passwd'])), 'Server path rejected.');
    foreach (['../test.png', "bad\r\n.png", 'bad".png', 'folder\\test.png'] as $name) {
        $assert(
            is_wp_error($upload->execute(array_replace($input, ['filename' => $name]))),
            'Unsafe filename rejected.',
        );
    }
    foreach (
        ['@@@@', 'data:image/png;base64,' . $input['data_base64'], $input['data_base64'] . "\n"] as $data
    ) {
        $assert(
            is_wp_error($upload->execute(array_replace($input, ['data_base64' => $data]))),
            'Invalid base64 rejected.',
        );
    }
    $assert(
        is_wp_error(
            $upload->execute(
                array_replace($input, [
                    'filename' => 'bad.php',
                    'mime_type' => 'application/x-php',
                    'data_base64' => base64_encode('<?php echo 1;'),
                ]),
            ),
        ),
        'Native disallowed file type denied.',
    );
    $locked = wp_insert_user([
        'user_login' => 'owned_media_' . wp_generate_password(10, false),
        'user_pass' => wp_generate_password(32),
        'role' => 'editor',
    ]);
    $users[] = $locked;
    update_post_meta($id, '_edit_lock', time() . ':' . $locked);
    $r = $update->execute(['id' => $id, 'alt_text' => 'blocked']);
    $assert(
        is_wp_error($r) && get_post_meta($id, '_wp_attachment_image_alt', true) === '',
        'Other-user lock blocks metadata write without takeover.',
    );
    delete_post_meta($id, '_edit_lock');
    wp_set_current_user($locked);
    (new WP_User($locked))->add_cap('upload_files', false);
    wp_set_current_user(0);
    wp_set_current_user($locked);
    $assert(is_wp_error($upload->execute($input)), 'Missing upload permission denied.');
    $r = $update->execute(['id' => $id, 'alt_text' => 'Editor without upload permission']);
    $assert(!is_wp_error($r), 'Metadata editing follows native edit permission, not upload permission.');
    wp_set_current_user(0);
    $assert(
        is_wp_error($update->execute(['id' => $id, 'alt_text' => 'blocked'])),
        'Logged-out update denied.',
    );
    $assert(is_wp_error($upload->execute($input)), 'Logged-out upload denied.');
    wp_set_current_user($actor);
    // Only test-owned lock metadata is reset between distinct actor scenarios.
    delete_post_meta($id, '_edit_lock');
    // phpcs:disable WordPress.Security.NonceVerification -- Assert that native execution preserves the fixture request globals.
    $old_post = $_POST;
    $old_get = $_GET;
    $old_request = $_REQUEST;
    // phpcs:enable WordPress.Security.NonceVerification
    $_POST = ['owned' => 'preserve'];
    $_GET = ['owned' => 'preserve'];
    $_REQUEST = ['owned' => 'preserve'];
    $r = $update->execute(['id' => $id, 'description' => 'Context check']);
    // phpcs:disable WordPress.Security.NonceVerification -- Assert that native execution preserves the fixture request globals.
    $assert(
        !is_wp_error($r)
            && $_POST === ['owned' => 'preserve']
            && $_GET === ['owned' => 'preserve']
            && $_REQUEST === ['owned' => 'preserve'],
        'Request globals restored.',
    );
    // phpcs:enable WordPress.Security.NonceVerification
    $_POST = $old_post;
    $_GET = $old_get;
    $_REQUEST = $old_request;
    $r = OnMyBehalf\Utils\PostWrites::run(
        static fn() => $update->execute(['id' => $id, 'alt_text' => 'nested']),
        'page',
    );
    $assert(is_wp_error($r), 'Shared nested write guard applies.');
    wp_update_post(['ID' => $id, 'post_password' => 'owned-only-password']);
    $format = static fn($value) => 'Owned private format: %s';
    add_filter('private_title_format', $format, 1);
    $assert(
        post_password_required(get_post($id)),
        'Protected attachment requires a password outside REST scope.',
    );
    $r = $update->execute(['id' => $id, 'alt_text' => 'Protected attachment edit']);
    $assert(
        !is_wp_error($r) && post_password_required(get_post($id)),
        'Native password callback removed after write.',
    );
    $assert(
        apply_filters('private_title_format', 'Private: %s') === 'Owned private format: %s',
        'Only owned native title callbacks removed; unrelated callback preserved.',
    );
    wp_get_ability('on-my-behalf/get-media')->execute(['id' => $id]);
    $assert(
        apply_filters('private_title_format', 'Private: %s') === 'Owned private format: %s',
        'Read also removes its own native title callback.',
    );
    remove_filter('private_title_format', $format, 1);
    $fail = static function () {
        throw new RuntimeException('Owned native hook failure');
    };
    add_action('rest_after_insert_attachment', $fail);
    try {
        $partial = $upload->execute(array_replace($input, ['title' => 'Owned partial upload']));
    } finally {
        remove_action('rest_after_insert_attachment', $fail);
    }
    $assert(
        is_wp_error($partial) && $partial->get_error_data()['may_be_partial']
            && !str_contains($partial->get_error_message(), 'Owned native hook failure'),
        'Failure after insertion warns about possible persistence without exposing the exception.',
    );
    $observed = $partial->get_error_data()['observed_attachment_ids'];
    $assert(
        count($observed) === 1 && get_post_type($observed[0]) === 'attachment',
        'Native partial insertion remains observable.',
    );
    $assert(
        str_contains($partial->get_error_message(), (string) $observed[0]),
        'Known observed ID survives text-only adapter errors.',
    );
    $assert(
        file_exists(get_attached_file($observed[0])),
        'No automatic rollback/deletion of uncertain upload.',
    );
} finally {
    wp_set_current_user($actor);
    if ($hook) {
        remove_action('rest_after_insert_attachment', $hook, 10);
    }
    remove_action('add_attachment', $capture, PHP_INT_MIN);
    foreach ($ids as $id) {
        wp_delete_attachment($id, true);
    }
    foreach ([$parent, $navigation] as $owned_parent) {
        if ($owned_parent) {
            wp_delete_post($owned_parent, true);
        }
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($users as $id) {
        wp_delete_user($id);
    }
}
$assert(
    get_posts(['post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) ===
        $native_before,
    'Preexisting post IDs preserved.',
);
WP_CLI::success(sprintf('%d native media-write assertions passed.', $count));
