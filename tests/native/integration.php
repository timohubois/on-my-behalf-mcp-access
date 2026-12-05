<?php

/** Complete-field native API checks. Layout save checks use a temporary draft on the owned fixture. */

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
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
$posts = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 2]);
$assert(
    [] !== $admins && count($posts) === 2 && $posts[0]->ID !== $posts[1]->ID,
    'An existing administrator and two distinct published pages are required for unrelated REST isolation.',
);
$initial_user = get_current_user_id();
$images = get_posts([
    'post_type' => 'attachment',
    'post_status' => 'inherit',
    'post_mime_type' => 'image',
    'numberposts' => 1,
    'fields' => 'ids',
]);
$assert(count($images) === 1, 'An installed fixture image is required for native ACF REST formatting.');
$image_id = (int) $images[0];
$post_id = $posts[0]->ID;
$before = get_post_meta($post_id);
$find = wp_get_ability('on-my-behalf/get-posts');
$list = wp_get_ability('on-my-behalf/get-fields');
$layout_ability = wp_get_ability('on-my-behalf/get-layout');
$read = wp_get_ability('on-my-behalf/get-field');
$definition = wp_get_ability('on-my-behalf/get-field-definition');
foreach ([$find, $list, $layout_ability, $read, $definition] as $ability) {
    $assert($ability instanceof WP_Ability, 'Ability is registered.');
}
$args = ['post_id' => $post_id];
$root = 'field_mcp_test_group';
$fc = 'field_mcp_test_sections';
$text = 'field_mcp_test_text';
$number = 'field_mcp_test_number';
$custom = 'field_mcp_test_custom';
$rows = 'field_mcp_test_rows';
$repeater = 'field_mcp_test_repeater';
$unsupported = 'field_mcp_test_unsupported';
$selected = $args + ['field_key' => $fc, 'layout' => 'example'];

