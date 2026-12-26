<?php

/** Standalone transport policy and native endpoint guards; no services, WordPress bootstrap or keys. */

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration -- Keep the related class doubles together, including WordPress globals.

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require __DIR__ . '/../support/admin-access-fixture.php';
use OnMyBehalf\Admin\Settings;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\Tests\RequestBodyProbe;

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$configure = static function (string $base = 'http://flynt-components.localhost:8084'): void {
    $GLOBALS['admin_state']['base_url'] = $base;
    $GLOBALS['admin_state']['url_overrides'] = [];
    $GLOBALS['admin_state']['ssl'] = str_starts_with($base, 'https://');
    $GLOBALS['admin_state']['ready'] = true;
    $GLOBALS['admin_state']['multisite'] = false;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_HOST'] = (string) wp_parse_url($base, PHP_URL_HOST);
    if (wp_parse_url($base, PHP_URL_PORT) !== null) {
        $_SERVER['HTTP_HOST'] .= ':' . wp_parse_url($base, PHP_URL_PORT);
    }
    unset(
        $_SERVER['HTTP_ORIGIN'],
        $_SERVER['HTTP_FORWARDED'],
        $_SERVER['HTTP_X_FORWARDED_FOR'],
        $_SERVER['HTTP_X_FORWARDED_HOST'],
        $_SERVER['HTTP_X_FORWARDED_PROTO'],
    );
};

foreach (
    [
        'http://localhost',
        'http://localhost:8080',
        'http://flynt-components.localhost:8084',
        'http://nested.project.localhost:12345',
        'http://127.0.0.1:8080',
        'http://[::1]:8080',
    ] as $base
) {
    foreach (['127.0.0.1', '::1'] as $peer) {
        $configure($base);
        $_SERVER['REMOTE_ADDR'] = $peer;
        $assert(
            Server::hasAllowedUrls()
                && Server::usesLocalHttp()
                && Server::allowsRequest()
                && Server::requestPermission() === true,
            'HTTP requires only validated loopback addresses, not an environment setting: ' . $base,
        );
        $assert(Settings::setupIssue() === null, 'Local HTTP has no fictitious HTTPS setup blocker.');
    }
}
foreach (
    [
        'http://site.test',
        'http://site.local',
        'http://192.168.1.10',
        'http://10.0.0.1',
        'http://0.0.0.0',
        'http://127.0.0.2',
        'http://2130706433',
        'http://127.1',
        'http://localhost.example.com',
        'http://notlocalhost',
        'http://localhost.',
        'http://localhost:0',
        'http://localhost:65536',
        'http://user@localhost',
        'http://localhost/#fragment',
        "http://localhost/\npath",
        'ftp://localhost',
    ] as $base
) {
    $configure($base);
    $assert(
        !Server::hasAllowedUrls() && !Server::allowsRequest(),
        'No arbitrary DNS, private-network, alternate-IP, malformed or non-HTTP exception: ' .
            wp_json_encode($base),
    );
}
$keys = [
    'on-my-behalf/v1/mcp',
    'issuer',
    'authorization',
    'on-my-behalf/v1/oauth/token',
    'on-my-behalf/v1/oauth/register',
    'on-my-behalf/v1/oauth/protected-resource',
    'on-my-behalf/v1/oauth/authorization-server',
];
foreach ($keys as $key) {
    foreach (
        [
            'https://flynt-components.localhost:8084/path',
            'http://other.localhost:8084/path',
            'http://flynt-components.localhost:8085/path',
            'http://remote.test/path',
        ] as $url
    ) {
        $configure();
        $state['url_overrides'] = [$key => $url];
        $assert(
            !Server::hasAllowedUrls() && !Server::allowsRequest(),
            'Every advertised URL must use the same loopback HTTP origin: ' . $key,
        );
    }
}
foreach (['192.0.2.1', '192.168.1.2', '172.17.0.1', '::ffff:127.0.0.1', '', null, []] as $peer) {
    $configure();
    $_SERVER['REMOTE_ADDR'] = $peer;
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';
    $_SERVER['HTTP_FORWARDED'] = 'for=127.0.0.1;host=flynt-components.localhost:8084;proto=https';
    $assert(
        !Server::allowsRequest(),
        'Missing/non-loopback actual peers cannot be repaired with forwarded headers.',
    );
}
foreach (
    [
        'remote.test:8084',
        'localhost:8084',
        'flynt-components.localhost:8085',
        'flynt-components.localhost:8084/',
        'flynt-components.localhost:8084?',
        'user@flynt-components.localhost:8084',
        "flynt-components.localhost:8084\n",
        'flynt-components.localhost:',
        '',
        null,
        [],
    ] as $host
) {
    $configure();
    $_SERVER['HTTP_HOST'] = $host;
    $_SERVER['HTTP_X_FORWARDED_HOST'] = 'flynt-components.localhost:8084';
    $assert(
        !Server::allowsRequest(),
        'Host must match the canonical origin, without forwarded-header repair.',
    );
}
$configure('http://localhost');
$_SERVER['HTTP_HOST'] = 'LOCALHOST:80';
$assert(
    Server::allowsRequest() && Server::resource() === 'http://localhost/wp-json/on-my-behalf/v1/mcp',
    'Parsed authority permits default ports/case without rewriting the exact resource URL.',
);
foreach (
    [
        'http://flynt-components.localhost:8084',
        'http://localhost:6274',
        'https://inspector.localhost:6274',
        'http://127.0.0.1:6274',
        'http://[::1]:6274',
    ] as $origin
) {
    $configure();
    $_SERVER['HTTP_ORIGIN'] = $origin;
    $assert(
        Server::hasAllowedOrigin() && Server::allowsRequest(),
        'Local browser clients may use another explicitly loopback origin/port.',
    );
}
foreach (
    [
        'https://evil.example',
        'http://localhost.evil.example',
        'https://claude.ai',
        'null',
        '',
        'http://localhost/',
        'http://localhost?x=1',
        'http://localhost#x',
        'http://user@localhost',
        "http://localhost\n",
        'http://localhost http://127.0.0.1',
        null,
        [],
    ] as $origin
) {
    $configure();
    $_SERVER['HTTP_ORIGIN'] = $origin;
    $permission = Server::requestPermission();
    $assert(
        !Server::hasAllowedOrigin()
            && !Server::allowsRequest()
            && is_wp_error($permission)
            && $permission->get_error_data()['status'] === 403,
        'Absent differs from malformed/opaque/non-local Origin; invalid present Origin is forbidden.',
    );
}
$configure('https://remote.test');
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$_SERVER['HTTP_HOST'] = 'remote.test';
$assert(
    Server::hasAllowedUrls() && Server::allowsRequest() && !Server::usesLocalHttp(),
    'Normal HTTPS remains available to remote clients without the local exception.',
);
$state['ssl'] = false;
$assert(!Server::allowsRequest(), 'An HTTPS canonical address still requires an actual HTTPS request.');

