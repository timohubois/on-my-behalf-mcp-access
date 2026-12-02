<?php

/** Native MCP catalogs across providers, unavailable storage and exact resource/prompt authorization. */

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

// One mixed-provider catalog serves availability, filtering and mutation cases.
$state['catalog'] = [];
$offered = ['native/default-tool'];
foreach (['on-my-behalf', 'vendor'] as $provider) {
    foreach (['tool', 'resource', 'prompt'] as $type) {
        $name = $provider . '/' . $type;
        $offered[] = $name;
        $meta = ['mcp' => ['public' => true, 'type' => $type]];
        if ($type === 'resource') {
            $meta['mcp']['uri'] = $provider . '://guide';
        }
        $state['catalog'][] = standaloneAbility($name, [
            'meta' => $meta,
            'label' => $provider . ' <' . $type . '>',
            'description' => 'Complete ' . $provider . ' ' . $type . ' instructions & details',
            'category' => $provider,
        ]);
    }
}
$state['catalog'][] = standaloneAbility('native/default-tool');
foreach (['tool', 'resource', 'prompt'] as $type) {
    $state['catalog'][] = standaloneAbility('private/' . $type, [
        'meta' => ['mcp' => ['public' => false, 'type' => $type]],
    ]);
    $state['catalog'][] = standaloneAbility('mcp-adapter/' . $type, [
        'meta' => ['mcp' => ['public' => true, 'type' => $type]],
    ]);
}
$state['catalog'][] = standaloneAbility('vendor/unsupported', [
    'meta' => ['mcp' => ['public' => true, 'type' => 'other']],
]);
$catalog = AbilityAccess::catalog();
$names = array_keys($catalog);
sort($names);
sort($offered);
$assert(
    $names === $offered,
    'All providers and native tool defaults are offered; private, infrastructure and unsupported types are excluded.',
);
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
    $GLOBALS['native_per_page'],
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
        'on_my_behalf_connection' => 'alpha',
        'on_my_behalf_status' => 'allowed',
    ]);
    $table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
    $expected = $offered;
    if ($type !== '') {
        $expected = ['on-my-behalf/' . $type, 'vendor/' . $type];
        if ($type === 'tool') {
            $expected[] = 'native/default-tool';
        }
    }
    $names = array_map(static fn(WP_Ability $ability): string => $ability->get_name(), $table->items);
    sort($expected);
    sort($names);
    $assert($names === $expected, 'Explicit native type filtering spans all providers: ' . $type);
    foreach ($table->items as $ability) {
        $assert(
            $ability === $catalog[$ability->get_name()],
            'Type filtering retains complete original native objects.',
        );
    }
    $assert(
        !str_contains($html, 'private/')
            && !str_contains($html, 'mcp-adapter/')
            && !str_contains($html, 'vendor/unsupported')
            && !str_contains($html, 'evil.invalid'),
        'Catalog HTML excludes private/unsupported metadata and arbitrary return authority.',
    );
    foreach ($x->query('//thead//a') as $link) {
        $args = $query($link->getAttribute('href'));
        $assert(
            $args['view'] === 'abilities'
                && $args['user_id'] === '7'
                && !array_intersect(array_keys($args), [
                    'on_my_behalf_connection',
                    'on_my_behalf_status',
                    'redirect_to',
                ]),
            'Every forbidden query key is absent from own-account catalog sorting.',
        );
    }
}
$assert(
    $x->query('//thead/tr/th[contains(@class,"column-type")]')->length === 1
        && $x->query('//select[@name="on_my_behalf_type"]')->length === 1
        && $x->query('//input[@name="view" and @value="abilities"]')->length === 1,
    'The shared native catalog form has one Type column/filter and the canonical view.',
);
foreach (['tool', 'resource', 'prompt'] as $type) {
    [, , $x] = $render('abilities', ['on_my_behalf_type' => $type]);
    $choose = $x
        ->query('//tr[@data-on-my-behalf-id="vendor/' . $type . '"]//a[text()="Choose an application"]')
        ->item(0);
    $assert(
        $choose !== null
            && $query($choose->getAttribute('href'))['on_my_behalf_choose_ability'] === 'vendor/' . $type,
        'Any provider/type can be reviewed before it is approved.',
    );
}
[$page] = $render('abilities', [
    'on_my_behalf_type' => '',
    'on_my_behalf_choose_ability' => 'vendor/resource',
    'on_my_behalf_ability' => 'vendor/tool',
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
$state['catalog'] = [];
for ($i = 1; $i <= 45; ++$i) {
    $state['catalog'][] = standaloneAbility('native/item-' . $i);
}
[$page] = $render('abilities', ['paged' => '2']);
$table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
$assert(
    $table->get_pagination_arg('total_pages') === 3
        && count($table->items) === 20
        && $table->get_pagenum() === 2,
    'Catalog uses native twenty-row paging without an application target.',
);
$GLOBALS['native_per_page'] = ['on_my_behalf_actions_per_page' => 1];
[$page] = $render();
$table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
$assert(count($table->items) === 1, 'Catalog respects native personal page-size preferences.');
unset($GLOBALS['native_per_page']);
$state['catalog'] = $baseline['catalog'];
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

$grant = adminGrant('alpha', 7, ['on-my-behalf/tool', 'unavailable/retained']);
adminSeed('grant', $grant);
$other = SelfServiceAdminDB::$rows['grant:beta'];
$post = [
    'user_id' => '7',
    'on_my_behalf_connection' => 'alpha',
    'on_my_behalf_access_form' => 'actions',
    'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_alpha'),
    'on_my_behalf_apply' => '1',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (['allow', 'disallow'] as $operation) {
    foreach (['vendor/resource', 'vendor/prompt'] as $name) {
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
        $expected = array_merge($expected, ['vendor/resource', 'vendor/prompt']);
    }
    $assert(
        (new Store())->get('grant', 'alpha')['abilities'] === $expected
            && SelfServiceAdminDB::$rows['grant:beta'] === $other,
        'Cross-provider changes preserve unrelated/unavailable IDs and other approvals without approving dependencies.',
    );
}
$assert(
    SelfServiceAdminDB::$unexpectedWrites === []
        && in_array('on_my_behalf_oauth_keys', SelfServiceAdminDB::$optionReads, true),
    'Explicit resource/prompt Allow checks existing credential identity and writes only approval records.',
);
\OnMyBehalf\Tests\report("Native catalog checks passed ($count assertions).\n");
