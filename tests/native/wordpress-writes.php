<?php

/** Native content writes; also run without ACF to cover the optional definition guard. */

use OnMyBehalf\Abilities\WordPress\CreatePost;
use OnMyBehalf\Abilities\WordPress\UpdatePost;
use OnMyBehalf\Utils\PostWrites;

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';
if (
    !defined('WP_CLI')
    || !WP_CLI
    || 'development' !== wp_get_environment_type()
    || !current_user_can('manage_options')
) {
    throw new RuntimeException('Development administrator required.');
}
remove_action('shutdown', '_wp_cron');
global $wpdb;
$fingerprint = static fn() => [
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Snapshot persisted fixture state without cache or request filters.
    hash('sha256', wp_json_encode($wpdb->get_results("SELECT * FROM {$wpdb->posts} ORDER BY ID", ARRAY_A))),
    hash(
        'sha256',
        wp_json_encode($wpdb->get_results("SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A)),
    ),
];
$before = $fingerprint();
$prefix = 'MCP WordPress foundation ' . wp_generate_uuid4();
$actor = get_current_user_id();
$owned = [];
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$owner = static function ($id) use (&$owned, $prefix, $actor): bool {
    if (isset($owned[$id])) {
        return true;
    }
    $post = get_post($id);
    if (
        $post
        && (($post->post_type === 'page'
            && $post->post_author == $actor
            && str_starts_with($post->post_title, $prefix))
            || ($post->post_type === 'revision' && isset($owned[$post->post_parent])))
    ) {
        $owned[$id] = true;
        return true;
    }
    return false;
};
$post_guard = static function ($data, $input) use ($owner, $prefix) {
    if (!empty($input['ID']) && $owner($input['ID'])) {
        return $data;
    }
    if ($data['post_type'] === 'revision' && $owner($data['post_parent'])) {
        return $data;
    }
    if (
        empty($input['ID'])
        && $data['post_type'] === 'page'
        && str_starts_with(wp_unslash($data['post_title']), $prefix)
    ) {
        return $data;
    }
    throw new RuntimeException('Refused foreign post mutation.');
};
add_filter('wp_insert_post_data', $post_guard, PHP_INT_MAX, 2);
$capture = static function ($id) use ($owner): void {
    $owner($id);
};
add_action('wp_insert_post', $capture, PHP_INT_MIN);
$meta_guard = static function ($check, $id) use ($owner) {
    if (!$owner($id)) {
        throw new RuntimeException('Refused foreign metadata mutation.');
    }
    return $check;
};
foreach (['add_post_metadata', 'update_post_metadata', 'delete_post_metadata'] as $hook) {
    add_filter($hook, $meta_guard, PHP_INT_MAX, 2);
}
$call = static function ($name, $input) use ($assert) {
    $result = wp_get_ability('on-my-behalf/' . $name)->execute($input);
    $assert(
        !is_wp_error($result),
        is_wp_error($result) ? $result->get_error_message() : 'Native operation succeeds.',
    );
    return $result;
};
$screen_before = $GLOBALS['current_screen'] ?? null;
$contexts = [];
$observe = static function ($id) use ($owner, &$contexts): void {
    if ($owner($id)) {
        $contexts[] = is_admin() && get_current_screen()->post_type === 'page';
    }
};
add_action('save_post', $observe);
try {
    $created = $call('create-post', [
        'post_type' => 'page',
        'post_title' => $prefix,
        'post_excerpt' => 'One',
        'post_status' => 'publish',
    ]);
    $id = $created['post']['ID'];
    $assert($created['post']['post_status'] === 'publish', 'Native capabilities allow publication.');
    $second = $call('update-post', ['post_id' => $id, 'post_excerpt' => 'Two']);
    $assert($second['post']['post_status'] === 'publish', 'Omitted status preserves publication.');
    $assert(
        $second['post']['post_date'] === $created['post']['post_date']
            && $second['post']['post_date_gmt'] === $created['post']['post_date_gmt'],
        'Omitted dates preserve the published date pair.',
    );
    $revision = current(wp_get_post_revisions($id));
    $assert(
        $revision && $revision->post_excerpt === 'Two',
        'Native WordPress revision contains the saved body.',
    );
    $call('update-post', ['post_id' => $id, 'post_excerpt' => 'Three']);
    $restored = $call('restore-post-revision', ['post_id' => $id, 'revision_id' => $revision->ID]);
    $assert(
        $restored['post']['post_excerpt'] === 'Two' && $restored['post']['post_status'] === 'publish',
        'Whole-post restore works on a published post.',
    );
    $assert(
        !empty($contexts) && !in_array(false, $contexts, true),
        'WordPress callbacks run in native editor context.',
    );
    $assert(($GLOBALS['current_screen'] ?? null) === $screen_before, 'Restore public screen context.');
    $assert($restored['post'] === get_post($id)->to_array(), 'Return the complete native WordPress record.');

    // A non-UTC timezone exposes stale-counterpart bugs without changing site options.
    $timezone = static fn() => 'Asia/Kathmandu';
    add_filter('pre_option_timezone_string', $timezone);
    try {
        $gmt = gmdate('Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS);
        $local = get_date_from_gmt($gmt);
        foreach (
            [
                ['publish', ['post_date' => $local]],
                ['future', ['post_date_gmt' => $gmt]],
                ['publish', ['post_date' => $local, 'post_date_gmt' => $gmt]],
            ] as [$status, $date]
        ) {
            $draft = $call('create-post', ['post_type' => 'page', 'post_title' => $prefix . ' dated draft']);
            $draft_id = $draft['post']['ID'];
            $assert(
                '0000-00-00 00:00:00' === $draft['post']['post_date_gmt'],
                'Exercise native floating-draft date reset.',
            );
            $scheduled = $call('update-post', ['post_id' => $draft_id, 'post_status' => $status] + $date);
            $assert(
                'future' === $scheduled['post']['post_status']
                    && $local === $scheduled['post']['post_date']
                    && $gmt === $scheduled['post']['post_date_gmt'],
                'Explicit draft scheduling survives wp_update_post and derives the native date pair.',
            );
            $later_gmt = gmdate('Y-m-d H:i:s', time() + 8 * DAY_IN_SECONDS);
            $later = $call('update-post', ['post_id' => $draft_id, 'post_date_gmt' => $later_gmt]);
            $assert(
                'future' === $later['post']['post_status']
                    && $later_gmt === $later['post']['post_date_gmt']
                    && get_date_from_gmt($later_gmt) === $later['post']['post_date'],
                'GMT-only rescheduling preserves omitted future status and replaces stale local time.',
            );
        }
        $scheduled = $call('update-post', ['post_id' => $id, 'post_date' => $local]);
        $assert(
            'future' === $scheduled['post']['post_status']
                && $gmt === $scheduled['post']['post_date_gmt']
                && $local === $scheduled['post']['post_date']
                && 'Two' === $scheduled['post']['post_excerpt'],
            'Local-only published-post update replaces stale GMT; native core owns future normalization and ' .
            'omitted content.',
        );
        update_post_meta($id, '_edit_lock', '1:' . $actor);
        $invalid = wp_get_ability('on-my-behalf/update-post')->execute([
            'post_id' => $id,
            'post_date' => '2030-02-30 12:00:00',
        ]);
        $assert(
            is_wp_error($invalid)
                && 'invalid_date' === $invalid->get_error_code()
                && $scheduled['post'] === get_post($id)->to_array(),
            'Native Gregorian-date rejection leaves saved post fields unchanged.',
        );
        $assert(
            $id === $invalid->get_error_data()['post_id']
                && true === $invalid->get_error_data()['may_be_partial']
                && str_contains($invalid->get_error_message(), 'Post ID: ' . $id . '.')
                && str_contains($invalid->get_error_message(), 'do not automatically retry')
                && '1:' . $actor !== get_post_meta($id, '_edit_lock', true),
            'A returned date error preserves the ID and warns about the persisted lock.',
        );
        $denied_publish = static function ($caps, $cap) {
            if ('publish_pages' === $cap) {
                return ['do_not_allow'];
            }
            return $caps;
        };
        add_filter('map_meta_cap', $denied_publish, PHP_INT_MAX, 2);
        try {
            $draft = $call('create-post', [
                'post_type' => 'page',
                'post_title' => $prefix . ' no publishing',
            ]);
            $pending = $call('update-post', [
                'post_id' => $draft['post']['ID'],
                'post_status' => 'publish',
                'post_date' => $local,
            ]);
            $assert(
                'pending' === $pending['post']['post_status'],
                'Explicit date intent never bypasses native publication capabilities.',
            );
        } finally {
            remove_filter('map_meta_cap', $denied_publish, PHP_INT_MAX);
        }
    } finally {
        remove_filter('pre_option_timezone_string', $timezone);
    }

    if (function_exists('acf_add_local_field_group')) {
        $group_key = 'group_mcp_write_dates';
        acf_add_local_field_group([
            'key' => $group_key,
            'title' => 'Owned request-local write fields',
            'fields' => [
                [
                    'key' => 'field_mcp_write_dates',
                    'name' => 'mcp_write_dates',
                    'label' => 'Selected root',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_mcp_write_keep',
                    'name' => 'mcp_write_keep',
                    'label' => 'Omitted root',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_mcp_write_cross_link',
                    'name' => 'mcp_write_cross_link',
                    'label' => 'Bidirectional relationship',
                    'type' => 'relationship',
                    'bidirectional' => 1,
                    'bidirectional_target' => ['field_mcp_write_cross_link'],
                ],
            ],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'page']]],
        ]);
        try {
            $draft = $call('create-post', [
                'post_type' => 'page',
                'post_title' => $prefix . ' combined ACF date',
            ]);
            $acf_id = $draft['post']['ID'];
            update_field('field_mcp_write_keep', 'Preserve this root', $acf_id);
            $seen_after_save = [];
            $observe_acf = static function ($saved_id) use ($acf_id, &$seen_after_save): void {
                if ($acf_id === (int) $saved_id) {
                    $seen_after_save[] = get_field('field_mcp_write_dates', $acf_id, false);
                }
            };
            add_action('wp_after_insert_post', $observe_acf);
            try {
                $future_gmt = gmdate('Y-m-d H:i:s', time() + 9 * DAY_IN_SECONDS);
                $saved = $call('save-acf-fields', [
                    'post_id' => $acf_id,
                    'fields' => ['field_mcp_write_dates' => 'Saved selected root'],
                    'post_status' => 'publish',
                    'post_date_gmt' => $future_gmt,
                ]);
            } finally {
                remove_action('wp_after_insert_post', $observe_acf);
            }
            $assert(
                'future' === $saved['post']['post_status']
                    && $future_gmt === $saved['post']['post_date_gmt']
                    && get_date_from_gmt($future_gmt) === $saved['post']['post_date'],
                'Combined native ACF saving preserves explicit draft scheduling.',
            );
            $assert(
                'Saved selected root' === get_field('field_mcp_write_dates', $acf_id, false)
                    && 'Preserve this root' === get_field('field_mcp_write_keep', $acf_id, false),
                'Selected ACF root persists without replaying the omitted root.',
            );
            $assert(
                ['Saved selected root'] === $seen_after_save,
                'Final native after-insert hooks run once, after the selected ACF values are saved.',
            );
            add_filter('acf/is_trusted_save_context', '__return_false');
            try {
                $related = $call('save-acf-fields', [
                    'post_id' => $acf_id,
                    'fields' => ['field_mcp_write_cross_link' => [$id]],
                ]);
            } finally {
                remove_filter('acf/is_trusted_save_context', '__return_false');
            }
            $assert(
                $related['acf_save_post_result'] === true
                    && array_map('intval', (array) get_field('field_mcp_write_cross_link', $acf_id, false)) === [$id]
                    && array_map('intval', (array) get_field('field_mcp_write_cross_link', $id, false)) === [$acf_id]
                    && get_field('field_mcp_write_dates', $acf_id, false) === 'Saved selected root',
                'The selected relationship and native back-reference save without changing the omitted root.',
            );
            $call('trash-post', ['post_id' => $acf_id]);
            $trashed = get_post($acf_id)->to_array();
            $meta = get_post_meta($acf_id);
            $save_fields = wp_get_ability('on-my-behalf/save-acf-fields');
            $input = ['post_id' => $acf_id, 'fields' => ['field_mcp_write_dates' => 'Edit after restoration']];
            foreach ([[], ['post_status' => 'draft']] as $changes) {
                $error = $save_fields->execute($input + $changes);
                $assert(
                    is_wp_error($error) && 'on_my_behalf_wrong_post_status' === $error->get_error_code()
                        && ['status' => 409] === $error->get_error_data(),
                    'ACF saves, with or without a status change, require restoring a trashed record first.',
                );
            }
            $assert(
                $trashed === get_post($acf_id)->to_array() && $meta === get_post_meta($acf_id)
                    && 'Saved selected root' === get_field('field_mcp_write_dates', $acf_id, false),
                'Denied ACF saves preserve the post, its lock and its saved fields.',
            );
            $call('untrash-post', ['post_id' => $acf_id]);
            $call('save-acf-fields', $input);
            $assert(
                'draft' === get_post_status($acf_id)
                    && 'Edit after restoration' === get_field('field_mcp_write_dates', $acf_id, false)
                    && 'Preserve this root' === get_field('field_mcp_write_keep', $acf_id, false),
                'ACF editing works again after native restoration without overwriting an omitted field.',
            );
        } finally {
            acf_remove_local_field_group($group_key);
        }
    }

    // Native cached records exercise the type boundary without creating site configuration records.
    $fixture_id = PHP_INT_MAX - 20;
    $assert(!wp_using_ext_object_cache(), 'Synthetic excluded types require a request-local object cache.');
    foreach (['posts', 'post_meta'] as $group) {
        wp_cache_get($fixture_id, $group, false, $found);
        $assert(!$found, 'Synthetic excluded-type cache slot must be unused.');
    }
    $assert(
        null === get_post($fixture_id) && [] === get_post_meta($fixture_id),
        'Synthetic excluded-type ID has no native post or metadata.',
    );
    try {
        $types = ['attachment', 'wp_navigation', 'wp_block', 'wp_template', 'wp_global_styles'];
        $baseline_types = count($types);
        if (function_exists('acf_get_internal_post_type_instance')) {
            foreach (get_post_types(['show_ui' => true]) as $name) {
                if (acf_get_internal_post_type_instance($name)) {
                    $types[] = $name;
                }
            }
            $assert(
                count($types) > $baseline_types,
                'Loaded ACF supplies its actual UI-visible internal definition registry.',
            );
        }
        foreach ($types as $name) {
            $fixture = clone get_post($id);
            $fixture->ID = $fixture_id;
            $fixture->post_type = $name;
            $fixture->post_status = 'draft';
            wp_cache_set($fixture_id, $fixture, 'posts');
            $input = ['post_id' => $fixture_id, 'post_title' => 'Must not save'];
            $assert(
                !CreatePost::canExecute(['post_type' => $name]) && !UpdatePost::canExecute($input),
                'Native administrative records and media do not qualify as editable posts or pages.'
            );
            foreach ([CreatePost::execute(['post_type' => $name]), UpdatePost::execute($input)] as $error) {
                $assert(
                    is_wp_error($error) && 'on_my_behalf_forbidden' === $error->get_error_code(),
                    'Direct execution repeats the same type guard before mutation.',
                );
            }
            $assert(
                is_wp_error(wp_get_ability('on-my-behalf/update-post')->execute($input)),
                'Registered update ability rejects the excluded native type.',
            );
            $assert(
                !PostWrites::supportsType($name) && !PostWrites::canDeletePost($input),
                'The shared content rule also excludes field saves and Trash for non-editorial types.',
            );
        }
    } finally {
        wp_cache_delete($fixture_id, 'posts');
        wp_cache_delete($fixture_id, 'post_meta');
    }

    $uncertain = static function ($error, $code) use ($assert): array {
        $assert(
            is_wp_error($error) && $code === $error->get_error_code(),
            'Native hook failure has an operation-specific error.',
        );
        $data = $error->get_error_data();
        $assert(
            true === ($data['may_be_partial'] ?? false)
                && str_contains($error->get_error_message(), 'do not automatically retry'),
            'Uncertainty is explicit in metadata and adapter-visible warning text.',
        );
        return $data;
    };
    $throw_update = static function ($saved_id) use ($id): void {
        if ($id === (int) $saved_id) {
            throw new RuntimeException('Owned after-save failure.');
        }
    };
    add_action('save_post_page', $throw_update);
    try {
        $error = wp_get_ability('on-my-behalf/update-post')->execute([
            'post_id' => $id,
            'post_excerpt' => 'Persisted before throw',
        ]);
    } finally {
        remove_action('save_post_page', $throw_update);
    }
    $data = $uncertain($error, 'on_my_behalf_post_update_error');
    $assert(
        $id === $data['post_id'] && 'Persisted before throw' === get_post($id)->post_excerpt
            && !str_contains($error->get_error_message(), 'Owned after-save failure'),
        'Thrown save hook exposes the known target and partial-write warning, not private exception details.',
    );
    $call('update-post', ['post_id' => $id, 'post_excerpt' => 'Recovered context']);
    $throw_restore = static function ($restored_id) use ($id): void {
        if ($id === (int) $restored_id) {
            throw new RuntimeException('Owned post-restore hook failure.');
        }
    };
    add_action('wp_restore_post_revision', $throw_restore, PHP_INT_MAX);
    try {
        $error = wp_get_ability('on-my-behalf/restore-post-revision')->execute([
            'post_id' => $id,
            'revision_id' => $revision->ID,
        ]);
    } finally {
        remove_action('wp_restore_post_revision', $throw_restore, PHP_INT_MAX);
    }
    $data = $uncertain($error, 'on_my_behalf_restore_error');
    $assert(
        $id === $data['post_id']
            && $revision->ID === $data['revision_id']
            && str_contains($error->get_error_message(), 'Post ID: ' . $id . '.')
            && str_contains($error->get_error_message(), 'Selected revision ID: ' . $revision->ID . '.')
            && 'Two' === get_post($id)->post_excerpt,
        'Restore hook can fail after the parent persists its historical content.',
    );

    // Earlier save hooks can fail before the public insert event: never guess the new ID.
    foreach (['save_post_page', 'wp_insert_post'] as $hook) {
        $persisted_id = 0;
        $throw_insert = static function ($saved_id, $post, $update) use ($owner, &$persisted_id): void {
            if (!$update && 'page' === $post->post_type && $owner($saved_id)) {
                $persisted_id = (int) $saved_id;
                throw new RuntimeException('Owned insert-hook failure.');
            }
        };
        $callbacks_before = $GLOBALS['wp_filter']['wp_insert_post']->callbacks ?? [];
        add_action($hook, $throw_insert, 10, 3);
        try {
            $error = wp_get_ability('on-my-behalf/create-post')->execute([
                'post_type' => 'page',
                'post_title' => $prefix . ' throwing ' . $hook,
            ]);
        } finally {
            remove_action($hook, $throw_insert, 10);
        }
        $data = $uncertain($error, 'on_my_behalf_post_create_error');
        $assert(
            $persisted_id > 0 && get_post($persisted_id) instanceof WP_Post && !isset($data['post_id']),
            'Creation survives the exception but has no invented returned target ID.',
        );
        if ('wp_insert_post' === $hook) {
            $assert(
                [$persisted_id] === $data['observed_post_ids']
                    && str_contains($error->get_error_message(), (string) $persisted_id),
                'A reached public insert event supplies genuinely observed IDs, also in warning text.',
            );
        } else {
            $assert(
                [] === $data['observed_post_ids'],
                'Failure before the public event reports uncertainty without guessed IDs or lookup correlation.',
            );
        }
        $assert(
            $callbacks_before === ($GLOBALS['wp_filter']['wp_insert_post']->callbacks ?? []),
            'Temporary public insert observer is removed after a thrown hook.',
        );
    }

    $lock_id = $id;
    $throw_lock = static function ($meta_id, $saved_id, $key) use (&$lock_id, $owner): void {
        if ('_edit_lock' === $key && $owner($saved_id)) {
            $lock_id = (int) $saved_id;
            throw new RuntimeException('Owned persisted-lock failure.');
        }
    };
    update_post_meta($id, '_edit_lock', '1:' . $actor);
    add_action('updated_post_meta', $throw_lock, 10, 3);
    try {
        $error = wp_get_ability('on-my-behalf/set-post-lock')->execute(['post_id' => $id]);
    } finally {
        remove_action('updated_post_meta', $throw_lock, 10);
    }
    $data = $uncertain($error, 'on_my_behalf_lock_error');
    $assert(
        $id === $data['post_id'] && '1:' . $actor !== get_post_meta($id, '_edit_lock', true),
        'Known lock target and persisted metadata survive a thrown after-update hook.',
    );
    add_action('added_post_meta', $throw_lock, 10, 3);
    try {
        $error = wp_get_ability('on-my-behalf/create-post')->execute([
            'post_type' => 'page',
            'post_title' => $prefix . ' throwing lock',
        ]);
    } finally {
        remove_action('added_post_meta', $throw_lock, 10);
    }
    $data = $uncertain($error, 'on_my_behalf_lock_error');
    $assert(
        $lock_id === $data['post_id']
            && true === $data['post_created']
            && get_post($lock_id) instanceof WP_Post
            && '' !== get_post_meta($lock_id, '_edit_lock', true),
        'When insertion returned its ID, creation reports that known ID even if the subsequent lock hook throws.',
    );
    $call('create-post', ['post_type' => 'page', 'post_title' => $prefix . ' after failures']);
    $assert(
        ($GLOBALS['current_screen'] ?? null) === $screen_before,
        'Editor context and nested-write guard recover after uncertain writes.',
    );
} catch (Throwable $error) {
    WP_CLI::warning($error->getMessage());
    throw $error;
} finally {
    remove_action('save_post', $observe);
    foreach (
        get_posts(['post_type' => 'page', 'post_status' => 'any', 's' => $prefix, 'numberposts' => -1]) as $post
    ) {
        $owner($post->ID);
    }
    foreach (array_keys($owned) as $id) {
        if (get_post($id)) {
            wp_delete_post($id, true);
        }
    }
    foreach (['add_post_metadata', 'update_post_metadata', 'delete_post_metadata'] as $hook) {
        remove_filter($hook, $meta_guard, PHP_INT_MAX);
    }
    remove_filter('wp_insert_post_data', $post_guard, PHP_INT_MAX);
    remove_action('wp_insert_post', $capture, PHP_INT_MIN);
}
$assert($before === $fingerprint(), 'Owned records removed; existing posts and metadata unchanged.');
WP_CLI::success(
    sprintf(
        '%d native content-write assertions passed; ACF=%s, Flynt API=%s.',
        $count,
        function_exists('acf_get_field_groups') ? 'yes' : 'no',
        class_exists('Flynt\\Api') ? 'yes' : 'no',
    ),
);