$configure();
ob_start();
Settings::setupNotice();
$notice = ob_get_clean();
$assert(
    str_contains($notice, 'id="on-my-behalf-local-http"')
        && str_contains($notice, 'public URL or tunnel')
        && !str_contains($notice, 'Check setup'),
    'Ready local HTTP gets an honest native development warning, not a setup failure.',
);
$state['ready'] = false;
$state['manage_options'] = true;
$state['view_site_health_checks'] = true;
ob_start();
Settings::setupNotice();
$notice = ob_get_clean();
$assert(
    str_contains($notice, 'id="on-my-behalf-local-http"')
        && str_contains($notice, 'id="on-my-behalf-oauth-setup"')
        && str_contains($notice, 'Check application connections in Tools → Site Health.'),
    'Local allowance does not replace deliberate activation readiness.',
);

require_once __DIR__ . '/../support/request-body-probe.php';
$coreRest = wordpressSourceRoot() . '/wp-includes/rest-api';
require_once dirname($coreRest) . '/class-wp-http-response.php';
require_once $coreRest . '/class-wp-rest-response.php';
function register_rest_route(string $namespace, string $route, array $args): void
{
    $GLOBALS['transport_routes'][] = [$namespace, $route, $args];
}
$configure();
$server = new Server();
$server->routes();
$assert(count($GLOBALS['transport_routes']) === 4, 'Native OAuth routes remain the existing four routes.');
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
foreach ($GLOBALS['transport_routes'] as [$namespace, $route, $args]) {
    $result = $args['permission_callback']();
    $assert(
        is_wp_error($result) && $result->get_error_data()['status'] === 403,
        'Every native OAuth route rejects a rebinding origin before its controller.',
    );
}
$checkRequest = static function (mixed $result = null) use ($server): mixed {
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Preserve the exact fixture method for policy checks.
    $request = new WP_REST_Request($_SERVER['REQUEST_METHOD'], '/on-my-behalf/v1/mcp');
    $server->observeRequest([], $request);
    return $server->authenticationErrors($result);
};
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid';
$assert(
    Server::connection() === null
        && $checkRequest(true)->get_error_data()['status'] === 403,
    'Managed MCP authentication rejects invalid Origin before keys and never falls back to a cookie.',
);
$configure();
unset($_SERVER['HTTP_AUTHORIZATION']);
$_SERVER['REQUEST_METHOD'] = 'OPTIONS';
$_SERVER['HTTP_ORIGIN'] = 'http://localhost:6274';
$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] = 'authorization, content-type';
$assert(
    $checkRequest() === null && Server::connection() === null,
    'Unauthenticated local preflight reaches native REST without creating a connection.',
);
$nativeError = new WP_Error('native_authentication_error', 'Owned native authentication failure.');
$assert(
    $checkRequest($nativeError) === $nativeError,
    'OPTIONS does not override a native authentication error.',
);
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
$assert(
    $checkRequest()->get_error_data()['status'] === 403,
    'OPTIONS never bypasses the intentional local browser Origin policy.',
);
$configure('https://remote.test');
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$_SERVER['HTTP_ORIGIN'] = 'https://browser-client.example';
$assert(
    $checkRequest() === null && Server::connection() === null,
    'HTTPS cross-origin preflight needs no bearer and authenticates no MCP connection.',
);
$_GET['_method'] = 'POST';
$assert(
    $checkRequest()->get_error_data()['status'] === 401,
    'OPTIONS with native query-method override cannot reach unauthenticated MCP execution.',
);
unset($_GET['_method']);
$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'POST';
$assert(
    $checkRequest()->get_error_data()['status'] === 401,
    'OPTIONS with native header-method override cannot reach unauthenticated MCP execution.',
);
unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
foreach (['POST', 'GET', 'HEAD', 'DELETE', 'options', 'OPTIONS ', 'OPTI\\ONS'] as $method) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $assert(
        $checkRequest()->get_error_data()['status'] === 401,
        'Only the exact OPTIONS method is eligible for preflight; bearer required for: ' . $method,
    );
}
$_SERVER['REQUEST_METHOD'] = 'OPTIONS';
$configure();
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$assert(
    $checkRequest()->get_error_data()['status'] === 503,
    'Preflight does not bypass local peer validation.',
);
$assert(
    $server->token(new RequestBodyProbe())->get_status() === 503
        && $server->register(new RequestBodyProbe())->get_status() === 503
        && $server->metadata('authorization-server')->get_status() === 503
        && empty($GLOBALS['rest_body_reads']),
    'Non-local requests stop before body parsing, registration, keys or token processing.',
);
$assert(
    SelfServiceAdminDB::$writes === 0
        && !class_exists(OnMyBehalf\OAuth\Secrets::class, false)
        && !class_exists(OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\AuthorizationServer::class, false),
    'Transport policy, notices and rejected requests never load keys, provision or write.',
);
$configure();
$localGrant = adminGrant(GRANT_C);
adminSeed('grant', $localGrant);
$changed = OnMyBehalf\OAuth\Approvals::updateAbilities(7, $localGrant['id'], ['on-my-behalf/update-post'], 'allow');
$assert(
    $changed['abilities'] === ['on-my-behalf/get-posts', 'on-my-behalf/update-post']
        && SelfServiceAdminDB::$writes === 1,
    'Own-application Allow uses the same validated local transport, native permission and fresh merge path.',
);
$beforeWrites = SelfServiceAdminDB::$writes;
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
try {
    OnMyBehalf\OAuth\Approvals::updateAbilities(7, $localGrant['id'], ['on-my-behalf/get-posts'], 'allow');
    throw new RuntimeException('Expected remote local-HTTP denial.');
} catch (InvalidArgumentException) {
    $assert(
        SelfServiceAdminDB::$writes === $beforeWrites,
        'The local exception never authorizes a new action from a non-local peer.',
    );
}
OnMyBehalf\OAuth\Runtime::load();
$previousServer = $_SERVER;
$authorization = 'bAsIc  ' . base64_encode('client:%2B/one:two');
$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'HTTP_HOST' => 'site.test:8443',
    'REQUEST_SCHEME' => 'https',
    'SERVER_PROTOCOL' => 'HTTP/2.0',
    'REQUEST_URI' => '/index.php?unvalidated=raw',
    'SERVER_NAME' => '_',
    'HTTPS' => 'off',
    'QUERY_STRING' => 'unvalidated=raw',
    'HTTP_X_FORWARDED_PROTO' => 'http',
    'HTTP_X_FIXTURE_HEADER' => 'not part of OAuth',
    'HTTP_COOKIE' => 'fixture_cookie=unused',
    'PHP_AUTH_USER' => 'unused',
    'FIXTURE_SERVER_SETTING' => 'not part of the request',
    'HTTP_AUTHORIZATION' => $authorization,
];
$query = ['state' => '  +& exact state  '];
$post = ['client_secret' => 'literal+&%2B'];
$request = Server::request(query: $query, post: $post);
$assert(
    $request->getServerParams() == [
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'site.test:8443',
        'REQUEST_SCHEME' => 'https',
        'SERVER_PROTOCOL' => 'HTTP/2.0',
        'REQUEST_URI' => '/index.php',
    ]
        && (string) $request->getUri() === 'https://site.test:8443/index.php'
        && $request->getMethod() === 'POST' && $request->getProtocolVersion() === '2.0',
    'The PSR request keeps only validated SAPI metadata, not raw query, proxy hints or unrelated environment.',
);
$assert(
    $request->getQueryParams() === $query && $request->getParsedBody() === $post
        && $request->getHeader('Authorization') === [$authorization]
        && !$request->hasHeader('Cookie') && !$request->hasHeader('X-Fixture-Header'),
    'Only Authorization crosses the header boundary and opaque OAuth parameters remain exact.',
);
foreach (
    [
        ['REQUEST_METHOD', 'POST '],
        ['REQUEST_URI', 'relative/path'],
        ['REQUEST_URI', '/bad path'],
        ['REQUEST_URI', "/bad\npath"],
        ['REQUEST_SCHEME', 'ftp'],
        ['HTTPS', 'maybe'],
        ['HTTP_HOST', 'site.test/path'],
        ['HTTP_HOST', ['site.test']],
        ['SERVER_NAME', 'site.test?query'],
        ['SERVER_PORT', '8443extra'],
        ['SERVER_PORT', '65536'],
        ['SERVER_PORT', '0'],
        ['SERVER_PROTOCOL', '2.0'],
    ] as [$field, $invalid]
) {
    $_SERVER = [$field => $invalid];
    try {
        Server::request();
        throw new RuntimeException('Unexpected acceptance of malformed ' . $field);
    } catch (InvalidArgumentException $error) {
        $assert(
            $error->getMessage() === 'Invalid OAuth request metadata.',
            'Reject invalid ' . $field . ' before constructing the PSR request.',
        );
    }
}
$_SERVER = [
    'HTTPS' => '1',
    'SERVER_NAME' => 'site.test',
    'SERVER_PORT' => '8443',
    'REQUEST_URI' => '/site/a%2Bb?discard=1',
    'SERVER_PROTOCOL' => 'HTTP/1.1',
];
$request = Server::request();
$assert(
    (string) $request->getUri() === 'https://site.test:8443/site/a%2Bb' && $request->getMethod() === 'GET',
    'SAPI fallbacks retain a valid encoded path and explicit port, but not the raw query.',
);
$_SERVER = $previousServer;
// Forwarded Apache credentials must pass the same checks when reading the request from SAPI.
foreach (['bEaReR  abc._~+/-==', 'bAsIc  ' . base64_encode('client:%2B/one:two')] as $value) {
    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = $value;
    $assert(Server::request()->getHeader('Authorization') === [$value], 'Valid fallback bytes are unchanged.');
}
foreach (
    [
        ['Bearer first', 'Bearer second'],
        "Bearer\tabc",
        "Bearer abc\nBasic def",
        ' Bearer abc',
        'Bearer abc ',
        'Bearer abc, Bearer def',
        'Basic ' . base64_encode('missing-separator'),
        'Basic ' . base64_encode("client:value\x00"),
        'Basic bad==padding',
        'Digest bogus',
    ] as $value
) {
    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = $value;
    $assert(!Server::request()->hasHeader('Authorization'), 'Malformed fallback is not passed to OAuth.');
}
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer fallback';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer direct';
$assert(
    Server::request()->getHeader('Authorization') === ['Bearer direct'],
    'The fallback cannot replace a primary Authorization header.',
);
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
\OnMyBehalf\Tests\report(
    "Local HTTP transport checks passed ($count assertions). No live HTTP/browser or WordPress bootstrap.\n",
);
