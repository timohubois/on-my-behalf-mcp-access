<?php

/** Production entry points with real League and deterministic lock interleaving. */

declare(strict_types=1);

use OnMyBehalf\Admin\Consent;
use OnMyBehalf\OAuth\Repository;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Setup;
use OnMyBehalf\OAuth\User;
use OnMyBehalf\OAuth\Vendor\Nyholm\Psr7\Response;
use OnMyBehalf\OAuth\Vendor\Nyholm\Psr7\ServerRequest;

function tokenTestRequest(array $parameters): WP_REST_Request
{
    $request = new WP_REST_Request('POST');
    $request->set_body_params($parameters);
    return $request;
}

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_URI'] = '/wp-json/on-my-behalf/v1/mcp';
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/on-my-behalf/v1/mcp']];
$http = new Server();
$preResetGrant = array_replace($selfService, ['id' => bin2hex(random_bytes(24))]);
$preResetTokens = $issueForGrant($preResetGrant);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $preResetTokens['access_token'];
$bearerRequest = $requestForBearer();
$access = Server::authenticate($bearerRequest);
$current = static fn() => $access->asSubject($bearerRequest, static fn() => Server::connection());
verify(
    $access instanceof Server && $current()['id'] === $preResetGrant['id'] && Server::connection() === null,
    'The user has a real verified bearer before reset.',
);
$GLOBALS['availability_filter'] = static fn(bool $available, WP_User $user): bool => $available
    && $user->ID !== 7;
verify(
    is_wp_error($current()),
    'Availability withdrawal applies to an already verified bearer at its next operation.',
);
$oldRefresh = array_replace($refresh, ['refresh_token' => $preResetTokens['refresh_token']]);
$unauthorizedRefresh = $http->token(tokenTestRequest($oldRefresh));
verify(
    $unauthorizedRefresh->get_status() === 400,
    'A disabled explicit principal cannot refresh through the production token endpoint.',
);
unset($GLOBALS['availability_filter']);
verify(
    $current()['id'] === $preResetGrant['id'],
    'Restoring availability permits the unchanged live bearer.',
);

$replayGrant = array_replace($selfService, ['id' => bin2hex(random_bytes(24))]);
$replayTokens = $issueForGrant($replayGrant);
$replayRequest = array_replace($refresh, ['refresh_token' => $replayTokens['refresh_token']]);
verify(
    $http->token(tokenTestRequest($replayRequest))->get_status() === 200,
    'The replay control first completes real refresh rotation.',
);
$GLOBALS['availability_filter'] = static fn(bool $available, WP_User $user): bool => $user->ID !== 7;
verify(
    $http->token(tokenTestRequest($replayRequest))->get_status() === 400
        && $store->get('grant', $replayGrant['id'])['revoked'] === true,
    'An authentic used refresh still revokes its family when the availability extension withdraws access.',
);
unset($GLOBALS['availability_filter']);

