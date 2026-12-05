<?php

/** Connection setup failures versus invalid consent; no live WordPress or database. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\Admin\Consent;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;

function is_user_logged_in(): bool
{
    return get_current_user_id() > 0;
}
function wp_get_session_token(): string
{
    return $GLOBALS['session_token'];
}
function auth_redirect(): never
{
    throw new AdminRedirect('native-login');
}

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$failure = static function (callable $call, int $status) use ($assert): string {
    try {
        $call();
    } catch (AdminFailure $error) {
        $assert(
            $error->status === $status,
            'Unexpected native response: ' . $error->status . ' ' . $error->getMessage(),
        );
        return $error->getMessage();
    }
    throw new RuntimeException('Expected a bounded error instead of authorizing.');
};
$authorize = [new Consent(), 'authorize'];
$_SERVER['HTTP_HOST'] = 'site.test';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
$GLOBALS['session_token'] = 'fixture-native-session';
$tx = str_repeat('a', 64);
$params = [
    'action' => 'on_my_behalf_oauth_authorize',
    'client_id' => 'client-a',
    'redirect_uri' => 'https://app.test/callback',
    'resource' => Server::resource(),
    'state' => 'private-oauth-state',
    'scope' => 'mcp',
    'response_type' => 'code',
    'code_challenge' => str_repeat('b', 43),
    'code_challenge_method' => 'S256',
];
$pending = [
    'id' => $tx,
    'params' => $params,
    'identity' => Runtime::identity(),
    'user_id' => 7,
    'session' => hash('sha256', wp_get_session_token()),
    'used' => false,
    'expires' => time() + 600,
];
adminSeed('consent', $pending);
$records = SelfServiceAdminDB::$rows;
$post = [
    'transaction' => $tx,
    '_wpnonce' => wp_create_nonce('on_my_behalf_consent_' . $tx),
    'decision' => 'approve',
];
$view = static fn(): array => Consent::loadScreen($tx);
$_GET = $params;
[$viewTx, $name, , $offered] = $view();
$assert(
    $viewTx === $tx && $name === 'Editorial <Studio>',
    'Healthy native consent can still display the bound registered application.',
);
$assert(
    array_keys($offered) === [
        'on-my-behalf/get-posts', 'on-my-behalf/update-post', 'on-my-behalf/flynt-content-guide',
        'wp/get-site-info', 'vendor/legacy-tool',
    ],
    'Healthy native consent offers native eligible Core and third-party entries.',
);

$restart = static function (string $message) use ($assert): void {
    $assert(
        str_contains($message, 'Restart the connection from your application.')
            && !str_contains($message, 'Check setup'),
        'Invalid or expired consent does not advertise an outage on a healthy website.',
    );
};
$beforeConnections = SelfServiceAdminDB::$constructions;
$_GET = array_diff_key($params, ['state' => true]);
$restart($failure($authorize, 400));
$assert(
    SelfServiceAdminDB::$constructions === $beforeConnections,
    'A malformed authorization query fails before any OAuth readiness work.',
);
$_GET = array_replace($params, ['client_id' => 'unknown-client']);
$restart($failure($authorize, 400));
$_GET = array_replace($params, ['redirect_uri' => 'https://different.test/callback']);
$restart($failure($authorize, 400));
$restart($failure(static fn() => Consent::loadScreen(str_repeat('b', 64)), 400));
adminSeed('consent', array_replace($pending, ['expires' => time() - 1]));
$restart($failure($view, 400));
adminSeed('consent', array_replace($pending, ['used' => true]));
$restart($failure($view, 400));
adminSeed('consent', $pending);
$GLOBALS['session_token'] = 'different-native-session';
$restart($failure($view, 400));
$GLOBALS['session_token'] = 'fixture-native-session';

$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (['on-my-behalf/get-post-lock', 'vendor/missing-tool', 'on-my-behalf/get-flynt-components'] as $unsupported) {
    $_POST = $post + ['selected_abilities' => wp_json_encode(['on-my-behalf/get-posts', $unsupported])];
    $restart($failure($authorize, 400));
    $assert(
        SelfServiceAdminDB::$writes === 0 && SelfServiceAdminDB::$rows === $records,
        'An unsupported ID rejects a packed approval without consuming consent or saving the valid choice.',
    );
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$state['option_overrides'][Runtime::KEY_OPTION] = adminBundleFromOtherSalt();
$_GET = $params;
$beforeConnections = SelfServiceAdminDB::$constructions;
$GLOBALS['session_token'] = '';
try {
    $authorize();
    throw new RuntimeException('Expected native login.');
} catch (AdminRedirect $redirect) {
    $assert(
        $redirect->url === 'native-login' && SelfServiceAdminDB::$constructions === $beforeConnections,
        'No setup verification or disclosure before the native session is established.',
    );
}
$GLOBALS['session_token'] = 'fixture-native-session';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array_replace($post, ['_wpnonce' => 'bad-nonce']);
$assert(
    $failure($authorize, 403) === 'Invalid nonce.'
        && SelfServiceAdminDB::$constructions === $beforeConnections,
    'POST still requires native nonce validation before readiness can be reported.',
);

foreach ([false, true] as $administrator) {
    $state['manage_options'] = $administrator;
    $state['view_site_health_checks'] = $administrator;
    $state['edit_users'] = $administrator;
    $guidance = $administrator ? 'Tools → Site Health' : 'Ask a website administrator to check application connections';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    foreach ([$failure($authorize, 503), $failure($view, 503)] as $message) {
        $assert(
            str_contains($message, $guidance),
            'Both native GET routes give actionable setup guidance when credentials cannot be verified.',
        );
        $assert(
            !str_contains($message, $params['state'])
                && !str_contains($message, $params['redirect_uri'])
                && !str_contains($message, $tx)
                && !str_contains($message, 'decrypted')
                && !str_contains($message, 'Restart the connection'),
            'No raw evidence, OAuth parameters, external link or pointless retry on the blocked page.',
        );
        if ($administrator) {
            $assert(
                str_contains($message, '<a href="' . esc_url(admin_url('site-health.php')) . '">'),
                'An administrator gets the canonical local Site Health link.',
            );
        } else {
            $assert(
                str_contains($message, 'Ask a website administrator') && !str_contains($message, 'href='),
                'A regular account gets the exact instruction to pass on, not a maintenance control.',
            );
        }
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $post;
    $assert(
        str_contains($failure($authorize, 503), $guidance),
        'A blocked site cannot authorize even after valid session and nonce checks.',
    );
}
$assert(
    SelfServiceAdminDB::$writes === 0
        && SelfServiceAdminDB::$rows === $records
        && SelfServiceAdminDB::$unexpectedWrites === [],
    'Reported failures do not consume pending consent or write authority records.',
);

unset($state['option_overrides']);
$_SERVER['REQUEST_METHOD'] = 'GET';
$assert(
    $view()[0] === $tx,
    'Restoring the original bundle restores consent without a persistent diagnostic flag.',
);
\OnMyBehalf\Tests\report("Consent readiness checks passed ($count assertions).\n");
