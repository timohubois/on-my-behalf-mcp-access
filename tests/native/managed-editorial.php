<?php

/** Check provider approval and first-party content scope through the real HTTP Adapter. */

declare(strict_types=1);

use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Store;
use OnMyBehalf\Utils\PreviewLinks;

use function OnMyBehalf\Tests\aiSettings;

require __DIR__ . '/../support/native-fixture.php';
require_once __DIR__ . '/../support/native-ai-settings.php';
require_once __DIR__ . '/../support/assertions.php';
$count = 0;
$assert = \OnMyBehalf\Tests\assertions($count);
$bearer = getenv('ON_MY_BEHALF_OWNED_TOKEN');
$grant_id = getenv('ON_MY_BEHALF_TEST_PREVIEW_APPROVAL');
$assert(
    is_string($bearer) && $bearer !== '' && is_string($grant_id) && preg_match('/^[a-f0-9]{48}$/D', $grant_id),
    'Use a freshly enrolled approval on the owned HTTP fixture.',
);
$store = new Store();
$grant = $store->get('grant', $grant_id);
$actor = get_current_user_id();
$editor = get_user_by('login', 'fixtureeditor');
$assert(is_array($grant), 'The native fixture approval exists.');
$assert(
    $editor instanceof WP_User && $editor->ID !== $actor && $editor->roles === ['editor']
        && $grant['user_id'] === $editor->ID && $grant['resource'] === Server::resource()
        && $grant['abilities'] === [PreviewLinks::ABILITY],
    'Select only the dedicated fixture editor and exact preview approval.',
);
$mcp = static function (array $message, ?string $session = null) use ($assert, $bearer): array {
    $headers = [
        'Authorization' => 'Bearer ' . $bearer,
        'Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2025-11-25',
    ];
    if ($session !== null) {
        $headers['Mcp-Session-Id'] = $session;
    }
    $response = wp_remote_post(Server::resource(), [
        'headers' => $headers,
        'body' => wp_json_encode(['jsonrpc' => '2.0'] + $message, JSON_THROW_ON_ERROR),
        'redirection' => 0,
        'timeout' => 15,
    ]);
    $expected = isset($message['id']) ? 200 : 202;
    $assert(wp_remote_retrieve_response_code($response) === $expected, 'The fixture MCP request succeeds.');
    return [
        wp_remote_retrieve_header($response, 'mcp-session-id'),
        $expected === 200 ? json_decode(wp_remote_retrieve_body($response), true, 64, JSON_THROW_ON_ERROR) : [],
    ];
};
$core = 'core/settings-get';
$editorial = ['on-my-behalf/get-posts', 'on-my-behalf/update-post'];
$record_ids = [];
$case_variant = strtoupper($grant_id);
$assert($case_variant !== $grant_id, 'Use an approval ID with a distinct case variant.');
$read_denied = false;
try {
    $store->get('grant', $case_variant);
} catch (RuntimeException $error) {
    $read_denied = $error->getMessage() === 'OAuth record identity is ambiguous.';
}
$write_denied = false;
try {
    $store->transaction(static fn() => $store->put('grant', $case_variant, $grant, $grant['expires']));
} catch (RuntimeException $error) {
    $write_denied = $error->getMessage() === 'OAuth record identity is ambiguous.';
}
$assert(
    $read_denied && $write_denied && $store->get('grant', $grant_id) === $grant,
    'Collation-equivalent IDs cannot read or replace the original approval.',
);
try {
    $editor->set_role('administrator');
    $settings = wp_get_ability($core);
    $assert(
        user_can($editor, 'manage_options') && $settings instanceof WP_Ability,
        'The administrator has native settings authority and Core registers the ability.',
    );
    $key = $settings->get_input_schema()['properties']['fields']['items']['enum'][0];
    $settingsArgs = ['fields' => [$key]];
    $expected = $settings->execute($settingsArgs);
    $assert(is_array($expected) && array_key_exists($key, $expected), 'Core returns one native fixture setting.');
    $stored = $grant;
    $stored['abilities'] = array_merge($grant['abilities'], $editorial);
    $store->transaction(static fn() => $store->put('grant', $grant_id, $stored, $stored['expires']));
    foreach (['page', 'wp_navigation'] as $type) {
        $id = wp_insert_post([
            'post_type' => $type,
            'post_status' => 'draft',
            'post_title' => 'Owned scope probe',
        ], true);
        $assert(is_int($id) && $id > 0 && user_can($editor, 'edit_post', $id), 'Own an editable test record.');
        $record_ids[$type] = $id;
    }
    [$session] = $mcp([
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'Owned editorial boundary fixture', 'version' => '1.0.0'],
        ],
    ]);
    $assert(is_string($session) && $session !== '', 'The real Adapter returns a session.');
    $mcp(['method' => 'notifications/initialized'], $session);
    $listed = static function () use ($mcp, $session): array {
        [, $response] = $mcp(['id' => 2, 'method' => 'tools/list'], $session);
        return array_column($response['result']['tools'] ?? [], 'name');
    };
    $names = $listed();
    $assert(
        in_array('on-my-behalf-update-post', $names, true) && !in_array('core-settings-get', $names, true),
        'Listing includes approved editorial tools but not an unapproved Core tool.',
    );
    $call = static function (string $name, array $arguments) use ($mcp, $session): array {
        [, $response] = $mcp([
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ], $session);
        return $response;
    };
    $blocked = static fn(array $result): bool => isset($result['error']) || ($result['result']['isError'] ?? false);
    $generic = ['ability_name' => $core, 'parameters' => $settingsArgs];
    $assert($blocked($call('core-settings-get', $settingsArgs)), 'Public exposure does not grant direct access.');
    $assert(
        $blocked($call('mcp-adapter-execute-ability', $generic)),
        'Public exposure does not grant generic access.',
    );

    $stored['abilities'][] = $core;
    $store->transaction(static fn() => $store->put('grant', $grant_id, $stored, $stored['expires']));
    $assert(in_array('core-settings-get', $listed(), true), 'Explicit approval lists the native Core tool.');
    aiSettings([$core => false]);
    try {
        $assert(
            !in_array('core-settings-get', $listed(), true)
                && $blocked($call('core-settings-get', $settingsArgs))
                && $blocked($call('mcp-adapter-execute-ability', $generic))
                && $store->get('grant', $grant_id) === $stored,
            'Hiding a public Core tool removes it from the live session and both execution paths, not the grant.',
        );
        // The next HTTP request sees provider defaults again, not the saved overrides.
        $experiment = 'wpai_feature_mcp-adapter_enabled';
        $enabled = get_option($experiment);
        $assert($enabled && update_option($experiment, '0'), 'Disable the optional exposure experiment.');
        try {
            $defaults = $listed();
            $assert(
                in_array('core-settings-get', $defaults, true)
                    && !in_array('on-my-behalf-update-post', $defaults, true)
                    && !$blocked($call('core-settings-get', $settingsArgs))
                    && !$blocked($call('mcp-adapter-execute-ability', $generic))
                    && $store->get('grant', $grant_id) === $stored,
                'Provider defaults restore only the public tool on this approval, without reconnecting.',
            );
        } finally {
            $assert(update_option($experiment, $enabled), 'Restore the exposure experiment.');
        }
        $assert(!in_array('core-settings-get', $listed(), true), 'The saved hide applies again when enabled.');
    } finally {
        aiSettings([$core => null]); // Restore the provider default, not an explicit allow.
    }
    $assert(in_array('core-settings-get', $listed(), true), 'Restoring exposure lists the same approved tool.');
    $direct = $call('core-settings-get', $settingsArgs);
    $viaHelper = $call('mcp-adapter-execute-ability', $generic);
    $assert(
        !$blocked($direct) && ($direct['result']['structuredContent'] ?? null) === $expected
            && !$blocked($viaHelper) && ($viaHelper['result']['structuredContent']['success'] ?? false)
            && ($viaHelper['result']['structuredContent']['data'] ?? null) === $expected,
        'Direct and generic execution return the same native value only after exact approval.',
    );
    $editor->set_role('editor');
    $assert(
        !in_array('core-settings-get', $listed(), true)
            && $blocked($call('core-settings-get', $settingsArgs))
            && $blocked($call('mcp-adapter-execute-ability', $generic)),
        'Losing the native capability hides and denies the approved ability through either path.',
    );
    $editor->set_role('administrator');
    $navigation = $record_ids['wp_navigation'];
    $before = get_post($navigation)->to_array();
    $before_meta = get_post_meta($navigation);
    $assert(
        $blocked($call('on-my-behalf-update-post', ['post_id' => $navigation, 'post_title' => 'Must not save'])),
        'The permitted update tool still rejects a navigation record an administrator could edit directly.',
    );
    clean_post_cache($navigation);
    wp_cache_delete($navigation, 'post_meta');
    $assert(
        get_post($navigation)->to_array() === $before && get_post_meta($navigation) === $before_meta,
        'Rejection leaves the navigation record and lock metadata unchanged.',
    );
    $page = $record_ids['page'];
    $result = $call('on-my-behalf-update-post', ['post_id' => $page, 'post_title' => 'Updated editorial fixture']);
    clean_post_cache($page);
    $assert(
        !$blocked($result) && get_post($page)->post_title === 'Updated editorial fixture',
        'The same bearer still edits an admitted page through real MCP.',
    );
} finally {
    $store->transaction(static fn() => $store->put('grant', $grant_id, $grant, $grant['expires']));
    $editor->set_role('editor');
    $store->close();
    foreach ($record_ids as $id) {
        wp_delete_post($id, true);
    }
}
WP_CLI::success(sprintf('%d native HTTP provider approval and editorial scope assertions passed.', $count));
