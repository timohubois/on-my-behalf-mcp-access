<?php

/** Configured origin/filter and entry-point contracts with in-memory WordPress; no site/client state. */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close process pipes opened by the CLI test.

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/assertions.php';

$cases = [
    'unset',
    'ipv4',
    'localhost',
    'ipv6',
    'subdirectory',
    'plain-route',
    'http-default-port',
    'https',
    'https-subdirectory',
    'https-ports',
    'https-default-port',
    'filter-valid',
    'filter-private',
    'filter-null',
    'filter-downgrade',
    'mixed-machine',
    'mixed-website',
    'remote-http-website',
    'private-origin',
    'named-alias',
    'wrong-http-port',
    'path',
    'query',
    'fragment',
    'credentials',
    'boolean',
    'null',
    'array',
    'empty',
    'malformed',
];
if (!isset($argv[1])) {
    foreach ($cases as $case) {
        $process = proc_open(
            [PHP_BINARY, __FILE__, $case],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start isolated constant case.');
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            \OnMyBehalf\Tests\fail($case . ': ' . $output . $error);
        }
    }
    echo 'Configured MCP origin checks passed (' .
        count($cases) .
        " isolated cases). No live HTTP, WordPress or Pi.\n";
    exit;
}
$case = $argv[1];
if (!in_array($case, $cases, true)) {
    throw new InvalidArgumentException('Unknown standalone case.');
}
require __DIR__ . '/../support/admin-access-fixture.php';
require_once wordpressSourceRoot() . '/wp-includes/rest-api/class-wp-rest-request.php';
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Repository;
use OnMyBehalf\OAuth\Store;
use OnMyBehalf\Admin\Settings;
use OnMyBehalf\Features\AgentInstructions;
$assert = \OnMyBehalf\Tests\assertions();
$authority = static function (string $url): string {
    $parts = wp_parse_url($url);
    $host = $parts['host'];
    if (isset($parts['port'])) {
        $host .= ':' . $parts['port'];
    }
    return $host;
};
$website = 'http://flynt-components.localhost:8084';
$origin = 'http://127.0.0.1:8084';
$expected = $origin;
$invalid = [
    'mixed-machine' => 'https://127.0.0.1:8084',
    'private-origin' => 'http://192.168.1.10:8084',
    'named-alias' => 'http://other.localhost:8084',
    'wrong-http-port' => 'http://127.0.0.1:8085',
    'path' => $origin . '/wp',
    'query' => $origin . '?x=1',
    'fragment' => $origin . '#x',
    'credentials' => 'http://user@127.0.0.1:8084',
    'boolean' => false,
    'null' => null,
    'array' => [],
    'empty' => '',
    'malformed' => 'http://localhost.evil.example:8084',
];
if ($case === 'localhost') {
    $origin = $expected = 'http://localhost:8084';
}
if ($case === 'ipv6') {
    $origin = $expected = 'http://[::1]:8084';
}
if ($case === 'subdirectory') {
    $website .= '/subsite';
}
if (str_starts_with($case, 'https')) {
    $website = 'https://site.example.test';
    $origin = $expected = 'https://mcp.example.test';
}
if ($case === 'https-subdirectory') {
    $website .= '/subsite';
}
if ($case === 'https-ports') {
    $website .= ':4443';
    $origin = $expected = 'https://mcp.example.test:9443';
}
if ($case === 'https-default-port') {
    $origin = 'https://MCP.EXAMPLE.TEST:443/';
}
if ($case === 'http-default-port') {
    $website = 'http://site.localhost:80';
    $origin = 'http://LOCALHOST:80/';
    $expected = 'http://localhost';
}
if ($case === 'mixed-website') {
    $website = 'https://site.localhost:8084';
}
if ($case === 'remote-http-website') {
    $website = 'http://remote.example:8084';
}
if (array_key_exists($case, $invalid)) {
    $origin = $invalid[$case];
}
$filtered = $origin;
if ($case === 'filter-valid') {
    $filtered = $expected = 'http://localhost:8084';
}
if ($case === 'filter-private') {
    $filtered = 'http://192.168.1.10:8084';
}
if ($case === 'filter-null') {
    $filtered = null;
}
if ($case === 'filter-downgrade') {
    $website = 'https://site.example.test';
    $origin = 'https://mcp.example.test';
    $filtered = 'http://127.0.0.1';
}
$calls = 0;
add_filter('OnMyBehalf/mcpOrigin', static function (mixed $value) use (
    &$calls,
    $origin,
    $filtered,
    $case,
    $assert,
): mixed {
    ++$calls;
    $assert(
        $case !== 'unset' && $value === $origin,
        'Only explicit configuration invokes the filter, with the original value.',
    );
    return $filtered;
});
if ($case !== 'unset') {
    define('ON_MY_BEHALF_ORIGIN', $origin);
}
$state['base_url'] = $website;
$state['ssl'] = str_starts_with($website, 'https:');
$state['read'] = true;
$state['url_overrides'] = [];
$state['catalog'] = [
    'on-my-behalf/get-posts' => \OnMyBehalf\Tests\standaloneAbility('on-my-behalf/get-posts'),
    'on-my-behalf/update-post' => \OnMyBehalf\Tests\standaloneAbility('on-my-behalf/update-post'),
];
$_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $authority($website)];
if ($case === 'unset') {
    $assert(
        Server::resource() === rest_url('on-my-behalf/v1/mcp')
            && Server::hasAllowedUrls()
            && Server::allowsRequest()
            && Server::allowsWebsiteRequest()
            && $calls === 0,
        'Unset preserves native URLs and transport without invoking the override filter.',
    );
    exit;
}
if ($case === 'plain-route') {
    $state['url_overrides']['on-my-behalf/v1/mcp'] =
        $website . '/index.php?rest_route=%2Fon-my-behalf%2Fv1%2Fmcp';
}
if (
    array_key_exists($case, $invalid)
    || in_array(
        $case,
        ['mixed-website', 'remote-http-website', 'filter-private', 'filter-null', 'filter-downgrade'],
        true,
    )
) {
    $assert(
        !Server::hasAllowedUrls() && !Server::allowsRequest() && !Server::allowsWebsiteRequest(),
        'Invalid final configuration fails closed for both contexts.',
    );
    $assert(
        is_wp_error(Server::requestPermission())
            && is_wp_error(Server::websiteRequestPermission())
            && $calls === 1,
        'Invalid configuration never falls back; filtering is resolved once.',
    );
    exit;
}
$local = !str_starts_with($website, 'https:');
$assert(
    Server::hasAllowedUrls() && Server::usesLocalHttp() === $local,
    'Configured transport is HTTPS or the explicit same-port loopback exception.',
);
$assert(
    Server::allowsWebsiteRequest() && !Server::allowsRequest(),
    'Website requests do not become machine requests.',
);
$assert(Settings::setupIssue() === null, 'Native Setup works with the explicit origin.');
$assert(
    str_starts_with(Server::authorizationUrl(), $website . '/'),
    'Browser consent remains on the native website.',
);
$assert(
    AgentInstructions::url() === rest_url('on-my-behalf/v1/agent-instructions'),
    'Public document stays native without a global REST rewrite.',
);
$assert(
    str_starts_with(Server::resource(), $expected . '/') && str_starts_with(Server::issuer(), $expected),
    'One configured machine identity is used during website approval.',
);
$assert(
    rest_url('wp/v2/posts') === $website . '/wp-json/wp/v2/posts',
    'Unrelated native REST URLs are unchanged.',
);
foreach (
    [Server::registrationUrl(), Server::tokenUrl(), Server::resourceMetadataUrl(), Server::metadataUrl()] as $url
) {
    $assert(str_starts_with($url, $expected . '/'), 'Every machine endpoint uses the explicit origin.');
}
if (in_array($case, ['subdirectory', 'https-subdirectory'], true)) {
    $assert(
        Server::resource() === $expected . '/subsite/wp-json/on-my-behalf/v1/mcp'
            && Server::issuer() === $expected . '/subsite',
        'Native installation paths survive.',
    );
}
if ($case === 'plain-route') {
    $assert(
        Server::resource() === $expected . '/index.php?rest_route=%2Fon-my-behalf%2Fv1%2Fmcp',
        'Native plain-permalink query routes survive.',
    );
}
$params = [
    'client_id' => 'client-a',
    'redirect_uri' => 'http://127.0.0.1:51777/callback',
    'state' => 'synthetic-state',
    'resource' => Server::resource(),
    'scope' => 'mcp',
    'response_type' => 'code',
    'code_challenge' => str_repeat('A', 43),
    'code_challenge_method' => 'S256',
];
Server::validateAuthorizationParameters($params);
Runtime::load();
$store = new Store();
$grant = adminGrant('origin-case');
$grant['resource'] = Server::resource();
adminSeed('client', [
    'id' => 'client-a',
    'name' => 'Synthetic origin client',
    'confidential' => false,
    'secret_hash' => '',
    'redirects' => ['http://127.0.0.1:51777/callback'],
    'revoked' => false,
    'expires' => 0,
]);
adminSeed('grant', $grant);
$machine = new Repository($store);
$browser = new Repository($store, websiteRequest: true);
$assert(
    $browser->validGrant($grant) && !$machine->validGrant($grant),
    'The caller explicitly selects the repository request context.',
);
$changed = OnMyBehalf\OAuth\Approvals::updateAbilities(7, $grant['id'], ['on-my-behalf/update-post'], 'allow');
$assert(
    $changed['abilities'] === ['on-my-behalf/get-posts', 'on-my-behalf/update-post'],
    'Native access management can allow an ability on its own machine-bound grant.',
);
$_SERVER['HTTP_HOST'] = $authority($expected);
$assert(
    Server::allowsRequest()
        && !Server::allowsWebsiteRequest()
        && $machine->validGrant($grant)
        && !$browser->validGrant($grant),
    'The machine Host cannot masquerade as the website context.',
);
$assert(
    !is_wp_error(Server::requestPermission()) && is_wp_error(Server::websiteRequestPermission()),
    'Permission callbacks use entry-point-specific origins.',
);
$old = $grant;
$old['resource'] = rest_url('on-my-behalf/v1/mcp');
$assert(!$machine->validGrant($old), 'Old native-resource approvals are not rebound.');
$server = new Server();
$_GET = [];
$_SERVER['REQUEST_URI'] = (string) wp_parse_url(Server::resource(), PHP_URL_PATH);
$assert(
    !Server::isResourceRequest(),
    'A pretty URL or plain path alone never establishes an authenticated request.',
);
$_GET['rest_route'] = OnMyBehalf\Features\McpServer::REST_PATH;
$assert(
    !Server::isResourceRequest() && !is_wp_error(Server::requestPermission()),
    'A valid machine origin and canonical native query route alone never establish an authenticated request.',
);
$_SERVER['REQUEST_METHOD'] = 'OPTIONS';
$checkRequest = static function () use ($server): mixed {
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Preserve the exact fixture method for policy checks.
    $request = new WP_REST_Request($_SERVER['REQUEST_METHOD'], OnMyBehalf\Features\McpServer::REST_PATH);
    $server->observeRequest([], $request);
    return $server->authenticationErrors(null);
};
$_SERVER['HTTP_ORIGIN'] = 'http://localhost:6274';
$assert(
    $checkRequest() === null && Server::connection() === null,
    'Configured-origin OPTIONS reaches native REST without bearer authentication, including plain query routes.',
);
$_GET['_method'] = 'POST';
$assert(
    $checkRequest()->get_error_data()['status'] === 401,
    'Configured-origin preflight cannot be changed into unauthenticated execution by native method override.',
);
unset($_GET['_method']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$assert(
    $checkRequest()->get_error_data()['status'] === 401,
    'Configured-origin actual MCP requests still need a bearer.',
);
unset($_SERVER['HTTP_ORIGIN']);
$_GET['rest_route'] .= '-other';
$assert(!Server::isResourceRequest(), 'A sibling route is not the MCP resource.');
$_GET['rest_route'] = '/on-my-behalf/v1/oauth/token';
$assert(
    $server->applicationPasswordApiRequest(true) === false,
    'The token query route excludes Application Password authentication.',
);
$_GET['rest_route'] .= '-other';
$assert(
    $server->applicationPasswordApiRequest(true) === true,
    'Unrelated query routes retain native Application Password behavior.',
);
$_GET = [];
$_SERVER['REQUEST_URI'] = (string) wp_parse_url(Server::tokenUrl(), PHP_URL_PATH);
$assert(
    $server->applicationPasswordApiRequest(true) === false,
    'The configured token path excludes Application Password authentication.',
);
$state['url_overrides']['on-my-behalf/v1/mcp'] = 'https://foreign.example/wp-json/on-my-behalf/v1/mcp';
$assert(
    Server::resource() === ''
        && !Server::hasAllowedUrls()
        && !Server::allowsRequest()
        && !Server::allowsWebsiteRequest(),
    'A foreign native REST source cannot be silently rebound to this origin.',
);
unset($state['url_overrides']['on-my-behalf/v1/mcp']);
if ($case === 'plain-route') {
    $state['url_overrides']['on-my-behalf/v1/mcp'] =
        $website . '/index.php?rest_route=%2Fon-my-behalf%2Fv1%2Fmcp';
}
$_GET['rest_route'] = OnMyBehalf\Features\McpServer::REST_PATH;
$_SERVER['REQUEST_METHOD'] = 'OPTIONS';
foreach (
    ['wrong.example:8084', $authority($expected) . ':1', 'user@localhost', 'localhost/', 'localhost?x=1'] as $host
) {
    $_SERVER['HTTP_HOST'] = $host;
    $assert(
        !Server::allowsRequest() && !Server::allowsWebsiteRequest(),
        'Wrong or malformed authorities fail closed.',
    );
    $assert(
        $checkRequest()->get_error_data()['status'] === 503,
        'Preflight cannot bypass the configured machine authority.',
    );
}
$_SERVER['HTTP_HOST'] = $authority($expected);
if ($local) {
    foreach (['null', 'https://evil.example', 'http://localhost/'] as $header) {
        $_SERVER['HTTP_ORIGIN'] = $header;
        $assert(
            !Server::allowsRequest() && !Server::allowsWebsiteRequest(),
            'Invalid browser Origins remain forbidden.',
        );
        $assert(
            $checkRequest()->get_error_data()['status'] === 403,
            'Configured local OPTIONS retains the exact browser Origin guard.',
        );
    }
    unset($_SERVER['HTTP_ORIGIN']);
    $_SERVER['REMOTE_ADDR'] = '::1';
    $assert(Server::allowsRequest(), 'An actual IPv6 loopback peer is supported.');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';
    $_SERVER['HTTP_X_FORWARDED_HOST'] = $authority($expected);
    $assert(
        !Server::allowsRequest() && !Server::allowsWebsiteRequest(),
        'Forwarded headers cannot turn a remote peer into loopback.',
    );
} else {
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    $assert(Server::allowsRequest(), 'HTTPS permits remote peers, but still checks its configured Host.');
    $state['ssl'] = false;
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    $assert(
        !Server::allowsRequest() && !Server::allowsWebsiteRequest(),
        'Forwarded protocol does not repair a non-TLS request.',
    );
}
$assert($calls === 1, 'The filtered identity is resolved once per request.');