$pendingCode = static function () use ($store, $preResetGrant, $params): string {
    $repository = new Repository($store);
    $repository->grant = $preResetGrant;
    $server = Server::authorizationServer($repository);
    $auth = $server->validateAuthorizationRequest(
        (new ServerRequest('GET', 'https://example.test/authorize'))->withQueryParams($params),
    );
    $auth->setUser(new User(7));
    $auth->setAuthorizationApproved(true);
    $response = $store->transaction(
        static fn() => $server->completeAuthorizationRequest($auth, new Response()),
    );
    parse_str(wp_parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $result);
    return $result['code'];
};
$redeem = array_replace($body, ['code' => $pendingCode()]);
$consentPage = static function (array $params): ?string {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = $params;
    try {
        (new Consent())->authorize();
    } catch (OAuthAdminRedirect $redirect) {
        parse_str(wp_parse_url($redirect->url, PHP_URL_QUERY) ?? '', $query);
        return $query['transaction'] ?? null;
    } catch (OAuthAdminFailure) {
        // A bounded production rejection never exposes a transaction.
    }
    return null;
};
$consentPost = static function (string $tx): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [
        'transaction' => $tx,
        '_wpnonce' => wp_create_nonce('on_my_behalf_consent_' . $tx),
        'decision' => 'approve',
        'abilities' => [OAUTH_READ],
    ];
    unset($GLOBALS['consent_redirect']);
    try {
        (new Consent())->authorize();
    } catch (OAuthAdminFailure) {
        // Both bounded rejection and committed redirect are intercepted in this double.
    }
};
$preResetConsent = $consentPage($params);
verify(
    is_string($preResetConsent)
        && $store->get('consent', $preResetConsent)['identity'] === Runtime::identity(),
    'The production consent form persists a session-bound pending transaction for the verified identity.',
);
$GLOBALS['availability_filter'] = static fn(bool $available, WP_User $user): bool => $user->ID !== 7;
verify($consentPage($params) === null, 'The availability extension prevents a new pending consent form.');
$consentPost($preResetConsent);
verify(
    !isset($GLOBALS['consent_redirect']) && $store->get('consent', $preResetConsent)['used'] === false,
    'The availability extension prevents a previously pending approval from granting access.',
);
unset($GLOBALS['availability_filter']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = [];

$resetThenInitialize = static function (OAuthTestDB $db) use (
    $http,
    $current,
    $oldRefresh,
    $preResetConsent,
    $redeem,
    $store,
    $consentPost,
): void {
    $db->beforeLock = null;
    $binding = Setup::check()['binding'];
    $db->commitFailure = true;
    $gate = Setup::reset($binding);
    $db->commitFailure = false;
    verify(
        is_wp_error($gate) && !Runtime::isReady(),
        'The modeled lost acknowledgement left a durable non-ready gate.',
    );
    verify(
        is_wp_error($current())
            && $http->token(tokenTestRequest($oldRefresh))->get_status() === 503
            && $http->token(tokenTestRequest($redeem))->get_status() === 503,
        'The gate fences the verified bearer, queued code and live refresh.',
    );
    $consentPost($preResetConsent);
    verify(
        !isset($GLOBALS['consent_redirect']) && $store->get('consent', $preResetConsent)['used'] === false,
        'The non-ready gate prevents pending consent from being consumed.',
    );
    verify(
        Setup::reset(Setup::check()['binding']) === true,
        'Explicit fresh confirmation completes the reset.',
    );
    verify(
        is_wp_error($current())
            && $http->token(tokenTestRequest($oldRefresh))->get_status() === 503
            && $http->token(tokenTestRequest($redeem))->get_status() === 503,
        'Completed reset remains unconfigured and rejects old authority.',
    );
    verify(
        Setup::initialize(Setup::check()['binding']) === true,
        'Separate explicit initialization publishes a new identity.',
    );
};
$oldClient = $store->get('client', 'test-client');
$beforeReplacement = Runtime::identity();
$beforeKeys = Runtime::keys();
$afterOperationInterleaves = [];
$db->beforeLock = static function (OAuthTestDB $db) use (
    $resetThenInitialize,
    &$afterOperationInterleaves,
): void {
    $resetThenInitialize($db);
    $afterOperationInterleaves = $db->rows;
};
verify(
    $http->token(tokenTestRequest($redeem))->get_status() === 503
        && $db->rows === $afterOperationInterleaves,
    'A queued real token endpoint rejects an older League server after reset and initialization without any ' .
    'protocol writes.',
);
verify(
    Runtime::keys()['signing'] !== $beforeKeys['signing']
        && Runtime::keys()['encryption'] !== $beforeKeys['encryption'],
    'Initialization after reset replaces both the access-token secret and the League encryption key.',
);
verify(
    Runtime::identity() !== $beforeReplacement
        && is_wp_error($current())
        && is_wp_error($withBearer()) && Server::connection() === null,
    'The original bearer cannot establish or carry a verified principal into the later identity.',
);
verify(
    $http->token(tokenTestRequest($redeem))->get_status() === 400
        && $http->token(tokenTestRequest($oldRefresh))->get_status() === 400,
    'A new invocation cannot reuse an old code or refresh under the newly initialized identity.',
);
$consentPost($preResetConsent);
verify(
    !isset($GLOBALS['consent_redirect']) && $store->get('consent', $preResetConsent)['used'] === false,
    'An old pending form and its correct nonce cannot cross the replacement identity.',
);
$legacyConsentId = str_repeat('f', 64);
$store->transaction(
    static fn() => $store->put(
        'consent',
        $legacyConsentId,
        array_diff_key($consentRecord, ['identity' => true]),
        time() + 600,
    ),
);
$consentPost($legacyConsentId);
verify(
    !isset($GLOBALS['consent_redirect']) && $store->get('consent', $legacyConsentId)['used'] === false,
    'Previously unbound pending consent remains inert.',
);

$replaceDuringLock = static function (OAuthTestDB $db) use (&$afterOperationInterleaves): void {
    $db->beforeLock = null;
    verify(
        Setup::reset(Setup::check()['binding']) === true
            && Setup::initialize(Setup::check()['binding']) === true,
        'Modeled separate lifecycle operations complete before the queued writer takes the lock.',
    );
    $afterOperationInterleaves = $db->rows;
};
unset($_SERVER['HTTP_AUTHORIZATION']);
$db->beforeLock = $replaceDuringLock;
$registration = new WP_REST_Request('POST');
$registration->set_header('Content-Type', 'application/json');
$registration->set_body(wp_json_encode(['redirect_uris' => ['https://client.test/new-callback']]));
verify(
    $http->register($registration)->get_status() === 503 && $db->rows === $afterOperationInterleaves,
    'A queued production DCR request cannot write counters or metadata under a later identity.',
);
$db->beforeLock = $replaceDuringLock;
verify(
    $consentPage($params) === null && $db->rows === $afterOperationInterleaves,
    'A queued production consent GET cannot write a transaction under a later identity.',
);
$nowPending = $consentPage($params);
verify(is_string($nowPending), 'The same retained registration can request consent in a new invocation.');
$db->beforeLock = $replaceDuringLock;
$consentPost($nowPending);
verify(
    !isset($GLOBALS['consent_redirect']) && $db->rows === $afterOperationInterleaves,
    'A queued production consent POST cannot write a grant or return a code under a later identity.',
);
$nowPending = $consentPage($params);
verify(
    is_string($nowPending) && $store->get('client', 'test-client') === $oldClient,
    'Reset preserves exact public registration metadata.',
);
$consentPost($nowPending);
verify(
    isset($GLOBALS['consent_redirect']) && $store->get('consent', $nowPending)['used'] === true,
    'A new explicit personal consent succeeds under the retained client and new identity.',
);
parse_str(wp_parse_url($GLOBALS['consent_redirect'], PHP_URL_QUERY), $freshCode);
$fresh = $http->token(tokenTestRequest(array_replace($body, ['code' => $freshCode['code']])));
verify(
    $fresh->get_status() === 200
        && isset($fresh->get_data()['access_token'], $fresh->get_data()['refresh_token']),
    'A newly consented client can exchange a code and receive new credentials.',
);

$currentEpoch = Runtime::identity();
$ownedExpired = str_repeat('a', 80);
$unknownExpired = str_repeat('b', 80);
$oldEpochExpired = str_repeat('c', 80);
$expires = time() - 60;
$store->transaction(static function () use (
    $store,
    $ownedExpired,
    $unknownExpired,
    $oldEpochExpired,
    $expires,
    $currentEpoch,
    $beforeReplacement,
): void {
    $shape = [
        'grant_id' => str_repeat('d', 48),
        'used' => true,
        'expires' => $expires,
        'identity' => $currentEpoch,
    ];
    $store->put('refresh', $ownedExpired, $shape, $expires);
    $store->put('unknown', $unknownExpired, $shape, $expires);
    $store->put(
        'refresh',
        $oldEpochExpired,
        array_replace($shape, ['identity' => $beforeReplacement]),
        $expires,
    );
});
$store->cleanup();
verify(
    !isset($db->rows['refresh:' . $ownedExpired])
        && isset($db->rows['unknown:' . $unknownExpired], $db->rows['refresh:' . $oldEpochExpired]),
    'Cleanup deletes only expired, exact-shape owned records in the verified current identity.',
);
