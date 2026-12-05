<?php

/** Native editorial discovery, media filters and revision query defaults on an owned site. */

declare(strict_types=1);

use OnMyBehalf\Abilities\WordPress\GetPosts;

require __DIR__ . '/../support/native-fixture.php';
require_once __DIR__ . '/../support/assertions.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$count = 0;
$assert = \OnMyBehalf\Tests\assertions($count);
$admin = get_current_user_id();
$assert(defined('WP_CLI') && WP_CLI && current_user_can('manage_options'), 'Select a fixture administrator.');
$ok = static function (mixed $result) use ($assert): array {
    $assert(is_array($result), is_wp_error($result) ? $result->get_error_code() : 'Expected a collection.');
    return $result;
};
$error = static function (mixed $result, string $code) use ($assert): void {
    $assert(is_wp_error($result) && $result->get_error_code() === $code, 'Expected denial: ' . $code);
};
$getPosts = wp_get_ability('on-my-behalf/get-posts');
$searchMedia = wp_get_ability('on-my-behalf/search-media');
$history = wp_get_ability('on-my-behalf/get-post-revisions');
$assert(
    $getPosts instanceof WP_Ability && $searchMedia instanceof WP_Ability && $history instanceof WP_Ability,
    'Use the installed native WordPress providers.',
);
$schema = $getPosts->get_input_schema();
$assert(
    !array_key_exists('default', $schema['properties']['post_type'])
        && !array_key_exists('default', $schema['properties']['posts_per_page']),
    'The installed schema does not invent a default content type or page size.',
);
$assert(
    $schema['anyOf'] === [
        ['required' => ['post_type']],
        ['required' => ['url']],
        ['required' => ['front_page'], 'properties' => ['front_page' => ['type' => 'boolean', 'enum' => [true]]]],
    ],
    'The installed schema requires a native list or singular selector.',
);
$assert(
    $schema['properties']['post_status']['enum'] === array_values(get_post_stati(['show_in_admin_status_list' => true]))
        && in_array('trash', $schema['properties']['post_status']['enum'], true),
    'The installed schema advertises native selectable editorial statuses, including Trash.',
);
foreach ([$searchMedia, $history] as $ability) {
    $bound = $ability->get_input_schema()['properties']['per_page'];
    $assert(
        $bound['minimum'] === 1
            && !array_key_exists('default', $bound) && !array_key_exists('maximum', $bound),
        'The installed media and revision schemas do not add a page-size default or cap.',
    );
}

$tag = 'omb' . bin2hex(random_bytes(5));
$ids = [];
$users = [];
$options = [];
$types = [];
$attachments = [];
$rememberOption = static function (string $name, mixed $value) use (&$options): void {
    $options[$name] ??= get_option($name);
    update_option($name, $value);
};
$insert = static function (array $data) use (&$ids, $tag, $admin, $assert): int {
    $id = wp_insert_post($data + ['post_title' => $tag, 'post_author' => $admin], true);
    $assert(is_int($id) && $id > 0, 'Create an owned query fixture record.');
    $ids[] = $id;
    return $id;
};
$postIds = static fn (array $result): array => array_column($result['posts'], 'ID');
$queries = [];
$observeQuery = static function (WP_Query $query) use (&$queries): void {
    $queries[] = $query->query;
};

