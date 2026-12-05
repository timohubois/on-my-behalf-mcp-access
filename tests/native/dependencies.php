<?php

/** Native installed identity/discovery; run optional ACF/theme configurations in fresh processes. */

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';
if (!defined('WP_CLI') || !WP_CLI || 'development' !== wp_get_environment_type()) {
    throw new RuntimeException('Run with WP-CLI on a development site only.');
}
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$slug = 'on-my-behalf-mcp-access';
$prefix = 'on-my-behalf';
$entry = dirname((new ReflectionClass(OnMyBehalf\Plugin::class))->getFileName(), 2) . '/' . $slug . '.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$header = get_plugin_data($entry, false, false);
$assert(
    $header['Name'] === 'On My Behalf – MCP Access' && $header['TextDomain'] === $slug,
    'Installed plugin identity.',
);
$assert(
    plugin_basename($entry) === $slug . '/' . $slug . '.php' && is_plugin_active(plugin_basename($entry)),
    'Canonical installed entry is active.',
);
$providers = [
    'wordpress' => [
        true,
        [
            'get-posts',
            'get-post-lock',
            'set-post-lock',
            'get-post-revisions',
            'restore-post-revision',
            'create-post',
            'update-post',
            'get-media',
            'search-media',
            'upload-media',
            'update-media',
            'trash-post',
            'untrash-post',
            'create-preview-link',
        ],
    ],
    'acf' => [
        function_exists('acf_format_value_for_rest'),
        ['get-fields', 'get-field', 'get-field-definition', 'get-layout', 'save-acf-fields'],
    ],
    'flynt' => [
        OnMyBehalf\Abilities\Flynt\GetComponents::isAvailable(),
        ['get-flynt-components', 'flynt-content-guide', 'edit-flynt-content', 'compose-flynt-content'],
    ],
];
$expected = [];
foreach ($providers as $provider => [$available, $names]) {
    foreach ($names as $name) {
        $registered = wp_has_ability($prefix . '/' . $name);
        $assert($available === $registered, 'Native provider availability controls registration: ' . $name);
        if (!$registered) {
            continue;
        }
        $expected[$prefix . '/' . $name] = true;
        $ability = wp_get_ability($prefix . '/' . $name);
        $assert(
            $ability instanceof WP_Ability && $prefix . '-' . $provider === $ability->get_category(),
            'Native discovery keeps the ability and provider category: ' . $name,
        );
        $properties = $ability->get_input_schema()['properties'] ?? [];
        foreach (array_intersect(['post_id', 'revision_id', 'id', 'post'], array_keys($properties)) as $field) {
            $assert('integer' === $properties[$field]['type'], 'Native record selector schema: ' . $field);
            $result = apply_filters('wp_ability_validate_input', true, [$field => 42.0], $ability->get_name());
            $assert(
                is_wp_error($result) && 'on_my_behalf_invalid_record_id' === $result->get_error_code(),
                'Every registered numeric record selector has exact ID validation: ' . $name . '/' . $field,
            );
        }
    }
}
foreach (wp_get_abilities() as $ability) {
    $name = $ability->get_name();
    if (!str_starts_with($name, $prefix . '/')) {
        continue;
    }
    $assert(
        isset($expected[$name]),
        'Every discovered owned ability belongs to the available release inventory: ' . $name,
    );
}
// First-party inventory is checked separately from native provider exposure.
$editorial = array_diff_key($expected, [$prefix . '/get-flynt-components' => true]);
$catalog = OnMyBehalf\Utils\AbilityAccess::catalog();
$owned = array_filter(
    $catalog,
    static fn(string $id): bool => str_starts_with($id, $prefix . '/'),
    ARRAY_FILTER_USE_KEY,
);
$assert(
    array_diff_key($editorial, $owned) === [] && array_diff_key($owned, $editorial) === [],
    'The managed catalog keeps the available built-in editorial IDs.',
);
$assert(isset($catalog['core/get-site-info'], $catalog['core/settings-get']), 'Native Core MCP abilities are offered.');
foreach ($catalog as $name => $ability) {
    $assert($ability === wp_get_ability($name), 'The managed catalog preserves the native object: ' . $name);
}
$upload = wp_get_ability($prefix . '/upload-media');
$assert(
    $upload->get_required_capabilities() === ['upload_files'],
    'Media upload declares native upload permission for discovery.',
);
WP_CLI::success(sprintf('%d installed identity/provider-discovery assertions passed.', $count));
