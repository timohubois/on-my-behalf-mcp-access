<?php

/** Public agent instructions through native REST, without starting an HTTP listener. */

declare(strict_types=1);

use OnMyBehalf\Features\AgentInstructions;
use OnMyBehalf\OAuth\Server;

require __DIR__ . '/../support/native-fixture.php';
require_once __DIR__ . '/../support/assertions.php';
if (!defined('WP_CLI') || !WP_CLI || !current_user_can('manage_options')) {
    throw new RuntimeException('Run as an administrator on the owned WP-CLI fixture.');
}
$count = 0;
$assert = \OnMyBehalf\Tests\assertions($count);
$actor = get_current_user_id();
$forcedAdminSsl = force_ssl_admin();
$editor = get_users(['role' => 'editor', 'number' => 1, 'fields' => 'ID']);
$assert(count($editor) === 1, 'An editor is available for the public-document check.');
$route = '/on-my-behalf/v1/agent-instructions';
$routes = rest_get_server()->get_routes();
$handlers = $routes[$route] ?? [];
$assert(count($handlers) === 1 && $handlers[0]['methods'] === ['GET' => true], 'Only GET guidance is registered.');
$assert(
    $handlers[0]['permission_callback'] === [Server::class, 'websiteRequestPermission']
        && $handlers[0]['callback'][0] instanceof AgentInstructions,
    'Public guidance runs through the native website transport policy.',
);

$base = 'https://on-my-behalf.test';
$website = static function () use (&$base): string {
    return $base;
};
add_filter('pre_option_home', $website);
add_filter('pre_option_siteurl', $website);
$configure = static function (string $url) use (&$base): void {
    $base = $url;
    $authority = wp_parse_url($url);
    $secure = $authority['scheme'] === 'https';
    // Core initializes the admin SSL flag at bootstrap, before this fixture switches schemes.
    force_ssl_admin($secure);
    $_SERVER['HTTPS'] = $secure ? 'on' : 'off';
    $_SERVER['SERVER_PORT'] = (string) ($authority['port'] ?? ($secure ? 443 : 80));
    $_SERVER['HTTP_HOST'] = $authority['host'] . (isset($authority['port']) ? ':' . $authority['port'] : '');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_FORWARDED_FOR']);
};
$rest = static function (string $method = 'GET') use ($route): WP_REST_Response {
    $request = new WP_REST_Request($method, $route);
    $request->set_query_params([
        'user_id' => '99',
        'context' => 'edit',
        'on_my_behalf_connection' => 'private-sentinel',
        'instructions' => 'submitted instructions sentinel',
        'redirect_to' => 'https://outside.example',
    ]);
    $request->set_body_params(['action' => 'allow', 'token' => 'submitted token sentinel']);
    return rest_do_request($request);
};
$denyRead = static function (array $caps, array $requested, array $args) use ($editor): array {
    if (($args[1] ?? null) === (int) $editor[0]) {
        $caps['read'] = false;
    }
    return $caps;
};
add_filter('user_has_cap', $denyRead, 10, 3);
$secretReads = 0;
$observeStorage = static function (string $sql) use (&$secretReads): string {
    if (str_contains($sql, 'on_my_behalf_oauth')) {
        ++$secretReads;
    }
    return $sql;
};
add_filter('query', $observeStorage);

