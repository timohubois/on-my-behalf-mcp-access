<?php

/** Native WordPress/Yoast regression requiring an owned fixture and its legitimately issued bearer. */

declare(strict_types=1);

use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Store;

require __DIR__ . '/../support/native-fixture.php';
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
$savedServer = $_SERVER;
$savedRoute = $GLOBALS['wp']->query_vars;
$savedUser = get_current_user_id();
$resolutions = 0;
$maximumResolutions = 0;
$readerChecks = 0;
$denyRead = false;
$throwOnRead = false;
$available = true;
$availabilitySubjects = [];
$observer = static function (mixed $user) use (&$resolutions): mixed {
    ++$resolutions;
    // A regressed implementation must fail boundedly, not consume the database's connection limit.
    if ($resolutions > 3) {
        throw new RuntimeException('Owned authentication recursion bound exceeded.');
    }
    return $user;
};
$capability = static function (
    array $caps,
    string $cap,
    int $subject
) use (
    $userId,
    &$readerChecks,
    &$denyRead,
    &$throwOnRead,
): array {
    if ($cap !== 'read' || $subject !== $userId) {
        return $caps;
    }
    ++$readerChecks;
    if ($throwOnRead) {
        throw new RuntimeException('Owned native capability-filter exception.');
    }
    if ($denyRead) {
        $caps[] = 'do_not_allow';
    }
    return $caps;
};
$availability = static function (
    bool $default,
    WP_User $subject
) use (
    &$available,
    &$availabilitySubjects,
): bool {
    // Resolving the current user from an extension must not inherit a prior native principal.
    $availabilitySubjects[] = [$subject->ID, get_current_user_id()];
    return $default && $available;
};
$priorIdentity = static fn(mixed $user): int => $priorId;
$notReady = static fn(mixed $value): string => 'owned-not-ready';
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
$resolve = static function () use (&$resolutions, &$maximumResolutions, $verify): WP_User {
    $resolutions = 0;
    // Re-enter the real native bootstrap, not a direct call with an already initialized global user.
    unset($GLOBALS['current_user']);
    $user = wp_get_current_user();
    $maximumResolutions = max($maximumResolutions, $resolutions);
    $verify(
        $resolutions > 0 && $resolutions <= 2,
        'Native authentication recursively resolved the current user ' . $resolutions . ' times.',
    );
    return $user;
};

