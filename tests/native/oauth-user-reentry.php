<?php

/** Native WordPress/Yoast regression requiring an owned fixture and its legitimately issued bearer. */

declare(strict_types=1);

use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Store;

$owned = require __DIR__ . '/../support/native-fixture.php';
if (!defined('WP_CLI') || !WP_CLI || !defined('OWNED_MCP_FIXTURE') || !OWNED_MCP_FIXTURE) {
    throw new RuntimeException(
        'An explicitly owned disposable fixture is required; no original-site test permitted.',
    );
}

$token = getenv('ON_MY_BEHALF_OWNED_TOKEN');
$userId = filter_var(getenv('ON_MY_BEHALF_TEST_USER_ID'), FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$priorId = filter_var(getenv('ON_MY_BEHALF_TEST_PRIOR_USER_ID'), FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if (
    !is_string($token)
    || $token === ''
    || !$userId
    || !$priorId
    || $userId === $priorId
    || !get_userdata($userId)
    || !get_userdata($priorId)
) {
    throw new RuntimeException(
        'An owned bearer, its real expected user and a different existing fixture user are required.',
    );
}

// Require the installed provider's real callback, not a copied implementation or a synthetic permission double.
$yoastHook = false;
foreach ($GLOBALS['wp_filter']['map_meta_cap']->callbacks ?? [] as $callbacks) {
    foreach ($callbacks as $hook) {
        $callback = $hook['function'];
        if (
            is_array($callback)
            && $callback[0] instanceof WPSEO_Register_Capabilities
            && $callback[1] === 'map_meta_cap_for_seo_manager'
        ) {
            $yoastHook = true;
        }
    }
}
if (!$yoastHook || !in_array('wordpress-seo/wp-seo.php', get_option('active_plugins', []), true)) {
    throw new RuntimeException(
        'Activate actual Yoast SEO with its native current-user-resolving capability hook.',
    );
}

$checks = 0;
require_once __DIR__ . '/../support/assertions.php';
$verify = \OnMyBehalf\Tests\assertions($checks);
$resource = Server::resource();
$verify(
    get_current_user_id() === $priorId && current_user_can('manage_options')
        && preg_match('~^http://127\.0\.0\.1:[1-9][0-9]+/~D', $resource) === 1,
    'Run under the separate fixture administrator with its owned loopback resource.',
);
$verify(
    rest_do_request(new WP_REST_Request('POST', McpServer::REST_PATH))->get_status() === 403
        && get_current_user_id() === $priorId && Server::connection() === null,
    'An internal request keeps the selected native identity and cannot enter managed HTTP.',
);
$store = new Store();
$originalMarker = $store->readKeyOption(Runtime::SETUP_OPTION);
$gateInstalled = false;
$testGate = 'owned-not-ready-' . bin2hex(random_bytes(16));
$setMarker = static function (string $expected, string $next): void {
    $store = new Store();
    $store->transaction(static function () use ($store, $expected, $next): void {
        if (
            !$store->changeKeyOption(Runtime::SETUP_OPTION, $expected, $next)
            || $store->readKeyOption(Runtime::SETUP_OPTION) !== $next
        ) {
            throw new RuntimeException('Owned setup-marker transition could not be verified.');
        }
    });
};
if ($originalMarker === null || !Runtime::isPublished($originalMarker)) {
    throw new RuntimeException('This fixture must have a verified OAuth installation.');
}
// Observe the real HTTP lifecycle on this installation only. No credentials or request bodies enter the probe.
$directory = realpath(WPMU_PLUGIN_DIR);
$verify(
    is_string($directory) && str_starts_with($directory . '/', $owned . '/sites/'),
    'The temporary observer must belong to this fresh installation.',
);
$path = $directory . '/owned-authorization-' . wp_generate_uuid4() . '.php';
$probe = <<<'PHP'
<?php
use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Server;
if (!defined('OWNED_MCP_FIXTURE') || !OWNED_MCP_FIXTURE || realpath(ABSPATH) !== __ROOT__) {
    return;
}
$case = $_SERVER['HTTP_X_OWNED_CHECK'] ?? '';
$events = [];
$record = static function (string $stage) use (&$events): void {
    $events[$stage] = [get_current_user_id(), Server::connection()['user_id'] ?? null];
};
add_action('wp_loaded', static fn() => $record('loaded'));
add_filter('rest_authentication_errors', static function ($result) use ($record) {
    $record('auth');
    return $result;
}, PHP_INT_MAX);
add_filter('map_meta_cap', static function ($caps, $cap, $subject) use (&$events, $case) {
    if ($cap === 'read' && $subject === __SUBJECT__) {
        $events['reader'] ??= get_current_user_id();
        if ($case === 'deny-reader') {
            $caps[] = 'do_not_allow';
        }
        if ($case === 'reader-exception') {
            throw new RuntimeException('Owned reader check failed.');
        }
    }
    return $caps;
}, 11, 3);
add_filter('OnMyBehalf/isMcpAccessAvailableForUser', static function ($available, $user) use ($case, &$events) {
    $withdrawn = $case === 'unavailable' || ($case === 'withdraw' && isset($events['dispatch']));
    return $available && (!$withdrawn || $user->ID !== __SUBJECT__);
}, 10, 2);
add_filter('mcp_adapter_default_transport_permission_user_capability', static function ($cap) use ($record, $case) {
    $record('permission');
    return $case === 'deny-transport' ? 'manage_options' : $cap;
});
add_filter('rest_request_before_callbacks', static function ($result, $handler, $request) use ($record) {
    $record(strcasecmp($request->get_route(), McpServer::REST_PATH) === 0 ? 'before' : 'internal');
    return $result;
}, 10, 3);
add_filter('rest_dispatch_request', static function ($result, $request) use ($record) {
    if (strcasecmp($request->get_route(), McpServer::REST_PATH) === 0) {
        $record('dispatch');
    }
    return $result;
}, 10, 2);
add_filter('mcp_adapter_initialize_response', static function ($result) use ($record, &$events) {
    $record('handler');
    $events['public'] = rest_do_request('/wp/v2/types/page')->get_status();
    $record('resumed');
    $events['private'] = rest_do_request('/wp/v2/users/me')->get_status();
    $record('after-denial');
    $events['options'] = rest_do_request(new WP_REST_Request('OPTIONS', '/wp/v2/types/page'))->get_status();
    $record('after-options');
    return $result;
});
add_filter('rest_request_after_callbacks', static function ($result, $handler, $request) use ($record) {
    if (strcasecmp($request->get_route(), McpServer::REST_PATH) === 0) {
        $record('after');
    }
    return $result;
}, 10, 3);
add_filter('rest_post_dispatch', static function ($response) use ($record, &$events) {
    $record('finished');
    $response->header('X-Owned-Events', wp_json_encode($events));
    return $response;
}, PHP_INT_MAX);
PHP;
// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quote the canonical fixture root.
$probe = str_replace(['__ROOT__', '__SUBJECT__'], [var_export(realpath(ABSPATH), true), $userId], $probe);
$send = static function (string $case, int $expected) use ($resource, $verify, $token): array {
    $headers = [
        'X-Owned-Check' => $case,
        'Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2025-11-25',
    ];
    if ($case !== 'missing') {
        $headers['Authorization'] = 'Bearer ' . ($case === 'invalid' ? 'invalid-owned-token' : $token);
    }
    $response = wp_remote_post($resource, [
        'headers' => $headers,
        'body' => wp_json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'clientInfo' => ['name' => 'Disposable authorization check', 'version' => '1.0'],
                'capabilities' => (object) [],
            ],
        ], JSON_THROW_ON_ERROR),
        'redirection' => 0,
        'timeout' => 15,
    ]);
    $status = wp_remote_retrieve_response_code($response);
    $verify($status === $expected, "Unexpected owned HTTP status for $case ($status).");
    $events = json_decode(wp_remote_retrieve_header($response, 'x-owned-events'), true, 16, JSON_THROW_ON_ERROR);
    $anonymous = [0, null];
    $verify(
        $events['loaded'] === $anonymous && $events['auth'] === $anonymous && $events['finished'] === $anonymous,
        "Bootstrap, REST authentication and final response have no delegated authority ($case).",
    );
    foreach (['before', 'dispatch', 'after'] as $stage) {
        $verify(($events[$stage] ?? $anonymous) === $anonymous, "Native $stage hook remains isolated ($case).");
    }
    if ($expected === 200) {
        $verify((bool) wp_remote_retrieve_header($response, 'mcp-session-id'), 'The Adapter created a session.');
        $verify(
            str_contains(wp_remote_retrieve_header($response, 'cache-control'), 'no-store'),
            'Restoring the prior anonymous user does not make the managed response cacheable.',
        );
    } else {
        $verify(!isset($events['handler']), 'Rejected credentials or permissions cannot reach the Adapter handler.');
    }
    if (in_array($case, ['missing', 'invalid'], true)) {
        $verify(
            wp_remote_retrieve_header($response, 'www-authenticate')
                === 'Bearer resource_metadata="' . Server::resourceMetadataUrl() . '", scope="mcp"'
                && str_contains(wp_remote_retrieve_header($response, 'cache-control'), 'no-store'),
            'Missing or invalid credentials retain uncached native OAuth discovery.',
        );
    }
    return $events;
};
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Create an exclusive owned MU file.
$file = fopen($path, 'x');
$verify($file !== false, 'Create a new fixture observer.');
try {
    try {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write the owned probe only.
        $verify(fwrite($file, $probe) === strlen($probe), 'The complete observer is installed.');
    } finally {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the owned file handle.
        fclose($file);
    }
    $send('missing', 401);
    $send('invalid', 401);
    $send('deny-reader', 401);
    $send('reader-exception', 401);
    $send('unavailable', 401);
    $denied = $send('deny-transport', 403);
    $subject = [$userId, $userId];
    $verify($denied['permission'] === $subject, 'The Adapter applies its actual filtered capability as the subject.');
    $withdrawn = $send('withdraw', 401);
    $verify(
        $withdrawn['permission'] === $subject && isset($withdrawn['dispatch']),
        'The handler rechecks live access after the Adapter permission check.',
    );
    $gateInstalled = true;
    $setMarker($originalMarker, $testGate);
    $send('not-ready', 401);
    $setMarker($testGate, $originalMarker);
    $gateInstalled = false;
    $events = $send('valid', 200);
    $verify(
        $events['reader'] === 0 && $events['permission'] === $subject && $events['handler'] === $subject
            && isset($events['before'], $events['dispatch'], $events['after']),
        'Yoast can resolve the native user during reader validation. Only Adapter callbacks get the live subject.',
    );
    $verify(
        $events['internal'] === [0, null] && $events['public'] === 200 && $events['private'] === 401
            && $events['resumed'] === $subject && $events['after-denial'] === $subject
            && $events['options'] === 200 && $events['after-options'] === $subject,
        'Internal REST callbacks stay anonymous and the outer authority returns after success and denial.',
    );
} finally {
    if ($gateInstalled && (new Store())->readKeyOption(Runtime::SETUP_OPTION) === $testGate) {
        $setMarker($testGate, $originalMarker);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove this run's exclusive MU file.
    unlink($path);
}

WP_CLI::success(sprintf('%d native OAuth and Yoast assertions passed.', $checks));