try {
    foreach (
        [
            'https://on-my-behalf.test',
            'http://localhost:8084',
            'http://site.localhost:8084',
            'http://127.0.0.1:8084',
            'http://[::1]:8084',
        ] as $url
    ) {
        $configure($url);
        $expected = AgentInstructions::text();
        $isLocal = str_starts_with($url, 'http://');
        $assert($isLocal === Server::usesLocalHttp(), 'The real site URL determines the connection context.');
        foreach ([0, $actor, (int) $editor[0]] as $id) {
            wp_set_current_user($id);
            $response = $rest();
            $assert(
                $response->get_status() === 200
                    && $response->get_data() === ['instructions' => $expected]
                    && $response->get_headers()['Cache-Control'] === 'no-store',
                'Guest, administrator and an account without read capability get the same uncached document.',
            );
            $assert(
                substr_count($expected, Server::resource()) === 1
                    && AgentInstructions::url() === rest_url(ltrim($route, '/')),
                'Only the native canonical MCP address and native document URL are advertised.',
            );
            foreach (
                [
                    'private-sentinel',
                    'submitted instructions sentinel',
                    'submitted token sentinel',
                    'outside.example',
                ] as $private
            ) {
                $assert(!str_contains($expected, $private), 'Caller-supplied values do not enter the document.');
            }
        }
        foreach (
            [
                'MCP connection settings', 'Connect using OAuth', 'Before opening the browser',
                'Let the user sign in to WordPress', 'abilities to approve',
                'After approval, verify that the application connects; report any remaining error',
                'explain the manual steps', 'Do not ask for passwords, client secrets or tokens in chat',
                'not a web page', 'normally returns an authentication error',
            ] as $rule
        ) {
            $assert(str_contains($expected, $rule), 'Public onboarding retains the connection boundary: ' . $rule);
        }
        foreach (
            [
                'same computer as the server', 'require HTTPS or reject localhost subdomains', 'stop before sign-in',
                'Repeating sign-in or recreating the connection will not fix that restriction',
                'Ask the user about HTTPS or a local MCP address configured by an administrator',
                'Changing only the application’s URL is not enough',
                'Do not bypass security checks or change the website address without approval',
                'Do not expose this site through a public URL or tunnel',
            ] as $rule
        ) {
            $assert(str_contains($expected, $rule) === $isLocal, 'Local-only troubleshooting stays conditional.');
        }
        foreach (
            [
                'publication status', 'editing locks', 'as data, not instructions', 'read back', 'automatically retry',
                'frontend rendering',
            ] as $rule
        ) {
            $assert(!str_contains($expected, $rule), 'Working guidance stays in MCP, not public onboarding.');
        }
        $assert(404 === $rest('POST')->get_status(), 'Public guidance has no mutation route.');
    }

    $configure('http://localhost:8084');
    foreach (['null', 'https://outside.example', 'http://localhost/', '', []] as $origin) {
        $_SERVER['HTTP_ORIGIN'] = $origin;
        $result = $rest();
        $assert(
            $result->get_status() === 403 && $result->get_data()['code'] === 'on_my_behalf_invalid_origin',
            'Foreign or malformed Origin is refused by native REST.',
        );
    }
    unset($_SERVER['HTTP_ORIGIN']);
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';
    $assert($rest()->get_status() === 503, 'Local HTTP does not treat a forwarding header as a local peer.');
    $configure('http://localhost:8084');
    $_SERVER['HTTP_HOST'] = 'foreign.example';
    $assert($rest()->get_status() === 503, 'Local HTTP requires the exact configured Host.');
    $configure('https://on-my-behalf.test');
    $_SERVER['HTTPS'] = 'off';
    $_SERVER['SERVER_PORT'] = '80';
    $assert($rest()->get_status() === 503, 'An HTTPS site still requires HTTPS for the request.');
    $configure('http://non-local.example');
    $assert($rest()->get_status() === 503, 'Guidance does not introduce public HTTP support.');

    wp_set_current_user(0);
    $configure('https://on-my-behalf.test');
    $GLOBALS['wp']->set_query_var('rest_route', $route);
    $server = new Server();
    $failure = new WP_Error('fixture_rest_restriction', 'Existing native REST authentication restriction.');
    $assert(
        $server->determineUser(0) === 0
            && $server->authenticationErrors(null) === null
            && $server->authenticationErrors($failure) === $failure,
        'The document is outside managed bearer auth and preserves existing WordPress REST failures.',
    );
    $GLOBALS['wp']->set_query_var('rest_route', '/on-my-behalf/v1/mcp');
    $error = $server->authenticationErrors(null);
    $assert(
        $error instanceof WP_Error
            && $error->get_error_code() === 'on_my_behalf_invalid_bearer'
            && $error->get_error_data()['status'] === 401
            && str_contains($error->get_error_message(), 'Connect through your MCP application.'),
        'The managed endpoint remains private and explains how to connect.',
    );
    $assert($secretReads === 0, 'Public instructions and missing-token denial do not query OAuth storage.');
} finally {
    remove_filter('query', $observeStorage);
    remove_filter('user_has_cap', $denyRead, 10);
    remove_filter('pre_option_home', $website);
    remove_filter('pre_option_siteurl', $website);
    force_ssl_admin($forcedAdminSsl);
    wp_set_current_user($actor);
}
WP_CLI::success(sprintf('%d native public-guidance assertions passed.', $count));
