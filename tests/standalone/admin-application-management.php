<?php

/** Native selection/confirmation, stored registration dates and exact-set bulk revocation. No live site. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';

require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\Admin\Applications;
use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\Features\AgentInstructions;
use OnMyBehalf\OAuth\Server;

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$dom = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($doc);
};
$render = static function (array $post = [], array $query = []) use ($dom): array {
    $getArgs = ['page' => 'on-my-behalf-access', 'view' => 'applications', 'user_id' => '7'] + $query;
    $formFields = $post;
    $_GET = $getArgs;
    $_POST = $formFields;
    $_REQUEST = array_merge($getArgs, $formFields);
    $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
    $page = new McpAccess();
    $page->menu();
    $page->load();
    ob_start();
    $page->page();
    $html = ob_get_clean();
    return [$html, $dom($html)];
};
$payload = static function (DOMXPath $x): array {
    $pairs = [];
    foreach ($x->query('//form[@id="on-my-behalf-revoke-confirmation"]/input') as $input) {
        $pairs[] =
            rawurlencode($input->getAttribute('name')) . '=' . rawurlencode($input->getAttribute('value'));
    }
    parse_str(implode('&', $pairs), $post);
    return $post;
};
$save = static function (array $post): AdminRedirect|AdminFailure {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $post;
    try {
        (new Applications())->saveConnections();
    } catch (AdminRedirect | AdminFailure $result) {
        return $result;
    }
    throw new RuntimeException('Expected a bounded result.');
};

$client = json_decode(SelfServiceAdminDB::$rows['client:client-a']['data'], true, 512, JSON_THROW_ON_ERROR);
$client['issued_at'] = 1700000000;
adminSeed('client', $client);
$client['id'] = 'client-b';
$client['name'] = 'Research <Helper>';
$client['issued_at'] = 1800000000;
adminSeed('client', $client);
$extra = adminGrant(GRANT_C);
$extra['client_id'] = 'client-b';
$extra['retained_native_field'] = ['keep' => true];
adminSeed('grant', $extra);
$legacy = adminGrant(str_repeat('d', 48));
$legacy['policy'] = 'unsupported';
adminSeed('grant', $legacy);
$baseline = SelfServiceAdminDB::$rows;
$methodBulk = [
    'user_id' => '7',
    'view' => 'applications',
    'on_my_behalf_connections_form' => 'bulk',
    'bulk_action' => '1',
    'action' => 'revoke',
    'on_my_behalf_selected_approvals' => [GRANT_A],
    '_wpnonce' => wp_create_nonce('bulk-on-my-behalf-approvals'),
];
$methodFinal = [
    'user_id' => '7',
    'on_my_behalf_connections_form' => '1',
    'on_my_behalf_connections_nonce' => wp_create_nonce('on_my_behalf_connections_7_' . GRANT_A),
    'on_my_behalf_connections' => [GRANT_A => ['present' => '1', 'revoke' => '1']],
];
$methodWrites = SelfServiceAdminDB::$writes;
foreach ([' POST', 'POST ', "\tPOST", 'PO\\ST', 'PO<b>ST', '<b>POST</b>', 'post', 'GET', '', null, []] as $method) {
    foreach (
        ['prepareBulkRevocation' => $methodBulk, 'saveConnections' => $methodFinal] as $handler => $post
    ) {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $post;
        $_REQUEST = $post;
        try {
            if ($handler === 'prepareBulkRevocation') {
                (new Applications())->prepareBulkRevocation($post);
            } else {
                (new Applications())->saveConnections();
            }
            throw new RuntimeException('Malformed method unexpectedly accepted.');
        } catch (AdminFailure $failure) {
            $assert(
                $failure->status === 405
                    && SelfServiceAdminDB::$rows === $baseline
                    && SelfServiceAdminDB::$writes === $methodWrites,
                'Only an exact POST can prepare or confirm a revocation; malformed methods never write.',
            );
        }
    }
}
[$html, $x] = $render([], ['orderby' => 'registered', 'order' => 'desc']);
$connectId = OnMyBehalf\Admin\Settings::CONNECTION_GUIDE_ID;
$assert(
    $x->query('//a[@class="page-title-action"]')->length === 0
        && $x->query('//nav/a[contains(@href,"view=setup") and .="Setup"]')->length === 1
        && $x->query('//section[@class="card on-my-behalf-connection-card"] | //button[@data-on-my-behalf-copy]')
            ->length === 0,
    'Populated Applications uses the Setup tab, not a duplicate header button or connection card.',
);
$unreadable = adminBundleFromOtherSalt();
$state['option_overrides'][OnMyBehalf\OAuth\Runtime::KEY_OPTION] = $unreadable;
$optionReads = SelfServiceAdminDB::$optionReads;
[, $blockedList] = $render();
$assert(
    $blockedList->query('//nav/a[contains(@href,"view=setup") and .="Setup"]')->length === 1
        && $blockedList->query('//a[text()="Revoke"]')->length > 0
        && SelfServiceAdminDB::$optionReads === $optionReads,
    'Setup remains navigable and existing approvals stay revocable without verifying credentials on Applications.',
);
unset($state['option_overrides'][OnMyBehalf\OAuth\Runtime::KEY_OPTION]);
SelfServiceAdminDB::$rows = array_intersect_key(
    $baseline,
    array_flip(['client:client-a', 'grant:' . FOREIGN_GRANT]),
);
$emptyRows = SelfServiceAdminDB::$rows;
[, $empty] = $render();
$card = $empty
    ->query(
        '//section[@class="card on-my-behalf-connection-card"]/h2[@id="' .
            $connectId .
            '" and .="Connect your first application"]/..',
    )
    ->item(0);
$assert(
    $card !== null && $empty->query('//table | //form')->length === 0,
    'First use replaces the empty list and filters with the same connection card as Setup, with a first-use heading.',
);
$address = $empty
    ->query('.//input[@id="on-my-behalf-server-address" and @readonly and not(@name)]', $card)
    ->item(0);
$prompt = $empty
    ->query(
        './details[summary[.="View setup instructions"]]/textarea[@id="on-my-behalf-agent-instructions" and @readonly]',
        $card,
    )
    ->item(0);
$assert(
    $address?->getAttribute('value') === Server::resource()
        && str_contains($prompt?->textContent ?? '', AgentInstructions::url())
        && $empty->query('.//button[@data-on-my-behalf-copy and @hidden]', $card)->length === 2,
    'The first-use card offers the real prompt and address as selectable fields; both copy controls are enhancements.',
);
$state['option_overrides'][OnMyBehalf\OAuth\Runtime::KEY_OPTION] = $unreadable;
[$blocked, $blockedDom] = $render();
$assert(
    str_contains(
        $blocked,
        'Ask a website administrator to check application connections.',
    )
        && $blockedDom->query(
            '//section[@class="card on-my-behalf-connection-card"] | //button[@data-on-my-behalf-copy]',
        )->length === 0,
    'An unreadable saved identity replaces the connection card with role-appropriate setup guidance.',
);
unset($state['option_overrides'][OnMyBehalf\OAuth\Runtime::KEY_OPTION]);
foreach (
    [
        ['ready', false, 'Ask a website administrator to check application connections.'],
        ['ssl', false, 'Applications need an HTTPS website address.'],
        ['multisite', true, 'Application connections are not available on WordPress Multisite.'],
    ] as [$key, $value, $guidance]
) {
    $previous = $state;
    $state[$key] = $value;
    [$blocked, $blockedDom] = $render();
    $assert(
        str_contains($blocked, $guidance)
            && $blockedDom->query(
                '//a[@class="page-title-action"] | //section[@class="card on-my-behalf-connection-card"] | ' .
                '//button[@data-on-my-behalf-copy]',
            )->length === 0,
        'Existing readiness guidance remains visible; no connection is offered when blocked by ' . $key . '.',
    );
    $state = $previous;
}
$previous = $state;
$state['ready'] = false;
$state['manage_options'] = true;
$state['view_site_health_checks'] = true;
[, $blockedDom] = $render();
$assert(
    $blockedDom->query('//a[text()="Check application connections in Tools → Site Health."]')
        ->item(0)?->getAttribute('href') === admin_url('site-health.php'),
    'An administrator gets the native Site Health link when setup is blocked.',
);
$state = $previous;
add_filter('OnMyBehalf/isMcpAccessAvailableForUser', static fn(): bool => false);
[$blocked, $blockedDom] = $render();
$assert(
    str_contains(
        $blocked,
        'Your account cannot connect applications. Ask a website administrator for help.',
    )
        && $blockedDom->query(
            '//section[@class="card on-my-behalf-connection-card"] | //button[@data-on-my-behalf-copy] | ' .
            '//a[@class="page-title-action"]',
        )->length === 0,
    'An ineligible account is not invited to connect.',
);
$state = $previous;
SelfServiceAdminDB::$table = false;
[$blocked, $blockedDom] = $render();
$assert(
    str_contains($blocked, 'The database table for application connections is missing or inaccessible.')
        && $blockedDom->query('//*[@id="' . $connectId . '"]')->length === 0,
    'Unreadable storage is not mistaken for an empty account.',
);
SelfServiceAdminDB::$table = true;
$assert(
    SelfServiceAdminDB::$rows === $emptyRows && SelfServiceAdminDB::$writes === $methodWrites,
    'The connection guidance reads but never initializes or changes application data.',
);
SelfServiceAdminDB::$rows = $baseline;
$optionReads = SelfServiceAdminDB::$optionReads;
$assert(
    $x->query('//thead/tr/*')->length === 4,
    'Native selection accompanies Application, Approved abilities and Registered.',
);
$assert(
    $x->query('//tr[@data-on-my-behalf-approval]//input[@name="on_my_behalf_selected_approvals[]"]')
        ->length === 3,
    'Only own supported approvals have selectable checkboxes.',
);
$assert(
    $x->query('//select[@name="action" or @name="action2"]/option[@value="revoke"]')->length === 2,
    'Native top and bottom bulk menus offer Revoke.',
);
$assert(
    $x->query('//form[@id="on-my-behalf-approvals-search" and @method="post"]/input[@name="_wpnonce"]')
        ->length === 1,
    'Core supplies the bulk nonce in the native POST form.',
);
$assert(
    $x
        ->query('//tr[@data-on-my-behalf-approval]')
        ->item(0)
        ->getElementsByTagName('input')
        ->item(0)
        ->getAttribute('value') === GRANT_C,
    'Registered sorting uses stored client registration time.',
);
$assert(
    str_contains($html, gmdate('Y-m-d H:i', 1800000000)) && !str_contains($html, '>Last used<'),
    'Registration is formatted with native site date/time options, not described as activity.',
);
$assert(
    $x->query('//form[@id="on-my-behalf-revoke-confirmation"]')->length === 0
        && $x->query('//div[@class="row-actions"]//a[text()="Revoke"]')->length === 3,
    'List shows navigational Revoke links, not mutation controls.',
);
unset($client['issued_at']);
adminSeed('client', $client);
[$html, $x] = $render();
$assert(
    $x->query(
        '//tr[@data-on-my-behalf-approval]/td[contains(@class,"column-registered") and text()="Unknown"]',
    )->length === 1,
    'Missing registration time is Unknown, never a made-up approval or last-use date.',
);
SelfServiceAdminDB::$rows = $baseline;
$bulk = [
    'view' => 'applications',
    'user_id' => '7',
    'on_my_behalf_connections_form' => 'bulk',
    '_wpnonce' => wp_create_nonce('bulk-on-my-behalf-approvals'),
    'action' => 'revoke',
    'action2' => '-1',
    'bulk_action' => 'Apply',
    'on_my_behalf_selected_approvals' => [GRANT_A, GRANT_C],
    'orderby' => 'registered',
    'order' => 'desc',
];
[$html, $x] = $render($bulk);
$assert(
    SelfServiceAdminDB::$writes === 0 && SelfServiceAdminDB::$rows === $baseline,
    'Apply prepares confirmation without revoking or rewriting any record.',
);
$assert(
    $x->query('//form[@id="on-my-behalf-revoke-confirmation"]')->length === 1
        && $x->query('//table')->length === 0,
    'Confirmation replaces the table instead of duplicating it or exposing another operation.',
);
$assert(
    $x->query('//h1[text()="Revoke these application approvals?"]')->length === 1
        && $x->query('//nav | //a[text()="Back to Applications"]')->length === 0
        && $x->query('//a[text()="Cancel"]')->length === 1
        && get_current_screen()->get_options() === [],
    'Bulk revocation has one task heading and one way back, without list navigation or Screen Options.',
);
$assert(
    $x->query('//a[@href="#' . $connectId . '"] | //h2[@id="' . $connectId . '"]')->length === 0,
    'Connection guidance is hidden while confirming revocation.',
);
$assert(
    $x->query('//li/p/code[text()="' . GRANT_A . '" or text()="' . GRANT_C . '"]')->length === 2
        && !str_contains($html, '<Helper>'),
    'The exact selected approvals are identifiable, with escaped names and complete references.',
);
$confirm = $payload($x);
$assert(
    array_keys($confirm['on_my_behalf_connections']) === [GRANT_A, GRANT_C],
    'Final form contains exactly the selected targets.',
);
$assert(
    str_contains($x->query('//a[text()="Cancel"]')->item(0)->getAttribute('href'), 'orderby=registered'),
    'Cancel preserves bounded navigation and makes no write.',
);
$changed = $confirm;
$changed['on_my_behalf_connections'][GRANT_B] = ['present' => '1', 'revoke' => '1'];
$result = $save($changed);
$assert(
    $result instanceof AdminFailure && $result->status === 403 && SelfServiceAdminDB::$writes === 0,
    'The confirmed target-set nonce cannot authorize an expanded selection.',
);
$changed = $confirm;
$changed['on_my_behalf_connections'][GRANT_C]['unrelated'] = '1';
$storesBefore = SelfServiceAdminDB::$constructions;
$result = $save($changed);
$assert(
    $result instanceof AdminFailure
        && $result->status === 400
        && str_contains($result->getMessage(), 'No changes were made')
        && SelfServiceAdminDB::$constructions === $storesBefore
        && SelfServiceAdminDB::$rows === $baseline,
    'Even with the exact target nonce, Admin rejects unexpected operation fields before calling storage.',
);
$foreign = $extra;
$foreign['user_id'] = 8;
adminSeed('grant', $foreign);
$before = SelfServiceAdminDB::$rows;
$result = $save($confirm);
$assert(
    $result instanceof AdminFailure
        && str_contains($result->getMessage(), 'No changes were made')
        && SelfServiceAdminDB::$writes === 0
        && SelfServiceAdminDB::$rows === $before,
    'Fresh ownership of every selected approval is checked before the first write, with a known rejection ' .
    'rather than uncertainty.',
);
SelfServiceAdminDB::$rows = $baseline;
$bottom = $bulk;
$bottom['action'] = '-1';
$bottom['action2'] = 'revoke';
[$html, $x] = $render($bottom);
$assert(
    $x->query('//form[@id="on-my-behalf-revoke-confirmation"]')->length === 1
        && SelfServiceAdminDB::$writes === 0,
    'Bottom Apply works without JavaScript synchronizing the native selectors.',
);
$single = $bulk;
$single['on_my_behalf_selected_approvals'] = [GRANT_A];
[$html, $x] = $render($single);
$singleConfirm = $payload($x);
$assert(
    $singleConfirm['on_my_behalf_connections_nonce'] ===
        wp_create_nonce('on_my_behalf_connections_7_' . GRANT_A)
        && str_contains($html, 'Revoke approval for Editorial &lt;Studio&gt;?'),
    'One selected approval keeps the existing single-target nonce and singular confirmation.',
);
foreach ([[], array_fill(0, 129, GRANT_A)] as $ids) {
    $invalid = $bulk;
    $invalid['on_my_behalf_selected_approvals'] = $ids;
    try {
        $render($invalid);
        throw new RuntimeException('Invalid selection accepted.');
    } catch (AdminFailure $error) {
        $assert(
            $error->status === 400
                && SelfServiceAdminDB::$writes === 0
                && SelfServiceAdminDB::$rows === $baseline,
            'Empty and oversized selections are rejected without writes.',
        );
    }
}
foreach ([[GRANT_A, GRANT_A], [GRANT_A, FOREIGN_GRANT], [GRANT_A, $legacy['id']], [GRANT_A, [GRANT_C]]] as $ids) {
    [, $problem] = $render(
        array_replace($bulk, ['on_my_behalf_selected_approvals' => $ids, 's' => 'Editorial']),
    );
    $back = $problem->query('//a[text()="Back to Applications"]')->item(0);
    $assert(
        $problem->query('//form | //table')->length === 0
            && $back !== null
            && str_contains($back->getAttribute('href'), 's=Editorial')
            && SelfServiceAdminDB::$writes === 0
            && SelfServiceAdminDB::$rows === $baseline,
        'Duplicate, foreign, unsupported and malformed targets show no confirmation form and leave a safe ' .
        'read-only return.',
    );
}
$navigation = $bulk;
unset($navigation['bulk_action'], $navigation['_wpnonce']);
$navigation['filter_action'] = 'Filter';
$navigation['redirect_to'] = 'https://foreign.example';
try {
    $render($navigation);
    throw new RuntimeException('Expected read-only navigation redirect.');
} catch (AdminRedirect $result) {
    $assert(
        SelfServiceAdminDB::$writes === 0
            && !str_contains($result->url, 'foreign.example')
            && str_contains($result->url, 'view=applications'),
        'Filter/search ignores checked rows and selected operations and redirects only to bounded own-account ' .
        'GET navigation.',
    );
}
$invalid = $bulk;
$invalid['filter_action'] = 'Filter';
try {
    $render($invalid);
    throw new RuntimeException('Mixed intent accepted.');
} catch (AdminFailure $error) {
    $assert(
        $error->status === 400 && SelfServiceAdminDB::$writes === 0,
        'Conflicting navigation and bulk intent cannot mutate.',
    );
}
[$html, $x] = $render($bulk);
$confirm = $payload($x);
$writes = SelfServiceAdminDB::$writes;
SelfServiceAdminDB::$failReadBack = true;
SelfServiceAdminDB::$readBackAfter = $writes;
$result = $save($confirm);
$assert(
    $result instanceof AdminFailure
        && str_contains($result->getMessage(), 'could not be confirmed')
        && SelfServiceAdminDB::$writes === $writes + 1
        && SelfServiceAdminDB::$rows === $baseline,
    'A post-write read-back failure reports uncertainty and stops after the first attempted write, without ' .
    'replaying the transaction.',
);
SelfServiceAdminDB::$failReadBack = false;
SelfServiceAdminDB::$readBackAfter = PHP_INT_MAX;

// Single-row revocation reuses the same exact-target confirmation and save handler.
$context = [
    's' => 'Editorial',
    'on_my_behalf_ability' => 'on-my-behalf/get-posts',
    'orderby' => 'registered',
    'order' => 'desc',
    'paged' => '2',
];
[, $x] = $render([], array_replace($context, ['paged' => '1']));
$revoke = $x->query('//a[text()="Revoke"]')->item(0);
parse_str((string) wp_parse_url($revoke->getAttribute('href'), PHP_URL_QUERY), $reviewArgs);
$assert(
    wp_parse_url($revoke->getAttribute('href'), PHP_URL_FRAGMENT) === 'on-my-behalf-page-heading'
        && $reviewArgs['on_my_behalf_connection'] === GRANT_A,
    'The native row link identifies the exact review and targets its focusable heading.',
);
[, $x] = $render(
    [],
    $context + [
        'on_my_behalf_connection' => GRANT_A,
        'on_my_behalf_view' => 'revoke',
        'redirect_to' => 'https://foreign.example',
    ],
);
$single = $payload($x);
$assert(
    $single['on_my_behalf_connections_nonce'] === wp_create_nonce('on_my_behalf_connections_7_' . GRANT_A)
        && array_keys($single['on_my_behalf_connections']) === [GRANT_A],
    'The native review GET generates only the intended target-bound form.',
);
$assert(
    $x->query('//h1[text()="Revoke approval for Editorial <Studio>?"]')->length === 1
        && $x->query(
            '//nav | //a[text()="Back to Applications"] | //ul[contains(@class,"on-my-behalf-review-list")]/li/strong',
        )->length === 0
        && $x->query('//a[text()="Cancel"]')->length === 1
        && get_current_screen()->get_options() === [],
    'Single revocation names the app once in the task heading and keeps Cancel as its only return link.',
);
$assert(
    $x->query('//table')->length === 0
        && $x->query('//li/p/code[text()="' . GRANT_A . '"]')->length === 1
        && str_contains($x->document->textContent, 'Work already running may finish')
        && str_contains(
            $x->document->textContent,
            'This approval will no longer give the application access to your account.',
        )
        && str_contains($x->document->textContent, 'Completed edits are not undone.'),
    'Single review replaces the table with the exact approval and consequences.',
);
parse_str(
    (string) wp_parse_url($x->query('//a[text()="Cancel"]')->item(0)->getAttribute('href'), PHP_URL_QUERY),
    $cancel,
);
$assert(
    $cancel == ['page' => 'on-my-behalf-access', 'user_id' => '7', 'view' => 'applications'] + $context
        && SelfServiceAdminDB::$rows === $baseline,
    'Review and Cancel are read-only and preserve search, approved-ability filter, sort and pagination, not ' .
    'arbitrary URLs.',
);
[, $missing] = $render(
    [],
    [
        'on_my_behalf_connection' => bin2hex(random_bytes(24)),
        'on_my_behalf_view' => 'revoke',
        's' => 'Editorial',
        'redirect_to' => 'https://foreign.example',
    ],
);
$back = $missing->query('//a[text()="Back to Applications"]');
$assert(
    $missing->query('//h1[text()="Revoke approval"]')->length === 1
        && $missing->query('//nav | //form | //a[text()="Cancel"]')->length === 0
        && $back->length === 1,
    'An unavailable approval has one way back and no revocation action.',
);
parse_str((string) wp_parse_url($back->item(0)->getAttribute('href'), PHP_URL_QUERY), $backArgs);
$assert(
    $backArgs === [
        'page' => 'on-my-behalf-access',
        'user_id' => '7',
        'view' => 'applications',
        's' => 'Editorial',
    ] && SelfServiceAdminDB::$rows === $baseline,
    'The unavailable task returns only to the same own-account filtered list without changing anything.',
);
$single['on_my_behalf_connections'] = [GRANT_B => ['present' => '1', 'revoke' => '1']];
$writes = SelfServiceAdminDB::$writes;
$result = $save($single);
$assert(
    $result instanceof AdminFailure
        && $result->status === 403
        && SelfServiceAdminDB::$writes === $writes
        && SelfServiceAdminDB::$rows === $baseline,
    'A nonce for the first approval cannot revoke the second, even for the same account.',
);
$single['on_my_behalf_connections'] = [GRANT_A => ['present' => '1', 'revoke' => '1']];
SelfServiceAdminDB::$failWrite = true;
$result = $save($single);
SelfServiceAdminDB::$failWrite = false;
$assert(
    $result instanceof AdminFailure
        && $result->status === 400
        && str_contains($result->getMessage(), 'could not be confirmed')
        && !str_contains($result->getMessage(), 'No changes were made'),
    'Attempted single revocation reports uncertainty, never a pre-write rejection or rollback promise.',
);
$reload = $dom($result->getMessage())->query('//a')->item(0);
parse_str((string) wp_parse_url($reload->getAttribute('href'), PHP_URL_QUERY), $args);
$assert(
    $args === ['page' => 'on-my-behalf-access', 'user_id' => '7', 'view' => 'applications'],
    'Uncertain revocation returns directly to the approvals that must be inspected.',
);
$assert(
    SelfServiceAdminDB::$writes === $writes + 1 && SelfServiceAdminDB::$rows === $baseline,
    'A failed single revoke is attempted exactly once, with both approvals unchanged in the simulated transaction.',
);
$retained = adminGrant(str_repeat('0', 48));
adminSeed('grant', $retained);
[, $x] = $render([], ['on_my_behalf_connection' => $retained['id'], 'on_my_behalf_view' => 'revoke']);
$result = $save($payload($x));
$assert(
    $result instanceof AdminRedirect
        && json_decode(SelfServiceAdminDB::$rows['grant:' . $retained['id']]['data'], true) ===
            array_replace($retained, ['revoked' => true]),
    'A digits-only approval ID remains an exact string through confirmation and revocation.',
);
$assert(
    SelfServiceAdminDB::$optionReads === $optionReads,
    'Listing populated approvals, confirming and revoking never verify OAuth keys.',
);
\OnMyBehalf\Tests\report(
    'Application management checks passed (' . $count . " assertions). No live WordPress or Pi.\n",
);
