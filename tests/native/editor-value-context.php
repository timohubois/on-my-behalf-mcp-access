<?php

/** Native editor-context reads with request-local fixtures and a read-only SQL guard. */

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';
if (
    !defined('WP_CLI')
    || !WP_CLI
    || 'development' !== wp_get_environment_type()
    || !current_user_can('manage_options')
    || wp_using_ext_object_cache()
) {
    throw new RuntimeException('Development administrator and request-local object cache required.');
}
remove_action('shutdown', '_wp_cron');
global $wpdb;
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$fingerprint = static fn() => [
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Snapshot persisted fixture state without cache or request filters.
    hash('sha256', wp_json_encode($wpdb->get_results("SELECT * FROM {$wpdb->posts} ORDER BY ID", ARRAY_A))),
    hash(
        'sha256',
        wp_json_encode($wpdb->get_results("SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A)),
    ),
];
$before = $fingerprint();
$blocked = 0;
$sql_guard = static function ($sql) use (&$blocked) {
    if (!preg_match('/^\s*(SELECT\b|SHOW\b|DESCRIBE\b|DESC\b|EXPLAIN\b)/i', $sql)) {
        ++$blocked;
        throw new RuntimeException('Editor context fixture refused non-read SQL.');
    }
    return $sql;
};
add_filter('query', $sql_guard, PHP_INT_MAX);
$id = 2147482998;
$other_id = $id - 1;
foreach ([$id => 'page', $other_id => 'post'] as $target => $type) {
    $assert(!get_post($target), 'Synthetic post ID must not exist.');
    wp_cache_set(
        $target,
        new WP_Post(
            (object) [
                'ID' => $target,
                'post_author' => get_current_user_id(),
                'post_status' => 'draft',
                'post_type' => $type,
                'post_title' => 'Request-local editor fixture',
                'post_parent' => 0,
                'post_password' => '',
            ],
        ),
        'posts',
    );
}
$key = 'field_mcp_editor_layouts';
$group = 'field_mcp_editor_group';
$nested = 'field_mcp_editor_nested';
$outside = 'field_mcp_editor_outside';
$addon = 'field_mcp_editor_addon';
$name = 'mcpEditorLayouts';
$layout = static fn($suffix) => [
    [
        'key' => 'layout_mcp_editor_' . $suffix,
        'name' => 'example',
        'label' => 'Example',
        'sub_fields' => [['key' => 'field_mcp_editor_copy_' . $suffix, 'name' => 'copy', 'type' => 'text']],
    ],
];
acf_add_local_field_group([
    'key' => 'group_mcp_editor',
    'title' => 'Request-local editor fields',
    'location' => [
        [['param' => 'post_type', 'operator' => '==', 'value' => 'page']],
        [['param' => 'post_type', 'operator' => '==', 'value' => 'post']],
    ],
    'fields' => [
        ['key' => $key, 'name' => $name, 'type' => 'flexible_content', 'layouts' => $layout('root')],
        [
            'key' => $outside,
            'name' => 'mcpEditorOutside',
            'type' => 'flexible_content',
            'layouts' => $layout('outside'),
        ],
        [
            'key' => $addon,
            'name' => 'mcpEditorAddon',
            'type' => 'flexible_content',
            'layouts' => $layout('addon'),
        ],
        [
            'key' => $group,
            'name' => 'mcpEditorGroup',
            'type' => 'group',
            'sub_fields' => [
                [
                    'key' => 'field_mcp_editor_rows',
                    'name' => 'rows',
                    'type' => 'repeater',
                    'sub_fields' => [
                        [
                            'key' => $nested,
                            'name' => 'sections',
                            'type' => 'flexible_content',
                            'layouts' => $layout('nested'),
                        ],
                    ],
                ],
            ],
        ],
    ],
]);
$meta = [
    $name => ['example', 'example'],
    $name . '_0_copy' => 'Hidden row',
    $name . '_1_copy' => 'Visible row',
    $name . '_0_acf_hide_layout' => 0,
    'mcpEditorGroup_rows' => 2,
    'mcpEditorAddon' => ['example', 'example'],
    'mcpEditorAddon_0_acf_hide_layout' => 1,
    'mcpEditorAddon_0_copy' => 'Add-on hidden',
    'mcpEditorAddon_1_copy' => 'Add-on visible',
    '_' . $name . '_layout_meta' => [
        'disabled' => [0],
        'renamed' => [0 => 'Hidden label'],
        'native_extra' => ['keep' => true],
    ],
    'mcpEditorOutside' => ['example'],
    '_mcpEditorOutside_layout_meta' => ['renamed' => [0 => 'Separate root']],
];
foreach ([0, 1] as $row) {
    $prefix = 'mcpEditorGroup_rows_' . $row . '_sections';
    $meta[$prefix] = ['example', 'example'];
    $meta[$prefix . '_0_copy'] = 'Nested hidden ' . $row;
    $meta[$prefix . '_1_copy'] = 'Nested visible ' . $row;
    $meta['_' . $prefix . '_layout_meta'] = ['disabled' => [0], 'renamed' => [0 => 'Nested label ' . $row]];
}
$metadata = static function ($pre, $target, $field_name, $hidden) use ($id, $other_id, &$meta) {
    if (in_array((int) $target, [$id, $other_id], true) && !$hidden && array_key_exists($field_name, $meta)) {
        return $meta[$field_name];
    }
    return $pre;
};
add_filter('acf/pre_load_metadata', $metadata, 10, 4);
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
$globals = static function (): array {
    $state = [];
    foreach (['current_screen', 'typenow', 'taxnow', 'post'] as $name) {
        $state[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
    }
    return $state;
};
$original = $globals();
unset($GLOBALS['current_screen']);
$GLOBALS['typenow'] = 'original-type';
$GLOBALS['taxnow'] = null;
$initial = $globals();
$screen_actions = did_action('current_screen');
$filter_before = $GLOBALS['wp_filter']['acf/load_value/type=flexible_content']->callbacks ?? [];
$ability = wp_get_ability('on-my-behalf/get-field');
$read = static function ($field_key, $target = null) use ($ability, $id, $assert): array {
    $value = $ability->execute(['post_id' => $target ?? $id, 'field_key' => $field_key]);
    $assert(!is_wp_error($value), is_wp_error($value) ? $value->get_error_message() : 'Field read succeeds.');
    return $value;
};
try {
    $assert(!is_admin(), 'Start in frontend/CLI context.');
    acf_get_store('values')->reset();
    $frontend = get_field($key, $id, false);
    $assert(
        1 === count($frontend) && isset($frontend[1]),
        'Frontend genuinely filters disabled rows before editor read.',
    );
    $frontend_group = get_field($group, $id, false);
    $assert(
        1 === count($frontend_group['field_mcp_editor_rows'][0][$nested]),
        'Seed a filtered nested-field cache as well.',
    );
    if (class_exists('ACF_Hide_Layout')) {
        $assert(
            1 === count(get_field($addon, $id, false)),
            'Add-on-only frontend fixture filters its hidden row.',
        );
        $addon_result = $read($addon);
        $assert(
            2 === count($addon_result['value']),
            'Retain add-on-hidden rows without synthesizing add-on flag fields.',
        );
    }
    $result = $read($key);
    $assert(
        2 === count($result['value']) && 'Hidden row' === $result['value'][0]['copy'],
        'Editor returns hidden and visible rows.',
    );
    $assert(
        [['field_key' => $key, 'field_name' => $name, 'value' => $meta['_' . $name . '_layout_meta']]] ===
            $result['layout_meta'],
        'Return the complete native control record separately, including unknown native metadata properties.',
    );
    $assert(
        !isset($result['value'][0]['acf_fc_layout_disabled']),
        'Do not inject control metadata into the native value.',
    );
    $assert($initial === $globals(), 'Restore absent, null and sentinel globals after successful read.');
    $assert(
        $frontend === get_field($key, $id, false),
        'Editor value cache does not leak into the next frontend read.',
    );
    $nested_result = $read($group);
    foreach ([0, 1] as $row) {
        $assert(
            2 === count($nested_result['value']['rows'][$row]['sections']),
            'Retain disabled rows in every nested occurrence.',
        );
        $entry = $nested_result['layout_meta'][$row];
        $prefix = 'mcpEditorGroup_rows_' . $row . '_sections';
        $assert(
            $entry === [
                'field_key' => $nested,
                'field_name' => $prefix,
                'value' => $meta['_' . $prefix . '_layout_meta'],
            ],
            'Identify each nested native occurrence without custom value paths.',
        );
    }
    $assert(
        $frontend_group === get_field($group, $id, false),
        'Nested editor caches do not leak into frontend reads.',
    );
    $nested_filter = static function (
        $value,
        $target,
        $field
    ) use (
        $id,
        $other_id,
        $key,
        $outside,
        $read,
        $assert,
    ) {
        static $inside = false;
        if ($field['key'] === $key && (int) $target === $other_id) {
            $assert(
                is_admin() && get_current_screen()->post_type === 'post',
                'Nested call uses its own parent post type.',
            );
        }
        if ($field['key'] !== $key || (int) $target !== $id || $inside) {
            return $value;
        }
        $inside = true;
        try {
            $assert(
                is_admin() && get_current_screen()->post_type === 'page',
                'Native callbacks see the parent editor type.',
            );
            get_field($outside, $id, false);
            $inner = $read($key, $other_id);
            $assert(2 === count($inner['value']), 'Nested other-post read succeeds.');
            $assert(
                get_current_screen()->post_type === 'page',
                'Nested other-type read restores the outer page screen.',
            );
        } finally {
            $inside = false;
        }
        return $value;
    };
    add_filter('acf/rest/format_value_for_rest', $nested_filter, 20, 3);
    $result = $read($key);
    remove_filter('acf/rest/format_value_for_rest', $nested_filter, 20);
    $assert(
        1 === count($result['layout_meta']) && $key === $result['layout_meta'][0]['field_key'],
        'Do not collect controls from another post or a separate root loaded by a project callback.',
    );
    $assert($initial === $globals(), 'Nested calls restore the original outer globals.');
    $throw = static function ($value, $target, $field) use ($key) {
        if ($field['key'] === $key) {
            throw new RuntimeException('Expected editor formatter exception.');
        }
        return $value;
    };
    add_filter('acf/rest/format_value_for_rest', $throw, 30, 3);
    $error = $ability->execute(['post_id' => $id, 'field_key' => $key]);
    remove_filter('acf/rest/format_value_for_rest', $throw, 30);
    $assert(
        is_wp_error($error) && 'on_my_behalf_rest_format_error' === $error->get_error_code(),
        'Surface formatter exceptions.',
    );
    $assert(
        $initial === $globals() && $frontend === get_field($key, $id, false),
        'Thrown calls restore context and clear editor caches.',
    );
    $assert(
        $filter_before === ($GLOBALS['wp_filter']['acf/load_value/type=flexible_content']->callbacks ?? []),
        'Remove scoped metadata observers.',
    );
    $assert(
        $screen_actions === did_action('current_screen'),
        'Do not dispatch admin screen lifecycle actions.',
    );
    $outside_result = $read($outside);
    $assert(
        $outside_result['layout_meta'] === [[
            'field_key' => $outside,
            'field_name' => 'mcpEditorOutside',
            'value' => $meta['_mcpEditorOutside_layout_meta'],
        ]],
        'A separate root returns its own native controls when explicitly selected.',
    );
    $meta['_' . $name . '_layout_meta'] = ['disabled' => [1], 'renamed' => [1 => 'New native state']];
    $result = $read($key);
    $assert(
        $meta['_' . $name . '_layout_meta'] === $result['layout_meta'][0]['value'],
        'Do not return stale field-type layout metadata on a repeated call.',
    );
    $assert(0 === $blocked && $before === $fingerprint(), 'No database writes or source post/meta changes.');
} catch (Throwable $error) {
    WP_CLI::warning($error->getMessage());
    throw $error;
} finally {
    foreach ($original as $name => [$existed, $value]) {
        if ($existed) {
            $GLOBALS[$name] = $value;
        } else {
            unset($GLOBALS[$name]);
        }
    }
    remove_filter('acf/pre_load_metadata', $metadata, 10);
    remove_filter('query', $sql_guard, PHP_INT_MAX);
    acf_get_store('values')->reset();
    wp_cache_delete($id, 'posts');
    wp_cache_delete($other_id, 'posts');
}
WP_CLI::success(
    sprintf('%d editor value-context assertions passed. No persisted fixtures or source changes.', $count),
);