try {
    foreach (['editor', 'contributor'] as $role) {
        $id = wp_insert_user([
            'user_login' => $tag . '-' . $role,
            'user_pass' => wp_generate_password(),
            'role' => $role,
        ]);
        $assert(is_int($id) && $id > 0, 'Create an owned native ' . $role . '.');
        $users[$role] = $id;
    }
    $typeOverrides = [
        'book' => [],
        'hidden' => ['show_ui' => false],
        'staff' => [
            'capabilities' => ['edit_posts' => 'manage_options', 'edit_post' => 'manage_options'],
            'map_meta_cap' => false,
        ],
    ];
    foreach ($typeOverrides as $kind => $args) {
        $name = $tag . $kind;
        $type = register_post_type($name, $args + [
            'public' => true,
            'show_ui' => true,
            'map_meta_cap' => true,
            'rewrite' => false,
            'supports' => ['title', 'editor', 'revisions'],
        ]);
        $assert($type instanceof WP_Post_Type, 'Register an owned native fixture type: ' . $kind);
        $types[$kind] = $name;
    }
    $published = $insert([
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_date' => '2025-01-05 00:00:00',
        'post_password' => 'owned-fixture-password',
    ]);
    $private = $insert(['post_type' => 'page', 'post_status' => 'private', 'post_date' => '2025-01-04 00:00:00']);
    $draft = $insert(['post_type' => 'page', 'post_status' => 'draft', 'post_date' => '2025-01-03 00:00:00']);
    $olderDraft = $insert(['post_type' => 'page', 'post_status' => 'draft', 'post_date' => '2025-01-02 00:00:00']);
    $unmatched = $insert([
        'post_type' => 'page',
        'post_status' => 'draft',
        'post_title' => 'Unmatched title',
        'post_date' => '2025-01-06 00:00:00',
    ]);
    $trash = $insert(['post_type' => 'page', 'post_status' => 'trash', 'post_date' => '2025-01-06 00:00:00']);
    $excluded = [];
    foreach ($types as $type) {
        $excluded[$type] = $insert(['post_type' => $type, 'post_status' => 'publish']);
    }
    $front = $insert([
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => 'Owned front page',
        'post_date' => '2025-01-07 00:00:00',
    ]);
    $otherPost = $insert(['post_status' => 'publish', 'post_date' => '2025-01-06 00:00:00']);
    $ownPost = $insert([
        'post_status' => 'draft',
        'post_author' => $users['contributor'],
        'post_date' => '2025-01-05 00:00:00',
    ]);
    $rememberOption('posts_per_page', 2);
    $rememberOption('page_on_front', $front);
    $rememberOption('show_on_front', 'page');
    $rememberOption('sticky_posts', array_merge((array) get_option('sticky_posts'), [$otherPost]));

    wp_set_current_user($users['editor']);
    foreach ([[], ['s' => $tag], ['front_page' => false]] as $input) {
        $assert(is_wp_error($getPosts->execute($input)), 'The native input schema requires a selector.');
    }
    foreach ([...array_values($types), 'any', $tag] as $type) {
        $error($getPosts->execute(['post_type' => $type]), 'ability_invalid_permissions');
    }
    add_action('pre_get_posts', $observeQuery);
    try {
        $ok($getPosts->execute(['post_type' => 'page']));
        $assert(
            $queries === [[
                'post_type' => 'page',
                'post_status' => get_post_stati(['show_in_admin_all_list' => true]),
                'perm' => 'readable',
                'ignore_sticky_posts' => true,
            ]],
            'The native collection receives no fabricated search, page, size or sort.',
        );
        $queries = [];
        $error(GetPosts::execute(['s' => $tag]), 'on_my_behalf_forbidden');
        $assert($queries === [], 'A direct call with missing scope never reaches WP_Query.');
    } finally {
        remove_action('pre_get_posts', $observeQuery);
    }
    $input = ['post_type' => 'page', 's' => $tag];
    $first = $ok($getPosts->execute($input));
    $assert(
        $first['posts'] === [get_post($published)->to_array(), get_post($private)->to_array()]
            && $first['paged'] === 1 && $first['max_num_pages'] === 2,
        'Omitted page size uses the native option; published/private records retain complete native data and order.',
    );
    $assert(
        $postIds($ok($getPosts->execute($input + ['paged' => 2]))) === [$draft, $olderDraft],
        'The next default page includes only matching drafts; not Trash or the nonmatching draft.',
    );
    $listed = $postIds($ok($getPosts->execute(['post_type' => 'page', 'posts_per_page' => 20])));
    $assert(
        array_values(array_intersect($listed, $ids))
            === [$front, $unmatched, $published, $private, $draft, $olderDraft],
        'Omitting search includes the other draft and front page; no other owned type or trashed page leaks in.',
    );
    $queries = [];
    add_action('pre_get_posts', $observeQuery);
    try {
        $filtered = $ok($getPosts->execute($input + ['post_status' => 'draft', 'posts_per_page' => 1, 'paged' => 2]));
        $assert(
            $queries === [[
                'post_type' => 'page', 'post_status' => 'draft', 'perm' => 'readable', 'ignore_sticky_posts' => true,
                's' => $tag, 'posts_per_page' => 1, 'paged' => 2,
            ]],
            'Explicit selectors reach the real native query unchanged.',
        );
    } finally {
        remove_action('pre_get_posts', $observeQuery);
    }
    $assert(
        $postIds($filtered) === [$olderDraft] && $filtered['paged'] === 2 && $filtered['max_num_pages'] === 2,
        'Explicit native status, search and page-size selectors intersect on the requested page.',
    );
    $assert(
        $postIds($ok($getPosts->execute($input + ['post_status' => 'trash']))) === [$trash],
        'Explicit Trash selection returns only the owned trashed record.',
    );
    $assert(
        $postIds($ok($getPosts->execute(['post_type' => 'post', 's' => $tag, 'post_status' => 'draft'])))
            === [$ownPost],
        'A published sticky post cannot leak into a draft-only collection.',
    );
    $assert(
        $postIds($ok($getPosts->execute($input + ['front_page' => 'false']))) === [$published, $private],
        'Native false-string normalization leaves list/search selected.',
    );
    $url = static fn (int $id): string => add_query_arg('p', $id, home_url('/'));
    $error($getPosts->execute($input + ['url' => $url($published)]), 'on_my_behalf_invalid_selector');
    foreach ([['front_page' => true], ['url' => home_url('/')], ['url' => get_permalink($front)]] as $input) {
        $result = $ok($getPosts->execute($input));
        $assert(
            $result['posts'] === [get_post($front)->to_array()] && $result['max_num_pages'] === 1,
            'Configured front-page and native URLs resolve the complete page without a supplied type.',
        );
    }
    $input = ['url' => $url($published)];
    $assert(
        $postIds($ok($getPosts->execute($input))) === [$published]
            && $postIds($ok($getPosts->execute($input + ['post_type' => 'page']))) === [$published],
        'Native URL identifies an editable page, with or without a matching type constraint.',
    );
    $error($getPosts->execute($input + ['post_type' => 'post']), 'on_my_behalf_post_type_mismatch');
    $unresolved = $ok($getPosts->execute(['url' => $url(PHP_INT_MAX)]));
    $assert($postIds($unresolved) === [], 'An unresolved URL stays empty.');
    $error($getPosts->execute(['url' => 'https://elsewhere.invalid/']), 'on_my_behalf_external_url');
    update_option('show_on_front', 'posts');
    $assert($postIds($ok($getPosts->execute(['front_page' => true]))) === [], 'A posts index is not a static page.');

    wp_set_current_user($users['contributor']);
    $input = ['post_type' => 'post', 's' => $tag, 'posts_per_page' => 1];
    $first = $ok($getPosts->execute($input));
    $assert(
        $first['posts'] === [] && $first['max_num_pages'] === 2
            && $postIds($ok($getPosts->execute($input + ['paged' => 2]))) === [$ownPost],
        'A native post author can list posts but not edit another author’s published match; filtering follows paging.',
    );
    $assert(
        $postIds($ok($getPosts->execute(['url' => $url($otherPost), 'post_type' => 'page']))) === []
            && $postIds($ok($getPosts->execute(['url' => $url($ownPost)]))) === [$ownPost],
        'A contributor can resolve their own post; a denied target exposes neither the record nor a type mismatch.',
    );
    $error($getPosts->execute(['post_type' => 'page']), 'ability_invalid_permissions');
    wp_set_current_user(0);
    $error($getPosts->execute(['url' => $url($published)]), 'ability_invalid_permissions');
    $error(GetPosts::execute(['front_page' => true]), 'on_my_behalf_forbidden');
    wp_set_current_user($admin);
    $assert(
        $postIds($ok($getPosts->execute($input))) === [$otherPost],
        'A native administrator sees the post match filtered out for a contributor.',
    );
    foreach ($excluded as $type => $target) {
        $targetUrl = $url($target);
        $assert(
            current_user_can('edit_post', $target) && url_to_postid($targetUrl) === $target,
            'Core allows the administrator to edit the resolved custom record: ' . $type,
        );
        $error($getPosts->execute(['post_type' => $type]), 'ability_invalid_permissions');
        $error($getPosts->execute(['post_type' => $type, 's' => $tag]), 'ability_invalid_permissions');
        $assert(
            $ok($getPosts->execute(['url' => $targetUrl])) === $unresolved
                && $ok($getPosts->execute(['url' => $targetUrl, 'post_type' => 'page'])) === $unresolved,
            'An unsupported URL reveals neither the custom record nor a type mismatch: ' . $type,
        );
    }

    foreach (['text/plain', 'image/png', 'text/plain', 'text/plain'] as $index => $mime) {
        $id = wp_insert_attachment([
            'post_status' => 'inherit',
            'post_mime_type' => $mime,
            'post_title' => $index === 3 ? 'Different media title' : $tag,
            'post_date' => sprintf('2025-01-07 00:00:%02d', $index),
        ], false, $front, true);
        $assert(is_int($id) && $id > 0, 'Create an owned attachment record without uploading a file.');
        $attachments[] = $id;
    }
    $mediaIds = static fn (array $result): array => array_column($result['media'], 'id');
    $queries = [];
    add_action('pre_get_posts', $observeQuery);
    try {
        $default = $ok($searchMedia->execute([]));
        $assert(
            $queries === [[
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'perm' => 'readable',
                'fields' => 'ids',
            ]],
            'Default media query leaves omitted pagination, ordering, search and MIME selectors to WordPress.',
        );
    } finally {
        remove_action('pre_get_posts', $observeQuery);
    }
    $nativeMedia = new WP_Query([
        'post_type' => 'attachment',
        'post_status' => 'inherit',
        'perm' => 'readable',
        'fields' => 'ids',
    ]);
    $assert(
        $nativeMedia->get('posts_per_page') === 2 && count($nativeMedia->posts) === 2
            && $default['page'] === 1 && $default['max_num_pages'] === $nativeMedia->max_num_pages
            && $mediaIds($default) === array_map('intval', $nativeMedia->posts),
        'The media collection agrees with the native query under the site’s two-item page size.',
    );
    $input = ['search' => $tag, 'mime_type' => 'text/plain', 'page' => 2, 'per_page' => 1];
    $media = $ok($searchMedia->execute($input));
    $assert(
        $mediaIds($media) === [$attachments[0]] && $media['page'] === 2 && $media['max_num_pages'] === 2,
        'Native media search, MIME and page selectors exclude nonmatching attachments.',
    );

    $assert(wp_revisions_enabled(get_post($published)), 'The owned fixture requires native revisions.');
    $revisions = [];
    foreach (range(0, 10) as $index) {
        $id = _wp_put_post_revision(get_post($published), $index === 10);
        $assert(is_int($id) && $id > 0, 'Create native revision or autosave for the owned parent.');
        $revisions[] = $id;
    }
    $foreign = _wp_put_post_revision(get_post($private));
    $assert(is_int($foreign) && $foreign > 0, 'Create a revision of a different owned parent.');
    $all = $ok($history->execute(['post_id' => $published]));
    $native = array_values(wp_get_post_revisions($published));
    $assert(
        $all['revisions'] === array_map(static fn(WP_Post $revision): array => $revision->to_array(), $native)
            && count($all['revisions']) === count($revisions) && $all['autosave_ids'] === [$revisions[10]]
            && $all['max_num_pages'] === 1 && $all['page'] === 1,
        'Omitted pagination matches the complete native revision history and preserves the autosave ID.',
    );
    $next = $ok($history->execute(['post_id' => (string) $published, 'page' => 2, 'per_page' => 10]));
    $assert(
        array_column($next['revisions'], 'ID') === [$revisions[0]] && $next['autosave_ids'] === []
            && $next['max_num_pages'] === 2 && $next['page'] === 2,
        'The native second page is scoped to the same parent and accepts an exact decimal string ID.',
    );
    foreach ([(float) $published, $published . '.0', $published . 'e0', (string) PHP_INT_MAX . '0'] as $invalid) {
        $error($history->execute(['post_id' => $invalid]), 'on_my_behalf_invalid_record_id');
    }
    wp_set_current_user($users['contributor']);
    $assert(
        is_wp_error($history->execute(['post_id' => $published])),
        'Native editorial history does not disclose revisions of an uneditable parent.',
    );
} finally {
    wp_set_current_user($admin);
    foreach ($options as $name => $value) {
        update_option($name, $value);
    }
    foreach ($attachments as $id) {
        wp_delete_attachment($id, true);
    }
    foreach (array_reverse($ids) as $id) {
        wp_delete_post($id, true);
    }
    foreach ($types as $name) {
        unregister_post_type($name);
    }
    foreach ($users as $id) {
        wp_delete_user($id);
    }
}

WP_CLI::success(sprintf('%d native editorial query and schema assertions passed.', $count));
