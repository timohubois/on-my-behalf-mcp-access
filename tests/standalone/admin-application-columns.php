<?php

/** Isolated native-table presentation/navigation; browser tests cover real core layout and saving. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';

require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\Admin\ApprovedApplicationListTable;
use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\OAuth\Store;

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$dom = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
};
$render = static function (string $view = 'abilities', array $query = []) use ($dom): array {
    $getArgs = ['page' => 'on-my-behalf-access', 'user_id' => '7', 'view' => $view] + $query;
    $_GET = $getArgs;
    $_REQUEST = $getArgs;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $optionReads = SelfServiceAdminDB::$optionReads;
    $page = new McpAccess();
    $page->menu();
    $page->load();
    ob_start();
    $page->page();
    $html = ob_get_clean();
    $x = $dom($html);
    if (
        ($view === 'abilities' || ($view === 'applications' && $x->query('//table')->length > 0))
        && SelfServiceAdminDB::$optionReads !== $optionReads
    ) {
        throw new RuntimeException(
            'Browsing populated Applications or Abilities must not verify OAuth credentials.',
        );
    }
    return [$html, $x];
};
$query = static function (string $url): array {
    parse_str(wp_parse_url($url, PHP_URL_QUERY) ?? '', $args);
    return $args;
};
$saveColumns = static function (DOMXPath $x, array $hidden): void {
    // common.js submits only rendered hidden headers; wp_ajax_hidden_columns replaces this entire native array.
    $rendered = [];
    foreach ($x->query('//thead/tr/th[@id]') as $header) {
        $rendered[] = $header->getAttribute('id');
    }
    update_user_meta(
        get_current_user_id(),
        'manage' . get_current_screen()->id . 'columnshidden',
        array_values(array_intersect($hidden, $rendered)),
    );
};
$legacyColumns = 'manageprofile_page_on-my-behalf-accesscolumnshidden';
$abilityColumns = 'manageprofile_page_on-my-behalf-access-abilitiescolumnshidden';
$actionColumns = 'manageprofile_page_on-my-behalf-access-actionscolumnshidden';
$cell = static function (DOMXPath $x, string $ability): DOMNode {
    return $x
        ->query('//tr[@data-on-my-behalf-id="' . $ability . '"]/td[contains(@class,"column-applications")]')
        ->item(0);
};
$title = static function (DOMXPath $x, string $ability): DOMNode {
    return $x
        ->query('//tr[@data-on-my-behalf-id="' . $ability . '"]/*[contains(@class,"column-title")]')
        ->item(0);
};
// Duplicate names, distinct callbacks and an unpresentable credential share the normal table fixture.
$client = json_decode(SelfServiceAdminDB::$rows['client:client-a']['data'], true, 512, JSON_THROW_ON_ERROR);
$client['secret_hash'] = 'sentinel-not-for-presentation';
adminSeed('client', $client);
$otherClient = $client;
$otherClient['id'] = 'client-b';
$otherClient['redirects'] = ['https://notes.test/second?one=1&two=2', 'http://127.0.0.1:61731/callback'];
adminSeed('client', $otherClient);
$beta = adminGrant(GRANT_B, 7, ['on-my-behalf/update-post']);
$beta['client_id'] = 'client-b';
adminSeed('grant', $beta);
$before = SelfServiceAdminDB::$rows;
$writes = SelfServiceAdminDB::$writes;
[$html, $x] = $render();
$assert(
    $x->query('//thead/tr/th[contains(@class,"column-applications")]')->length === 1
        && $x->query('//thead/tr/th[contains(@class,"column-status")]')->length === 0,
    'Only the catalog replaces Offered with Applications.',
);
$assert($x->query('//thead/tr/th')->length === 5, 'Catalog exposes the complete native metadata columns.');
foreach ($x->query('//tr[@data-on-my-behalf-action]') as $row) {
    $primary = $title($x, $row->getAttribute('data-on-my-behalf-id'));
    $id = $row->getAttribute('data-on-my-behalf-id');
    $assert(
        $x->query('./strong', $primary)->length === 1
            && $x->query('./p[@class="description on-my-behalf-ability-id"]', $primary)->item(0)->textContent ===
                $id,
        'The title retains its escaped label and complete technical ID as native description text.',
    );
    $assert(
        $x->query('./td[@data-colname="Description"]', $row)->item(0)->textContent ===
            OnMyBehalf\Utils\AbilityAccess::catalog()[$id]->get_description(),
        'Catalog descriptions retain complete native provider text.',
    );
    $assert(
        $x->query('./div[@class="row-actions"]/span/a', $primary)->length === 1
            && $x->query('./button[@class="toggle-row"]', $primary)->length === 1,
        'Catalog row links use the native reveal behavior and core mobile toggle.',
    );
    $assert(
        $x->query(
            './/a | .//button | .//form | .//input',
            $cell($x, $row->getAttribute('data-on-my-behalf-id')),
        )->length === 0,
        'Applications contains only the saved approval summary, with actions under Title.',
    );
}
$read = $cell($x, 'on-my-behalf/get-posts');
$edit = $x->query('.//a', $title($x, 'on-my-behalf/get-posts'))->item(0);
$args = $query($edit->getAttribute('href'));
$assert(
    str_contains($read->textContent, 'Editorial <Studio>')
        && $args['on_my_behalf_connection'] === GRANT_A
        && $args['view'] === 'actions'
        && $args['user_id'] === '7'
        && $args['s'] === 'on-my-behalf/get-posts'
        && !isset($args['on_my_behalf_ability'])
        && !isset($args['on_my_behalf_type']),
    'One approval links to the ordinary ability search within that approval, without an extra filter.',
);
$assert(
    $edit->textContent === 'Manage access'
        && $edit->getAttribute('aria-label') ===
            'Manage access for Get <posts>: Editorial <Studio> (approval ' . GRANT_A . ')',
    'The uniform management label retains the complete escaped ability, application and approval context.',
);
[, $searchPage] = $render('actions', $args);
$assert(
    $searchPage->query('//input[@type="search" and @value="on-my-behalf/get-posts"]')->length === 1
        && $searchPage->query('//tr[@data-on-my-behalf-action]')->length === 1
        && $searchPage->query('//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]')->length === 1,
    'Following the catalog link displays the ordinary search field and the matching result.',
);
[$html, $x] = $render('abilities', ['on_my_behalf_type' => 'prompt']);
$none = $cell($x, 'on-my-behalf/flynt-content-guide');
$choose = $x->query('.//a[text()="Choose an application"]', $title($x, 'on-my-behalf/flynt-content-guide'))->item(0);
$args = $query($choose->getAttribute('href'));
$assert(
    $none->firstChild->textContent === 'No approvals'
        && $args === [
            'page' => 'on-my-behalf-access',
            'user_id' => '7',
            'view' => 'applications',
            'on_my_behalf_choose_ability' => 'on-my-behalf/flynt-content-guide',
        ],
    'An unapproved ability keeps its no-approvals state and links to the own application chooser, not an empty ' .
    'approved-only filter.',
);
$assert(
    $choose->getAttribute('aria-label') === 'Choose an application for on-my-behalf/flynt-content-guide'
        && $x->query('.//form | .//button | .//input', $none)->length === 0,
    'The chooser is an accessible navigation link, not an implicit approval or new mutation control.',
);

[$html, $x] = $render('applications');
$assert(
    $x->query('//tr[@data-on-my-behalf-approval]')->length === 2,
    'Matching names and action counts remain independent own-account rows.',
);
foreach ([GRANT_A => $client, GRANT_B => $otherClient] as $reference => $registered) {
    $row = $x
        ->query('//tr[@id="on-my-behalf-approval-' . $reference . '" and @data-on-my-behalf-approval]')
        ->item(0);
    $addresses = [];
    foreach ($x->query('./*[contains(@class,"column-name")]/ul//code', $row) as $address) {
        $addresses[] = $address->textContent;
    }
    $expectedOrigins = array_values(
        array_unique(array_map([OnMyBehalf\Admin\Consent::class, 'returnOrigin'], $registered['redirects'])),
    );
    $assert(
        $addresses === $expectedOrigins,
        'The list shows only registered origins in order, not full callback URLs.',
    );
    $assert(
        $x->query('./*[contains(@class,"column-name")]/p/code[text()="' . $reference . '"]', $row)->length ===
            1,
        'The existing exact reference is visible inline for matching names.',
    );
    foreach (['Manage access', 'Revoke'] as $label) {
        $link = $x->query('.//a[starts-with(@aria-label,"' . $label . ':")]', $row)->item(0);
        $assert(
            $link->getAttribute('aria-label') ===
                $label . ': Editorial <Studio> (approval ' . $reference . ')',
            'Accessible row actions distinguish exact approvals with duplicate names.',
        );
    }
}
$assert(
    !str_contains($html, '<Studio>')
        && !str_contains($html, '/second?')
        && $x->query('//details | //summary')->length === 0,
    'Unverified names are escaped and callbacks do not add a disclosure to every row.',
);
$assert(
    !str_contains($html, $client['secret_hash']) && !str_contains($html, FOREIGN_GRANT),
    'Metadata presentation excludes credentials and foreign approvals.',
);
$assert(
    $x->query('//a[starts-with(@href,"https://notes.test/") or starts-with(@href,"http://127.0.0.1:")]')
        ->length === 0,
    'Unverified callbacks remain text, not external navigation controls.',
);
[$reviewHtml, $review] = $render('applications', [
    'on_my_behalf_connection' => GRANT_B,
    'on_my_behalf_view' => 'revoke',
]);
$assert(
    $review->query('//table')->length === 0
        && $review->query('//form[@id="on-my-behalf-revoke-confirmation"]')->length === 1,
    'No-JavaScript confirmation replaces the list with one review form.',
);
$assert(
    str_contains($reviewHtml, esc_html($otherClient['redirects'][0]))
        && !str_contains($reviewHtml, esc_html($client['redirects'][0]))
        && $review->query('//li/p/code[text()="' . GRANT_B . '"]')->length === 1
        && $review->query('//details')->length === 0,
    'The same-name approval review exposes only the exact selected approval and its escaped full callbacks ' .
    'without a disclosure.',
);
[$editorHtml, $editor] = $render('actions', ['on_my_behalf_connection' => GRANT_B]);
$assert(
    str_contains($editorHtml, esc_html($otherClient['redirects'][0]))
        && !str_contains($editorHtml, esc_html($client['redirects'][0]))
        && $editor->query('//section/p/code[text()="' . GRANT_B . '"]')->length === 1
        && $editor->query('//details')->length === 0,
    'Manage access exposes the exact reference and full registered callbacks as text.',
);
[, $filtered] = $render('applications', ['on_my_behalf_ability' => 'on-my-behalf/get-posts']);
$assert(
    $filtered->query('//tr[@data-on-my-behalf-approval]')->length === 1
        && $filtered->query('//tr[@data-on-my-behalf-approval]//p/code[text()="' . GRANT_A . '"]')->length === 1,
    'Duplicate references remain visible when one same-name approval is filtered out.',
);

$extra = adminGrant(GRANT_C);
$extra['retained_native_field'] = ['keep' => true];
adminSeed('grant', $extra);
// A review is no longer a list row. Use core striping and native pagination.
$checkStripes = static function (DOMXPath $x, int $expected) use ($assert): void {
    $table = $x->query('//table[contains(@class,"on-my-behalf-approvals")]')->item(0);
    $assert(
        in_array('striped', explode(' ', $table->getAttribute('class')), true),
        'Approval tables use native striping.',
    );
    $assert(
        $x->query('.//tbody/tr[@data-on-my-behalf-approval]', $table)->length === $expected,
        'The visible page has the expected number of approvals.',
    );
    $assert(
        $x->query('.//tbody/tr', $table)->length === $expected,
        'No hidden confirmation rows change the list structure.',
    );
};
[, $x] = $render('applications');
$checkStripes($x, 3);
$GLOBALS['native_per_page']['on_my_behalf_approvals_per_page'] = 2;
foreach (['1' => 2, '2' => 1] as $pageNumber => $expected) {
    [, $x] = $render('applications', ['paged' => (string) $pageNumber]);
    $checkStripes($x, $expected);
}
unset($GLOBALS['native_per_page']);
$_GET = [];
$_REQUEST = [];
$table = new ApprovedApplicationListTable(
    Approvals::readOwnGrants(new Store(), 7),
    ['client-a' => $client, 'client-b' => $otherClient],
    7,
    [],
);
$table->prepare_items();
foreach ([1, 2] as $display) {
    ob_start();
    $table->display();
    $checkStripes($dom(ob_get_clean()), 3);
}
$oldAddress = adminGrant(bin2hex(random_bytes(24)));
$oldAddress['resource'] = 'https://old.example.invalid/wp-json/on-my-behalf/v1/mcp';
adminSeed('grant', $oldAddress);
$revoked = adminGrant(bin2hex(random_bytes(24)));
$revoked['revoked'] = true;
adminSeed('grant', $revoked);
$unsupported = adminGrant(bin2hex(random_bytes(24)));
$unsupported['policy'] = 'legacy-policy';
adminSeed('grant', $unsupported);
$client = json_decode(SelfServiceAdminDB::$rows['client:client-a']['data'], true, 512, JSON_THROW_ON_ERROR);
$client['id'] = 'registration-only';
$client['name'] = 'Registration alone is not approval';
adminSeed('client', $client);
$client['id'] = 'revoked-client';
$client['name'] = 'Revoked client is unavailable';
$client['revoked'] = true;
adminSeed('client', $client);
$unavailable = adminGrant(bin2hex(random_bytes(24)));
$unavailable['client_id'] = $client['id'];
adminSeed('grant', $unavailable);
$native = Approvals::readOwnGrants(new Store(), 7);
$assert(
    in_array($extra, $native, true),
    'The shared read returns complete native grants, including unrelated stored fields.',
);
$assert(
    !array_filter(
        $native,
        static fn(array $grant): bool => $grant['user_id'] !== 7
            || $grant['revoked']
            || $grant['policy'] !== 'self-service',
    ),
    'The shared read exposes only supported, non-revoked own grants.',
);
[$html, $x] = $render();
$read = $cell($x, 'on-my-behalf/get-posts');
$link = $x->query('.//div[@class="row-actions"]//a', $title($x, 'on-my-behalf/get-posts'))->item(0);
$args = $query($link->getAttribute('href'));
$assert(
    $read->textContent === '2 approvals'
        && $args['on_my_behalf_ability'] === 'on-my-behalf/get-posts'
        && $args['view'] === 'applications',
    'Multiple grants of the same client count as approvals, not invented distinct applications.',
);
$assert(
    $link->textContent === 'View approvals'
        && $link->getAttribute('aria-label') === 'View approvals for Get <posts>',
    'The multiple-approval row action names its destination and ability context.',
);
$assert(
    !array_intersect(array_keys($args), ['on_my_behalf_connection', 's', 'redirect_to'])
        && $x->query('.//a', $read)->length === 0,
    'Multiple approvals use bounded native primary-cell navigation; the Applications count remains separate.',
);
$assert(
    !str_contains($html, 'Registration alone is not approval')
        && !str_contains($html, 'Revoked client is unavailable'),
    'Registration alone, foreign-user, revoked-client and old-resource approvals cannot inflate the catalog count.',
);

[$html, $x] = $render('applications', ['on_my_behalf_ability' => 'on-my-behalf/get-posts']);
$rows = $x->query('//tr[@data-on-my-behalf-approval]');
$assert($rows->length === 2, 'The count destination contains exactly the same current-server approvals.');
$headers = [];
foreach ($x->query('//thead/tr/*') as $header) {
    $headers[] = $header->getAttribute('id');
}
$assert(
    $headers === ['cb', 'name', 'actions', 'registered'],
    'Applications has native selection and three data columns, with no separate reference or return-address column.',
);
foreach ($rows as $row) {
    $name = $x->query('./*[contains(@class,"column-name")]', $row)->item(0);
    $reference = $x
        ->query('.//input[@name="on_my_behalf_selected_approvals[]"]', $row)
        ->item(0)
        ->getAttribute('value');
    $assert(
        in_array($reference, [GRANT_A, GRANT_C], true)
            && $row->getAttribute('id') === 'on-my-behalf-approval-' . $reference
            && $x->query('.//a[text()="Manage access"]', $name)->length === 1
            && $x->query('.//a[text()="Revoke"]', $name)->length === 1,
        'Native primary-cell actions and selection retain their exact approval target without displaying a ' .
        'reference column.',
    );
}
[$html, $x] = $render('applications', [
    'on_my_behalf_ability' => 'on-my-behalf/get-posts',
    'on_my_behalf_connection' => GRANT_C,
    'on_my_behalf_view' => 'revoke',
]);
$assert(
    $x->query(
        '//form[@id="on-my-behalf-revoke-confirmation"]' .
        '/input[@name="on_my_behalf_ability" and @value="on-my-behalf/get-posts"]',
    )->length === 1,
    'No-JavaScript confirmation carries the approved-ability filter.',
);
update_user_meta(7, $legacyColumns, ['reference', 'redirects', 'registered']);
[$html, $x] = $render('applications');
$assert(
    $x->query('//th[@id="registered" and contains(@class,"hidden")]')->length === 1,
    'Core ignores stale removed-column keys and respects the remaining hidden Registered preference.',
);
$assert(
    $x->query('//tr[@id="on-my-behalf-approval-' . GRANT_C . '"]//ul//code')->length === 1
        && get_user_option($legacyColumns) === ['reference', 'redirects', 'registered'],
    'The primary cell retains origins without resetting native saved preferences.',
);
unset($state['meta'][7][$legacyColumns]);

[$html, $x] = $render('applications');
$oldRow = $x->query('//tr[@id="on-my-behalf-approval-' . $oldAddress['id'] . '"]')->item(0);
$assert(
    str_contains($oldRow->textContent, 'MCP address changed. Reconnect from your application.')
        && $x->query('.//a[text()="Manage access"]', $oldRow)->length === 0
        && $x->query('.//a[text()="Revoke"]', $oldRow)->length === 1,
    'An old-resource approval keeps a short reconnect explanation and only its existing revoke action.',
);
$assert(
    $x->query('./td[contains(@class,"column-actions")]/p', $oldRow)->length === 0,
    'An address mismatch does not also masquerade as missing abilities.',
);
$unavailableRow = $x->query('//tr[@id="on-my-behalf-approval-' . $unavailable['id'] . '"]')->item(0);
$assert(
    str_contains($unavailableRow->textContent, 'Application unavailable')
        && $x->query(
            './/ul[contains(@class,"on-my-behalf-addresses")] | ./td[contains(@class,"column-actions")]/p',
            $unavailableRow,
        )->length === 0,
    'An unavailable registration has one explanation, without exposing invalid addresses or a misleading ' .
    'ability count.',
);
$missing = adminGrant(bin2hex(random_bytes(24)), 7, ['on-my-behalf/get-posts', 'removed/one', 'removed/two']);
adminSeed('grant', $missing);
[$html, $x] = $render('applications');
$missingRow = $x->query('//tr[@id="on-my-behalf-approval-' . $missing['id'] . '"]')->item(0);
$assert(
    $x->query('./td[contains(@class,"column-actions")]', $missingRow)->item(0)->firstChild->textContent ===
        '3 abilities'
        && $x->query('./td[contains(@class,"column-actions")]/p', $missingRow)->item(0)->textContent ===
            '2 no longer available',
    'The saved approval count remains unchanged; only catalog omissions get a concrete unavailable count.',
);
$missing['abilities'] = ['removed/one'];
adminSeed('grant', $missing);
[$html, $x] = $render('applications');
$assert(
    $x
        ->query('//tr[@id="on-my-behalf-approval-' . $missing['id'] . '"]/td[contains(@class,"column-actions")]/p')
        ->item(0)->textContent === '1 no longer available',
    'A single missing ability uses the same translated count contract.',
);
$missing['abilities'] = [];
adminSeed('grant', $missing);
[$html, $x] = $render('applications');
$emptyCount = $x
    ->query('//tr[@id="on-my-behalf-approval-' . $missing['id'] . '"]/td[contains(@class,"column-actions")]')
    ->item(0);
$assert(
    $emptyCount->textContent === '0 abilities' && $x->query('./p', $emptyCount)->length === 0,
    'An intentionally empty approval is not an unavailable connection or a missing-ability warning.',
);
$state['ready'] = false;
[$html, $x] = $render('applications');
$assert(
    str_contains($html, 'Application access is currently unavailable for this account or website.')
        && $x->query('//tr[@data-on-my-behalf-approval]/td[contains(@class,"column-actions")]/p')->length === 0,
    'Incomplete website setup is explained once under Application, not repeated as missing abilities.',
);
$state['ready'] = true;
$state['ssl'] = false;
[$html, $x] = $render('applications');
$assert(
    str_contains($html, 'Application access is currently unavailable for this account or website.')
        && $x->query('//tr[@data-on-my-behalf-approval]/td[contains(@class,"column-actions")]/p')->length === 0,
    'Unsupported transport likewise does not turn approved abilities into a false unavailable count.',
);
$state['ssl'] = true;
unset(SelfServiceAdminDB::$rows['grant:' . $missing['id']]);

[$html, $x] = $render('actions', ['on_my_behalf_connection' => GRANT_C]);
$back = $x->query('//a[normalize-space(text())="Back to Applications"]')->item(0);
$assert(
    $query($back->getAttribute('href')) === [
        'page' => 'on-my-behalf-access',
        'user_id' => '7',
        'view' => 'applications',
    ],
    'Back to applications targets the canonical own-account list without browser-history or mutation intent.',
);
$assert(
    $x->query('//thead/tr/th[contains(@class,"column-status") and normalize-space(.)="Status"]')->length === 1
        && $x->query('//thead/tr/th[contains(@class,"column-applications")]')->length === 0,
    'The application editor shows current status rather than repeating the catalog approvals column.',
);
$headers = [];
// Core renders the checkbox header as a table cell, not a column heading.
foreach ($x->query('//thead/tr/*[@id]') as $header) {
    $headers[] = $header->getAttribute('id');
}
$assert(
    $headers === ['cb', 'title', 'type', 'status', 'description', 'category'],
    'The editor exposes complete native metadata, selection and saved Status.',
);
foreach ($x->query('//tr[@data-on-my-behalf-action]') as $row) {
    $primary = $title($x, $row->getAttribute('data-on-my-behalf-id'));
    $assert(
        $x->query(
            './/button[@data-on-my-behalf-row-operation="allow" or @data-on-my-behalf-row-operation="disallow"]',
            $primary,
        )->length === 1 && $x->query('./button[@class="toggle-row"]', $primary)->length === 1,
        'The editor keeps its distinct Allow/Disallow mutations and one native mobile disclosure beneath Title.',
    );
}
$assert(
    $x->query('//section[@id="on-my-behalf-panel-actions" and @aria-label="Application abilities"]')
        ->length === 1,
    'The editor has an accessible section name without a duplicate heading.',
);
update_user_meta(7, $legacyColumns, ['namespace', 'category']);
[, $x] = $render('actions', ['on_my_behalf_connection' => GRANT_C]);
$assert(
    $x->query('//thead/tr/th[@id="category" and contains(@class,"hidden")]')->length === 0
        && $x->query('//*[contains(@class,"column-namespace")]')->length === 0
        && $x->query('./p[@class="description on-my-behalf-ability-id"]', $title($x, 'on-my-behalf/get-posts'))->item(0)
            ->textContent === 'on-my-behalf/get-posts',
    'The editor keeps its own defaults and shows the full ID beneath Title.',
);
$assert(
    get_user_option($actionColumns) === false
        && get_user_option($legacyColumns) === ['namespace', 'category'],
    'The action editor neither copies nor rewrites Applications preferences.',
);
[, $x] = $render('abilities');
$assert(
    $x->query('//thead/tr/th[@id="category" and contains(@class,"hidden")]')->length === 0
        && get_user_option($abilityColumns) === false,
    'The catalog does not inherit Applications column preferences.',
);
unset($state['meta'][7][$legacyColumns]);

// Persist exactly what native Screen Options saves, cross views, and reopen each native preference.
[, $x] = $render('applications');
$saveColumns($x, ['registered']);
[, $x] = $render('abilities');
$catalogScreen = get_current_screen()->id;
$saveColumns($x, ['category']);
[, $x] = $render('applications');
$assert(
    get_current_screen()->id === 'profile_page_on-my-behalf-access'
        && get_user_option($legacyColumns) === ['registered']
        && get_user_option($abilityColumns) === ['category'],
    'Hiding Category in Abilities cannot replace the legacy Applications Registered preference.',
);
$assert(
    $catalogScreen === 'profile_page_on-my-behalf-access-abilities',
    'The catalog owns a separate native screen ID, including the pagenow column-save target.',
);
$assert(
    $x->query('//thead/tr/th[@id="registered" and contains(@class,"hidden")]')->length === 1,
    'Returning to Applications reopens its saved hidden column.',
);
[, $x] = $render('abilities');
$assert(
    $x->query('//thead/tr/th[@id="category" and contains(@class,"hidden")]')->length === 1,
    'Returning to Abilities reopens its independently saved Category preference.',
);
[, $x] = $render('actions', ['on_my_behalf_connection' => GRANT_C]);
$assert(
    get_current_screen()->id === 'profile_page_on-my-behalf-access-actions',
    'The application editor owns its own native screen rather than the catalog column set.',
);
$saveColumns($x, ['description']);
[, $x] = $render('abilities');
$assert(
    $x->query('//thead/tr/th[@id="category" and contains(@class,"hidden")]')->length === 1
        && $x->query('//thead/tr/th[@id="description" and not(contains(@class,"hidden"))]')->length === 1,
    'Saving editor columns cannot overwrite catalog columns.',
);
[, $x] = $render('actions', ['on_my_behalf_connection' => GRANT_A]);
$assert(
    $x->query('//thead/tr/th[@id="description" and contains(@class,"hidden")]')->length === 1
        && $x->query('//thead/tr/th[@id="category" and not(contains(@class,"hidden"))]')->length === 1
        && get_user_option($actionColumns) === ['description'],
    'Another approval reuses the editor native preference, not the catalog preference or a per-grant store.',
);
$saveColumns($x, []);
[, $x] = $render('abilities');
$saveColumns($x, []);
update_user_meta(7, $legacyColumns, ['namespace', 'category', 'description', 'registered']);
foreach (['abilities', 'actions'] as $view) {
    [, $x] = $render($view, ['on_my_behalf_connection' => GRANT_A]);
    $assert(
        $x->query('//thead/tr/th[contains(@class,"hidden")]')->length === 0,
        'An explicitly saved empty native preference never falls back to legacy hidden columns: ' . $view,
    );
}
$assert(
    get_user_option($abilityColumns) === []
        && get_user_option($actionColumns) === []
        && get_user_option($legacyColumns) === ['namespace', 'category', 'description', 'registered'],
    'Native empty preferences remain authoritative without resetting or migrating the old key.',
);
$assert(
    get_hidden_columns(WP_Screen::get('unrelated_page')) === [],
    'Plugin column settings do not supply defaults to unrelated screens.',
);
unset(
    $state['meta'][7][$legacyColumns],
    $state['meta'][7][$abilityColumns],
    $state['meta'][7][$actionColumns],
);

foreach (['abilities', 'applications', 'actions'] as $view) {
    [$html, $x] = $render($view, ['on_my_behalf_connection' => GRANT_A, 's' => '<Test> & café']);
    $subtitle = $x->query('//h1/following-sibling::span[@class="subtitle"]/strong')->item(0);
    $assert(
        $subtitle !== null
            && $subtitle->textContent === '& café'
            && !str_contains($html, '<Test>')
            && $x->query('//h1[contains(@class,"wp-heading-inline")]')->length === 1,
        'Native search subtitles use the actual validated search term and escape it beside the section heading.',
    );
}
[$html, $x] = $render('abilities', ['s' => ['not-a-search']]);
$assert(
    $x->query('//span[@class="subtitle"]')->length === 0,
    'Malformed search values do not create a subtitle.',
);

[$html, $x] = $render('actions', [
    'on_my_behalf_connection' => bin2hex(random_bytes(24)),
    'redirect_to' => 'https://evil.test',
    'action' => 'revoke',
]);
$assert(
    $x->query('//a[normalize-space(text())="Back to Applications"]')->length === 1
        && !str_contains($html, 'evil.test'),
    'Unavailable editor targets still have an explicit safe route back.',
);

SelfServiceAdminDB::$rows = array_filter(SelfServiceAdminDB::$rows, static function (array $row): bool {
    if ($row['kind'] !== 'grant') {
        return true;
    }
    $grant = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
    return !in_array($grant['id'], [GRANT_A, GRANT_B, GRANT_C], true);
});
[$html, $x] = $render();
$links = $x->query('//a[text()="Connection setup"]');
$assert(
    $links->length === 1
        && $x->query('//table//a[text()="Connection setup"]')->length === 0
        && $query($links->item(0)->getAttribute('href')) === [
            'page' => 'on-my-behalf-access',
            'user_id' => '7',
            'view' => 'setup',
        ],
    'Foreign, revoked, unsupported, unavailable-client and old-resource records cannot falsely offer an ' .
    'available approval; registration alone leads to Setup.',
);
$empty = adminGrant(bin2hex(random_bytes(24)));
$empty['abilities'] = [];
adminSeed('grant', $empty);
[$html, $x] = $render();
$choose = $x->query('.//a[text()="Choose an application"]', $title($x, 'on-my-behalf/get-posts'))->item(0);
$assert(
    $choose !== null && $choose->getAttribute('aria-label') === 'Choose an application for Get <posts>',
    'An available approval with zero abilities still offers the application chooser.',
);

SelfServiceAdminDB::$rows = $before;
SelfServiceAdminDB::$table = false;
[$html, $x] = $render();
$assert(
    $x->query('//tr[@data-on-my-behalf-action]')->length === count(OnMyBehalf\Utils\AbilityAccess::catalog())
        && $cell($x, 'on-my-behalf/get-posts')->textContent === 'Unavailable'
        && str_contains($html, 'Application approvals could not be loaded.'),
    'Missing expected storage cannot hide actions or falsely report no approvals.',
);
$assert(
    $x->query('.//div[@class="row-actions"]', $title($x, 'on-my-behalf/get-posts'))->length === 0
        && $x->query('.//button[@class="toggle-row"]', $title($x, 'on-my-behalf/get-posts'))->length === 1,
    'Unavailable approval context offers no invented row action while retaining native mobile disclosure.',
);
[$html, $x] = $render('applications');
$assert(
    str_contains($html, 'The database table for application connections is missing or inaccessible.')
        && !str_contains($html, 'No applications approved yet'),
    'The application list reports missing expected storage instead of an empty-success state.',
);
$state['ready'] = false;
[$html, $x] = $render();
$assert(
    $cell($x, 'on-my-behalf/get-posts')->firstChild->textContent === 'No approvals'
        && $x->query('//a[text()="Connection setup" and contains(@href,"view=setup")]')->length === 1
        && !str_contains($html, 'Application approvals could not be loaded.'),
    'A genuinely unconfigured site without a table still has a usable catalog and setup guidance.',
);
[$html, $x] = $render('applications');
$assert(
    $x->query('//table')->length === 0
        && $x->query('//*[@id="on-my-behalf-server-address"] | //button[@data-on-my-behalf-copy]')->length ===
            0
        && str_contains($html, 'No applications approved yet')
        && !str_contains($html, 'missing or inaccessible'),
    'An unconfigured installation shows blocked first-use guidance without creating storage.',
);
$state['ready'] = true;
SelfServiceAdminDB::$table = true;
SelfServiceAdminDB::$rows['grant:' . GRANT_A]['data'] = '{';
[$html, $x] = $render();
$assert(
    $x->query('//tr[@data-on-my-behalf-action]')->length === count(OnMyBehalf\Utils\AbilityAccess::catalog())
        && $cell($x, 'on-my-behalf/get-posts')->textContent === 'Unavailable',
    'Corrupt approval JSON produces unavailable context, not false empty state or a lost catalog.',
);
[$html, $x] = $render('applications');
$assert(
    str_contains($html, 'Saved application connection data is invalid')
        && !str_contains($html, 'No applications approved yet'),
    'The application list keeps corrupt-record failures visible rather than rendering an empty table.',
);
SelfServiceAdminDB::$rows = $before;
$reads = SelfServiceAdminDB::$reads;
try {
    Approvals::readOwnGrants(new Store(), 8);
    throw new RuntimeException('Expected current-account restriction.');
} catch (InvalidArgumentException) {
    $assert(
        SelfServiceAdminDB::$reads === $reads,
        'A foreign-account collection is rejected before reading its records.',
    );
}
$assert(
    SelfServiceAdminDB::$writes === $writes && SelfServiceAdminDB::$rows === $before,
    'All rendering, filters and defaults leave authority records byte-for-byte unchanged.',
);
\OnMyBehalf\Tests\report(sprintf("Success: %d isolated application-column/navigation assertions passed.\n", $count));
