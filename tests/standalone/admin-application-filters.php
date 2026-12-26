<?php

/** One approved-ability filter, broad editor type filtering and advisory review context. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Admin\ActionListTable;
use OnMyBehalf\Admin\ApprovedApplicationListTable;
use OnMyBehalf\Admin\McpAccess;

use function OnMyBehalf\Tests\standaloneAbility;

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$query = static function (string $url): array {
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $args);
    return $args;
};
// Use editorial IDs with fixture metadata to exercise every presentation type.
$types = [
    'prompt' => ['on-my-behalf/get-field-definition', 'on-my-behalf/get-fields', 'on-my-behalf/get-layout'],
    'resource' => ['on-my-behalf/get-media', 'on-my-behalf/search-media', 'on-my-behalf/upload-media'],
    'tool' => ['on-my-behalf/create-post', 'on-my-behalf/update-post', 'on-my-behalf/trash-post'],
];
$state['catalog'] = [];
foreach ($types as $type => $names) {
    foreach ([2 => 'Zebra', 1 => 'alpha', 0 => 'Alpha'] as $index => $label) {
        $state['catalog'][] = standaloneAbility($names[$index], [
            'meta' => ['mcp' => ['public' => true, 'type' => $type]],
            'label' => $label . ' ' . $type,
        ]);
    }
}
$state['catalog'][] = standaloneAbility('on-my-behalf/get-posts', ['label' => 'Beta tool']);
$state['catalog'][] = standaloneAbility('on-my-behalf/get-post-lock', [
    'meta' => ['mcp' => ['public' => false, 'type' => 'resource']],
]);
$state['catalog'][] = standaloneAbility('vendor/resource', [
    'meta' => ['mcp' => ['public' => true, 'type' => 'unsupported']],
]);
SelfServiceAdminDB::$rows = array_filter(
    SelfServiceAdminDB::$rows,
    static fn(array $row): bool => $row['kind'] === 'client',
);
$shared = ['on-my-behalf/get-media', 'on-my-behalf/get-field-definition'];
adminSeed('grant', adminGrant(GRANT_A, 7, ['on-my-behalf/create-post', ...$shared, 'unavailable/retained']));
adminSeed('grant', adminGrant(GRANT_B, 7, ['on-my-behalf/create-post', 'on-my-behalf/search-media']));
adminSeed('grant', adminGrant(GRANT_C, 7, ['on-my-behalf/update-post', ...$shared]));
$emptyId = str_repeat('d', 48);
adminSeed('grant', adminGrant($emptyId, 7, []));
adminSeed('grant', adminGrant(str_repeat('e', 48), 8, ['on-my-behalf/create-post', ...$shared]));
$old = adminGrant(str_repeat('1', 48), 7, ['on-my-behalf/create-post', 'on-my-behalf/get-media']);
$old['resource'] = 'https://old.invalid/mcp';
adminSeed('grant', $old);
$missing = adminGrant(str_repeat('2', 48), 7, ['on-my-behalf/create-post', 'on-my-behalf/get-media']);
$missing['client_id'] = 'missing-client';
adminSeed('grant', $missing);
$records = SelfServiceAdminDB::$rows;
$writes = SelfServiceAdminDB::$writes;
if (($argv[1] ?? '') === '--post') {
    $GLOBALS['redirect_exit'] = true;
    $formFields = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $_GET = [
        'page' => 'on-my-behalf-access',
        'user_id' => '7',
        'view' => 'actions',
        'on_my_behalf_connection' => GRANT_A,
    ];
    $_POST = $formFields;
    $_REQUEST = $formFields;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $page = new McpAccess();
    $page->menu();
    $page->load();
    exit(1);
}
$render = static function (array $args = [], string $view = 'applications'): array {
    $getArgs = ['page' => 'on-my-behalf-access', 'user_id' => '7', 'view' => $view] + $args;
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
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return [$html, new DOMXPath($doc)];
};
$rows = static function (DOMXPath $x): array {
    $ids = [];
    foreach (
        $x->query('//tr[@data-on-my-behalf-approval]//input[@name="on_my_behalf_selected_approvals[]"]') as $id
    ) {
        $ids[] = $id->getAttribute('value');
    }
    sort($ids);
    return $ids;
};
$ids = static function (DOMXPath $x): array {
    $result = [];
    foreach ($x->query('//tr[@data-on-my-behalf-action]') as $row) {
        $result[] = $row->getAttribute('data-on-my-behalf-id');
    }
    return $result;
};
[, $x] = $render();
$assert(
    $x->query('//form[@id="on-my-behalf-approvals-search"]//select[@name="on_my_behalf_ability"]')->length ===
        1
        && $x->query('//label[@for="on-my-behalf-approval-ability"]')->item(0)->textContent ===
            'Approved ability',
    'Applications has one clearly labeled approved-ability selector, not three type selectors.',
);
$options = [];
foreach ($x->query('//select[@name="on_my_behalf_ability"]/option') as $option) {
    $options[] = $option->getAttribute('value');
}
$assert(
    $options === [
        '',
        'on-my-behalf/get-field-definition',
        'on-my-behalf/get-fields',
        'on-my-behalf/get-media',
        'on-my-behalf/search-media',
        'on-my-behalf/create-post',
        'on-my-behalf/update-post',
        'on-my-behalf/get-posts',
        'on-my-behalf/get-layout',
        'on-my-behalf/upload-media',
        'on-my-behalf/trash-post',
    ],
    'All first, then all types A-Z by native label with an exact-identity tie-break.',
);
$assert(
    $x->query('//select/option[@value="on-my-behalf/get-media"]')->item(0)->textContent ===
        'Alpha resource (Resource)',
    'Mixed choices identify the type without replacing the native label or identity.',
);
foreach (
    [
        'tool' => [GRANT_A, GRANT_B],
        'resource' => [GRANT_A, GRANT_C],
        'prompt' => [GRANT_A, GRANT_C],
    ] as $type => $expected
) {
    $name = $types[$type][0];
    [, $x] = $render(['on_my_behalf_ability' => $name]);
    $assert(
        $rows($x) === $expected,
        'One exact ability can match multiple own current-server approvals: ' . $type,
    );
    foreach (
        $x->query('//thead//a | //form[@method="post" and @id!="on-my-behalf-approvals-search"]') as $node
    ) {
        if ($node->nodeName === 'a') {
            $args = $query($node->getAttribute('href'));
        } else {
            $args = [];
            foreach ($x->query('./input', $node) as $input) {
                $args[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }
        $assert(
            ($args['on_my_behalf_ability'] ?? '') === $name,
            'Sort and independent revoke forms preserve the approved-ability filter.',
        );
    }
}
[, $x] = $render(['on_my_behalf_ability' => 'on-my-behalf/create-post', 's' => 'absent application']);
$assert(
    $rows($x) === [] && str_contains($x->document->textContent, 'No matching approved applications.'),
    'Search intersects approved access without falsely claiming the account has no approvals.',
);
$assert(
    $x->query(
        '//select[starts-with(@id,"bulk-action-selector-")] | //table//input[@type="checkbox"] | ' .
        '//tr[@class="no-items"]//a',
    )->length === 0,
    'Empty results show the message without extra actions or bulk controls.',
);
$assert(
    $x->query('//select[@name="on_my_behalf_ability"]/option[@selected and @value="on-my-behalf/create-post"]')
        ->length === 1 && $x->query('//input[@type="search" and @value="absent application"]')->length === 1,
    'The usual search and filter controls remain available to change or clear both values.',
);
$invalidFilters = [
    ['nested'], 2, null, 'missing/ability', 'on-my-behalf/get-post-lock', 'vendor/resource', str_repeat('x', 192),
];
foreach ($invalidFilters as $invalid) {
    $assert(
        !isset(
            ApprovedApplicationListTable::navigation(['on_my_behalf_ability' => $invalid])[
                'on_my_behalf_ability'
            ],
        ),
        'Malformed/private/unknown approval filters are ignored, not coerced.',
    );
    $assert(
        !isset(
            ActionListTable::navigation(
                ['on_my_behalf_choose_ability' => $invalid],
                AbilityAccess::catalog(),
            )['on_my_behalf_choose_ability'],
        ),
        'Invalid review context cannot choose an editor type or become a permission.',
    );
}
[, $x] = $render([
    'on_my_behalf_choose_ability' => 'on-my-behalf/upload-media',
    'on_my_behalf_ability' => 'on-my-behalf/create-post',
]);
$assert(
    $rows($x) === [GRANT_A, GRANT_B, GRANT_C, $emptyId],
    'Reviewing a not-yet-approved item includes empty approvals and never applies an already-approved constraint.',
);
$assert(
    $x->query('//label[@for="on-my-behalf-approval-ability"]')->item(0)->textContent ===
        'Review access for'
        && $x->query(
            '//select[@name="on_my_behalf_choose_ability"]/option[@selected and @value="on-my-behalf/upload-media"]',
        )->length === 1
        && $x->query('//form[@id="on-my-behalf-approvals-search"]/input[@name="on_my_behalf_choose_ability"]')
            ->length === 0,
    'The same single selector explicitly labels review intent, without a duplicate hidden source.',
);
foreach ($x->query('//thead//a') as $link) {
    $assert(
        ($query($link->getAttribute('href'))['on_my_behalf_choose_ability'] ?? '') === 'on-my-behalf/upload-media',
        'Chooser sorting retains the exact review context.',
    );
}
foreach ($x->query('//a[text()="Manage access"]') as $link) {
    $args = $query($link->getAttribute('href'));
    $assert(
        ($args['s'] ?? '') === 'on-my-behalf/upload-media'
            && ($args['on_my_behalf_choose_ability'] ?? '') === 'on-my-behalf/upload-media'
            && !isset($args['on_my_behalf_ability'])
            && !isset($args['on_my_behalf_type']),
        'Chooser destinations start a regular search and keep review intent only for Back to Applications.',
    );
}
$reset = ApprovedApplicationListTable::navigation([
    'on_my_behalf_choose_ability' => '',
    's' => 'Editorial',
    'paged' => '9',
    'filter_action' => 'Filter',
]);
$assert(
    $reset === ['s' => 'Editorial'],
    'All abilities exits review mode, preserves search and resets paging.',
);
[, $x] = $render(['on_my_behalf_choose_ability' => '', 'filter_action' => 'Filter', 's' => 'Editorial']);
$assert(
    $x->query('//select[@name="on_my_behalf_ability"]/option[@selected]')->length === 0
        && $x->query('//input[@type="search" and @name="s"]')->item(0)->getAttribute('value') === 'Editorial',
    'Clearing review restores the ordinary approved-ability selector and retains the independent text search.',
);
foreach ($x->query('//a[text()="Manage access"]') as $link) {
    $assert(
        !isset($query($link->getAttribute('href'))['on_my_behalf_choose_ability']),
        'Cleared review intent cannot return through a candidate link.',
    );
}
foreach (['tool', 'resource', 'prompt'] as $type) {
    $term = $types[$type][0];
    [, $x] = $render(
        ['on_my_behalf_connection' => GRANT_A, 'on_my_behalf_choose_ability' => $term, 's' => $term],
        'actions',
    );
    $assert(
        $ids($x) === [$term] && $x->query('//input[@type="search" and @value="' . $term . '"]')->length === 1,
        'The ability ID is visibly searched using the regular ability table: ' . $type,
    );
    $assert(
        $x->query(
            '//select[@name="on_my_behalf_type"]/option[@selected] | //input[@type="checkbox" and @checked]',
        )->length === 0,
        'Search does not set a type filter, select or authorize rows: ' . $type,
    );
}
$assert(
    $x->query('//thead/tr/th[contains(@class,"column-type")]')->length === 1
        && $x->query(
            '//select[@name="on_my_behalf_choose_ability"] | //a[text()="Show all abilities" or text()="Clear ' .
            'filters"]',
        )->length === 0
        && $x->query('//label[@for="on-my-behalf-type"]')->item(0)->textContent === 'Filter by type',
    'Search uses the ordinary editor without changing its controls.',
);
$assert(
    $x->query('//form[@id="on-my-behalf-actions-form"]/input[@name="on_my_behalf_choose_ability"]')
        ->length === 1
        && $x->query(
            '//form[@data-on-my-behalf-row-form]/input[@name="s" and @value="on-my-behalf/get-field-definition"]',
        )->length === 1,
    'The editor keeps its visible search and independent return context in form submissions.',
);
$back = $query(
    $x->query('//a[normalize-space(text())="Back to Applications"]')->item(0)->getAttribute('href'),
);
$assert(
    ($back['on_my_behalf_choose_ability'] ?? '') === 'on-my-behalf/get-field-definition' && !isset($back['s']),
    'Back restores the Applications chooser, not the editor search.',
);
foreach ($x->query('//thead//a') as $link) {
    $assert(
        ($query($link->getAttribute('href'))['s'] ?? '') === 'on-my-behalf/get-field-definition',
        'Sorting preserves the ordinary search.',
    );
}
[, $x] = $render(
    ['on_my_behalf_connection' => GRANT_A, 'on_my_behalf_choose_ability' => 'on-my-behalf/upload-media', 's' => ''],
    'actions',
);
$assert(
    count($ids($x)) === 10 && $x->query('//input[@type="search" and @value=""]')->length === 1,
    'Clearing the search restores the full list even when the chooser remains in the return context.',
);
[, $x] = $render(
    [
        'on_my_behalf_connection' => GRANT_A,
        'on_my_behalf_ability' => 'on-my-behalf/create-post',
        'on_my_behalf_type' => 'resource',
        's' => 'Zebra',
    ],
    'actions',
);
$assert(
    $ids($x) === ['on-my-behalf/upload-media'],
    'A different search term and type work normally even when Back carries the original ability.',
);
$back = $query(
    $x->query('//a[normalize-space(text())="Back to Applications"]')->item(0)->getAttribute('href'),
);
$assert(
    ($back['on_my_behalf_ability'] ?? '') === 'on-my-behalf/create-post' && !isset($back['on_my_behalf_type']),
    'Back restores the original approval filter, independent of the editor type.',
);
[, $x] = $render(['s' => 'Editorial', 'on_my_behalf_ability' => 'on-my-behalf/create-post']);
$editor = $query($x->query('//a[text()="Manage access"]')->item(0)->getAttribute('href'));
$assert(
    ($editor[ActionListTable::APPLICATION_SEARCH] ?? '') === 'Editorial'
        && ($editor['s'] ?? '') === 'on-my-behalf/create-post'
        && !isset($editor['on_my_behalf_type']),
    'Management links from filtered Applications carry its return search separately from the ability search.',
);
[, $x] = $render($editor, 'actions');
$assert(
    $ids($x) === ['on-my-behalf/create-post']
        && $x->query('//input[@type="search" and @value="on-my-behalf/create-post"]')->length === 1,
    'Following the Management link from Applications lands on the searched ability.',
);
$back = $query(
    $x->query('//a[normalize-space(text())="Back to Applications"]')->item(0)->getAttribute('href'),
);
$assert(
    ($back['s'] ?? '') === 'Editorial'
        && ($back['on_my_behalf_ability'] ?? '') === 'on-my-behalf/create-post'
        && !isset($back[ActionListTable::APPLICATION_SEARCH]),
    'Back restores both Applications filters instead of the editor search.',
);
$assert(
    $x->query(
        '//form[@id="on-my-behalf-actions-form"]/input[@name="' .
            ActionListTable::APPLICATION_SEARCH .
            '" and @value="Editorial"]',
    )->length === 1
        && $x->query(
            '//form[@data-on-my-behalf-row-form]/input[@name="' .
                ActionListTable::APPLICATION_SEARCH .
                '" and @value="Editorial"]',
        )->length === 1,
    'Row and bulk submissions retain the read-only return search.',
);
[, $x] = $render(
    [
        'on_my_behalf_connection' => GRANT_A,
        'on_my_behalf_type' => 'resource',
        'on_my_behalf_status' => 'allowed',
    ],
    'actions',
);
$assert($ids($x) === ['on-my-behalf/get-media'], 'Saved allowed status intersects the selected type.');
[, $x] = $render(
    [
        'on_my_behalf_connection' => GRANT_A,
        'on_my_behalf_type' => 'tool',
        'on_my_behalf_category' => 'absent',
    ],
    'actions',
);
$assert(count($ids($x)) === 4, 'Invalid categories cannot widen the valid type filter.');
[, $x] = $render(
    ['on_my_behalf_connection' => GRANT_A, 's' => 'resource', 'on_my_behalf_category' => 'native'],
    'actions',
);
$assert(
    $ids($x) === ['on-my-behalf/get-media', 'on-my-behalf/search-media', 'on-my-behalf/upload-media']
        && $x->query('//select[@name="on_my_behalf_category"]/option[@selected and @value="native"]')->length ===
            1,
    'A valid category intersects the normal substring search.',
);
$views = '//ul[@class="subsubsub"]';
foreach (
    [
        ['s' => 'on-my-behalf/upload-media'],
        ['s' => 'on-my-behalf/upload-media', 'on_my_behalf_status' => 'all'],
        ['on_my_behalf_type' => 'resource'],
        ['on_my_behalf_category' => 'native'],
    ] as $filter
) {
    [, $x] = $render(['on_my_behalf_connection' => GRANT_A] + $filter, 'actions');
    $assert(
        $x->query($views . '//a[@aria-current="page" or @class="current"]')->length === 0,
        'An unrestricted status with a search or filter does not mark All as current.',
    );
}
foreach (['allowed' => 'on-my-behalf/get-media', 'not-allowed' => 'on-my-behalf/upload-media'] as $status => $term) {
    $search = array_replace($editor, [
        's' => $term,
        'on_my_behalf_status' => $status,
        'on_my_behalf_type' => 'resource',
        'on_my_behalf_category' => 'native',
        'paged' => '1',
    ]);
    [, $x] = $render($search, 'actions');
    $assert(
        $ids($x) === [$term]
            && $x->query($views . '/li[@class="' . $status . '"]/a[@aria-current="page"]')->length === 1
            && $x->query($views . '/li[@class="all"]/a[@aria-current="page"]')->length === 0,
        'Searching within a selected status keeps that status current.',
    );
    $all = $query(
        $x
            ->query($views . '/li[@class="all"]/a')
            ->item(0)
            ->getAttribute('href'),
    );
    $assert(
        !array_intersect(array_keys($all), [
            's',
            'on_my_behalf_type',
            'on_my_behalf_category',
            'on_my_behalf_status',
            'paged',
        ]) && $all['on_my_behalf_connection'] === GRANT_A,
        'All clears the search and ability filters and stays on the same approval.',
    );
    [, $x] = $render($all, 'actions');
    $assert(
        count($ids($x)) === 10
            && $x->query($views . '/li[@class="all"]/a[@aria-current="page"]')->length === 1
            && $x->query('//input[@type="search" and @value=""]')->length === 1,
        'Following All returns to the full unfiltered list.',
    );
    $back = $query(
        $x->query('//a[normalize-space(text())="Back to Applications"]')->item(0)->getAttribute('href'),
    );
    $assert(
        ($back['s'] ?? '') === 'Editorial' && ($back['on_my_behalf_ability'] ?? '') === 'on-my-behalf/create-post',
        'All does not clear unrelated Back to Applications context.',
    );
}
foreach ([['resource'], 'private', 1, null] as $invalid) {
    $assert(
        !isset(
            ActionListTable::navigation(['on_my_behalf_type' => $invalid], AbilityAccess::catalog())[
                'on_my_behalf_type'
            ],
        ),
        'Malformed and unknown type filters are ignored.',
    );
}
$assert(
    ActionListTable::navigation(
        [
            'on_my_behalf_status' => ['allowed'],
            'orderby' => 'bad',
            'on_my_behalf_category' => 'bad',
            's' => [],
            'redirect_to' => 'https://evil.test',
        ],
        AbilityAccess::catalog(),
    ) === [],
    'Malformed native list navigation cannot become a return URL or mutation authority.',
);
$post = [
    'user_id' => '7',
    'on_my_behalf_connection' => GRANT_A,
    'on_my_behalf_access_form' => 'actions',
    'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . GRANT_A),
    'on_my_behalf_choose_ability' => 'on-my-behalf/upload-media',
    'on_my_behalf_type' => '',
    ActionListTable::APPLICATION_SEARCH => 'Editorial',
    'on_my_behalf_selected_actions' => ['on-my-behalf/trash-post'],
    'filter_action' => 'Filter',
    's' => '',
    'paged' => '8',
];
foreach (
    [
        ['Filter', 'on-my-behalf/upload-media'],
        ['Search abilities', 'on-my-behalf/update-post'],
        ['Search abilities', ''],
    ] as [$control, $term]
) {
    $post['s'] = $term;
    if ($control === 'Search abilities') {
        unset($post['filter_action'], $post['paged']); // Native search does not submit either control.
    }
    $command =
        escapeshellarg(PHP_BINARY) .
        ' ' .
        escapeshellarg(__FILE__) .
        ' --post ' .
        escapeshellarg(base64_encode(wp_json_encode($post)));
    $output = [];
    exec($command, $output, $status);
    $result = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
    $args = $query($result['url']);
    $assert(
        $status === 0
            && $result['writes'] === 0
            && $result['rows'] === $records
            && !isset($args['paged'])
            && ($args['s'] ?? null) === $term
            && ($args['on_my_behalf_type'] ?? null) === ''
            && $args['on_my_behalf_choose_ability'] === 'on-my-behalf/upload-media'
            && $args[ActionListTable::APPLICATION_SEARCH] === 'Editorial',
        'Native ' .
            $control .
            ' POST uses the submitted search, preserves return context, and never applies checked rows.',
    );
    [, $x] = $render($args, 'actions');
    $assert(
        $term === '' ? count($ids($x)) === 10 : $ids($x) === [$term],
        'The redirect displays the normal search results after editing or clearing the term.',
    );
}
$assert(
    SelfServiceAdminDB::$writes === $writes && SelfServiceAdminDB::$rows === $records,
    'All mixed-type navigation remains read-only, including the dedicated editor’s readiness check.',
);
\OnMyBehalf\Tests\report("Simplified application/editor filter checks passed ($count assertions).\n");
