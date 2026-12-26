<?php

/** Standalone self-service admin rendering, ownership and application-bound mutation checks. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Admin\McpAccess;
require __DIR__ . '/../support/admin-access-fixture.php';
require __DIR__ . '/../support/admin-approval-capabilities-fixture.php';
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
$query = static function (string $url): array {
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $args);
    return $args;
};
$render = static function (string $view = 'applications', array $query = []): string {
    $getArgs = array_replace(['page' => 'on-my-behalf-access', 'user_id' => '7'], $query);
    if ($view !== '') {
        $getArgs['view'] = $view;
    }
    if ($view === 'actions') {
        $getArgs += ['on_my_behalf_connection' => GRANT_A];
    }
    $_GET = $getArgs;
    $_REQUEST = $getArgs;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $ui = new McpAccess();
    $ui->menu();
    $ui->load();
    ob_start();
    $ui->page();
    return ob_get_clean();
};
$valid = [
    'user_id' => '7',
    'on_my_behalf_connection' => GRANT_A,
    'on_my_behalf_access_form' => 'actions',
    'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . GRANT_A),
    'on_my_behalf_apply' => '1',
    'action' => 'allow',
    'on_my_behalf_selected_actions' => ['on-my-behalf/update-post'],
];
$update = static function (array $post, string $method = 'POST'): array|WP_Error {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = $post;
    $_REQUEST = $post;
    return (new ReflectionMethod(McpAccess::class, 'updateAccess'))->invoke(new McpAccess(), $post);
};
if (($argv[1] ?? '') === '--page-post') {
    if (($argv[3] ?? '') === 'demoted') {
        $state['required_capabilities']['on-my-behalf/get-posts'] = ['edit_posts'];
    }
    $GLOBALS['redirect_exit'] = true;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $formFields = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $_GET = [
        'page' => 'on-my-behalf-access',
        'user_id' => '7',
        'view' => 'actions',
        'on_my_behalf_connection' => GRANT_A,
    ];
    $_POST = $formFields;
    $_REQUEST = $formFields;
    $page = new McpAccess();
    $page->menu();
    $page->load();
    exit(1);
}
$settings = new OnMyBehalf\Admin\Settings();
$pluginLinks = [
    'deactivate' => '<a href="plugins.php?action=deactivate">Deactivate</a>',
    'delete' => '<a href="plugins.php?action=delete">Delete</a>',
];
$state['network'] = true;
$assert(
    $settings->pluginActionLinks($pluginLinks) === $pluginLinks,
    'Network administration gets no unsupported personal Settings destination.',
);
$state['network'] = false;
$state['read'] = false;
$assert(
    $settings->pluginActionLinks($pluginLinks) === $pluginLinks,
    'No Settings link is exposed without native personal read authority.',
);
$state['read'] = true;
$ui = new McpAccess();
$ui->menu();
$assert(
    !isset($state['hooks']['user_row_actions'])
        && !isset($state['hooks']['wp_ajax_nopriv_on_my_behalf_action'])
        && !isset($state['hooks']['wp_ajax_on_my_behalf_action']),
    'Own-account menu has no other-user management or custom AJAX route.',
);
$writes = SelfServiceAdminDB::$writes;
$render();
$assert(
    SelfServiceAdminDB::$writes === $writes
        && !class_exists(OnMyBehalf\OAuth\Secrets::class, false)
        && !class_exists(OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\AuthorizationServer::class, false),
    'Rendering never initializes OAuth, reads keys or mutates policy.',
);

// Retain the saved-state and boundary checks; the native suite verifies the regular editor markup.
$actions = $render('actions');
$ax = $dom($actions);
foreach ($ax->query('//tr[@data-on-my-behalf-action]') as $row) {
    $id = $row->getAttribute('data-on-my-behalf-id');
    $saved = $id === 'on-my-behalf/get-posts' ? ['allowed', 'Allowed'] : ['not-allowed', 'Not approved'];
    $labels = $ax->query('.//*[@data-on-my-behalf-action-status="' . $saved[0] . '"]', $row);
    $assert($labels->length === 2, 'The desktop and mobile status expose the same saved state.');
    foreach ($labels as $label) {
        $assert(
            $label->textContent === $saved[1]
                && !$label->hasAttribute('role')
                && !$label->hasAttribute('tabindex'),
            'Saved status remains labeled, noninteractive text.',
        );
    }
}
$rowButtons = $ax->query('//tr[@data-on-my-behalf-action]//button[@data-on-my-behalf-row-operation]');
$assert(
    $rowButtons->length === count(AbilityAccess::catalog()),
    'Each editable row has an explicit operation.',
);
foreach ($rowButtons as $button) {
    $id = $ax->query('ancestor::tr', $button)->item(0)->getAttribute('data-on-my-behalf-id');
    $operation = $id === 'on-my-behalf/get-posts' ? 'disallow' : 'allow';
    $form = $ax
        ->query(
            '//form[@id="' .
                $button->getAttribute('form') .
                '" and @method="post" and @data-on-my-behalf-row-form]',
        )
        ->item(0);
    $assert(
        $form !== null
            && $button->getAttribute('name') === 'action'
            && $button->getAttribute('value') === $operation,
        'Row buttons submit the explicit inverse operation through their own POST forms.',
    );
    $assert(
        $ax->query('.//input[@name="on_my_behalf_connection" and @value="' . GRANT_A . '"]', $form)->length === 1
            && $ax->query(
                './/input[@name="on_my_behalf_access_nonce" and @value="' .
                    wp_create_nonce('on_my_behalf_application_7_' . GRANT_A) . '"]',
                $form,
            )->length === 1,
        'Every row carries the exact application-bound nonce and ID.',
    );
    $selected = $ax->query('./input[@name="on_my_behalf_selected_actions[]" and @type="hidden"]', $form);
    $assert(
        $selected->length === 1 && $selected->item(0)->getAttribute('value') === $id,
        'A row form submits only its own ability, independent of checked bulk rows.',
    );
}
$assert(
    str_contains($ax->document->textContent, 'lets the application use it as you')
        && str_contains($ax->document->textContent, 'including to site settings'),
    'Manage access explains what expanding an existing approval can delegate.',
);
$assert(
    !str_contains($actions, 'on-my-behalf/get-post-lock') && !str_contains($actions, 'mcp-adapter/'),
    'Private and infrastructure abilities never become selectable.',
);
foreach ($ax->query('//ul[@class="subsubsub"]//a | //thead//a') as $link) {
    $args = $query($link->getAttribute('href'));
    $assert(
        $args['view'] === 'actions'
            && $args['on_my_behalf_connection'] === GRANT_A
            && $args['user_id'] === '7',
        'Native list navigation remains bound to this application.',
    );
}
$remove = array_replace($valid, [
    'action' => 'disallow',
    'on_my_behalf_selected_actions' => ['on-my-behalf/get-posts'],
]);
adminSeed('grant', adminGrant(GRANT_A, 7, ['retired/unavailable', 'on-my-behalf/update-post']));
foreach (
    [
        ['user_id' => '8'],
        ['user_id' => ['7']],
        ['on_my_behalf_connection' => null],
        ['on_my_behalf_connection' => [GRANT_A]],
        [
            'on_my_behalf_connection' => FOREIGN_GRANT,
            'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . FOREIGN_GRANT),
        ],
        ['on_my_behalf_access_nonce' => 'wrong'],
        ['on_my_behalf_access_nonce' => [$valid['on_my_behalf_access_nonce']]],
        ['on_my_behalf_access_nonce' => $valid['on_my_behalf_access_nonce'] . ' '],
        ['on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . GRANT_B)],
        ['on_my_behalf_access_form' => 'connections'],
        ['on_my_behalf_access_enabled' => '1'],
        ['on_my_behalf_selected_actions' => null],
        ['on_my_behalf_selected_actions' => 'on-my-behalf/get-posts'],
        ['on_my_behalf_selected_actions' => []],
        ['on_my_behalf_selected_actions' => [['on-my-behalf/get-posts']]],
        ['on_my_behalf_selected_actions' => ['x' => 'on-my-behalf/get-posts']],
        ['on_my_behalf_selected_actions' => ['on-my-behalf/get-posts', 'on-my-behalf/get-posts']],
        ['on_my_behalf_selected_actions' => ['on-my-behalf/get-post-lock']],
        ['on_my_behalf_selected_actions' => ['unknown/tool']],
        ['on_my_behalf_selected_actions' => ['on-my-behalf/get-posts', 'on-my-behalf/update-post']],
        ['action' => 'toggle'],
        ['action2' => 'disallow'],
        ['on_my_behalf_apply' => '0'],
        ['bulk_action' => 'Apply'],
        ['filter_action' => 'Filter'],
    ] as $invalid
) {
    $rows = SelfServiceAdminDB::$rows;
    $writes = SelfServiceAdminDB::$writes;
    $reply = $update(array_replace($valid, $invalid));
    $assert(
        is_wp_error($reply)
            && SelfServiceAdminDB::$rows === $rows
            && SelfServiceAdminDB::$writes === $writes
            && !str_contains($reply->get_error_message(), 'Private'),
        'Invalid target, intent, shape, selected IDs or conflicting operation fails before writes.',
    );
}
foreach (
    [
        'bad id', 'bad<id>', "bad\0id", "bad\nid", str_repeat('x', 129),
        str_repeat('a', 47), str_repeat('a', 49), strtoupper(GRANT_A), str_repeat('g', 48), GRANT_A . "\n",
    ] as $invalidId
) {
    $reply = $update(array_replace($valid, [
        'on_my_behalf_connection' => $invalidId,
        'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . $invalidId),
    ]));
    $assert(
        is_wp_error($reply) && $reply->get_error_data()['status'] === 403 && SelfServiceAdminDB::$writes === $writes,
        'Malformed approval IDs fail authorization rather than becoming storage lookups.',
    );
}
foreach (['GET', 'PUT', 'DELETE'] as $method) {
    $writes = SelfServiceAdminDB::$writes;
    $reply = $update($valid, $method);
    $assert(
        is_wp_error($reply)
            && $reply->get_error_data()['status'] === 403
            && SelfServiceAdminDB::$writes === $writes,
        'Only POST can authorize an action change.',
    );
}
$state['manage_options'] = true;
$state['edit_users'] = true;
$reply = $update(
    array_replace($valid, [
        'user_id' => '8',
        'on_my_behalf_connection' => FOREIGN_GRANT,
        'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_8_' . FOREIGN_GRANT),
    ]),
);
$assert(
    is_wp_error($reply) && $reply->get_error_data()['status'] === 403,
    'Even an administrator cannot consent for another account.',
);
$state['manage_options'] = false;
$state['edit_users'] = false;
foreach (['read', 'network'] as $flag) {
    $state[$flag] = $flag === 'network';
    $reply = $update($valid);
    $assert(
        is_wp_error($reply) && $reply->get_error_data()['status'] === 403,
        'Current native read and site context are required.',
    );
    $state[$flag] = $flag === 'read';
}
$beforeBlocked = SelfServiceAdminDB::$rows;
$beforeBlockedWrites = SelfServiceAdminDB::$writes;
$assert(
    $ax->query('//button[@data-on-my-behalf-row-operation="allow"]')->length > 0,
    'Readable credentials permit native Allow controls.',
);
$state['option_overrides'][OnMyBehalf\OAuth\Runtime::KEY_OPTION] = adminBundleFromOtherSalt();
$blocked = $dom($render('actions'));
$assert(
    $blocked->query(
        '//button[@data-on-my-behalf-row-operation="allow"] | //select[@name="action" or ' .
        '@name="action2"]/option[@value="allow"]',
    )->length === 0,
    'A published marker with unreadable credentials must not offer row or bulk Allow.',
);
$assert(
    str_contains(
        $blocked->document->textContent,
        'Ask a website administrator to check application connections.',
    ),
    'The blocked editor gives the account the same next step as Setup.',
);
$assert(
    $blocked->query('//button[@data-on-my-behalf-row-operation="disallow"]')->length > 0,
    'Unreadable credentials do not hide Disallow.',
);
$noBulk = $dom($render('actions', ['s' => 'on-my-behalf/get-posts']));
$assert(
    $noBulk->query('//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]')->length === 1
        && $noBulk->query('//table//input[@type="checkbox"]')->length === 0,
    'No select-all control is offered when the current results have no bulk action.',
);
$assert(
    SelfServiceAdminDB::$rows === $beforeBlocked && SelfServiceAdminDB::$writes === $beforeBlockedWrites,
    'Verifying the editor’s readiness does not mutate OAuth records.',
);
unset($state['option_overrides'][OnMyBehalf\OAuth\Runtime::KEY_OPTION]);
$state['ready'] = false;
$assert(is_wp_error($update($valid)), 'New authorizations fail closed when setup is unavailable.');
$assert(
    !is_wp_error($update(array_replace($remove, ['on_my_behalf_selected_actions' => ['on-my-behalf/update-post']]))),
    'Owner can still reduce saved access after setup becomes unavailable.',
);
$readsBeforeEditor = SelfServiceAdminDB::$rowReads;
$storesBeforeEditor = SelfServiceAdminDB::$constructions;
$unready = $dom($render('actions'));
$assert(
    $unready->query('//button[@data-on-my-behalf-row-operation="allow"]')->length === 0,
    'Unavailable setup offers no Allow row control.',
);
$assert(
    SelfServiceAdminDB::$rowReads === $readsBeforeEditor + 2
        && SelfServiceAdminDB::$constructions === $storesBeforeEditor + 1,
    'The editor uses the authorized grant and validated client from one Store without re-reading client data.',
);
$state['ready'] = true;
$rows = SelfServiceAdminDB::$rows;
$writes = SelfServiceAdminDB::$writes;
SelfServiceAdminDB::$failWrite = true;
$reply = $update($valid);
SelfServiceAdminDB::$failWrite = false;
$assert(
    is_wp_error($reply)
        && $reply->get_error_code() === 'on_my_behalf_uncertain'
        && !str_contains($reply->get_error_message(), 'Nothing was saved')
        && SelfServiceAdminDB::$writes === $writes + 1
        && SelfServiceAdminDB::$rows === $rows,
    'Attempted-write failure reports uncertainty without retrying or promising rollback.',
);
$writes = SelfServiceAdminDB::$writes;
SelfServiceAdminDB::$readBackAfter = $writes;
SelfServiceAdminDB::$failReadBack = true;
$reply = $update($valid);
SelfServiceAdminDB::$failReadBack = false;
$assert(
    is_wp_error($reply)
        && $reply->get_error_code() === 'on_my_behalf_uncertain'
        && SelfServiceAdminDB::$writes === $writes + 1
        && SelfServiceAdminDB::$rows === $rows,
    'Unconfirmed read-back blocks optimistic success and does not replay the write.',
);
$legacy = adminGrant(str_repeat('d', 48));
unset($legacy['policy']);
$legacy['expires'] = time() + 7200;
adminSeed('grant', $legacy);
$legacyPage = $dom($render('actions', ['on_my_behalf_connection' => $legacy['id']]));
$assert(
    $legacyPage->query('//table')->length === 0
        && $legacyPage->query('//form[@data-on-my-behalf-row-form]')->length === 0
        && str_contains($legacyPage->document->textContent, 'approval is unavailable'),
    'Unsupported old approval has no editing UI or compatibility mode.',
);
$reply = $update(
    array_replace($valid, [
        'on_my_behalf_connection' => $legacy['id'],
        'on_my_behalf_access_nonce' => wp_create_nonce('on_my_behalf_application_7_' . $legacy['id']),
    ]),
);
$assert(
    is_wp_error($reply) && json_decode(SelfServiceAdminDB::$rows['grant:' . $legacy['id']]['data'], true) === $legacy,
    'An old record cannot be edited or silently migrated.',
);
$unsupportedList = $dom($render());
$assert(
    $unsupportedList->query('//tr[@id="on-my-behalf-approval-' . $legacy['id'] . '"]')->length === 0
        && $unsupportedList->query('//tr[@id="on-my-behalf-approval-' . GRANT_A . '"]')->length === 1,
    'Unsupported records are not current approvals and do not hide valid owned records.',
);
$navigation = $valid;
unset($navigation['on_my_behalf_apply']);
$navigation['action'] = '-1';
$navigation['s'] = 'on-my-behalf/get-posts';
$navigation['filter_action'] = 'Filter';
$navigation['redirect_to'] = 'https://evil.test';
$command =
    escapeshellarg(PHP_BINARY) .
    ' ' .
    escapeshellarg(__FILE__) .
    ' --page-post ' .
    escapeshellarg(base64_encode(wp_json_encode($navigation)));
exec($command, $output, $code);
$nav = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
$assert(
    $code === 0
        && $nav['writes'] === 0
        && $query($nav['url']) === [
            'page' => 'on-my-behalf-access',
            'user_id' => '7',
            'view' => 'actions',
            'on_my_behalf_connection' => GRANT_A,
            's' => 'on-my-behalf/get-posts',
        ],
    'Ordinary filter POST redirects to bounded own-app GET without policy writes.',
);
$filtered = $remove + [
    'on_my_behalf_status' => 'allowed',
    'on_my_behalf_type' => 'tool',
    's' => 'on-my-behalf/get-posts',
    'redirect_to' => 'https://invalid.example',
];
$output = [];
$command =
    escapeshellarg(PHP_BINARY) .
    ' ' .
    escapeshellarg(__FILE__) .
    ' --page-post ' .
    escapeshellarg(base64_encode(wp_json_encode($filtered))) .
    ' demoted';
exec($command, $output, $code);
$saved = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
$args = $query($saved['url']);
$assert(
    $code === 0
        && $saved['writes'] === 1
        && $args['on_my_behalf_status'] === 'allowed'
        && $args['on_my_behalf_type'] === 'tool'
        && $args['s'] === 'on-my-behalf/get-posts'
        && !isset($args['redirect_to']),
    'No-JavaScript Disallow removes a saved unavailable ability and returns with validated filters, not an ' .
    'arbitrary URL.',
);
$records = SelfServiceAdminDB::$rows;
SelfServiceAdminDB::$rows = $saved['rows'];
$filteredPage = $dom($render('actions', $args));
SelfServiceAdminDB::$rows = $records;
$assert(
    $filteredPage->query('//tr[@class="no-items"]')->length === 1
        && $filteredPage->query('//a[@aria-current="page" and starts-with(normalize-space(.), "Approved") ]')
            ->length === 1,
    'Removing the final allowed ability leaves the active filtered view empty.',
);
$assert(
    $filteredPage->query('//*[@id="on-my-behalf-access-saved" and @role="status" and @tabindex="-1"]')
        ->length === 1,
    'The return fragment identifies the native success notice.',
);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = ['user_id' => '7', 'view' => 'actions'];
$_POST = $valid;
$_REQUEST = $valid;
SelfServiceAdminDB::$failWrite = true;
try {
    (new McpAccess())->load();
    throw new RuntimeException('Expected an uncertain native response.');
} catch (AdminFailure $failure) {
    $reload = $dom($failure->getMessage())->query('//a[text()="Reload and check saved access"]')->item(0);
    $assert(
        $reload !== null
            && $query($reload->getAttribute('href')) === [
                'page' => 'on-my-behalf-access',
                'user_id' => '7',
                'view' => 'actions',
                'on_my_behalf_connection' => GRANT_A,
            ],
        'Uncertain native save offers a read-only return to the exact approval.',
    );
} finally {
    SelfServiceAdminDB::$failWrite = false;
}
$original = SelfServiceAdminDB::$rows['grant:' . GRANT_A];
SelfServiceAdminDB::$rows['grant:' . GRANT_A]['data'] = '{invalid';
$badData = $render();
SelfServiceAdminDB::$rows['grant:' . GRANT_A] = $original;
$assert(
    str_contains($badData, 'Saved application connection data is invalid')
        && !str_contains($badData, 'No applications approved yet')
        && !str_contains($badData, '{invalid'),
    'Corrupt storage yields bounded read failure, not an empty list or raw record.',
);
$state['required_capabilities'] = [
    'on-my-behalf/get-posts' => ['edit_posts'],
    'on-my-behalf/flynt-content-guide' => ['edit_theme_options'],
];
$state['edit_posts'] = true;
$assert(
    AbilityAccess::allowedAbilities(7) === [
        'on-my-behalf/get-posts', 'on-my-behalf/update-post', 'wp/get-site-info', 'vendor/legacy-tool',
    ],
    'Only declared capability minima, not tool names or callback predictions, narrow a personal approval.',
);
$state['edit_posts'] = false;
adminSeed('grant', adminGrant(GRANT_A, 7, ['on-my-behalf/get-posts', 'retired/unavailable']));
$before = SelfServiceAdminDB::$rows;
$x = $dom($render('actions'));
$savedRow = $x->query('//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]')->item(0);
$assert(
    $savedRow !== null
        && $x->query(
            './/strong[@data-on-my-behalf-unavailable and text()="Unavailable"]' .
            '/following-sibling::span[@data-on-my-behalf-saved-approval and text()="Approval saved"]',
            $savedRow,
        )->length === 2,
    'The saved capability-gated row is marked unavailable in both desktop and mobile status.',
);
$assert(
    $x->query('.//button[@data-on-my-behalf-row-operation="disallow"]', $savedRow)->length === 1
        && $x->query(
            './/input[@type="checkbox"] | .//button[@data-on-my-behalf-row-operation="allow"]',
            $savedRow,
        )->length === 0,
    'Saved unavailable rows can be removed with an explicit row action and cannot join native bulk Allow.',
);
$assert(
    $x->query('//tr[@data-on-my-behalf-id="on-my-behalf/flynt-content-guide"]')->length === 0
        && $x->query('//option[@value="allow"]')->length === 2
        && $x->query('//input[@type="checkbox" and @value="on-my-behalf/update-post"]')->length === 1,
    'The editor keeps eligible bulk choices but does not offer unsaved unavailable abilities.',
);
$x = $dom($render('actions', ['on_my_behalf_status' => 'allowed']));
$assert(
    $x->query('//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]')->length === 1
        && $x->query('//form[@data-on-my-behalf-row-form]')->length === 1
        && $x->query('//option[@value="allow"]')->length === 0,
    'The saved view retains the no-JavaScript removal form and does not offer bulk Allow without eligible rows.',
);
$x = $dom($render('abilities', ['on_my_behalf_status' => 'all']));
$assert(
    $x->query('//tr[@data-on-my-behalf-id="on-my-behalf/flynt-content-guide"]')->length === 1
        && $x->query('//tr[@data-on-my-behalf-id="on-my-behalf/flynt-content-guide"]//a')->length === 0,
    'The general catalog still browses an unavailable unsaved ability without suggesting that the account can add it.',
);
$assert(
    $x->query('//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]//a[text()="Manage access"]')->length === 1,
    'The general catalog still links to existing saved access for a capability-gated ability.',
);
$x = $dom($render());
$summary = $x
    ->query('//tr[@id="on-my-behalf-approval-' . GRANT_A . '"]/td[contains(@class,"column-actions")]')
    ->item(0);
$assert(
    $summary->firstChild->textContent === '2 abilities'
        && $x->query(
            './p[text()="1 currently unavailable for this account"] | ./p[text()="1 no longer available"]',
            $summary,
        )->length === 2
        && SelfServiceAdminDB::$rows === $before,
    'Applications distinguishes account-specific unavailability from a missing provider without altering the ' .
    'saved approval.',
);
$bulk = array_replace($valid, [
    'bulk_action' => 'Apply',
    'on_my_behalf_selected_actions' => ['on-my-behalf/update-post', 'on-my-behalf/flynt-content-guide'],
]);
unset($bulk['on_my_behalf_apply']);
$writes = SelfServiceAdminDB::$writes;
foreach (
    [
        $bulk,
        array_replace($valid, ['on_my_behalf_selected_actions' => ['on-my-behalf/flynt-content-guide']]),
        array_replace($valid, ['on_my_behalf_selected_actions' => ['on-my-behalf/get-posts']]),
    ] as $unavailableAllow
) {
    $reply = $update($unavailableAllow);
    $assert(
        is_wp_error($reply)
            && $reply->get_error_code() === 'on_my_behalf_invalid'
            && SelfServiceAdminDB::$rows === $before
            && SelfServiceAdminDB::$writes === $writes,
        'An exact but currently unavailable ID rejects the entire row or bulk Allow without writing.',
    );
}
$reply = $update(
    array_replace($bulk, [
        'action' => '-1',
        'action2' => 'allow',
        'on_my_behalf_selected_actions' => ['on-my-behalf/update-post'],
    ]),
);
$assert(
    $reply['grant']['abilities'] === ['on-my-behalf/get-posts', 'retired/unavailable', 'on-my-behalf/update-post'],
    'Bulk Allow of an eligible ID does not prune previously saved unavailable IDs.',
);
$state['edit_posts'] = true;
$x = $dom($render('actions'));
$assert(
    $x->query('//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]//input[@type="checkbox"]')->length === 1
        && $x->query(
            '//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]' .
            '//*[@data-on-my-behalf-unavailable]',
        )->length === 0,
    'Restoring the capability makes the existing saved choice available without resaving.',
);
$state['edit_posts'] = false;
$reply = $update($remove);
$assert(
    $reply['grant']['abilities'] === ['retired/unavailable', 'on-my-behalf/update-post']
        && $dom($render('actions'))->query('//tr[@data-on-my-behalf-id="on-my-behalf/get-posts"]')->length === 0,
    'Disallow removes the saved unavailable public ID and does not migrate other grants.',
);
$assert(
    SelfServiceAdminDB::$unexpectedWrites === []
        && in_array('on_my_behalf_oauth_keys', SelfServiceAdminDB::$optionReads, true),
    'Allow verifies existing credential identity and writes only approval records.',
);
\OnMyBehalf\Tests\report('Self-service admin access checks passed (' . $count . " assertions).\n");
