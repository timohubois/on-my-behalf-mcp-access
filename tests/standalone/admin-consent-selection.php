<?php

/** Grouped consent and personal-label presentation, with no live WordPress or database. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';

require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\Admin\AbilityPresets;
use OnMyBehalf\Admin\Applications;
use OnMyBehalf\Admin\Consent;
use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Admin\AbilitySelection;
use OnMyBehalf\Admin\ApprovedApplicationListTable;
use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\OAuth\Grant;
use OnMyBehalf\OAuth\Store;

use function OnMyBehalf\Tests\standaloneAbility;

function get_bloginfo(string $field): string
{
    return 'Editorial site';
}

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$parse = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
};
$state['catalog'][] = standaloneAbility('on-my-behalf/get-fields', [
    'meta' => ['mcp' => ['public' => true, 'type' => 'resource']],
    'category' => 'secondary',
    'label' => 'A <resource>',
    'description' => 'Full original <description> & data.',
]);
$state['catalog'][] = standaloneAbility('on-my-behalf/get-media', ['category' => 'secondary', 'label' => 'Z tool']);
$state['catalog'][] = standaloneAbility('on-my-behalf/search-media', [
    'meta' => ['mcp' => ['public' => true], 'annotations' => ['readonly' => true]],
    'category' => 'secondary',
]);
$state['catalog'][] = standaloneAbility('on-my-behalf/upload-media', [
    'meta' => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false]],
    'category' => 'secondary',
]);
$state['catalog'][] = standaloneAbility('on-my-behalf/set-post-lock', [
    'meta' => ['mcp' => ['public' => true, 'type' => 'unknown']],
]);
$catalog = AbilityAccess::catalog();
$writes = SelfServiceAdminDB::$writes;
ob_start();
AbilitySelection::render($catalog);
$html = '<form method="post">' . ob_get_clean() . '</form>';
$x = $parse($html);
$choices = $x->query('//input[@name="abilities[]"]');
$assert(
    !str_contains($html, 'on-my-behalf/set-post-lock') && !str_contains($html, 'on-my-behalf/get-post-lock')
        && str_contains($html, 'wp/get-site-info') && str_contains($html, 'vendor/legacy-tool')
        && !str_contains($html, 'on-my-behalf/get-flynt-components'),
    'Consent includes provider-exposed Core and third-party abilities, but not private or ineligible entries.',
);
$ids = [];
foreach ($choices as $choice) {
    $id = $choice->getAttribute('value');
    $ids[] = $id;
    $choiceId = $choice->getAttribute('id');
    [$typeId, $descriptionId] = explode(' ', $choice->getAttribute('aria-describedby'));
    $labels = $x->query('//label[@for="' . $choiceId . '"]');
    $description = $x->query('//*[@id="' . $descriptionId . '"]')->item(0);
    $assert(
        $choiceId !== ''
            && $labels->length === 1
            && $labels->item(0)->textContent === $catalog[$id]->get_label(),
        'Each checkbox has a unique, clickable native ability label.',
    );
    $assert(
        $description?->textContent === $catalog[$id]->get_description(),
        'Descriptions are complete original provider text, not generated permission summaries.',
    );
    $assert(
        $x->query('//*[@id="' . $typeId . '"]')->length === 1,
        'The effect or type is readable separately from the native description.',
    );
    $assert(
        $x->query('./following-sibling::div/p[normalize-space(span)="Technical ID:"]/code', $choice)->item(0)
            ?->textContent === $id,
        'The exact technical ID is secondary text alongside its choice.',
    );
}
$assert(count(array_unique($ids)) === count($catalog), 'Each exact ability identity is offered once.');
$assert(
    str_contains($html, 'Resource') && str_contains($html, 'Prompt') && str_contains($html, 'Tool'),
    'All three existing MCP types remain identified.',
);
$assert(
    str_contains($html, 'Read-only tool') && str_contains($html, 'Tool: may change data'),
    'Strict provider hints label effects without changing ability identities.',
);
$assert(
    strpos($html, 'A &lt;resource&gt;') < strpos($html, 'Z tool'),
    'Individual choices follow the shared natural label order.',
);

// Exercise the real JavaScript formdata listener with a deliberately oversized presentation-only choice list.
// This catalog never goes through consent authorization or the registry.
$large = [];
for ($i = 1; $i <= 72; ++$i) {
    $id = 'fixture/choice-' . $i;
    $large[$id] = standaloneAbility($id);
}
$transaction = str_repeat('a', 64);
ob_start();
Consent::renderForm($transaction, 'Fixture editor', 'https://app.test/callback', $large);
$largeForm = $parse(ob_get_clean());
$warning = $largeForm->query(
    '//form[@id="on-my-behalf-consent-form"]' .
    '//p[@id="on-my-behalf-consent-access-warning" and not(ancestor::*[@hidden])]',
)->item(0);
$approve = $largeForm->query('//button[@name="decision" and @value="approve"]')->item(0);
$assert(
    $warning instanceof DOMElement
        && str_contains($warning->textContent, 'act as you later without asking again')
        && str_contains($warning->textContent, 'signed out of WordPress')
        && str_contains($warning->textContent, 'receive private data')
        && str_contains($warning->textContent, 'administrative tasks')
        && str_contains($warning->textContent, 'change site settings')
        && $approve?->getAttribute('aria-describedby') === $warning->getAttribute('id'),
    'The approval control describes ongoing and potentially administrative access even without JavaScript.',
);
$assert(
    str_contains($largeForm->document->textContent, 'must reconnect after its access token expires')
        && !str_contains($largeForm->document->textContent, 'renew access automatically'),
    'A code-only application is not described as being able to renew access.',
);
ob_start();
Consent::renderForm($transaction, 'Fixture editor', 'https://app.test/callback', $large, canRefresh: true);
$renewalForm = $parse(ob_get_clean());
$assert(
    str_contains($renewalForm->document->textContent, 'renew access automatically')
        && str_contains($renewalForm->document->textContent, 'After 30 days without renewal'),
    'A refresh-capable application explains automatic renewal and the inactivity limit.',
);
$fields = [];
foreach ($largeForm->query('//*[@id="on-my-behalf-consent-form"]/descendant::*[@name and not(@form)]') as $field) {
    $fields[] = [$field->getAttribute('name'), $field->getAttribute('value')];
}
$script = <<<'JS'
    const [asset, fields] = process.argv.slice(1)
    let pack
    const node = { querySelector: () => node, addEventListener() {} }
    const form = {
      querySelector: selector => ['[data-on-my-behalf-search]', '[data-on-my-behalf-preset]'].includes(selector)
        ? null : node,
      querySelectorAll: () => [],
      addEventListener(event, handler) { if (event === 'formdata') pack = handler }
    }
    global.document = {
      getElementById: () => form, querySelector: () => null, documentElement: { lang: 'en' }
    }
    global.window = { wp: { i18n: { __: text => text } }, addEventListener() {} }
    require(asset)
    const formData = new FormData()
    for (const [name, value] of JSON.parse(fields)) formData.append(name, value)
    pack({ formData })
    console.log(new URLSearchParams(formData).toString())
    JS;
$command = 'node -e ' . escapeshellarg($script) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/assets/admin.js') .
    ' ' . escapeshellarg(wp_json_encode($fields));
exec($command, $output, $status);
$assert(
    $status === 0 && count($fields) === count($large) + 4 && count($output) === 1,
    'The fixture submits all 72 choices alongside the normal approval fields.',
);
parse_str($output[0], $packed);
$assert(
    array_keys($packed) === ['_wpnonce', 'transaction', 'approval_name', 'selected_abilities', 'decision']
        && $packed['_wpnonce'] === wp_create_nonce('on_my_behalf_consent_' . $transaction)
        && $packed['transaction'] === $transaction
        && $packed['approval_name'] === 'Fixture editor' && $packed['decision'] === 'approve'
        && json_decode($packed['selected_abilities'], true, 2, JSON_THROW_ON_ERROR) === array_keys($large),
    'Approval compacts 72 exact IDs into a single POST field and sends intent last.',
);
$assert(
    $largeForm->query('//button[@value="deny" and @form="on-my-behalf-consent-cancel-form"]')->length === 1
        && $largeForm->query('//form[@id="on-my-behalf-consent-cancel-form"]//input')->length === 2,
    'Cancel still submits only the request binding and intent, regardless of the choice count.',
);

$renderPresets = static function (array $presets) use ($parse): DOMXPath {
    ob_start();
    AbilityPresets::render($presets);
    return $parse('<form method="post">' . ob_get_clean() . '</form>');
};
$expected = array_map(static fn(string $id): string => 'on-my-behalf/' . $id, [
    'get-posts', 'create-post', 'update-post', 'get-post-lock', 'set-post-lock',
    'get-post-revisions', 'restore-post-revision', 'create-preview-link',
    'search-media', 'get-media', 'upload-media', 'update-media',
    'get-fields', 'get-field-definition', 'get-layout', 'get-field', 'save-acf-fields',
    'flynt-content-guide', 'compose-flynt-content', 'edit-flynt-content',
]);
$presetChoices = $catalog;
foreach ([...$expected, 'on-my-behalf/trash-post', 'on-my-behalf/untrash-post'] as $id) {
    $presetChoices[$id] ??= standaloneAbility($id);
}
$presetChoices['on-my-behalf/get-flynt-components'] = standaloneAbility('on-my-behalf/get-flynt-components');
$state['catalog'] = $presetChoices;
$offered = AbilityAccess::catalog();
$presets = AbilityPresets::forChoices($offered);
$assert(
    count($presets) === 2 && $presets[0]['abilities'] === $expected,
    'The Flynt shortcut covers the full editorial workflow without pulling in other offered actions.',
);
$assert(
    $presets[1]['label'] === 'YOLO' && $presets[1]['abilities'] === array_keys($offered)
        && in_array('on-my-behalf/trash-post', $presets[1]['abilities'], true)
        && in_array('wp/get-site-info', $presets[1]['abilities'], true)
        && in_array('vendor/legacy-tool', $presets[1]['abilities'], true)
        && !in_array('on-my-behalf/get-flynt-components', $presets[1]['abilities'], true),
    'YOLO adds only offered abilities, including Core and third-party tools.',
);
$allowed = $offered;
unset($allowed['on-my-behalf/upload-media'], $allowed['on-my-behalf/restore-post-revision']);
$limited = AbilityPresets::forChoices($allowed);
$assert(
    $limited[0]['abilities'] === array_values(array_filter($expected, static fn($id) => isset($allowed[$id])))
        && $limited[1]['abilities'] === array_keys($allowed),
    'Neither shortcut can select a tool that is not already offered to this account.',
);
foreach (['on-my-behalf/flynt-content-guide', 'on-my-behalf/save-acf-fields'] as $required) {
    $unavailable = $offered;
    unset($unavailable[$required]);
    $onlyAll = AbilityPresets::forChoices($unavailable);
    $assert(
        count($onlyAll) === 1 && $onlyAll[0]['abilities'] === array_keys($unavailable),
        'Only YOLO is offered without both Flynt guidance and ACF saving.',
    );
}
$assert(
    $renderPresets(AbilityPresets::forChoices([]))->query('//*[@data-on-my-behalf-preset]')->length === 0,
    'No preset controls when no abilities are offered.',
);
$stock = AbilityPresets::forChoices($catalog);
$single = $renderPresets($stock);
$shortcut = $single->query('//*[@data-on-my-behalf-preset and @hidden]//button[@type="button"]')->item(0);
$assert(
    $shortcut instanceof DOMElement
        && explode(' ', $shortcut->getAttribute('data-abilities')) === array_keys($catalog)
        && trim($shortcut->textContent) === 'YOLO'
        && $single->query('//select | //input | //button[@name]')->length === 0,
    'One preset uses one non-submit button with no extra form fields; it stays hidden without JavaScript.',
);
$assert(
    $single->query('//*[@id="' . $shortcut->getAttribute('aria-describedby') . '"]')->item(0)?->textContent
        === $stock[0]['description'],
    'The broad access disclosure is associated with the select-all shortcut.',
);
$multiple = $renderPresets($limited);
$select = $multiple->query('//*[@data-on-my-behalf-preset and @hidden]//select[not(@name)]')->item(0);
$assert(
    $select instanceof DOMElement
        && $multiple->query('./option', $select)->length === 3
        && $multiple->query('./option[1][@value=""]', $select)->length === 1
        && $multiple->query('//select[@name] | //input | //button[@name or @type="submit"]')->length === 0
        && $multiple->query('//button[@disabled and @type="button"]')->length === 1,
    'Multiple presets use one blank-first native picker with no submitted preset value.',
);
$add = $multiple->query('//button[@data-on-my-behalf-add-preset]')->item(0);
$description = $multiple->query('//*[@data-on-my-behalf-preset-description]')->item(0);
$assert(
    $add instanceof DOMElement && $description instanceof DOMElement
        && $add->getAttribute('aria-describedby') === $description->getAttribute('id'),
    'The picker’s Add button is associated with the current preset warning.',
);
foreach ($limited as $index => $preset) {
    $option = $multiple->query('./option[@value="' . $index . '"]', $select)->item(0);
    $assert(
        $option instanceof DOMElement && trim($option->textContent) === $preset['label']
            && explode(' ', $option->getAttribute('data-abilities')) === $preset['abilities']
            && $option->getAttribute('data-description') === $preset['description'],
        'Each preset renders its own set of offered IDs and describes its effects.',
    );
}
$withMarkup = array_replace($limited[1], ['label' => 'Test <label>', 'description' => 'Test & compare <choices>.']);
$escaped = $renderPresets([$limited[0], $withMarkup])->query('//option[last()]')->item(0);
$assert(
    $escaped instanceof DOMElement && trim($escaped->textContent) === $withMarkup['label']
        && $escaped->getAttribute('data-description') === $withMarkup['description'],
    'Preset labels and descriptions remain text in the picker.',
);
$hook = 'OnMyBehalf/consentAbilityPresets';
add_filter($hook, static function (array $defaults, array $offeredIds) use ($assert, $limited, $allowed): array {
    $assert(
        $defaults === ['flynt-editing' => $limited[0], 'yolo' => $limited[1]] && $offeredIds === array_keys($allowed),
        'Site code receives the eligible IDs and the translated defaults under stable keys.',
    );
    unset($defaults['yolo']);
    $defaults['editorial-review'] = [
        'label' => 'Editorial review',
        'description' => 'Read content and revisions. Reads may include private content.',
        'abilities' => [
            'on-my-behalf/get-posts', ['bad'], 'on-my-behalf/upload-media', 12,
            'on-my-behalf/get-posts', 'on-my-behalf/get-post-revisions',
        ],
    ];
    $defaults[] = ['label' => 'Unavailable', 'description' => 'No access', 'abilities' => ['vendor/missing-tool']];
    $defaults[] = ['label' => 'No description', 'abilities' => ['on-my-behalf/get-posts']];
    $defaults[] = ['label' => 'Bad IDs', 'description' => 'Not a preset', 'abilities' => 'on-my-behalf/get-posts'];
    $defaults[] = false;
    return $defaults;
}, 10, 2);
$custom = AbilityPresets::forChoices($allowed);
$assert(
    $custom === [$limited[0], [
        'label' => 'Editorial review',
        'description' => 'Read content and revisions. Reads may include private content.',
        'abilities' => ['on-my-behalf/get-posts', 'on-my-behalf/get-post-revisions'],
    ]],
    'Site code can remove defaults and add a shortcut; only unique offered IDs in valid presets survive.',
);
unset($state['hooks'][$hook]);
foreach ([[], null] as $disabled) {
    add_filter($hook, static fn() => $disabled);
    $assert(AbilityPresets::forChoices($allowed) === [], 'An empty or invalid filter result shows no shortcuts.');
    unset($state['hooks'][$hook]);
}
$client = (new Store())->get('client', 'client-a');
$named = adminGrant(GRANT_A);
$named['label'] = 'Laptop <editor>';
adminSeed('grant', $named);
$source = $named;
$assert(
    Applications::applicationName($named, $client) === $named['label'] && $named === $source,
    'Reading the exact approval’s personal name leaves its complete source record unchanged.',
);
$assert(
    Applications::applicationName(adminGrant(GRANT_B), $client) === $client['name'],
    'Another approval of the same client keeps the registered name.',
);
foreach (['', null, []] as $badLabel) {
    $bad = array_replace($named, ['label' => $badLabel]);
    $assert(
        Applications::applicationName($bad, $client) === $client['name'],
        'Missing or nontext display metadata falls back to the native client name.',
    );
    $assert(Grant::isValid($bad), 'Cosmetic metadata cannot add or remove OAuth authority.');
}
$getArgs = ['page' => 'on-my-behalf-access', 'user_id' => '7', 'view' => 'applications', 's' => 'Laptop'];
$_GET = [];
$_REQUEST = [];
$table = new ApprovedApplicationListTable(
    Approvals::readOwnGrants(new Store(), 7),
    ['client-a' => $client],
    7,
    $getArgs,
);
$table->prepare_items();
$assert(
    array_column($table->items, 'id') === [GRANT_A],
    'Applications search uses the personal approval name, not a shared client rename.',
);
ob_start();
$table->display();
$tableHtml = ob_get_clean();
$assert(
    str_contains($tableHtml, 'Laptop &lt;editor&gt;') && !str_contains($tableHtml, 'Laptop <editor>'),
    'Names and accessible management/revocation labels are escaped on output.',
);
$assert(
    $parse($tableHtml)->query('//tr[@data-on-my-behalf-approval]//p/code[text()="' . GRANT_A . '"]')->length === 0,
    'A unique name does not need an inline reference.',
);
$getArgs = [
    'page' => 'on-my-behalf-access',
    'user_id' => '7',
    'view' => 'actions',
    'on_my_behalf_connection' => GRANT_A,
];
$_GET = $getArgs;
$_REQUEST = $getArgs;
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$page = new McpAccess();
$page->menu();
$page->load();
ob_start();
$page->page();
$editor = ob_get_clean();
$assert(
    str_contains($editor, 'Manage access: Laptop &lt;editor&gt;'),
    'Reopening the exact approval retains its personal name in the editor heading.',
);
$assert(
    (new Store())->get('client', 'client-a') === $client,
    'Named presentation never changes the shared registration.',
);
$assert(SelfServiceAdminDB::$writes === $writes, 'Grouped rendering and named navigation perform no writes.');
$assert(
    (new Store())->get('grant', GRANT_B) === adminGrant(GRANT_B, 7, ['on-my-behalf/update-post']),
    'An unlabelled approval of the same client is unchanged.',
);
\OnMyBehalf\Tests\report(
    "Grouped consent and approval-name checks passed ($count assertions). No live WordPress or Pi.\n",
);
