<?php

/** Enroll a fresh fixture application over loopback HTTP using native login and the no-JS consent form. */

declare(strict_types=1);

use OnMyBehalf\Abilities\Flynt\GetComponents;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Store;
use OnMyBehalf\Utils\PreviewLinks;

require __DIR__ . '/native-fixture.php';
require_once __DIR__ . '/assertions.php';
$assert = \OnMyBehalf\Tests\assertions();
$assert(defined('WP_CLI') && WP_CLI && current_user_can('manage_options'), 'Run as the fixture administrator.');
$issuer = Server::issuer();
$assert(preg_match('~^http://127\.0\.0\.1:[1-9][0-9]+$~D', $issuer) === 1, 'Use an owned loopback listener.');
$password = getenv('ON_MY_BEHALF_FIXTURE_EDITOR_PASSWORD');
$assert(is_string($password) && $password !== '', 'Set the newly created fixture editor password privately.');
$editor = get_user_by('login', 'fixtureeditor');
$assert($editor instanceof WP_User && $editor->roles === ['editor'], 'Use only the disposable editor.');

// Keep the HTTP cookie jar in memory. Never follow redirects implicitly or print response data.
$cookies = [];
$request = static function (
    string $url,
    array|string|null $data = null,
    int $expected = 200,
) use (
    &$cookies,
    $issuer,
    $assert,
): array {
    $assert(str_starts_with($url, $issuer . '/'), 'All HTTP requests must stay on the owned loopback listener.');
    $args = ['method' => 'GET', 'cookies' => array_values($cookies), 'redirection' => 0, 'timeout' => 15];
    if ($data !== null) {
        $args['method'] = 'POST';
        $args['body'] = $data;
        if (is_string($data)) {
            $args['headers'] = ['Content-Type' => 'application/json'];
        }
    }
    $response = wp_remote_request($url, $args);
    $status = wp_remote_retrieve_response_code($response);
    $path = wp_parse_url($url, PHP_URL_PATH);
    $assert(
        $status === $expected,
        "Fixture enrollment returned an unexpected HTTP status on $path: " . ($status ?: 'no response'),
    );
    foreach (wp_remote_retrieve_cookies($response) as $cookie) {
        $cookies[$cookie->name] = $cookie;
    }
    return [
        wp_remote_retrieve_body($response),
        wp_remote_retrieve_header($response, 'location'),
        wp_remote_retrieve_header($response, 'referrer-policy'),
    ];
};

$callback = $issuer . '/fixture-client-callback'; // Capture, but do not follow the callback response.
$verifier = bin2hex(random_bytes(32));
$state = ' ' . bin2hex(random_bytes(24)) . '+ & ';
$resource = Server::resource();
[$body] = $request(Server::registrationUrl(), wp_json_encode([
    'client_name' => 'Disposable integration client',
    'redirect_uris' => [$callback],
    'token_endpoint_auth_method' => 'none',
    'grant_types' => ['authorization_code', 'refresh_token'],
], JSON_THROW_ON_ERROR), 201);
$client = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['client_id'] ?? null;
$assert(is_string($client) && $client !== '', 'Native dynamic registration returned a public client.');
$authorize = add_query_arg([
    'client_id' => $client,
    'redirect_uri' => $callback,
    'response_type' => 'code',
    'scope' => 'mcp',
    'resource' => $resource,
    'state' => rawurlencode($state),
    'code_challenge_method' => 'S256',
    'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
], Server::authorizationUrl());
[, $login] = $request($authorize, expected: 302);
$assert(str_starts_with($login, $issuer . '/wp-login.php?'), 'Anonymous enrollment goes to native WordPress login.');
$request($login);
[, $afterLogin] = $request($issuer . '/wp-login.php', [
    'log' => 'fixtureeditor',
    'pwd' => $password,
    'redirect_to' => $authorize,
    'testcookie' => '1',
], 302);
$assert($afterLogin === $authorize, 'Native login returns to the original authorization request.');
[, $screen] = $request($afterLogin, expected: 302);
$assert(str_contains($screen, 'view=consent'), 'Native authorization opens the consent screen.');
[$html, , $consentReferrerPolicy] = $request($screen);
$assert($consentReferrerPolicy === 'strict-origin', 'Consent referrers omit paths and queries, not the origin.');
$profile = admin_url('profile.php');
[, , $nativeReferrerPolicy] = $request($profile);
$access = add_query_arg(['page' => 'on-my-behalf-access', 'user_id' => (string) $editor->ID], $profile);
[, , $accessReferrerPolicy] = $request($access);
$assert(
    is_string($nativeReferrerPolicy) && $nativeReferrerPolicy !== ''
        && $accessReferrerPolicy === $nativeReferrerPolicy,
    'MCP Access leaves Core’s referrer policy intact for native account forms.',
);
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
$xpath = new DOMXPath($dom);
$form = $xpath->query('//form[.//button[@name="decision" and @value="approve"]]')->item(0);
$assert($form instanceof DOMElement, 'Native consent has an explicit approval form.');
$warningId = 'on-my-behalf-consent-access-warning';
$warning = $xpath->query(".//p[@id='$warningId' and not(ancestor::*[@hidden])]", $form)->item(0);
$assert(
    $warning instanceof DOMElement && str_contains($warning->textContent, 'change site settings')
        && $xpath->query(".//button[@value='approve' and @aria-describedby='$warningId']", $form)->length === 1,
    'The no-JavaScript approval form discloses potentially administrative access before approval.',
);
$input = [];
foreach ($xpath->query('.//input[@type="hidden"]', $form) as $field) {
    $input[$field->getAttribute('name')] = $field->getAttribute('value');
}
$choice = $xpath->query('.//input[@type="checkbox" and @value="' . PreviewLinks::ABILITY . '"]', $form)->item(0);
$assert(
    $choice instanceof DOMElement && !$choice->hasAttribute('checked'),
    'The preview ability must be explicitly selected in the native consent form.',
);
$assert($choice->getAttribute('name') === 'abilities[]', 'Use the rendered native selection field.');
$preset = $xpath->query('.//*[@data-on-my-behalf-preset and @hidden]', $form)->item(0);
$assert($preset instanceof DOMElement, 'Presets are hidden without JavaScript.');
$offered = [];
foreach ($xpath->query('.//input[@type="checkbox" and @name="abilities[]"]', $form) as $offeredChoice) {
    $offered[] = $offeredChoice->getAttribute('value');
    $assert(!$offeredChoice->hasAttribute('checked'), 'Consent offers ordinary unchecked ability choices.');
}