// Project-provided custom type: ACF owns its formatting, including lack of a value schema.
acf_register_field_type(
    new class extends acf_field {
        public $name = 'mcp_project_type';
        // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the ACF API used by the native test field.
        public function get_rest_schema(array $field)
        {
            return [];
        }
        // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the ACF API used by the native test field.
        public function format_value_for_rest($value, $post_id, array $field)
        {
            return $value;
        }
    },
);
$layout = [
    'key' => 'layout_mcp_test_example',
    'name' => 'example',
    'label' => 'Example',
    'project_metadata' => ['purpose' => 'Preserve native metadata'],
    'sub_fields' => [
        ['key' => 'field_mcp_test_heading', 'name' => 'heading', 'type' => 'text', 'required' => 1],
        ['key' => 'field_mcp_test_image', 'name' => 'image', 'type' => 'image', 'return_format' => 'array'],
        ['key' => 'field_mcp_test_nested_custom', 'name' => 'payload', 'type' => 'mcp_project_type'],
    ],
];
acf_add_local_field_group([
    'key' => 'group_mcp_test',
    'title' => 'Native test fields',
    'show_in_rest' => 0,
    'project_group_metadata' => ['source' => 'native-group'],
    'fields' => [
        [
            'key' => $root,
            'name' => 'envelope',
            'type' => 'group',
            'sub_fields' => [
                [
                    'key' => $fc,
                    'name' => 'sections',
                    'type' => 'flexible_content',
                    'layouts' => [
                        $layout,
                        [
                            'key' => 'layout_mcp_test_unused',
                            'name' => 'unused',
                            'label' => 'Unused',
                            'sub_fields' => [],
                        ],
                    ],
                ],
            ],
        ],
        [
            'key' => $text,
            'name' => 'standaloneText',
            'type' => 'text',
            'project_setting' => ['native' => true],
        ],
        ['key' => $number, 'name' => 'standaloneNumber', 'type' => 'number', 'min' => 2, 'max' => 8],
        ['key' => $custom, 'name' => 'projectPayload', 'type' => 'mcp_project_type'],
        [
            'key' => $rows,
            'name' => 'components',
            'type' => 'flexible_content',
            'layouts' => [
                [
                    'key' => 'layout_mcp_test_rows',
                    'name' => 'row',
                    'label' => 'Row',
                    'sub_fields' => [
                        ['key' => 'field_mcp_test_row_text', 'name' => 'text', 'type' => 'text'],
                    ],
                ],
            ],
        ],
        [
            'key' => $repeater,
            'name' => 'repeatedItems',
            'type' => 'repeater',
            'sub_fields' => [['key' => 'field_mcp_test_repeated_text', 'name' => 'text', 'type' => 'text']],
        ],
        ['key' => $unsupported, 'name' => 'unsupported', 'type' => 'mcp_unregistered_type'],
    ],
    'location' => [[['param' => 'post', 'operator' => '==', 'value' => (string) $post_id]]],
]);
acf_add_local_field_group([
    'key' => 'group_mcp_test_other',
    'title' => 'Wrong context',
    'fields' => [
        [
            'key' => 'field_mcp_test_other',
            'name' => 'other',
            'type' => 'flexible_content',
            'layouts' => [
                [
                    'key' => 'layout_mcp_test_other',
                    'name' => 'other',
                    'label' => 'Other',
                    'sub_fields' => [],
                ],
            ],
        ],
    ],
    'location' => [[['param' => 'post', 'operator' => '==', 'value' => (string) PHP_INT_MAX]]],
]);
$deep = ['native' => true];
for ($i = 0; $i < 16; ++$i) {
    $deep = ['child' => $deep];
}
$long = str_repeat('Ä complete native content ', 2000);
$values = [
    $root => [
        $fc => [
            [
                'acf_fc_layout' => 'example',
                'field_mcp_test_heading' => $long,
                'field_mcp_test_image' => (string) $image_id,
                'field_mcp_test_nested_custom' => ['deep' => $deep],
            ],
        ],
    ],
    $text => $long,
    $number => '5',
    $custom => ['nested' => $deep, 'items' => range(0, 40)],
    $rows => array_fill(0, 27, ['acf_fc_layout' => 'row', 'field_mcp_test_row_text' => $long]),
    $repeater => array_fill(0, 31, ['field_mcp_test_repeated_text' => $long]),
    $unsupported => 'Unsupported native REST formatter',
];
$value_reads = 0;
$value_filter = static function ($value, $id, $field) use ($values, &$value_reads) {
    if (!array_key_exists($field['key'], $values)) {
        return $value;
    }
    ++$value_reads;
    return $values[$field['key']];
};
add_filter('acf/load_value', $value_filter, 100, 3);
try {
    // Validate the actual registered envelope through WordPress's schema engine.
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture unexpected PHP diagnostics in the test runner.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep the original diagnostic for the CLI failure report.
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        foreach (
            [
                null,
                false,
                true,
                0,
                -1,
                1.25,
                '',
                'Native value',
                [],
                ['nested' => [null, false, 1]],
                (object) [],
            ] as $value
        ) {
            $validated = rest_validate_value_from_schema(
                $args + ['field_key' => $root, 'value' => $value],
                $read->get_output_schema(),
                'output',
            );
            $assert(true === $validated, 'Every native JSON value validates without schema warnings.');
        }
    } finally {
        restore_error_handler();
    }
    wp_set_current_user(0);
    foreach (
        [
            [$find, ['front_page' => true]],
            [$list, $args],
            [$layout_ability, $selected],
            [$read, $args + ['field_key' => $root]],
            [$definition, $args + ['field_key' => $root]],
        ] as [$ability, $input]
    ) {
        $assert(is_wp_error($ability->execute($input)), 'Anonymous access is denied.');
    }
    $assert(
        is_wp_error(OnMyBehalf\Abilities\Acf\GetField::execute($args + ['field_key' => $text])),
        'Direct PHP reads also enforce native permission checks.',
    );
    $assert(
        is_wp_error(OnMyBehalf\Abilities\Acf\GetFieldDefinition::execute($args + ['field_key' => $text])),
        'Direct PHP definitions also enforce native permission checks.',
    );
    wp_set_current_user((int) $admins[0]);
    $assert(is_wp_error($list->execute(['post_id' => 0])), 'Invalid post IDs are rejected.');
    $assert(
        is_wp_error($list->execute(['post_id' => PHP_INT_MAX])),
        'Nonexistent posts cannot be inspected.',
    );
    $inventory = $ok($list->execute($args));
    $assert(0 === $value_reads, 'Definition discovery does not load saved field values.');
    $entries = [];
    foreach ($inventory['fields'] as $entry) {
        $entries[$entry['field']['key']] = $entry;
    }
    foreach ([$root, $text, $number, $custom, $rows, $repeater, $unsupported] as $key) {
        $assert(
            isset($entries[$key]),
            'Discover applicable top-level fields, including non-Flexible Content types.',
        );
    }
    $assert(
        !isset($entries[$fc]) && !isset($entries['field_mcp_test_other']),
        'No recursive inventory or unrelated field groups.',
    );
    $assert(
        acf_get_field_group('group_mcp_test') === $entries[$text]['field_group'],
        'Return the complete native field group separately from the field definition.',
    );
    $assert(
        ['source' => 'native-group'] === $entries[$text]['field_group']['project_group_metadata'],
        'Keep custom group metadata unchanged.',
    );
    foreach ([$root, $text, $number, $custom, $rows, $repeater, $unsupported] as $key) {
        $native = acf_get_field($key);
        $expected = array_intersect_key($native, array_flip(['key', 'name', 'label', 'type']));
        if ('flexible_content' === $native['type']) {
            $expected['layouts'] = array_map(
                static fn($layout) => array_intersect_key($layout, array_flip(['key', 'name', 'label'])),
                array_values($native['layouts']),
            );
        }
        $assert(
            $expected === $entries[$key]['field'],
            'Discovery returns only native inventory properties in native order.',
        );
    }
    $native_layouts = $entries[$rows]['field']['layouts'];
    $assert(1 === count($native_layouts), 'Keep all available native layouts.');
    $assert(
        ['key', 'name', 'label'] === array_keys($native_layouts[0]),
        'Layout discovery omits full child definitions.',
    );
    $assert(
        !isset($entries[$root]['field']['sub_fields']),
        'Group discovery does not recursively export children.',
    );
    foreach ([$root, $text, $number, $custom, $rows, $repeater] as $key) {
        $details = $ok($definition->execute($args + ['field_key' => $key]));
        $native = acf_get_field($key);
        $assert(
            $native === $details['field'],
            'Explicit definition reads preserve all native metadata and children.',
        );
        $assert(
            (acf_get_field_rest_schema($native) ?: null) === $details['rest_schema'],
            'Return complete native REST schemas.',
        );
        $assert(
            ['post_id', 'field_key', 'field', 'rest_schema'] === array_keys($details),
            'Definitions contain no saved values.',
        );
    }
    $assert(0 === $value_reads, 'Discovery and explicit definitions do not load saved values.');
    $assert(
        !isset($entries[$text]['field']['field_group_title']),
        'Do not insert integration metadata into native fields.',
    );

    foreach ([$root, $text, $number, $custom, $rows, $repeater] as $key) {
        $result = $ok($read->execute($args + ['field_key' => $key]));
        $native_field = acf_get_field($key);
        $expected = acf_format_value_for_rest(
            get_field($key, $post_id, false),
            $post_id,
            $native_field,
            'light',
        );
        $assert(
            $expected === $result['value'],
            'Return the complete native formatted value without projection or slicing.',
        );
        $expected_keys = ['post_id', 'field_key', 'value'];
        if (in_array($key, [$root, $rows], true)) {
            $expected_keys[] = 'layout_meta';
        }
        $assert(
            $expected_keys === array_keys($result),
            'Value reads keep native layout controls outside complete values.',
        );
    }
    $assert(
        $long === $read->execute($args + ['field_key' => $text])['value'],
        'Do not truncate standalone text.',
    );
    $assert(
        5 === $read->execute($args + ['field_key' => $number])['value'],
        'Native formatting owns numeric types.',
    );
    $group_value = $read->execute($args + ['field_key' => $root])['value'];
    // Reuse the complete group/image fixture for REST-light isolation and nested dispatch.
    $rest_read = static function (int $id) use ($assert): array {
        $request = new WP_REST_Request('GET', rest_get_route_for_post($id));
        $request->set_query_params(['context' => 'edit', '_fields' => 'id,acf']);
        $response = rest_do_request($request);
        $assert(200 === $response->get_status(), 'Ordinary native REST read succeeds.');
        return $response->get_data();
    };
    $other_id = $posts[1]->ID;
    $baseline = $rest_read($post_id);
    $other_baseline = $rest_read($other_id);
    $assert(!isset($baseline['acf']['envelope']), 'General REST does not expose the REST-disabled group.');
    $server = rest_get_server();
    $routes_before = $server->get_routes();
    $additional_before = $GLOBALS['wp_rest_additional_fields'] ?? [];
    $groups_before = acf_get_field_groups();
    $setting_before = acf_get_setting('rest_api_enabled');
    $check_isolation = static function () use (
        $assert,
        $rest_read,
        $post_id,
        $baseline,
        $other_id,
        $other_baseline,
        $server,
        $routes_before,
        $additional_before,
        $groups_before,
        $setting_before,
    ): void {
        $assert(
            $baseline === $rest_read($post_id) && $other_baseline === $rest_read($other_id),
            'Ordinary and unrelated REST output stays unchanged.',
        );
        $assert($routes_before === $server->get_routes(), 'No routes or endpoint arguments change.');
        $assert(
            $additional_before === ($GLOBALS['wp_rest_additional_fields'] ?? []),
            'No additional REST field registrations change.',
        );
        $assert(
            $groups_before === acf_get_field_groups()
                && $setting_before === acf_get_setting('rest_api_enabled'),
            'Native field groups/exposure flags and ACF REST setting stay unchanged.',
        );
    };
    $read_args = $args + ['field_key' => $root];
    $native_filter = static function ($value, $id, $field) use ($root) {
        if ($field['key'] === $root) {
            $value['project_native_filter'] = true;
        }
        return $value;
    };
    add_filter('acf/rest/format_value_for_rest', $native_filter, 20, 3);
    try {
        $assert(
            true === $ok($read->execute($read_args))['value']['project_native_filter'],
            'Project native formatting filters remain authoritative.',
        );
    } finally {
        remove_filter('acf/rest/format_value_for_rest', $native_filter, 20);
    }
    $nested_filter = static function (
        $value,
        $id,
        $field,
    ) use (
        $root,
        $read,
        $read_args,
        $rest_read,
        $post_id,
        $baseline,
        $other_id,
        $other_baseline,
        $assert,
        $group_value,
    ) {
        static $inside = false;
        if ($field['key'] !== $root || $inside) {
            return $value;
        }
        $inside = true;
        try {
            $assert(
                $baseline === $rest_read($post_id) && $other_baseline === $rest_read($other_id),
                'Nested ordinary dispatch never sees temporary field exposure.',
            );
            $nested = $read->execute($read_args);
            $assert(
                !is_wp_error($nested) && $group_value === $nested['value'],
                'Nested read returns the same complete native light value.',
            );
        } finally {
            $inside = false;
        }
        return $value;
    };
    add_filter('acf/rest/format_value_for_rest', $nested_filter, 20, 3);
    try {
        $assert(
            $group_value === $ok($read->execute($read_args))['value'],
            'Nested dispatch leaves the outer value unchanged.',
        );
    } finally {
        remove_filter('acf/rest/format_value_for_rest', $nested_filter, 20);
    }
    $check_isolation();
    $throw_filter = static function ($value, $id, $field) use ($root) {
        if ($field['key'] === $root) {
            throw new RuntimeException('Fixture formatter exception.');
        }
        return $value;
    };
    add_filter('acf/rest/format_value_for_rest', $throw_filter, 20, 3);
    try {
        $failure = $read->execute($read_args);
        $assert(
            is_wp_error($failure) && 'on_my_behalf_rest_format_error' === $failure->get_error_code(),
            'Formatter exceptions are explicit; no raw or partial fallback.',
        );
    } finally {
        remove_filter('acf/rest/format_value_for_rest', $throw_filter, 20);
    }
    $assert(
        $group_value === $ok($read->execute($read_args))['value'],
        'A later native read recovers after the formatter exception.',
    );
    $check_isolation();
    add_filter('acf/settings/rest_api_enabled', '__return_false');
    try {
        $assert(
            false === acf_get_setting('rest_api_enabled')
                && $group_value === $ok($read->execute($read_args))['value'],
            'Native light formatting works without enabling general ACF REST.',
        );
    } finally {
        remove_filter('acf/settings/rest_api_enabled', '__return_false');
    }
    $check_isolation();
    $image_value = $group_value['sections'][0]['image'];
    $assert(
        $long === $group_value['sections'][0]['heading']
            && $image_id === (is_array($image_value) ? $image_value['ID'] ?? null : $image_value),
        'A complete group includes the nested text and image in the provider’s native representation.',
    );
    $assert(
        27 === count($read->execute($args + ['field_key' => $rows])['value']),
        'Return all saved component rows.',
    );
    $assert(
        31 === count($read->execute($args + ['field_key' => $repeater])['value']),
        'Return every repeater row.',
    );
    $assert(
        is_wp_error($definition->execute($args + ['field_key' => $fc])),
        'Definitions select applicable roots, not child occurrences.',
    );
    $assert(
        is_wp_error($definition->execute($args + ['field_key' => 'field_mcp_test_other'])),
        'Definitions cannot escape applicable roots.',
    );
    $empty_value = static fn($pre, $id, $field) => $field['key'] === $rows ? false : $pre;
    add_filter('acf/pre_load_value', $empty_value, 10, 3);
    $empty_read = $ok($read->execute($args + ['field_key' => $rows]));
    $assert(null === $empty_read['value'], 'Preserve ACF native null for an empty Flexible Content field.');
    remove_filter('acf/pre_load_value', $empty_value, 10);
    $assert(
        is_wp_error($read->execute($args + ['field_key' => $fc])),
        'Do not guess a saved child occurrence: read the owning complete top-level group.',
    );
    $failure = $read->execute($args + ['field_key' => $unsupported]);
    $assert(
        is_wp_error($failure) && 'on_my_behalf_rest_format_error' === $failure->get_error_code(),
        'Unsupported formatting is explicit, with no raw or partial fallback.',
    );
    foreach (['format' => 'unformatted', 'value_path' => [], 'offset' => 0, 'limit' => 1] as $key => $value) {
        $assert(
            is_wp_error($read->execute($args + ['field_key' => $text, $key => $value])),
            'The complete-field contract rejects format, path, and pagination options.',
        );
    }
    $assert(
        ['post_id', 'field_key', 'revision_id'] === array_keys($read->get_input_schema()['properties']),
        'Field reads retain parent/key selection with an optional native revision.',
    );
    $assert(
        ['post_id'] === array_keys($list->get_input_schema()['properties']),
        'Field discovery has one selector.',
    );

    $details = $ok($layout_ability->execute($selected));
    $assert(
        $layout['project_metadata'] === $details['layout']['project_metadata'],
        'Keep custom layout metadata.',
    );
    $assert(
        3 === count($details['layout']['sub_fields']),
        'Return all layout fields, not a selected sub-field.',
    );
    $assert(3 === count($details['rest_schemas']), 'Return native schemas for every direct layout field.');
    $schemas = array_column($details['rest_schemas'], 'schema', 'field_key');
    $assert(
        in_array('integer', $schemas['field_mcp_test_image']['type'], true),
        'Native image schema describes light IDs, not configured expanded images.',
    );
    $by_key = $ok($layout_ability->execute($args + ['field_key' => $fc, 'layout' => $layout['key']]));
    $assert($details === $by_key, 'Use native layout key/name matching.');
    $unused = $ok($layout_ability->execute($args + ['field_key' => $fc, 'layout' => 'unused']));
    $assert(
        [] === $unused['layout']['sub_fields'] && [] === $unused['rest_schemas'],
        'Inspect available unused layouts.',
    );
    $assert(
        is_wp_error(
            $layout_ability->execute($args + ['field_key' => 'field_mcp_test_other', 'layout' => 'other']),
        ),
        'Native global lookup must not escape the applicable root scope.',
    );
    $assert(
        is_wp_error($layout_ability->execute($args + ['field_key' => $fc, 'layout' => 'missing'])),
        'Reject unknown layouts.',
    );

    $schema_filter = static function ($schema, $field) use ($text) {
        if ($field['key'] === $text) {
            $schema['x-project'] = ['native' => true];
        }
        return $schema;
    };
    add_filter('acf/rest/get_field_schema', $schema_filter, 10, 2);
    $assert(
        ['native' => true] ===
            $definition->execute($args + ['field_key' => $text])['rest_schema']['x-project'],
        'Honor native project schema filters.',
    );
    remove_filter('acf/rest/get_field_schema', $schema_filter, 10);
    $throw_schema = static function ($schema, $field) use ($text) {
        if ($field['key'] === $text) {
            throw new RuntimeException('Fixture schema error.');
        }
        return $schema;
    };
    add_filter('acf/rest/get_field_schema', $throw_schema, 10, 2);
    $bad_definition = $definition->execute($args + ['field_key' => $text]);
    $assert(
        is_wp_error($bad_definition)
            && 'on_my_behalf_rest_format_error' === $bad_definition->get_error_code(),
        'Schema failures are explicit in definition reads.',
    );
    $assert(
        $long === $ok($read->execute($args + ['field_key' => $text]))['value'],
        'Saved-value reads do not request schemas.',
    );
    remove_filter('acf/rest/get_field_schema', $throw_schema, 10);
    $check_isolation();
    $invalid_schema = static fn($schema) => ['x-invalid' => INF];
    add_filter('acf/rest/get_field_schema', $invalid_schema);
    $bad_definition = $definition->execute($args + ['field_key' => $text]);
    $assert(
        is_wp_error($bad_definition) && 'on_my_behalf_json_error' === $bad_definition->get_error_code(),
        'Reject unencodable native definitions/schemas without fallback.',
    );
    remove_filter('acf/rest/get_field_schema', $invalid_schema);
    $assert(
        ['post_id', 'field_key'] === array_keys($definition->get_input_schema()['properties']),
        'Definition reads have exactly two selectors.',
    );
    $assert(
        is_wp_error(
            OnMyBehalf\Abilities\Acf\GetFieldDefinition::execute(['post_id' => 0, 'field_key' => $text]),
        ),
        'Direct definition reads reject invalid post context.',
    );
    $invalid = static fn($value) => INF;
    add_filter('acf/rest/format_value_for_rest/key=' . $custom, $invalid);
    $bad = $read->execute($args + ['field_key' => $custom]);
    $assert(
        is_wp_error($bad) && 'on_my_behalf_json_error' === $bad->get_error_code(),
        'Reject unencodable native results.',
    );
    remove_filter('acf/rest/format_value_for_rest/key=' . $custom, $invalid);

    $found = $ok($find->execute(['url' => get_permalink($post_id)]));
    $assert($post_id === $found['posts'][0]['ID'], 'Resolve a URL without a user-supplied ID.');
    $assert(
        isset($found['posts'][0]['post_title'], $found['max_num_pages']),
        'Preserve native WordPress query terminology.',
    );
    $native_post = get_post($post_id)->to_array();
    $assert(
        $native_post === $found['posts'][0],
        'URL resolution returns the complete native post array export.',
    );
    $assert(
        array_key_exists('post_password', $found['posts'][0]),
        'Complete native data includes editor-sensitive properties.',
    );
    $assert(
        !array_key_exists('permalink', $found['posts'][0]),
        'Do not insert a derived permalink into the native post record.',
    );
    $front_filter = static fn() => 'page';
    $front_id_filter = static fn() => (string) $post_id;
    add_filter('pre_option_show_on_front', $front_filter);
    add_filter('pre_option_page_on_front', $front_id_filter);
    $home = $ok($find->execute(['front_page' => true]));
    $assert($native_post === $home['posts'][0], 'Homepage resolution uses the same complete native export.');
    remove_filter('pre_option_show_on_front', $front_filter);
    remove_filter('pre_option_page_on_front', $front_id_filter);
    $numeric_page = $ok($find->execute(['post_type' => 'page', 'paged' => '2']));
    $assert(2 === $numeric_page['paged'], 'Native numeric-string post pagination is returned as an integer.');
    $query_args = ['post_type' => 'page', 'posts_per_page' => 1000];
    $native_query_filter = static function ($query_posts) use ($post_id) {
        foreach ($query_posts as $index => $post) {
            if ($post->ID !== $post_id) {
                continue;
            }
            $copy = clone $post;
            $copy->post_content_filtered = 'Native fixture content';
            $copy->post_password = 'mcp-fixture-password';
            $query_posts[$index] = $copy;
        }
        return $query_posts;
    };
    add_filter('the_posts', $native_query_filter);
    $queried = $ok($find->execute($query_args));
    $queried_posts = array_column($queried['posts'], null, 'ID');
    $assert(
        'Native fixture content' === $queried_posts[$post_id]['post_content_filtered'],
        'Native query-export properties are not projected away.',
    );
    $assert(
        'mcp-fixture-password' === $queried_posts[$post_id]['post_password'],
        'The trusted-editor native export deliberately has no hidden password redaction.',
    );
    remove_filter('the_posts', $native_query_filter);
    $invalid_post_filter = static function ($query_posts) use ($post_id) {
        foreach ($query_posts as $index => $post) {
            if ($post->ID !== $post_id) {
                continue;
            }
            $copy = clone $post;
            $copy->post_content_filtered = INF;
            $query_posts[$index] = $copy;
        }
        return $query_posts;
    };
    add_filter('the_posts', $invalid_post_filter);
    $bad_post = $find->execute($query_args);
    $assert(
        is_wp_error($bad_post) && 'on_my_behalf_json_error' === $bad_post->get_error_code(),
        'An unencodable native post fails explicitly, without a partial or projected result.',
    );
    remove_filter('the_posts', $invalid_post_filter);
    $assert(
        $native_post === get_post($post_id)->to_array(),
        'Query fixtures do not mutate the native cached post.',
    );
    $assert(is_wp_error($find->execute(['url' => 'https://example.org/'])), 'Do not resolve external URLs.');
    $assert(
        is_wp_error($find->execute(['s' => 'test', 'front_page' => true])),
        'Reject ambiguous selectors.',
    );
    $deny_post = static fn($caps, $cap, $id, $arguments) => 'edit_post' === $cap
    && ($arguments[0] ?? null) === $post_id
        ? ['do_not_allow']
        : $caps;
    add_filter('map_meta_cap', $deny_post, 10, 4);
    foreach (
        [
            [$list, $args],
            [$layout_ability, $selected],
            [$read, $args + ['field_key' => $text]],
            [$definition, $args + ['field_key' => $text]],
        ] as [$ability, $input]
    ) {
        $assert(is_wp_error($ability->execute($input)), 'Enforce object-level capability denial.');
    }
    $assert(
        [] === $ok($find->execute(['url' => get_permalink($post_id)]))['posts'],
        'Discovery filters uneditable posts.',
    );
    $denied_query = $ok($find->execute($query_args));
    $assert(
        !in_array($post_id, array_column($denied_query['posts'], 'ID'), true),
        'Query discovery never exports a denied post or its sensitive properties.',
    );
    remove_filter('map_meta_cap', $deny_post, 10);
    $assert($before === get_post_meta($post_id), 'No content metadata was modified.');
    $check_isolation();
    $assert(empty(acf_get_field_group('group_mcp_test')['show_in_rest']), 'Fixture remains REST-disabled.');
} finally {
    remove_filter('acf/load_value', $value_filter, 100);
    foreach (
        [
            ['acf/pre_load_value', $empty_value ?? null, 10],
            ['acf/rest/get_field_schema', $schema_filter ?? null, 10],
            ['acf/rest/get_field_schema', $throw_schema ?? null, 10],
            ['acf/rest/get_field_schema', $invalid_schema ?? null, 10],
            ['acf/rest/format_value_for_rest/key=' . $custom, $invalid ?? null, 10],
            ['pre_option_show_on_front', $front_filter ?? null, 10],
            ['pre_option_page_on_front', $front_id_filter ?? null, 10],
            ['the_posts', $native_query_filter ?? null, 10],
            ['the_posts', $invalid_post_filter ?? null, 10],
            ['map_meta_cap', $deny_post ?? null, 10],
        ] as [$hook, $callback, $priority]
    ) {
        if (null !== $callback) {
            remove_filter($hook, $callback, $priority);
        }
    }
    acf_remove_local_field_group('group_mcp_test');
    acf_remove_local_field_group('group_mcp_test_other');
    wp_set_current_user($initial_user);
}

