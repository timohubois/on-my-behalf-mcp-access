<?php

/** Native multi-provider catalog, unavailable storage and catalog navigation. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\OAuth\Store;

use function OnMyBehalf\Tests\standaloneAbility;

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$query = static function (string $url): array {
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $args);
    return $args;
};
$render = static function (mixed $view = 'abilities', array $query = []): array {
    $getArgs = array_replace(['page' => 'on-my-behalf-access', 'user_id' => '7'], $query);
    if ($view !== null) {
        $getArgs['view'] = $view;
    }
    $_GET = $getArgs;
    $_REQUEST = $getArgs;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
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

// Types are native metadata for this mixed-provider fixture.
$types = [
    'tool' => [
        'get-posts', 'create-post', 'update-post', 'trash-post', 'untrash-post', 'get-post-lock', 'set-post-lock',
        'get-post-revisions', 'restore-post-revision', 'create-preview-link', 'search-media', 'get-media',
        'upload-media', 'update-media', 'get-field-definition', 'get-layout', 'get-field', 'save-acf-fields',
    ],
    'resource' => ['flynt-content-guide', 'get-fields'],
    'prompt' => ['compose-flynt-content', 'edit-flynt-content'],
];
$native = [];
foreach ($types as $type => $slugs) {
    $types[$type] = array_map(static fn(string $slug): string => 'on-my-behalf/' . $slug, $slugs);
    foreach ($types[$type] as $name) {
        $mcp = ['public' => true];
        if ($type !== 'tool') {
            $mcp['type'] = $type;
        }
        if ($type === 'resource') {
            $mcp['uri'] = $name;
        }
        $native[$name] = standaloneAbility($name, ['meta' => ['mcp' => $mcp]]);
    }
}
$providerTypes = [
    'core/get-site-info' => 'tool',
    'core/users-query' => 'tool',
    'vendor/tool' => 'tool',
    'vendor/resource' => 'resource',
    'vendor/prompt' => 'prompt',
];
foreach ($providerTypes as $name => $type) {
    $types[$type][] = $name;
    $native[$name] = standaloneAbility($name, ['meta' => ['mcp' => ['public' => true, 'type' => $type]]]);
}
$excluded = [
    'mcp-adapter/execute-ability' => ['public' => true, 'type' => 'tool'],
    'on-my-behalf/get-flynt-components' => ['public' => true, 'type' => 'tool'],
    'vendor/private-tool' => ['public' => false, 'type' => 'tool'],
    'vendor/unsupported-type' => ['public' => true, 'type' => 'command'],
];
$state['catalog'] = $native;
foreach ($excluded as $name => $mcp) {
    $state['catalog'][$name] = standaloneAbility($name, ['meta' => ['mcp' => $mcp]]);
}
$catalog = AbilityAccess::catalog();
$offered = array_keys($native);
$assert(
    $catalog === $native,
    'Provider exposure retains original objects across Core, first-party and third-party abilities.',
);
$name = 'on-my-behalf/get-field';
foreach ([['public' => false, 'type' => 'tool'], ['public' => true, 'type' => 'other']] as $mcp) {
    $state['catalog'][$name] = standaloneAbility($name, ['meta' => ['mcp' => $mcp]]);
    $assert(!isset(AbilityAccess::catalog()[$name]), 'Editorial IDs still need a public, supported MCP type.');
}
$state['catalog'][$name] = $native[$name];
$GLOBALS['native_per_page'] = ['on_my_behalf_actions_per_page' => 50];
$baseline = $state;
$records = SelfServiceAdminDB::$rows;
$server = $_SERVER;
$constructions = SelfServiceAdminDB::$constructions;
SelfServiceAdminDB::$rows = [];
SelfServiceAdminDB::$table = false;
$writes = SelfServiceAdminDB::$writes;
foreach (['secure-ready', 'https-missing', 'setup-missing', 'multisite', 'local-http'] as $case) {
    $state = array_replace($baseline, [
        'ready' => $case !== 'setup-missing',
        'ssl' => $case !== 'https-missing',
        'multisite' => $case === 'multisite',
    ]);
    $_SERVER = $server;
    if ($case === 'local-http') {
        $state['base_url'] = 'http://site.localhost:8084';
        $state['ssl'] = false;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'site.localhost:8084';
    }
    [$page, $html, $x] = $render();
    $table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
    $assert(
        count($table->items) === count($offered),
        'The complete catalog remains available without storage or approvals: ' . $case,
    );
    foreach ($table->items as $ability) {
        $assert(
            $ability === $catalog[$ability->get_name()],
            'Unavailable storage never replaces complete native objects with projections.',
        );
    }
    $assert(
        SelfServiceAdminDB::$writes === $writes && SelfServiceAdminDB::$rows === [],
        'Catalog availability never creates storage or approvals.',
    );
}
// Restore the one loaded fixture through its reference; no fixture includes or warmed-class resets.
$state = $baseline;
$GLOBALS['actor'] = 7;
SelfServiceAdminDB::$rows = $records;
SelfServiceAdminDB::$writes = 0;
SelfServiceAdminDB::$reads = 0;
SelfServiceAdminDB::$constructions = $constructions;
SelfServiceAdminDB::$table = true;
SelfServiceAdminDB::$failWrite = false;
SelfServiceAdminDB::$failReadBack = false;
SelfServiceAdminDB::$readBackAfter = PHP_INT_MAX;
$GLOBALS['wpdb']->last_error = '';
$_GET = [];
$_POST = [];
$_REQUEST = [];
$_SERVER = $server;
unset(
    $GLOBALS['current_screen'],
    $GLOBALS['redirect_exit'],
    $GLOBALS['menu'],
    $GLOBALS['notices'],
);
$writes = SelfServiceAdminDB::$writes;
foreach ([null, '', 'invalid', ['resources'], 'tools', 'resources', 'prompts', 'applications'] as $view) {
    [$page] = $render($view);
    $assert(
        (new ReflectionProperty(McpAccess::class, 'view'))->getValue($page) === 'applications',
        'Missing, malformed and former type views resolve to canonical Applications.',
    );
    if (is_string($view) && in_array($view, ['tools', 'resources', 'prompts'], true)) {
        $assert(
            !array_intersect(array_keys($query(McpAccess::url(7, $view))), ['view', 'on_my_behalf_type']),
            'Former type URLs do not silently become a catalog/type filter.',
        );
    }
}
foreach (['', 'tool', 'resource', 'prompt'] as $type) {
    [$page, $html, $x] = $render('abilities', [
        'on_my_behalf_type' => $type,
        'redirect_to' => 'https://evil.invalid',
        'on_my_behalf_connection' => GRANT_A,
        'on_my_behalf_status' => 'allowed',
    ]);
    $table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
    $expected = $type === '' ? $offered : $types[$type];
    $names = array_map(static fn(WP_Ability $ability): string => $ability->get_name(), $table->items);
    sort($expected);
    sort($names);
    $assert($names === $expected, 'Explicit native type filtering applies across providers: ' . $type);
    foreach ($table->items as $ability) {
        $assert(
            $ability === $catalog[$ability->get_name()],
            'Type filtering retains complete original native objects.',
        );
    }
    foreach (array_keys($excluded) as $name) {
        $assert(!str_contains($html, $name), 'Catalog HTML does not surface out-of-scope abilities: ' . $name);
    }
    $assert(!str_contains($html, 'evil.invalid'), 'Catalog HTML excludes arbitrary return authority.');
    foreach ($x->query('//thead//a') as $link) {
        $args = $query($link->getAttribute('href'));
        $assert(
            $args['view'] === 'abilities'
                && $args['user_id'] === '7'
                && $args['on_my_behalf_status'] === 'all'
                && !array_intersect(array_keys($args), ['on_my_behalf_connection', 'redirect_to']),
            'Every forbidden query key is absent from own-account catalog sorting.',
        );
    }
}
$assert(
    $x->query('//thead/tr/th[contains(@class,"column-type")]')->length === 1
        && $x->query('//select[@name="on_my_behalf_type"]')->length === 1
        && $x->query('//input[@name="view" and @value="abilities"]')->length === 1
        && $x->query('//ul[@class="subsubsub"]')->length === 0,
    'The native catalog form does not show redundant All/Mine filters when their choices match.',
);
foreach (['tool', 'resource', 'prompt'] as $type) {
    [, , $x] = $render('abilities', ['on_my_behalf_type' => $type]);
    $name = $type === 'tool' ? 'on-my-behalf/create-post' : $types[$type][0];
    $choose = $x->query('//tr[@data-on-my-behalf-id="' . $name . '"]//a[text()="Choose an application"]')->item(0);
    $assert(
        $choose !== null && $query($choose->getAttribute('href'))['on_my_behalf_choose_ability'] === $name,
        'Each supported ability type can be reviewed before it is approved.',
    );
}
[$page] = $render('abilities', [
    'on_my_behalf_type' => '',
    'on_my_behalf_choose_ability' => 'on-my-behalf/flynt-content-guide',
    'on_my_behalf_ability' => 'on-my-behalf/get-posts',
]);
$table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
$assert(
    count($table->items) === count($offered),
    'Explicit All types remains broad despite editor/approval return context.',
);
[, $html, $x] = $render('abilities', ['s' => 'no matching content']);
$assert(
    $x->query('//tr[@data-on-my-behalf-action]')->length === 0
        && str_contains($html, 'No matching abilities.'),
    'Empty search results do not masquerade as an unavailable catalog.',
);
unset($GLOBALS['native_per_page']);
[$page] = $render('abilities', ['paged' => '1']);
$table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
$assert(count($table->items) === 20, 'The first catalog page uses the native twenty-row default.');
[$page] = $render('abilities', ['paged' => '2']);
$table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
$assert(
    $table->get_pagination_arg('total_pages') === 2
        && count($table->items) === count($offered) - 20
        && $table->get_pagenum() === 2,
    'The second catalog page shows the remaining offered abilities without an application target.',
);
$GLOBALS['native_per_page'] = ['on_my_behalf_actions_per_page' => 1];
[$page] = $render();
$table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
$assert(count($table->items) === 1, 'Catalog respects native personal page-size preferences.');
unset($GLOBALS['native_per_page']);
$state['catalog'] = $baseline['catalog'];
$upload = 'on-my-behalf/upload-media';
$uploadRow = '//tr[@data-on-my-behalf-id="' . $upload . '"]';
$state['required_capabilities'][$upload] = ['upload_files'];
$state['upload_files'] = false;
[, , $mine] = $render('abilities', ['s' => $upload]);
$allLink = $mine->query('//li[@class="all"]/a')->item(0);
$assert(
    $mine->query($uploadRow)->length === 0
        && $mine->query('//li[@class="mine"]/a[@aria-current="page"]')->length === 1
        && $mine->query('//input[@name="on_my_behalf_status" and @value="mine"]')->length === 1
        && $allLink !== null,
    'Mine defaults to the current account’s consent candidates and keeps that view when searching.',
);
[, , $all] = $render('abilities', $query($allLink->getAttribute('href')));
$assert(
    $all->query($uploadRow . '//*[@data-on-my-behalf-unavailable and text()="Unavailable"]')->length === 1
        && $all->query($uploadRow . '//a[text()="Choose an application"]')->length === 0
        && $all->query('//li[@class="all"]/a[@aria-current="page"]')->length === 1
        && $all->query('//input[@name="s" and @value="' . $upload . '"]')->length === 1,
    'All keeps the search and lists the public ability without offering an unavailable approval action.',
);
$term = 'media & on_my_behalf_status=all # test';
[, , $delimiters] = $render('abilities', ['s' => $term, 'on_my_behalf_status' => 'mine']);
$viewArgs = $query($delimiters->query('//li[@class="all"]/a')->item(0)->getAttribute('href'));
$assert(
    $viewArgs['s'] === $term && $viewArgs['on_my_behalf_status'] === 'all' && !isset($viewArgs['paged']),
    'Catalog view links carry search delimiters as text and do not carry the old page number.',
);
$state['upload_files'] = true;
[, , $restored] = $render('abilities', ['s' => $upload, 'on_my_behalf_status' => 'mine']);
$assert(
    $restored->query($uploadRow)->length === 1 && $restored->query('//ul[@class="subsubsub"]')->length === 0,
    'Restoring the capability restores the choice without adding a redundant view switch.',
);
unset($state['required_capabilities'], $state['upload_files']);
$state['catalog_eligibility_failure'] = true;
[, $failureHtml, $fallback] = $render('abilities', ['on_my_behalf_status' => 'mine']);
$assert(
    $fallback->query('//tr[@data-on-my-behalf-action]')->length > 1
        && $fallback->query('//input[@name="on_my_behalf_status" and @value="all"]')->length === 1
        && $fallback->query('//ul[@class="subsubsub"] | //*[@data-on-my-behalf-unavailable]')->length === 0
        && $fallback->query('//a[text()="Choose an application"]')->length === 0
        && $fallback->query('//a[text()="View approvals" or text()="Manage access"]')->length > 0
        && str_contains($failureHtml, 'WordPress could not check which abilities your account can approve.')
        && !str_contains($failureHtml, 'Private provider capability check failure.'),
    'A failed capability lookup keeps All and existing approval links, without guessing eligibility or offering Allow.',
);
unset($state['catalog_eligibility_failure']);
$state['read'] = false;
try {
    $render();
    throw new RuntimeException('Expected read denial.');
} catch (AdminFailure $error) {
    $assert($error->status === 403, 'Browsing the catalog still requires native read.');
}
$state['read'] = true;
$state['manage_options'] = true;
try {
    $render('abilities', ['user_id' => '8']);
    throw new RuntimeException('Expected own-account denial.');
} catch (AdminFailure $error) {
    $assert($error->status === 403, 'Administrator capabilities do not permit browsing as another account.');
}
$state['manage_options'] = false;
$assert(
    SelfServiceAdminDB::$writes === $writes && SelfServiceAdminDB::$rows === $records,
    'Catalog browsing and denied requests leave complete approval records unchanged.',
);

$grant = adminGrant(GRANT_A, 7, ['on-my-behalf/get-posts', 'vendor/prompt', 'unavailable/retained']);
adminSeed('grant', $grant);
$other = SelfServiceAdminDB::$rows['grant:' . GRANT_B];
$post = [
    'user_id' => '7',
    'on_my_behalf_connection' => GRANT_A,
    'on_my_behalf_access_form' => 'actions',
    'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . GRANT_A),
    'on_my_behalf_apply' => '1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$otherTypes = ['on-my-behalf/flynt-content-guide', 'vendor/resource', 'on-my-behalf/compose-flynt-content'];
$records = SelfServiceAdminDB::$rows;
$writes = SelfServiceAdminDB::$writes;
foreach (array_keys($excluded) as $name) {
    $invalidPost = $post + ['action' => 'allow', 'on_my_behalf_selected_actions' => [$otherTypes[0], $name]];
    $_GET = [];
    $_POST = $_REQUEST = $invalidPost;
    $result = (new ReflectionMethod(McpAccess::class, 'updateAccess'))->invoke(new McpAccess(), $invalidPost);
    $assert(
        is_wp_error($result) && $result->get_error_code() === 'on_my_behalf_invalid'
            && SelfServiceAdminDB::$rows === $records && SelfServiceAdminDB::$writes === $writes,
        'A mixed Allow containing a registered but out-of-scope ID is rejected without writes: ' . $name,
    );
}
foreach (['allow', 'disallow'] as $operation) {
    foreach ($otherTypes as $name) {
        $post['action'] = $operation;
        $post['on_my_behalf_selected_actions'] = [$name];
        $_GET = [];
        $_POST = $post;
        $_REQUEST = $post;
        $result = (new ReflectionMethod(McpAccess::class, 'updateAccess'))->invoke(new McpAccess(), $post);
        $assert(
            !is_wp_error($result),
            'Exact registered public resources and prompts support explicit ' . $operation . '.',
        );
    }
    $expected = $grant['abilities'];
    if ($operation === 'allow') {
        $expected = array_merge($expected, $otherTypes);
    }
    $assert(
        (new Store())->get('grant', GRANT_A)['abilities'] === $expected
            && SelfServiceAdminDB::$rows['grant:' . GRANT_B] === $other,
        'Changes preserve unsupported and missing legacy IDs and other approvals without approving dependencies.',
    );
}
$assert(
    SelfServiceAdminDB::$unexpectedWrites === []
        && in_array('on_my_behalf_oauth_keys', SelfServiceAdminDB::$optionReads, true),
    'Explicit resource/prompt Allow checks existing credential identity and writes only approval records.',
);
\OnMyBehalf\Tests\report("Native catalog checks passed ($count assertions).\n");