try {
    $parts = wp_parse_url(Server::resource());
    $verify(
        is_array($parts)
            && $parts['scheme'] === 'http'
            && $parts['host'] === '127.0.0.1'
            && isset($parts['port']),
        'This fixture must declare its exact loopback machine origin.',
    );
    $_SERVER['HTTP_HOST'] = $parts['host'] . ':' . $parts['port'];
    $_SERVER['SERVER_PORT'] = (string) $parts['port'];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = $parts['path'];
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTPS']);
    $GLOBALS['wp']->query_vars['rest_route'] = McpServer::REST_PATH;
    add_filter('determine_current_user', $observer, 29);
    add_filter('map_meta_cap', $capability, 11, 3);
    add_filter('OnMyBehalf/isMcpAccessAvailableForUser', $availability, 10, 2);

    $verify(
        $resolve()->ID === $userId && Server::connection()['user_id'] === $userId,
        'The real native bootstrap must authenticate the issued bearer subject.',
    );
    $verify(
        $resolutions === 2 && $readerChecks > 0,
        'Actual Yoast must perform one bounded nested lookup while native reader checks remain in use.',
    );
    $verify(
        in_array([$userId, 0], $availabilitySubjects, true),
        'Availability receives the explicit authorized subject while native reentry stays anonymous.',
    );
    $verify(
        (new Server())->authenticationErrors(null) === true && get_current_user_id() === $userId,
        'Native REST authentication retains only the verified bearer identity.',
    );

    add_filter('determine_current_user', $priorIdentity, 25);
    $verify(
        $resolve()->ID === $userId,
        'A valid bearer must replace, not inherit, the earlier different identity.',
    );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid-owned-token';
    $verify(
        $resolve()->ID === 0 && Server::connection() === null,
        'Invalid bearer must fail closed despite an earlier native identity.',
    );
    $error = (new Server())->authenticationErrors(null);
    $verify(
        is_wp_error($error) && $error->get_error_data()['status'] === 401,
        'Invalid MCP bearer cannot fall back to another authentication mechanism.',
    );

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    $denyRead = true;
    $verify(
        $resolve()->ID === 0 && Server::connection() === null,
        'Native reader denial must remain authoritative with a correctly signed bearer.',
    );
    $denyRead = false;
    $verify(
        $resolve()->ID === $userId,
        'Native reader denial must release the guard for a later legitimate resolution.',
    );
    $throwOnRead = true;
    $verify(
        $resolve()->ID === 0 && Server::connection() === null,
        'Native capability exceptions must fail closed and clear prior connection state.',
    );
    $throwOnRead = false;
    $verify(
        $resolve()->ID === $userId,
        'Native capability exceptions must always release the re-entry guard.',
    );

    $available = false;
    $verify(
        Server::connection() === null,
        'Withdrawing availability stops a previously authenticated connection at its next operation.',
    );
    $verify(
        $resolve()->ID === 0 && Server::connection() === null,
        'Withdrawing availability prevents new bearer establishment.',
    );
    $available = true;
    $verify($resolve()->ID === $userId, 'Restoring availability permits this otherwise valid bearer.');

    add_filter('pre_option_on_my_behalf_oauth_setup_version', $notReady);
    $verify($resolve()->ID === $userId, 'Filtered readiness cannot change verified managed authority.');
    remove_filter('pre_option_on_my_behalf_oauth_setup_version', $notReady);
    $gateInstalled = true;
    $setMarker($originalMarker, $testGate);
    $verify(
        Server::connection() === null,
        'Raw non-ready state fences a previously verified bearer before its next authorization.',
    );
    $verify($resolve()->ID === 0 && Server::connection() === null, 'Raw non-ready setup must fail closed.');
    $setMarker($testGate, $originalMarker);
    $gateInstalled = false;
    $verify($resolve()->ID === $userId, 'Restoring original setup releases the early readiness guard.');
    $_SERVER['HTTP_HOST'] = 'not-the-owned-host.invalid:' . $parts['port'];
    $verify($resolve()->ID === 0 && Server::connection() === null, 'Untrusted Host must fail closed.');
    $_SERVER['HTTP_HOST'] = $parts['host'] . ':' . $parts['port'];
    $verify($resolve()->ID === $userId, 'The early transport return must release the guard.');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid-owned-token';
    $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/pages';
    $GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/pages';
    $verify(
        $resolve()->ID === $priorId,
        'Unrelated REST requests must preserve the native/provider identity.',
    );
    $sentinel = new WP_Error('owned-native-provider-result');
    $verify(
        (new Server())->authenticationErrors($sentinel) === $sentinel,
        'Unrelated REST authentication results must remain untouched.',
    );
} finally {
    // Clear the temporary verified connection as well as native request/user state.
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid-owned-token';
    $GLOBALS['wp']->query_vars['rest_route'] = McpServer::REST_PATH;
    (new Server())->determineUser(0);
    remove_filter('determine_current_user', $observer, 29);
    remove_filter('determine_current_user', $priorIdentity, 25);
    remove_filter('map_meta_cap', $capability, 11);
    remove_filter('OnMyBehalf/isMcpAccessAvailableForUser', $availability, 10);
    if ($gateInstalled && (new Store())->readKeyOption(Runtime::SETUP_OPTION) === $testGate) {
        $setMarker($testGate, $originalMarker);
    }
    remove_filter('pre_option_on_my_behalf_oauth_setup_version', $notReady);
    $_SERVER = $savedServer;
    $GLOBALS['wp']->query_vars = $savedRoute;
    wp_set_current_user($savedUser);
}

echo wp_json_encode([
    'assertions' => $checks,
    'actual_yoast_hook' => $yoastHook,
    'maximum_current_user_resolutions' => $maximumResolutions,
    'native_reader_checks' => $readerChecks,
    'wordpress' => get_bloginfo('version'),
    'yoast' => WPSEO_VERSION,
]) . "\n";