$save = wp_get_ability('on-my-behalf/save-acf-fields');
$assert($save instanceof WP_Ability, 'ACF save ability is registered.');
wp_set_current_user((int) $admins[0]);
$marker = 'mcp-layout-membership-' . wp_generate_uuid4();
$save_id = wp_insert_post(
    [
        'post_type' => 'post',
        'post_status' => 'draft',
        'post_title' => $marker,
        'post_name' => $marker,
        'meta_input' => ['_mcp_layout_membership_owner' => $marker],
    ],
    true,
);
$assert(is_int($save_id) && $save_id > 0, 'A temporary layout-save draft was created.');

$make_flex = static function (string $suffix, string $layout, array $children): array {
    return [
        'key' => 'field_mcp_membership_' . $suffix,
        'name' => 'mcp_membership_' . $suffix,
        'type' => 'flexible_content',
        'layouts' => [
            [
                'key' => 'layout_mcp_membership_' . $suffix,
                'name' => $layout,
                'label' => ucfirst($layout),
                'sub_fields' => $children,
            ],
        ],
    ];
};
$top_text = 'field_mcp_membership_top_text';
$inner_text = 'field_mcp_membership_inner_text';
$top = $make_flex('top', 'article', [
    ['key' => $top_text, 'name' => 'text', 'type' => 'text', 'required' => 1],
]);
$inner = $make_flex('inner', 'image', [['key' => $inner_text, 'name' => 'text', 'type' => 'text']]);
$outer = $make_flex('outer', 'panel', [$inner]);
$group = 'field_mcp_membership_group';
$items = 'field_mcp_membership_items';
$omitted = 'field_mcp_membership_omitted';
$clone = 'field_mcp_membership_clone';
$clone_name = 'mcp_membership_clone_' . $top['name'];
$group_key = 'group_mcp_membership_fixture';
$save_hooks = [];
$updates = [];
foreach (['pre_post_update', 'acf/save_post', 'wp_after_insert_post'] as $hook) {
    $save_hooks[$hook] = static function (int $id) use ($save_id, $hook, &$updates): void {
        if ($id === $save_id) {
            $updates[] = $hook;
        }
    };
    add_action($hook, $save_hooks[$hook]);
}
$watch_lock = static function ($short_circuit, int $id, string $key) use ($save_id, &$updates) {
    if ($id === $save_id && '_edit_lock' === $key) {
        $updates[] = 'lock';
    }
    return $short_circuit;
};
add_filter('update_post_metadata', $watch_lock, 10, 3);
try {
    acf_add_local_field_group([
        'key' => $group_key,
        'title' => 'Layout membership fixture',
        'fields' => [
            $top,
            [
                'key' => $group,
                'name' => 'mcp_membership_group',
                'type' => 'group',
                'sub_fields' => [
                    [
                        'key' => $items,
                        'name' => 'items',
                        'type' => 'repeater',
                        'sub_fields' => [$outer],
                    ],
                ],
            ],
            ['key' => $omitted, 'name' => 'mcp_membership_omitted', 'type' => 'text'],
            [
                'key' => $clone,
                'name' => 'mcp_membership_clone',
                'type' => 'clone',
                'clone' => [$top['key']],
                'display' => 'group',
                'prefix_name' => 1,
            ],
        ],
        'location' => [[['param' => 'post', 'operator' => '==', 'value' => (string) $save_id]]],
    ]);
    $nested_fields = static function (array $row) use ($group, $items, $outer, $inner): array {
        return [
            $group => [
                $items => [
                    'row-0' => [
                        $outer['key'] => [
                            'row-0' => [
                                'acf_fc_layout' => 'panel',
                                $inner['key'] => ['row-0' => $row],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    };
    $top_row = [
        'acf_fc_layout' => 'article',
        $top_text => 'Original row text',
        'acf_fc_layout_disabled' => '1',
        'acf_fc_layout_custom_label' => 'Saved label',
        'acf_hide_layout' => '1',
    ];
    $fields =
        [
            $top['key'] => ['row-0' => $top_row],
            $omitted => 'Omitted root value',
            $clone => [$top['key'] => ['row-0' => $top_row]],
        ] + $nested_fields(['acf_fc_layout' => 'image', $inner_text => 'Nested row text']);
    $run_save = static fn(array $fields, array $properties = []) => $save->execute(
        ['post_id' => $save_id, 'fields' => $fields] + $properties,
    );
    $native_sequence = ['lock', 'pre_post_update', 'acf/save_post', 'wp_after_insert_post'];
    $seed = $ok($run_save($fields, ['post_title' => 'Layout membership draft']));
    $assert(
        $native_sequence === $updates && true === $seed['acf_save_post_result'],
        'Keep one native update, ACF save and after-insert in order.',
    );
    $assert('Layout membership draft' === get_post($save_id)->post_title, 'Save the combined native title.');
    $nested_name = 'mcp_membership_group_items_0_mcp_membership_outer_0_mcp_membership_inner';
    $assert(
        ['article'] === get_post_meta($save_id, $top['name'], true)
            && 'Original row text' === get_post_meta($save_id, $top['name'] . '_0_text', true)
            && ['image'] === get_post_meta($save_id, $nested_name, true)
            && 'Nested row text' === get_post_meta($save_id, $nested_name . '_0_text', true)
            && ['article'] === get_post_meta($save_id, $clone_name, true)
            && 'Original row text' === get_post_meta($save_id, $clone_name . '_0_text', true),
        'Seed real root, nested and grouped Clone row order and text.',
    );
    $assert(
        ['disabled' => [0], 'renamed' => ['Saved label']] ===
            get_post_meta($save_id, '_' . $top['name'] . '_layout_meta', true)
            && '1' === get_post_meta($save_id, $top['name'] . '_0_acf_hide_layout', true),
        'Persist native and Hide Layout controls.',
    );
    $state = static fn(): array => [
        get_post($save_id)->to_array(),
        get_post_meta($save_id),
        array_keys(wp_get_post_revisions($save_id)),
    ];
    $saved_state = $state();
    foreach (
        [
            [
                [$top['key'] => ['row-0' => ['acf_fc_layout' => 'mistyped']]],
                'acf[' . $top['key'] . '][row-0]',
            ],
            [
                [
                    $top['key'] => [
                        'row-0' => ['acf_fc_layout_disabled' => '1', 'acf_fc_layout' => 'mistyped'],
                    ],
                ],
                'acf[' . $top['key'] . '][row-0]',
            ],
            [
                $nested_fields(['acf_fc_layout' => 'article']),
                "acf[$group][$items][row-0][{$outer['key']}][row-0][{$inner['key']}][row-0]",
            ],
            [
                $nested_fields([$inner_text => 'Missing selector']),
                "acf[$group][$items][row-0][{$outer['key']}][row-0][{$inner['key']}][row-0]",
            ],
            [
                [$clone => [$top['key'] => ['row-0' => ['acf_fc_layout' => 'mistyped']]]],
                "acf[$clone][{$top['key']}][row-0]",
            ],
            [
                [
                    $clone => [
                        $top['key'] => null,
                        $top['name'] => ['row-0' => ['acf_fc_layout_disabled' => '1']],
                    ],
                ],
                "acf[$clone][{$top['name']}][row-0]",
            ],
        ] as [$invalid_fields, $input_path]
    ) {
        $updates = [];
        $failure = $run_save($invalid_fields, ['post_title' => 'Rejected title']);
        $assert(
            is_wp_error($failure)
                && 'on_my_behalf_invalid_acf_layout' === $failure->get_error_code()
                && $input_path . '[acf_fc_layout]' === $failure->get_error_data()['input'],
            'Reject the exact invalid native row selector.',
        );
        $assert(
            [] === $updates && $saved_state === $state(),
            'Rejection leaves the post, lock, rows, controls and revisions unchanged.',
        );
    }
    $updates = [];
    $incomplete = [$top['key'] => ['row-0' => ['acf_fc_layout' => 'article', $top_text => '']]];
    $invalid_value = $run_save($incomplete, ['post_status' => 'publish']);
    $assert(
        is_wp_error($invalid_value)
            && 'on_my_behalf_acf_validation' === $invalid_value->get_error_code()
            && 'acf[' . $top['key'] . '][row-0][' . $top_text . ']' ===
                $invalid_value->get_error_data()['errors'][0]['input'],
        'A valid layout with a missing required value still returns the native ACF field error.',
    );
    $assert([] === $updates && $saved_state === $state(), 'Native publication validation precedes writes.');

    $updates = [];
    $draft_value = $ok($run_save($incomplete));
    $assert(
        $draft_value['acf_save_post_result'] === true && $draft_value['post']['post_status'] === 'draft'
            && '' === get_post_meta($save_id, $top['name'] . '_0_text', true) && $updates === $native_sequence,
        'The same incomplete values are saved to the draft via the native save sequence.',
    );

    $updates = [];
    $ok(
        $run_save([
            $top['key'] => [],
            $clone => [
                $top['name'] => ['row-0' => array_replace($top_row, [$top_text => 'Name-based clone row'])],
            ],
            $group => [
                'items' => [
                    'acfcloneindex' => [$outer['name'] => [[]]],
                    'row-0' => [
                        $outer['name'] => [
                            'row-0' => [
                                'acf_fc_layout' => 'panel',
                                $inner['name'] => ['row-0' => ['acf_fc_layout' => 'image']],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    );
    $assert(
        $native_sequence === $updates
            && '' === get_post_meta($save_id, $top['name'], true)
            && !metadata_exists('post', $save_id, $top['name'] . '_0_text'),
        'An explicitly empty root clears its native rows.',
    );
    $assert(
        'Nested row text' === get_post_meta($save_id, $nested_name . '_0_text', true)
            && 'Omitted root value' === get_post_meta($save_id, 'mcp_membership_omitted', true)
            && 'Name-based clone row' === get_post_meta($save_id, $clone_name . '_0_text', true),
        'Name-based children and Clone values work with the template row, omitted roots and omitted conditional ' .
        'children.',
    );
} finally {
    foreach ($save_hooks as $hook => $watch) {
        remove_action($hook, $watch);
    }
    remove_filter('update_post_metadata', $watch_lock, 10);
    acf_remove_local_field_group($group_key);
    wp_set_current_user($initial_user);
    $test_post = get_post($save_id);
    $assert(
        $test_post instanceof WP_Post
            && 'post' === $test_post->post_type
            && 'draft' === $test_post->post_status
            && (int) $test_post->post_author === (int) $admins[0]
            && $marker === $test_post->post_name
            && $marker === get_post_meta($save_id, '_mcp_layout_membership_owner', true),
        'Confirm the temporary draft before cleanup.',
    );
    $assert(
        wp_delete_post($save_id, true) instanceof WP_Post && null === get_post($save_id),
        'Remove the owned layout-save draft.',
    );
}
WP_CLI::success(sprintf('%d complete-field assertions passed.', $count));
