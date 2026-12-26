<?php

/** Setup guidance, protected maintenance and native navigation; no live WordPress. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';

require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\Admin\Settings;
use OnMyBehalf\Admin\SiteHealth;
use OnMyBehalf\Features\AgentInstructions;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$render = static function (array $query = [], ?array $post = null): array {
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $getArgs = array_replace(
        ['page' => 'on-my-behalf-access', 'user_id' => (string) get_current_user_id(), 'view' => 'setup'],
        $query,
    );
    $formFields = $post ?? [];
    $_GET = $getArgs;
    $_POST = $formFields;
    $_REQUEST = array_merge($getArgs, $formFields);
    get_current_screen()->remove_options();
    get_current_screen()->remove_help_tabs();
    $page = new McpAccess();
    $page->menu();
    $page->load();
    ob_start();
    $page->page();
    $html = ob_get_clean();
    $doc = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($old);
    return [$page, $html, new DOMXPath($doc)];
};
$baseline = $state;
$records = SelfServiceAdminDB::$rows;
$state['adapter_available'] = false;
$state['manage_options'] = true;
$state['view_site_health_checks'] = true;
$missing = (new SiteHealth())->checkConnections();
[, , $unavailable] = $render();
$assert(
    Runtime::isReady()
        && $missing['status'] === 'recommended'
        && str_contains($missing['description'], 'Install and activate the official WordPress MCP Adapter.')
        && $missing['actions'] === ''
        && $unavailable->query('//*[@id="on-my-behalf-server-address" or @id="on-my-behalf-agent-instructions"]')
            ->length === 0,
    'Working OAuth cannot make Setup or Site Health ready without MCP Adapter.',
);
$state = $baseline;
[, , $populated] = $render();
$assert(
    $populated->query('//a[contains(@href,"ai-mcp-access")]')->length === 0
        && $populated->query('//section[@class="card on-my-behalf-connection-card"]/h2[.="Connect an application"]')
        ->length === 1 && ($state['catalog_reads'] ?? 0) === 1,
    'Setup initializes the managed server before showing the connection card, even with saved approvals.',
);
SelfServiceAdminDB::$rows = [
    'client:broken' => [
        'kind' => 'client',
        'id' => 'broken',
        'data' => '<script>private corrupt record</script>',
        'expires' => 0,
    ],
];
$corrupt = SelfServiceAdminDB::$rows;
$writes = SelfServiceAdminDB::$writes;
$unreadableBundle = adminBundleFromOtherSalt();

// A working setup still provides all selectable connection instructions.
$catalogReads = $state['catalog_reads'];
[, $html, $x] = $render([
    's' => 'discard-search',
    'on_my_behalf_connection' => 'discard-target',
    'redirect_to' => 'https://evil.test',
    'on_my_behalf_access_saved' => '1',
]);
$assert(
    $x->query('//form | //table | //input[@type="checkbox"] | //*[@name="on_my_behalf_access_nonce"]')
        ->length === 0 && get_current_screen()->get_options() === [],
    'Setup is neither a mutation form nor a list-table screen.',
);
$card = $x
    ->query(
        '//section[@class="card on-my-behalf-connection-card" and @aria-labelledby="' .
            Settings::CONNECTION_GUIDE_ID .
            '"][h2[@id="' .
            Settings::CONNECTION_GUIDE_ID .
            '" and .="Connect an application"]]',
    )
    ->item(0);
$assert($card !== null, 'Setup renders the native-sized connection card with its repeatable task heading.');
$address = $x->query(
    './/input[@id="on-my-behalf-server-address" and @type="url" and @readonly and not(@name)]',
    $card,
);
$assert(
    $address->length === 1
        && $x->query('//label[@for="on-my-behalf-server-address"]')->length === 1
        && $address->item(0)->getAttribute('aria-describedby') === 'on-my-behalf-server-address-description'
        && $x->query('//*[@id="on-my-behalf-server-address-description"]')->length === 1,
    'The selectable server address is labeled, described, read-only and unnamed.',
);
$instructions = $x->query(
    './details[not(@open) and summary[.="View setup ' .
    'instructions"]]/textarea[@id="on-my-behalf-agent-instructions" and @readonly and not(@name)]',
    $card,
);
$assert(
    $instructions->length === 1
        && $instructions->item(0)->getAttribute('aria-describedby') ===
            'on-my-behalf-agent-instructions-description'
        && $x->query('//label[@for="on-my-behalf-agent-instructions"]')->length === 1
        && $x->query('//*[@id="on-my-behalf-agent-instructions-description"]')->length === 1,
    'The native disclosure holds a labeled, selectable prompt without JavaScript; it is not a saved setting.',
);
$text = $instructions->item(0)->textContent;
$assert(
    str_contains($text, 'using OAuth')
        && str_contains($text, 'Let me complete WordPress sign-in and approval')
        && str_contains(
            $text,
            'If you cannot read the URL or configure MCP connections, explain what I need to do.',
        ),
    'Connection guidance leaves sign-in/approval to the user and retains the manual-configuration fallback.',
);
$assert(
    $x->query(
        './button[@class="button button-primary" and @data-on-my-behalf-copy="on-my-behalf-agent-instructions" ' .
        'and @hidden and .="Copy setup ' .
        'instructions"]/following-sibling::details/following-sibling::div[h3[.="Set up ' .
        'manually"]]/p[input[@id="on-my-behalf-server-address"]]/following-sibling::button'
        . '[@data-on-my-behalf-copy="on-my-behalf-server-address" ' .
        'and @hidden and .="Copy address"]',
        $card,
    )->length === 1,
    'Setup instructions lead; the address has its own copy control beneath the field. Copy buttons target their ' .
    'fields and are hidden without JavaScript.',
);
$assert(
    !str_contains($html, 'discard-search')
        && !str_contains($html, 'discard-target')
        && !str_contains($html, 'evil.test')
        && !str_contains($html, 'Application access updated.')
        && !str_contains($html, 'private corrupt record')
        && $state['catalog_reads'] === $catalogReads,
    'Setup ignores carried intent, does not re-register the server, and never leaks saved storage.',
);

foreach ([false, true] as $administrator) {
    foreach (
        [
            'ready',
            'unreadable-bundle',
            'missing-storage',
            'setup-missing',
            'ineligible',
            'https-missing',
            'multisite',
            'local-http',
            'remote-http',
            'invalid-origin',
        ] as $case
    ) {
        $state = array_replace($baseline, [
            'edit_users' => $administrator,
            'manage_options' => $administrator,
            'view_site_health_checks' => $administrator,
            'ready' => $case !== 'setup-missing',
            'ssl' => $case !== 'https-missing',
            'multisite' => $case === 'multisite',
            'catalog_failure' => true,
        ]);
        SelfServiceAdminDB::$table = $case !== 'missing-storage';
        if ($case === 'unreadable-bundle') {
            $state['option_overrides'][Runtime::KEY_OPTION] = $unreadableBundle;
        } elseif ($case === 'ineligible') {
            add_filter('OnMyBehalf/isMcpAccessAvailableForUser', static fn(): bool => false);
        }
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_HOST'], $_SERVER['HTTP_ORIGIN']);
        if (in_array($case, ['local-http', 'remote-http', 'invalid-origin'], true)) {
            $state['base_url'] = 'http://site.localhost:8084';
            $state['ssl'] = false;
            $_SERVER['REMOTE_ADDR'] = $case === 'remote-http' ? '192.0.2.1' : '127.0.0.1';
            $_SERVER['HTTP_HOST'] = 'site.localhost:8084';
            if ($case === 'invalid-origin') {
                $_SERVER['HTTP_ORIGIN'] = 'https://foreign.example';
            }
        }
        $canConnect = in_array($case, ['ready', 'local-http'], true);
        $check = $canConnect || in_array($case, ['unreadable-bundle', 'missing-storage'], true);
        $inspect = $administrator && $case === 'setup-missing';
        $beforeConnections = SelfServiceAdminDB::$constructions;
        $beforeOptionReads = count(SelfServiceAdminDB::$optionReads);
        $beforeRowReads = SelfServiceAdminDB::$rowReads;
        [, $html, $x] = $render([
            's' => 'discard-search',
            'on_my_behalf_connection' => 'discard-target',
            'redirect_to' => 'https://evil.test',
            'on_my_behalf_access_saved' => '1',
        ]);
        $text = $x->query('//textarea[@id="on-my-behalf-agent-instructions"]')->item(0)?->textContent;
        if ($canConnect) {
            $assert(
                $x->query('//input[@id="on-my-behalf-server-address"]')->item(0)?->getAttribute('value') ===
                    Server::resource()
                    && is_string($text)
                    && substr_count($text, AgentInstructions::url()) === 1
                    && !str_contains($text, Server::resource()),
                'Healthy setup exposes its exact native endpoint and public-guidance URL: ' . $case,
            );
        } else {
            $assert(
                $text === null
                    && $x->query(
                        '//*[@id="on-my-behalf-server-address"] | //button[@data-on-my-behalf-copy]',
                    )->length === 0
                    && $x->query('//section[@class="card on-my-behalf-connection-card"]' .
                        '/h2[.="Application connections unavailable"]')->length === 1,
                'Blocked users see an explanation in the connection card, never copy controls: ' .
                    $case,
            );
        }
        $assert(
            $x->query('//section[@class="card on-my-behalf-connection-card"]')->length === 1
                && $x->query('//section')->length === 1
                && $x->query('//button[.="Check setup"]')->length === 0
                && ($administrator || $x->query('//form | //summary[.="Reset all app connections"]')->length === 0),
            'Only the connection card is shown; regular users never see maintenance controls: ' . $case,
        );
        $assert(
            SelfServiceAdminDB::$constructions === $beforeConnections + (int) $check + (int) $inspect
                && count(SelfServiceAdminDB::$optionReads) ===
                    $beforeOptionReads + ($canConnect ? 6 : ($check || $inspect ? 3 : 0)),
            'Setup verifies readiness only where useful and inspects unpublished state only for an admin: ' . $case,
        );
        $assert(
            ($state['catalog_reads'] ?? 0) === 0
                && SelfServiceAdminDB::$rowReads === $beforeRowReads + (int) $inspect
                && SelfServiceAdminDB::$writes === $writes
                && SelfServiceAdminDB::$rows === $corrupt,
            'Browsing never writes and only unpublished recovery discovery needs a record scan: ' . $case,
        );
        $assert(
            isset(get_current_screen()->get_help_tabs()['on-my-behalf-connect'])
                && isset(get_current_screen()->get_help_tabs()['on-my-behalf-oauth-setup']) === $administrator,
            'Everyone gets connection Help; only website managers get maintenance steps.',
        );
        $assert(
            $x->query('//*[@id="on-my-behalf-oauth-setup"]')->length ===
                (int) (!$canConnect && $case !== 'ineligible') && !str_contains($html, 'marked ready'),
            'Only the actual blocker appears, once, with no invented ready status.',
        );
        if (in_array($case, ['unreadable-bundle', 'missing-storage'], true)) {
            $assert(
                str_contains(
                    $html,
                    $administrator
                        ? 'Check application connections in Tools → Site Health.'
                        : 'Ask a website administrator to check application connections.',
                ) && !str_contains($html, 'could not be verified with the current server configuration'),
                'Blocked setup offers a role-appropriate next step and leaves diagnosis to Site Health.',
            );
        }
        if ($case === 'local-http') {
            $assert(
                str_contains($html, 'id="on-my-behalf-local-http"')
                    && str_contains(
                        $text,
                        'http://site.localhost:8084/wp-json/on-my-behalf/v1/agent-instructions',
                    )
                    && str_contains($html, 'public URL or tunnel'),
                'Setup retains the local-only warning and the prompt uses the real HTTP guidance URL, not ' .
                'invented HTTPS.',
            );
        }
    }
}

$state = array_replace($baseline, ['catalog_failure' => true]);
unset($_SERVER['HTTP_ORIGIN']);
$unsafeQuery = '?x=</textarea><script id="injected">bad</script>';
$state['url_overrides']['on-my-behalf/v1/mcp'] = 'https://site.test/mcp' . $unsafeQuery;
[, , $x] = $render();
$assert(
    $x->query('//*[@id="on-my-behalf-oauth-setup"]')->length === 1
        && $x->query('//*[@id="on-my-behalf-server-address"] | //script')->length === 0,
    'An invalid configured endpoint is not presented as a connection address.',
);
unset($state['url_overrides']);
$url = $state['url_overrides']['on-my-behalf/v1/agent-instructions'] =
    'https://site.test/instructions' . $unsafeQuery;
[, , $x] = $render();
$prompt = $x->query('//textarea')->item(0)->textContent;
$assert(
    $x->query('//script | //*[@id="injected"]')->length === 0 && str_contains($prompt, $url),
    'Escaping preserves the instructions URL in the selectable field used for copying, without emitting markup.',
);

$state = $baseline;
foreach ([false, true] as $administrator) {
    $state['edit_users'] = $administrator;
    $state['manage_options'] = $administrator;
    $url = McpAccess::url(7, 'setup');
    parse_str(wp_parse_url($url, PHP_URL_QUERY), $args);
    $assert(
        $args === ['page' => 'on-my-behalf-access', 'user_id' => '7', 'view' => 'setup']
            && str_contains($url, $administrator ? '/users.php?' : '/profile.php?'),
        'Setup is a canonical own-account view under the native parent.',
    );
    $assert(
        Settings::url() === $url && McpAccess::url(8, 'setup') === '',
        'The Plugins destination is Setup, never a foreign-account editor.',
    );
}
foreach ([['read' => false], ['network' => true], ['foreign' => true]] as $denial) {
    $state = array_replace($baseline, $denial);
    try {
        $render(['user_id' => isset($denial['foreign']) ? '8' : '7']);
        throw new RuntimeException('Expected Setup ownership/read denial.');
    } catch (AdminFailure $error) {
        $assert(
            $error->status === 403,
            'Setup retains native read, own-account and network-admin boundaries.',
        );
    }
}
$reads = SelfServiceAdminDB::$reads;
$constructions = SelfServiceAdminDB::$constructions;
$state = $baseline;
foreach (['POST', 'PUT'] as $method) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $getArgs = ['page' => 'on-my-behalf-access', 'user_id' => '7', 'view' => 'setup'];
    $formFields = [
        'user_id' => '7',
        'on_my_behalf_connection' => GRANT_A,
        'on_my_behalf_access_form' => 'actions',
        'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . GRANT_A),
        'on_my_behalf_apply' => '1',
        'action' => 'allow',
        'on_my_behalf_selected_actions' => ['on-my-behalf/update-post'],
    ];
    $_GET = $getArgs;
    $_POST = $formFields;
    $_REQUEST = array_merge($getArgs, $formFields);
    try {
        (new McpAccess())->load();
        throw new RuntimeException('Expected denial of unrelated or non-POST Setup request.');
    } catch (AdminFailure $error) {
        $assert(
            $error->status === 400 && str_contains($error->getMessage(), 'Invalid setup action'),
            'Even otherwise valid application intent cannot turn Setup into an application write destination.',
        );
    }
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['wp_screen_options'] = ['option' => 'on_my_behalf_actions_per_page', 'value' => '35'];
(new McpAccess())->load();
$assert(
    SelfServiceAdminDB::$reads === $reads
        && SelfServiceAdminDB::$writes === $writes
        && SelfServiceAdminDB::$constructions === $constructions
        && SelfServiceAdminDB::$rows === $corrupt,
    'Native preference dispatch never becomes an application mutation or credential read.',
);
SelfServiceAdminDB::$rows = $records;
SelfServiceAdminDB::$table = true;
$state = $baseline;
$denied = static function (callable $handler, int $expected): string {
    try {
        $handler();
    } catch (AdminFailure $error) {
        if ($error->status === $expected) {
            return $error->getMessage();
        }
        throw $error;
    }
    throw new RuntimeException('Expected a bounded admin response.');
};
$action = Settings::MAINTENANCE;
$form = static function (string $operation, string $binding = '') use ($action): array {
    return [
        'action' => $action,
        'operation' => $operation,
        'binding' => $binding,
        'confirm' => '1',
        '_wpnonce' => wp_create_nonce($action . "_{$operation}_{$binding}"),
    ];
};
$state['activate_plugins'] = true;
$state['view_site_health_checks'] = true;
$denied(fn() => $render([], $form('review_reset')), 403);
$siteHealth = new SiteHealth();
$tests = ['direct' => ['native' => ['test' => 'wordpress']]];
$reads = SelfServiceAdminDB::$reads;
$assert(
    apply_filters('site_status_tests', $tests) === $tests
        && $siteHealth->checkConnections()['description'] === ''
        && SelfServiceAdminDB::$reads === $reads,
    'Site Health permission alone cannot register the test or read application setup.',
);
$state['activate_plugins'] = false;
$state['manage_options'] = true;
$state['edit_users'] = true;
$state['view_site_health_checks'] = false;
$assert(
    apply_filters('site_status_tests', $tests) === $tests,
    'Manage options alone does not grant access to WordPress Site Health.',
);
$state['view_site_health_checks'] = true;
foreach (['multisite', 'network'] as $unsupported) {
    $state[$unsupported] = true;
    $assert(apply_filters('site_status_tests', $tests) === $tests, 'No Site Health test on ' . $unsupported . '.');
    $state[$unsupported] = false;
}
$registered = apply_filters('site_status_tests', $tests);
$healthCheck = $registered['direct']['on_my_behalf_connections']['test'];
$assert(
    count($registered['direct']) === 2
        && $registered['direct']['native'] === $tests['direct']['native']
        && is_callable($healthCheck),
    'The plugin appends one direct test without replacing native tests.',
);
$url = Settings::url();
$beforeOptionReads = count(SelfServiceAdminDB::$optionReads);
[, $ordinary, $x] = $render($form('review_reset'));
$assert(
    !str_contains($ordinary, 'ai-mcp-access') && str_contains($ordinary, 'optional MCP Access experiment')
        && str_contains($ordinary, 'Copy setup instructions'),
    'Setup offers a connection without linking to a missing WordPress AI screen.',
);
$reviewForm = $x->query('//section[@class="card on-my-behalf-connection-card"]/following-sibling::details' .
    '[summary[.="Reset all app connections"] and not(@open)]' .
    '/form[@method="post"][input[@name="operation" and @value="review_reset"]]')->item(0);
$assert(
    $reviewForm?->getAttribute('action') === $url
        && $x->query('input[@name="binding"]', $reviewForm)->item(0)?->getAttribute('value') === ''
        && $x->query(
            './/button[@class="button-link" and .="Review reset"]',
            $reviewForm,
        )->length === 1
        && count(SelfServiceAdminDB::$optionReads) === $beforeOptionReads + 6
        && !str_contains($ordinary, 'Ready for connections.')
        && str_contains($ordinary, 'suspect unauthorized app access')
        && str_contains($ordinary, 'To withdraw specific approvals, use Revoke on the Applications tab.')
        && $x->query('//form/input[@name="operation" and @value="reset"]')->length === 0,
    'A healthy Setup offers only the connection card and a collapsed reset review; GET never opens the review.',
);
[, $review, $x] = $render([], $form('review_reset'));
$assert(
    $x->query('//nav/a[@aria-current="page" and .="Setup"]')->length === 1
        && $x->query('//section/h2[.="Reset all app connections?"]')->length === 1
        && $x->query('//section[@class="card on-my-behalf-connection-card"]')->length === 0,
    'The reset review opens directly and stays under the Setup tab.',
);
$confirm = $x->query('//form[.//button[@class="button button-primary" and .="Reset all app connections"]]')->item(0);
$binding = $x->query('input[@name="binding"]', $confirm)->item(0)?->getAttribute('value');
$assert(
    $confirm?->getAttribute('action') === $url
        && $x->query('.//a[.="Cancel"]', $confirm)->item(0)?->getAttribute('href') === $url
        && is_string($binding) && preg_match('/^[a-f0-9]{64}$/D', $binding) === 1
        && str_contains($review, 'disconnects every approved app for everyone on this site')
        && str_contains($review, 'It doesn’t undo changes apps made.')
        && str_contains($review, 'App connections stay off after the reset.')
        && str_contains($review, 'click Set up application connections in Setup')
        && str_contains($review, 'Users can then reconnect and approve their apps again.')
        && SelfServiceAdminDB::$writes === $writes,
    'Review reads current state and offers a bound confirmation and nonmutating Cancel.',
);
$denied(fn() => $render([], array_replace($form('review_reset'), ['operation' => 'reset'])), 400);
$denied(
    fn() => $render([], array_replace($form('review_reset'), ['operation' => 'reset', 'binding' => $binding])),
    403,
);
foreach (['initialize', 'reset'] as $operation) {
    foreach ([str_repeat('a', 63), str_repeat('0', 65), str_repeat('A', 64), $binding . "\n"] as $invalid) {
        $denied(fn() => $render([], $form($operation, $invalid)), 400);
    }
}
$denied(fn() => $render([], $form('review_reset', $binding)), 400);
$denied(fn() => $render([], $form('reset', str_repeat('0', 64))), 409);
$reviewPost = $form('review_reset');
foreach ([[$reviewPost['_wpnonce']], ' ' . $reviewPost['_wpnonce']] as $invalid) {
    $denied(fn() => $render([], array_replace($reviewPost, ['_wpnonce' => $invalid])), 403);
}
$denied(fn() => $render(['noheader' => '1'], $form('review_reset')), 400);
$denied(fn() => $render([], array_replace($form('review_reset'), ['_wpnonce' => 'invalid'])), 403);
$denied(fn() => $render([], $form('check')), 400);
$health = $healthCheck();
$assert(
    $health['status'] === 'good' && str_contains($health['label'], 'are ready') && $health['actions'] === '',
    'Healthy Site Health reports readiness and does not suggest a reset or another check.',
);
$state['managed_server_available'] = false;
$health = $healthCheck();
[, , $unavailable] = $render();
ob_start();
Settings::connectionGuide(true);
$emptyApplications = ob_get_clean();
$assert(
    $health['status'] === 'recommended'
        && str_contains($health['description'], 'MCP Adapter did not register the On My Behalf MCP server.')
        && $health['actions'] === ''
        && $unavailable->query('//*[@id="on-my-behalf-server-address"]')->length === 0
        && !str_contains($emptyApplications, 'Copy setup instructions')
        && str_contains($emptyApplications, 'See setup help')
        && SelfServiceAdminDB::$writes === $writes,
    'An absent managed server with a supported Adapter hides both connection cards without changing approvals.',
);
unset($state['managed_server_available']);
$state['option_overrides'][Runtime::KEY_OPTION] = $unreadableBundle;
$beforeRowReads = SelfServiceAdminDB::$rowReads;
$beforeConnections = SelfServiceAdminDB::$constructions;
$health = $healthCheck();
$assert(
    $health['status'] === 'recommended'
        && str_contains($health['description'], 'The stored credentials could not be verified')
        && str_contains($health['actions'], 'Open Setup to review a site-wide reset')
        && !str_contains($health['actions'], '<form')
        && !isset($health['binding'])
        && !str_contains($health['description'], $unreadableBundle)
        && SelfServiceAdminDB::$constructions === $beforeConnections + 1
        && SelfServiceAdminDB::$rowReads === $beforeRowReads + 1
        && SelfServiceAdminDB::$writes === $writes,
    'Site Health reports unreadable credentials from one read-only inspection, without exposing evidence or intent.',
);
unset($state['option_overrides']);
SelfServiceAdminDB::$failLock = true;
$health = $healthCheck();
[, , $x] = $render([], $form('review_reset'));
$assert(
    $health['status'] === 'recommended'
        && str_contains($health['description'], 'WordPress couldn’t read the app connection data.')
        && $health['actions'] === ''
        && $x->query('//*[@id="on-my-behalf-server-address"] | //form')->length === 0,
    'An unavailable inspection never advertises a connection or a reset confirmation.',
);
SelfServiceAdminDB::$failLock = false;
$state['ssl'] = false;
$health = $healthCheck();
$assert(
    $health['status'] === 'recommended' && str_contains($health['description'], 'address is unavailable'),
    'Valid credentials never imply readiness when the connection address is unusable.',
);
$state['ssl'] = true;
$state['ready'] = false;
SelfServiceAdminDB::$rows = [];
SelfServiceAdminDB::$table = false;
$health = $healthCheck();
$assert(
    $health['status'] === 'recommended'
        && str_contains($health['actions'], 'Open Setup to turn on app connections'),
    'Fresh Site Health points to Setup for the next action, not to reset.',
);
$state['managed_server_available'] = false;
[, , $x] = $render();
$assert(
    $healthCheck()['actions'] === '' && $x->query('//input[@name="operation"]')->length === 0,
    'Fresh Setup does not offer connection initialization while the managed server is unavailable.',
);
unset($state['managed_server_available']);
foreach ([null, $form('review_reset')] as $post) {
    [, , $x] = $render([], $post);
    $initialize = $x->query('//section/form[input[@name="operation" and @value="initialize"]]')->item(0);
    $assert(
        $initialize !== null
            && $x->query('.//button[.="Set up application connections"]', $initialize)->length === 1
            && preg_match('/^[a-f0-9]{64}$/D', $x->query('input[@name="binding"]', $initialize)
                ->item(0)?->getAttribute('value') ?? '') === 1
            && $x->query('//input[@name="operation" and @value!="initialize"]')->length === 0,
        'Fresh Setup, including when a reset review goes stale, offers only bound initialization.',
    );
}
// Completed reset receipt for the empty fixture above, with the old keys already gone.
$state['option_overrides'][Runtime::SETUP_OPTION] =
    'reset:1:' . str_repeat('a', 64) . ':' . hash('sha256', serialize([false, []]));
[, , $x] = $render(['mcp_setup_result' => 'reset']);
$health = $healthCheck();
$assert(
    $x->query('//div[contains(@class, "notice-success")]/p[.="All app connections were reset."]')->length === 1
        && $x->query('//form[input[@name="operation" and @value="initialize"]]' .
            '//button[.="Set up application connections"]')->length === 1
        && $x->query('//*[@id="on-my-behalf-server-address"]')->length === 0
        && $health['status'] === 'recommended'
        && str_contains($health['description'], 'App connections are off after a site-wide reset.')
        && str_contains($health['actions'], 'Open Setup to turn on app connections'),
    'After a reset, Setup and Site Health agree that connections are off and show the next administrator action.',
);
unset($state['option_overrides'][Runtime::SETUP_OPTION]);
SelfServiceAdminDB::$rows = $records;
SelfServiceAdminDB::$table = true;
$assert(
    SelfServiceAdminDB::$writes === $writes && SelfServiceAdminDB::$unexpectedWrites === [],
    'Stale or swapped maintenance forms do not write.',
);
\OnMyBehalf\Tests\report("Setup / agent instruction checks passed ($count assertions).\n");