if (GetComponents::isAvailable()) {
    $picker = $xpath->query('.//select[@data-on-my-behalf-preset-select and not(@name)]', $preset)->item(0);
    $assert($picker instanceof DOMElement, 'Flynt consent offers a non-submitting preset picker.');
    $flynt = $xpath->query('./option[normalize-space(.)="Flynt editing"]', $picker)->item(0);
    $assert($flynt instanceof DOMElement, 'The preset picker offers Flynt editing.');
    $ids = explode(' ', $flynt->getAttribute('data-abilities'));
    $assert(
        in_array(PreviewLinks::ABILITY, $ids, true) && in_array('on-my-behalf/save-acf-fields', $ids, true)
            && !in_array('on-my-behalf/trash-post', $ids, true) && array_diff($ids, $offered) === [],
        'The Flynt preset suggests only offered choices, including preview and ACF saving but not Trash.',
    );
    $all = $xpath->query('./option[normalize-space(.)="YOLO"]', $picker)->item(0);
} else {
    $all = $xpath->query('.//button[@type="button" and not(@name)]', $preset)->item(0);
    $assert(
        $all instanceof DOMElement && trim($all->textContent) === 'YOLO',
        'Without Flynt, YOLO is the one non-submitting shortcut.',
    );
}
$assert($all instanceof DOMElement, 'The select-all shortcut is available when the catalog is not empty.');
$allIds = explode(' ', $all->getAttribute('data-abilities'));
sort($allIds, SORT_STRING);
sort($offered, SORT_STRING);
$assert($allIds === $offered, 'YOLO contains exactly the same ability IDs as the consent checklist.');
$input['abilities'] = [PreviewLinks::ABILITY];
$input['approval_name'] = 'Édition Ångström';
$input['decision'] = 'approve';
[, $return] = $request($form->getAttribute('action'), $input, 302);
$assert(str_starts_with($return, $callback . '?'), 'Consent returns only to the client’s registered callback.');
parse_str(wp_parse_url($return, PHP_URL_QUERY) ?? '', $returned);
$assert(
    ($returned['state'] ?? null) === $state && isset($returned['code']),
    'The callback preserves exact OAuth state, including surrounding whitespace and URL delimiters.',
);
// OAuth token exchanges are not a browser-cookie request.
$cookies = [];
[$body] = $request(Server::tokenUrl(), [
    'grant_type' => 'authorization_code',
    'code' => $returned['code'],
    'client_id' => $client,
    'redirect_uri' => $callback,
    'code_verifier' => $verifier,
    'resource' => $resource,
]);
$exchange = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
$firstToken = $exchange['access_token'] ?? null;
$refresh = $exchange['refresh_token'] ?? null;
$assert(
    is_string($firstToken) && $firstToken !== '' && is_string($refresh) && $refresh !== '',
    'The real token endpoint issued access and refresh tokens.',
);
[$body] = $request(Server::tokenUrl(), [
    'grant_type' => 'refresh_token',
    'refresh_token' => $refresh,
    'client_id' => $client,
    'resource' => $resource,
]);
$renewal = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
$token = $renewal['access_token'] ?? null;
$rotated = $renewal['refresh_token'] ?? null;
$assert(
    is_string($token) && $token !== '' && $token !== $firstToken
        && is_string($rotated) && $rotated !== '' && $rotated !== $refresh,
    'The real token endpoint rotated the refresh token and issued new access for the same approval.',
);

$store = new Store();
try {
    $grants = [];
    foreach ($store->retainedRows() as $row) {
        if ($row['kind'] !== 'grant') {
            continue;
        }
        $record = json_decode($row['data'], true, 16, JSON_THROW_ON_ERROR);
        if ($record['client_id'] === $client && $record['user_id'] === $editor->ID && !$record['revoked']) {
            $grants[] = $record;
        }
    }
    $assert(
        count($grants) === 1 && $grants[0]['abilities'] === [PreviewLinks::ABILITY]
            && $grants[0]['label'] === $input['approval_name'],
        'One exact approval is saved and its non-ASCII label round-trips.',
    );
} finally {
    $store->close();
}
// Private handoff to the runner; never print to the CI log or persist an artifact.
WP_CLI::line(wp_json_encode([
    'token' => $token,
    'grant' => $grants[0]['id'],
    'editor' => $editor->ID,
    'admin' => get_current_user_id(),
], JSON_THROW_ON_ERROR));
