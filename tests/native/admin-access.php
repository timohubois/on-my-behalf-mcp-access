<?php

/** Native MCP Access admin controllers and list tables, in an empty disposable fixture. */

declare(strict_types=1);

use OnMyBehalf\Admin\ActionListTable;
use OnMyBehalf\Admin\Consent;
use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\Admin\Settings;
use OnMyBehalf\Features\AgentInstructions;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Store;
use OnMyBehalf\Utils\AbilityAccess;

require __DIR__ . '/../support/native-fixture.php';
if (!defined('WP_CLI') || !WP_CLI || is_multisite()) {
    throw new RuntimeException('Run with WP-CLI on an owned single-site installation only.');
}
require_once __DIR__ . '/../support/assertions.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

$count = 0;
$assert = \OnMyBehalf\Tests\assertions($count);
$admin = get_current_user_id();
$assert(current_user_can('manage_options') && current_user_can('edit_users'), 'Select the fixture administrator.');
$store = new Store();
$assert($store->hasTable() && $store->retainedRows() === [], 'Use initialized, empty OAuth storage.');
$assert(Runtime::isReady(), 'Use the OAuth identity initialized by native plugin activation.');
$keyOptions = [Runtime::SETUP_OPTION, Runtime::KEY_OPTION, Runtime::FINGERPRINT_OPTION];
$keys = $store->readKeyOptions($keyOptions);

// Model the fixture's configured website transport, not browser authentication or an OAuth transaction.
$authority = wp_parse_url(Server::authorizationUrl());
$_SERVER['HTTPS'] = $authority['scheme'] === 'https' ? 'on' : 'off';
$_SERVER['HTTP_HOST'] = $authority['host'] . (isset($authority['port']) ? ':' . $authority['port'] : '');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$assert(Server::allowsWebsiteRequest(), 'The fixture needs HTTPS or an explicitly configured local HTTP origin.');

$slug = 'on-my-behalf-access';
$setRequest = static function (string $url, array $query = [], ?array $post = null): void {
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $_SERVER['REQUEST_URI'] = wp_slash(wp_make_link_relative(add_query_arg($query, $url)));
    $_GET = $getFields = wp_slash($query);
    $_POST = $postFields = wp_slash($post ?? []);
    $_REQUEST = $postFields + $getFields;
};
$dom = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    return new DOMXPath($document);
};
$args = static function (string $url): array {
    parse_str(wp_parse_url($url, PHP_URL_QUERY) ?? '', $query);
    return $query;
};
$hidden = static function (DOMXPath $x, DOMNode $form): array {
    $fields = [];
    foreach ($x->query('.//input[@type="hidden"]', $form) as $input) {
        $fields[] = rawurlencode($input->getAttribute('name')) . '=' . rawurlencode($input->getAttribute('value'));
    }
    parse_str(implode('&', $fields), $payload);
    return $payload;
};

// Intercept only WordPress's terminal response boundaries; nonce, redirect validation and DB callbacks are real.
$respond = static function (callable $call): array {
    global $wp_current_filter;
    $currentFilters = $wp_current_filter;
    $response = ['status' => null, 'location' => null, 'html' => ''];
    $stop = new RuntimeException('Captured native admin response');
    $die = static function () use (&$response, $stop): Closure {
        return static function ($message, $title, $options) use (&$response, $stop): never {
            $response['status'] = $options['response'] ?? null;
            $response['html'] = (string) $message;
            throw $stop;
        };
    };
    $redirect = static function ($location, $status) use (&$response, $stop): never {
        $response['status'] = $status;
        $response['location'] = $location;
        throw $stop;
    };
    add_filter('wp_die_handler', $die, PHP_INT_MAX);
    // Capture the prepared destination at WordPress's redirect boundary, before WP-CLI cancels delivery.
    add_filter('wp_redirect', $redirect, PHP_INT_MIN, 2);
    $level = ob_get_level();
    ob_start();
    try {
        $call();
        $response['html'] = ob_get_contents();
    } catch (RuntimeException $error) {
        if ($error !== $stop) {
            throw $error;
        }
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        remove_filter('wp_die_handler', $die, PHP_INT_MAX);
        remove_filter('wp_redirect', $redirect, PHP_INT_MIN);
        // Unlike an HTTP exit, an intercepted hook returns to this fixture in the same process.
        $wp_current_filter = $currentFilters;
    }
    return $response;
};

// Core normally supplies these top-level parent hook names before admin_menu in a browser request.
$GLOBALS['admin_page_hooks']['users.php'] = 'users';
$GLOBALS['admin_page_hooks']['profile.php'] = 'profile';
$GLOBALS['admin_page_hooks']['tools.php'] = 'tools';
$prototype = new McpAccess();
remove_action('admin_menu', [$prototype, 'menu']);
remove_action('admin_enqueue_scripts', [$prototype, 'assets']);
$open = static function (
    array $query = [],
    ?array $post = null,
) use (
    $slug,
    $setRequest,
    $respond,
    $dom,
    $prototype,
): array {
    $parent = current_user_can('edit_users') ? 'users.php' : 'profile.php';
    $hook = get_plugin_page_hookname($slug, $parent);
    $GLOBALS['pagenow'] = $parent;
    $GLOBALS['plugin_page'] = $slug;
    $GLOBALS['hook_suffix'] = $hook;
    $query += ['page' => $slug, 'user_id' => (string) get_current_user_id()];
    $setRequest(admin_url($parent), $query, $post);
    // WP_Screen has a process-local registry; clone the native base to give each simulated request clean options.
    $screen = clone WP_Screen::get($hook);
    $screen->set_current_screen();
    $screen->set_parentage($parent);
    $page = clone $prototype;
    $response = $respond(static function () use ($page): void {
        $page->load();
        $page->page();
    });
    remove_filter('admin_body_class', [$page, 'bodyClass']);
    return [$dom($response['html'] ?: '<div></div>'), $screen, $response];
};
$adminPost = static function (
    string $action,
    array $query = [],
    ?array $post = null,
) use (
    $setRequest,
    $respond,
): array {
    $setRequest(admin_url('admin-post.php'), $query, $post);
    return $respond(static fn() => do_action('admin_post_' . $action));
};
$appRows = static fn(DOMXPath $x): array => array_map(
    static fn(DOMElement $row): string => substr($row->getAttribute('id'), strlen('on-my-behalf-approval-')),
    iterator_to_array($x->query('//tr[@data-on-my-behalf-approval]')),
);
$abilityRow = static fn(string $id): string => '//tr[@data-on-my-behalf-id="' . $id . '"]';

$suffix = strtolower(wp_generate_password(8, false));
$prefix = 'native-admin-' . $suffix;
$grantPrefix = bin2hex(random_bytes(23));
$users = [];
$records = [];
$makeUser = static function (string $role) use ($prefix, &$users, $assert): int {
    $id = wp_insert_user([
        'user_login' => $prefix . '-' . $role,
        'user_pass' => wp_generate_password(32),
        'display_name' => ucfirst($role) . ' <fixture>',
        'role' => $role,
    ]);
    $assert(is_int($id) && $id > 0, 'Create a disposable WordPress ' . $role . '.');
    $users[] = $id;
    return $id;
};
$seed = static function (string $kind, array $record) use ($store, &$records, $prefix, $grantPrefix, $assert): void {
    $id = $record['id'];
    $ownedPrefix = $kind === 'grant' ? $grantPrefix : $prefix . '-';
    $assert(str_starts_with($id, $ownedPrefix), 'Write only an owned admin fixture record.');
    $store->transaction(static function () use ($store, $kind, $id, $record, &$records, $assert): void {
        if (!isset($records[$kind][$id])) {
            $assert(!$store->hasRecord($kind, $id), 'Never replace preexisting OAuth records.');
        }
        $records[$kind][$id] = true;
        $store->put($kind, $id, $record);
    });
};

try {
    $editor = $makeUser('editor');
    $other = $makeUser('subscriber');
    $healthKey = 'on_my_behalf_connections';
    $nativeTests = ['direct' => ['native' => ['test' => 'wordpress']]];
    $pluginHook = 'plugin_action_links_on-my-behalf-mcp-access/on-my-behalf-mcp-access.php';
    $nativeLinks = ['deactivate' => '<a href="plugins.php">Deactivate</a>'];

    // Real menu, help, settings-link and Site Health integration under both account contexts.
    $retiredPages = [
        'on-my-behalf-applications', 'on-my-behalf-setup', 'on-my-behalf-settings', 'on-my-behalf-maintenance',
    ];
    foreach ([$admin => 'users.php', $editor => 'profile.php'] as $user => $parent) {
        wp_set_current_user($user);
        $GLOBALS['pagenow'] = $parent;
        $GLOBALS['plugin_page'] = $slug;
        $oauthQueries = 0;
        $watchQueries = static function (string $sql) use (&$oauthQueries): string {
            if (str_contains($sql, 'on_my_behalf_oauth')) {
                ++$oauthQueries;
            }
            return $sql;
        };
        add_filter('query', $watchQueries);
        try {
            do_action('admin_menu', '');
        } finally {
            remove_filter('query', $watchQueries);
        }
        $assert($oauthQueries === 0, 'Native menu registration does not access OAuth storage.');
        $hook = str_replace('.php', '', $parent) . '_page_' . $slug;
        $assert(
            has_action('load-' . $hook) && has_action($hook)
                && wp_parse_url(McpAccess::url($user), PHP_URL_PATH) === wp_parse_url(admin_url($parent), PHP_URL_PATH)
                && McpAccess::url($other) === '',
            'Native Users/Profile menu routes only to the current account.',
        );
        foreach ($retiredPages as $retiredPage) {
            foreach (['users.php', 'profile.php', 'options-general.php'] as $candidateParent) {
                $retiredHook = get_plugin_page_hookname($retiredPage, $candidateParent);
                $assert(
                    !isset($GLOBALS['_registered_pages'][$retiredHook]) && !has_action('load-' . $retiredHook),
                    'Neither role registers a retired connection or maintenance page: ' . $retiredHook,
                );
            }
        }
        [, , $response] = $open(['user_id' => (string) $other]);
        $assert($response['status'] === 403, 'Direct page load cannot target another user, even as administrator.');
        [$firstUse] = $open();
        [$setup, $screen] = $open(['view' => 'setup', 'operation' => 'review_reset', 's' => 'ignored']);
        $links = apply_filters($pluginHook, $nativeLinks);
        $assert(
            array_key_first($links) === 'settings' && array_diff_key($links, ['settings' => true]) === $nativeLinks
                && $args($dom($links['settings'])->query('//a')->item(0)->getAttribute('href')) === [
                    'page' => $slug, 'user_id' => (string) $user, 'view' => 'setup',
                ],
            'The installed Plugins action keeps core links and sends this account to Setup.',
        );
        $policyUrl = admin_url('tools.php?page=ai-mcp-access');
        $assert(
            $setup->query('//a[@href="' . $policyUrl . '"]')->length === ($user === $admin ? 1 : 0),
            'Only administrators get the Setup link to the official site-wide policy screen.',
        );
        $tabs = '//a[contains(@class,"nav-tab")]';
        $assert(
            $setup->query($tabs)->length === 3 && $setup->query($tabs . '[@aria-current="page"]')->length === 1
                && $setup->query('//table | //input[@type="search"]')->length === 0
                && $screen->get_option('per_page') === null && $screen->get_help_tab('on-my-behalf-connect') !== null,
            'Setup has native tab and Help context but is not a list table or search view.',
        );
        $prompt = $setup->query('//details//textarea[@readonly and not(@name)]')->item(0);
        $address = $setup->query('//input[@type="url" and @readonly and not(@name)]')->item(0);
        $assert(
            $prompt && str_contains($prompt->textContent, AgentInstructions::url())
                && str_contains($prompt->textContent, 'Let me complete WordPress sign-in and approval')
                && $address?->getAttribute('value') === Server::resource()
                && $setup->query('//label[@for="on-my-behalf-server-address"]')->length === 1,
            'Setup instructions and the configured address are labeled, selectable and not saved inputs.',
        );
        $assert(
            $firstUse->query('//textarea[@readonly]')->item(0)?->textContent === $prompt->textContent
                && $firstUse->query('//table | //input[@type="search"]')->length === 0,
            'An account without approvals sees the same instructions rather than an empty table.',
        );
        $siteTests = apply_filters('site_status_tests', $nativeTests);
        $assert(
            ($siteTests['direct']['native'] ?? null) === $nativeTests['direct']['native']
                && isset($siteTests['direct'][$healthKey]) === ($user === $admin)
                && ($screen->get_help_tab('on-my-behalf-oauth-setup') !== null) === ($user === $admin),
            'Site Health and maintenance Help are administrative without replacing native tests.',
        );
        foreach (['applications', 'abilities', 'setup'] as $view) {
            [, $helpScreen] = $open(['view' => $view]);
            $help = implode(' ', array_column($helpScreen->get_help_tabs(), 'content'));
            $assert(
                $help !== ''
                    && !preg_match('/Manual registrations|Register application|client ID|client secret/', $help),
                'Help describes supported connection tasks, not manual registration: ' . $view,
            );
        }
        if ($user === $admin) {
            $tools = array_filter(
                $GLOBALS['submenu']['tools.php'],
                static fn(array $entry): bool => $entry[0] === 'MCP Access'
                    || str_starts_with($entry[2], 'on-my-behalf'),
            );
            $assert(
                array_column($tools, 2) === ['ai-mcp-access'] && has_action('tools_page_ai-mcp-access'),
                'WordPress AI alone registers the site-wide MCP Access screen under Tools.',
            );
            $checkHealth = $siteTests['direct'][$healthKey]['test'];
            $health = $checkHealth();
            $assert($health['status'] === 'good' && $health['actions'] === '', 'Site Health reports a ready fixture.');
            $review = $setup->query('//details//form[.//input[@name="operation" and @value="review_reset"]]');
            $assert(
                $review->length === 1 && $setup->query('//input[@name="operation" and @value="reset"]')->length === 0,
                'Healthy Setup requires a separate reset review; carried GET intent cannot open the confirmation.',
            );
            $reviewPost = $hidden($setup, $review->item(0)) + ['confirm' => '1'];
            [$reset, , $response] = $open(['view' => 'setup'], $reviewPost);
            $assert(
                $response['status'] === null
                    && $reset->query('//h2[@id="on-my-behalf-reset-connections"]')->length === 1
                    && $reset->query('//input[@name="binding" and string-length(@value)>0]')->length === 1
                    && $reset->query('//a[text()="Cancel"]')->length === 1,
                'Review POST opens an exact-state, nonce-bound reset confirmation without resetting the site.',
            );
        } else {
            $assert($setup->query('//form')->length === 0, 'An editor has no Setup maintenance form.');
            [, , $response] = $open(['view' => 'setup'], $reviewPost);
            $assert($response['status'] === 403, 'An editor cannot post the setup review on their own screen.');
        }
    }
    $assert(
        $store->retainedRows() === [] && $store->readKeyOptions($keyOptions) === $keys,
        'Setup and Health only read.',
    );
    $secure = $authority['scheme'] === 'https';
    $_SERVER['HTTPS'] = 'off';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    wp_set_current_user($admin);
    [$blockedSetup, $blockedScreen] = $open(['view' => 'setup']);
    $blockedHealth = $checkHealth();
    $assert(
        $blockedHealth['status'] === 'recommended' && $blockedSetup->query('//input[@type="url"]')->length === 0
            && !str_contains($blockedHealth['description'], 'ready for MCP connections')
            && str_contains($blockedScreen->get_help_tab('on-my-behalf-oauth-setup')['content'], 'enable HTTPS'),
        'Unsupported request transport hides the address and offers the appropriate Help and Site Health findings.',
    );
    $_SERVER['HTTPS'] = $secure ? 'on' : 'off';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    wp_set_current_user($editor);

    do_action('admin_enqueue_scripts', 'profile.php');
    $assert(!wp_script_is('on-my-behalf-admin', 'enqueued'), 'Unrelated admin screens do not load the owned script.');
    do_action('admin_enqueue_scripts', 'profile_page_' . $slug);
    $assert(
        wp_style_is('on-my-behalf-admin', 'enqueued') && wp_script_is('on-my-behalf-admin', 'enqueued')
            && wp_scripts()->registered['on-my-behalf-admin']->textdomain === 'on-my-behalf-mcp-access',
        'The registered page loads the owned assets and language-pack domain.',
    );

    // The stock theme has no Flynt provider. Supply the reviewed resource and prompt for the native UI only.
    $category = $prefix;
    $registered = WP_Ability_Categories_Registry::get_instance()->register($category, [
        'label' => 'Fixture provider', 'description' => 'Test group',
    ]);
    $assert($registered !== null, 'Register the owned ability category.');
    $upload = 'on-my-behalf/upload-media';
    $write = 'on-my-behalf/update-post';
    $resource = 'on-my-behalf/flynt-content-guide';
    $promptId = 'on-my-behalf/compose-flynt-content';
    $publicExternal = $prefix . '/public-tool';
    $unreviewed = $prefix . '/private-tool';
    $descriptions = 'Full provider description <fixture> + & data.';
    foreach (
        [
            $resource => ['A <fixture> resource', 'resource'],
            $promptId => ['Fixture prompt', 'prompt'],
            $publicExternal => ['Public external fixture', 'tool'],
            $unreviewed => ['Private external fixture', 'tool'],
        ] as $name => [$label, $type]
    ) {
        $assert(
            WP_Abilities_Registry::get_instance()->register($name, [
                'label' => $label, 'description' => $descriptions, 'category' => $category,
                'execute_callback' => '__return_null', 'permission_callback' => '__return_true',
                'meta' => ['mcp' => ['public' => $name !== $unreviewed, 'type' => $type]],
            ]) instanceof WP_Ability,
            'Register native fixture ability: ' . $name,
        );
    }
    $catalog = AbilityAccess::catalog();
    $assert(
        isset($catalog[$upload], $catalog[$write], $catalog[$resource], $catalog[$promptId])
            && $catalog[$resource] === wp_get_ability($resource)
            && ($catalog[$publicExternal] ?? null) === wp_get_ability($publicExternal)
            && !isset($catalog[$unreviewed]),
        'The catalog preserves the public external provider object and excludes private abilities.',
    );

    // These are owned domain fixtures, not enrollments, credentials or pending consent records.
    $application = 'Editorial <Fixture>';
    $client = [
        'id' => $prefix . '-client-a', 'name' => $application, 'confidential' => false, 'secret_hash' => '',
        'dynamic' => false,
        'redirects' => ['https://first.example.test/private/callback?q=1'], 'revoked' => false,
        'issued_at' => 1700000000, 'fixture_internal' => 'private record marker',
    ];
    $clientB = array_replace($client, [
        'id' => $prefix . '-client-b', 'redirects' => ['https://second.example.test/other/callback'],
        'issued_at' => 1710000000,
    ]);
    $assert(
        !has_action('admin_post_on_my_behalf_manual_applications')
            && !has_action('admin_post_nopriv_on_my_behalf_manual_applications'),
        'Removed manual registration operations have no public or personal admin-post route.',
    );
    $seed('client', $client);
    $seed('client', $clientB);
    $assert(
        !array_filter(
            array_keys(get_registered_settings()),
            static fn(string $name): bool => str_starts_with($name, 'on_my_behalf_'),
        ),
        'No global OAuth settings editor or sanitizer is registered.',
    );
    $beforeManualPost = $store->retainedRows();
    foreach (['client', 'revoke-client'] as $operation) {
        $adminPost('on_my_behalf_manual_applications', ['page' => 'on-my-behalf-applications'], [
            'operation' => $operation,
            'client_id' => $client['id'],
            'client_name' => 'Must not be created',
            'redirects' => 'https://client.example.test/callback',
            'confirm_revoke_client' => '1',
            '_wpnonce' => wp_create_nonce('on_my_behalf_register_client_' . get_current_user_id()),
        ]);
        $assert(
            $store->retainedRows() === $beforeManualPost && $store->readKeyOptions($keyOptions) === $keys,
            'A retired submission cannot alter connection records or setup: ' . $operation,
        );
    }
    $makeGrant = static fn(int $index, int $user, array $allowed): array => [
        'id' => $grantPrefix . sprintf('%02x', $index), 'user_id' => $user, 'client_id' => $client['id'],
        'resource' => Server::resource(), 'policy' => 'self-service', 'expires' => 0, 'revoked' => false,
        'abilities' => $allowed, 'fixture_internal' => 'private record marker',
    ];
    $alpha = $makeGrant(1, $editor, [$upload, $unreviewed]) + ['label' => $application];
    $beta = array_replace($makeGrant(2, $editor, [$upload, $resource]), ['client_id' => $clientB['id']]);
    $empty = $makeGrant(3, $editor, []) + ['label' => 'Laptop <fixture>'];
    $old = array_replace($makeGrant(4, $editor, [$upload]), ['resource' => 'https://old.example.test/mcp']);
    $missing = array_replace($makeGrant(5, $editor, [$upload]), ['client_id' => $prefix . '-missing-client']);
    $legacy = array_replace($makeGrant(6, $editor, [$upload]), ['policy' => 'legacy']);
    $foreign = $makeGrant(7, $other, [$upload]);
    $foreignTwo = $makeGrant(8, $other, [$resource]);
    foreach ([$alpha, $beta, $empty, $old, $missing, $legacy, $foreign, $foreignTwo] as $grant) {
        $seed('grant', $grant);
    }
    $a = $alpha['id'];
    $b = $beta['id'];
    $before = $store->retainedRows();
    $view = ['view' => 'actions', 'on_my_behalf_connection' => $a];

    // Applications metadata, bounded navigation, and the read-only provider catalog.
    [$list, $listScreen] = $open(['view' => ['invalid'], 'orderby' => 'registered', 'order' => 'desc']);
    $rows = $appRows($list);
    $listSearch = $list->query('//form[@id="on-my-behalf-approvals-search"]');
    $assert(
        count($rows) === 5 && $rows[0] === $b && !in_array($foreign['id'], $rows, true)
            && !in_array($legacy['id'], $rows, true)
            && $list->query('//table[contains(@class,"striped")]')->length === 1
            && $listSearch->length === 1
            && $list->query('.//input[@name="view" and @value="applications"]', $listSearch->item(0))->length === 1,
        'Malformed view normalizes to the striped Applications table; sort uses registration, not last use.',
    );
    $listText = $list->document->textContent;
    $assert(
        str_contains($listText, $application) && str_contains($listText, 'https://first.example.test')
            && str_contains($listText, 'https://second.example.test') && !str_contains($listText, '/private/callback')
            && !str_contains($listText, 'private record marker') && $list->query('//fixture')->length === 0
            && $list->query('//tr[@id="on-my-behalf-approval-' . $a . '"]//code[text()="' . $a . '"]')->length === 1,
        'Duplicate names are escaped and disambiguated by non-link origins and approval references.',
    );
    $assert(
        str_contains($listText, 'MCP address changed') && str_contains($listText, 'Application unavailable')
            && str_contains($listText, '1 no longer available') && $list->query('//textarea')->length === 0,
        'Populated Applications distinguishes unavailable approvals and abilities without a first-use card.',
    );
    $filter = ['on_my_behalf_ability' => $upload, 's' => 'Editorial'];
    [$filtered] = $open($filter);
    $assert(
        $appRows($filtered) === [$a, $b]
            && $filtered->query('//select[@name="on_my_behalf_ability"]/option[@value="' . $resource . '"]')->length
                === 1,
        'One mixed-type selector intersects text and exact saved ability, excluding old-resource or missing clients.',
    );
    [$filteredOut] = $open(array_replace($filter, ['s' => 'No matching fixture app']));
    $assert(
        $appRows($filteredOut) === [] && $filteredOut->query('//tr[@class="no-items"]')->length === 1
            && $filteredOut->query('//input[@type="search"]')->length === 1,
        'No matching approvals is not first use; the search remains available.',
    );
    [$personal] = $open(['s' => 'Laptop']);
    $assert($appRows($personal) === [$empty['id']], 'Application search finds the individual approval label.');
    $catalogQuery = ['view' => 'abilities'];
    $catalogPageSize = static fn(): int => 100;
    add_filter('on_my_behalf_actions_per_page', $catalogPageSize);
    try {
        [$browse, $catalogScreen] = $open(
            $catalogQuery + [
                'on_my_behalf_status' => 'all',
                'on_my_behalf_connection' => $a,
                'redirect_to' => '/ignored',
            ],
        );
    } finally {
        remove_filter('on_my_behalf_actions_per_page', $catalogPageSize);
    }
    $assert(
        $browse->query($abilityRow($unreviewed))->length === 0
            && $browse->query($abilityRow($publicExternal))->length === 1
            && $browse->query('//form[@method="get"]')->length === 1
            && $browse->query('//input[@type="checkbox"] | //form[@method="post"]')->length === 0
            && $browse->query($abilityRow($resource) . '//td[@data-colname="Description"]')->item(0)?->textContent
                === $descriptions,
        'Catalog renders original provider metadata, including public but not private third-party abilities.',
    );
    [$resources] = $open($catalogQuery + [
        'on_my_behalf_category' => $category, 'on_my_behalf_type' => 'resource', 's' => $resource,
    ]);
    $assert(
        $resources->query('//tr[@data-on-my-behalf-action]')->length === 1
            && $resources->query($abilityRow($resource))->length === 1,
        'Category, type and search intersect on the catalog.',
    );
    $chooseLink = $browse->query($abilityRow($write) . '//a[text()="Choose an application"]')->item(0);
    $multipleLink = $browse->query($abilityRow($upload) . '//a[text()="View approvals"]')->item(0);
    $oneLink = $browse->query($abilityRow($resource) . '//a[text()="Manage access"]')->item(0);
    $assert(
        $args($chooseLink->getAttribute('href'))['on_my_behalf_choose_ability'] === $write
            && $args($multipleLink->getAttribute('href'))['on_my_behalf_ability'] === $upload
            && $args($oneLink->getAttribute('href'))['s'] === $resource,
        'Catalog sends zero, multiple and one matching approvals to their respective bounded navigation.',
    );
    [$chooser] = $open($args($chooseLink->getAttribute('href')) + ['on_my_behalf_ability' => $upload]);
    $assert(
        in_array($empty['id'], $appRows($chooser), true) && count($appRows($chooser)) === 3,
        'Reviewing an unapproved ability includes empty approvals and is not already-approved filtering.'
    );
    $manageLink = $filtered->query('//tr[@id="on-my-behalf-approval-' . $a . '"]//a[text()="Manage access"]')->item(0);
    [$filteredEditor] = $open($args($manageLink->getAttribute('href')) + [
        'on_my_behalf_status' => 'allowed',
        'on_my_behalf_choose_ability' => [$write],
        'redirect_to' => '/ignored',
    ]);
    $bulkForm = $filteredEditor->query('//form[@id="on-my-behalf-actions-form"]')->item(0);
    $bulkNavigation = $hidden($filteredEditor, $bulkForm);
    $assert(
        $bulkNavigation['on_my_behalf_status'] === 'allowed'
            && $bulkNavigation['on_my_behalf_ability'] === $upload
            && $bulkNavigation[ActionListTable::APPLICATION_SEARCH] === 'Editorial'
            && !isset($bulkNavigation['redirect_to'])
            && !isset($bulkNavigation['on_my_behalf_choose_ability']),
        'The editor form retains its validated return filters, not unrelated or malformed request values.',
    );
    $back = $filteredEditor->query('//a[text()="Back to Applications"]')->item(0);
    $resetLink = $filteredEditor->query('//li[@class="all"]/a')->item(0);
    $resetArgs = $args($resetLink->getAttribute('href'));
    $assert(
        array_intersect_key($args($back->getAttribute('href')), $filter) === $filter
            && $filteredEditor->query('//input[@type="search" and @value="' . $upload . '"]')->length === 1
            && $filteredEditor->query('//li[@class="allowed"]/a[@aria-current="page"]')->length === 1
            && array_intersect_key($resetArgs, ['s' => true, 'on_my_behalf_status' => true]) === []
            && $resetArgs[ActionListTable::APPLICATION_SEARCH] === 'Editorial',
        'Editor search/status/All stay independent from application return context.',
    );
    $search = '+ & data.';
    $onePerPage = static fn(): int => 1;
    add_filter('on_my_behalf_actions_per_page', $onePerPage);
    try {
        [$punctuation] = $open(array_replace($view, ['s' => $search]));
    } finally {
        remove_filter('on_my_behalf_actions_per_page', $onePerPage);
    }
    $linkTypes = [
        '//thead//a[contains(@href,"orderby=")]',
        '//a[contains(@class,"next-page")]',
        '//li[@class="allowed"]/a',
    ];
    foreach ($linkTypes as $selector) {
        $href = $punctuation->query($selector)->item(0)?->getAttribute('href');
        $assert(
            $href !== null && ($args($href)['s'] ?? null) === $search,
            'Native sorting, pagination and approval status links keep plus and ampersand in the same search term.',
        );
    }
    [$outsideEditor] = $open($view + ['s' => $unreviewed]);
    $assert(
        $outsideEditor->query($abilityRow($unreviewed))->length === 0
            && str_contains(
                $outsideEditor->document->textContent,
                'previously approved abilities are no longer offered',
            ),
        'A now-private ID already stored in the approval is unavailable, not an editable choice.',
    );
    [$legacyEditor] = $open(array_replace($view, ['on_my_behalf_connection' => $legacy['id']]));
    $assert(
        $legacyEditor->query('//table | //form')->length === 0
            && $legacyEditor->query('//a[text()="Back to Applications"]')->length === 1,
        'An unsupported grant has no edit path and retains a bounded return link.',
    );
    $assert($store->retainedRows() === $before, 'Browsing, filtering and choosing never change approval bytes.');

    // Exercise native Screen Options saves with core-generated nonces and reopen each view.
    $saveColumns = static function (
        WP_Screen $screen,
        string $column,
    ) use (
        $respond,
        $setRequest,
        $dom,
        $assert,
    ): void {
        $options = $respond(static fn() => $screen->render_screen_options());
        $x = $dom($options['html']);
        $nonce = $x->query('//input[@name="screenoptionnonce"]')->item(0)->getAttribute('value');
        $assert(
            $x->query('//input[@name="' . $column . '-hide" and @checked]')->length === 1,
            'Core offers the existing visible column in this screen’s preferences.',
        );
        $setRequest(admin_url('admin-ajax.php'), [], [
            'page' => $screen->id, 'hidden' => $column, 'screenoptionnonce' => $nonce,
        ]);
        $reply = $respond('wp_ajax_hidden_columns');
        $assert($reply['html'] === '1', 'The native hidden-columns handler accepts the actual Screen Options nonce.');
    };
    [, $editorScreen] = $open($view);
    $screens = [$listScreen, $catalogScreen, $editorScreen];
    $assert(
        array_map(static fn(WP_Screen $screen): string => $screen->id, $screens) === [
            'profile_page_' . $slug, 'profile_page_' . $slug . '-abilities', 'profile_page_' . $slug . '-actions',
        ] && array_map(static fn(WP_Screen $screen): string => $screen->base, $screens)
            === array_fill(0, 3, 'profile_page_' . $slug)
            && $listScreen->get_option('per_page', 'option') === 'on_my_behalf_approvals_per_page'
            && $editorScreen->get_option('per_page', 'option') === 'on_my_behalf_actions_per_page',
        'Column preferences have native per-view IDs while parent, base and per-page keys remain shared as intended.',
    );
    $saveColumns($listScreen, 'registered');
    $saveColumns($catalogScreen, 'category');
    $saveColumns($editorScreen, 'description');
    [$list, $savedList] = $open();
    [, $savedCatalog] = $open($catalogQuery);
    [, $savedEditor] = $open(array_replace($view, ['on_my_behalf_connection' => $b]));
    $assert(
        get_hidden_columns($savedList) === ['registered'] && get_hidden_columns($savedCatalog) === ['category']
            && get_hidden_columns($savedEditor) === ['description'],
        'Native Options saves survive reopening independently, and editor preferences follow the view, not a grant.',
    );
    $column = 'required-capabilities';
    $options = $respond(static fn() => $savedCatalog->render_screen_options());
    $assert(
        $dom($options['html'])->query('//input[@id="' . $column . '-hide"]')->length === 0
            && $browse->query('//thead/tr/th[@id="' . $column . '"]')->length === 0,
        'Editors have no Required capabilities column or Screen Options toggle.',
    );
    wp_set_current_user($admin);
    $preference = 'manageusers_page_' . $slug . '-abilitiescolumnshidden';
    try {
        [$adminCatalog, $adminScreen] = $open($catalogQuery + ['s' => $upload]);
        $options = $dom($respond(static fn() => $adminScreen->render_screen_options())['html']);
        $assert(
            $options->query('//input[@id="' . $column . '-hide" and not(@checked)]')->length === 1
                && $adminCatalog->query('//thead/tr/th[@id="' . $column . '" and contains(@class, " hidden")]')
                    ->length === 1
                && in_array($column, get_hidden_columns($adminScreen), true)
                && $adminCatalog->query($abilityRow($upload) . '//td[@data-colname="Required capabilities"]/code')
                    ->item(0)?->textContent === 'upload_files',
            'The catalog exposes the declared native capability in an initially hidden column for administrators.',
        );
        // Core receives the complete hidden list. Hiding only Category enables Required capabilities.
        $saveColumns($adminScreen, 'category');
        [$enabled, $enabledScreen] = $open($catalogQuery + ['s' => $write]);
        $assert(
            get_hidden_columns($enabledScreen) === ['category']
                && $enabled->query('//thead/tr/th[@id="' . $column . '" and not(contains(@class, " hidden"))]')
                    ->length === 1
                && $enabled->query($abilityRow($write) . '//td[@data-colname="Required capabilities"]')
                    ->item(0)?->textContent === 'None declared',
            'The admin’s native preference survives reopening, and callback-only abilities say None declared.',
        );
    } finally {
        delete_user_meta($admin, $preference);
        wp_set_current_user($editor);
    }
    $setRequest(admin_url('profile.php'), [], [
        'wp_screen_options' => ['option' => 'on_my_behalf_approvals_per_page', 'value' => '2'],
        'screenoptionnonce' => wp_create_nonce('screen-options-nonce'),
        '_wp_http_referer' => wp_make_link_relative(McpAccess::url($editor, 'applications')),
    ]);
    $response = $respond('set_screen_options');
    $assert(
        $response['status'] === 302 && (int) get_user_option('on_my_behalf_approvals_per_page') === 2,
        'Core stores the validated native personal page size and redirects.'
    );
    [$firstPage] = $open(['orderby' => 'registered', 'order' => 'desc']);
    [$secondPage] = $open(['orderby' => 'registered', 'order' => 'desc', 'paged' => '2']);
    $assert(
        count($appRows($firstPage)) === 2 && count($appRows($secondPage)) === 2
            && !array_intersect($appRows($firstPage), $appRows($secondPage))
            && $firstPage->query('//a[contains(@class,"next-page")]')->length >= 1,
        'The real list table applies the saved page size to bounded, disjoint pages.',
    );
    delete_user_option($editor, 'on_my_behalf_approvals_per_page');

    // Follow the rendered row form through load() and read the complete saved grant back from the DB.
    [$page] = $open($view + ['s' => $write]);
    $button = $page->query($abilityRow($write) . '//button[@data-on-my-behalf-row-operation="allow"]')->item(0);
    $rowForm = $page->query('//form[@id="' . $button->getAttribute('form') . '" and @method="post"]')->item(0);
    $assert(
        $page->query('//h1')->item(0)->textContent === 'Manage access: ' . $application
            && $page->query('//form//form')->length === 0
            && $page->query('//form[@id="on-my-behalf-actions-form" and @method="post"]')->length === 1
            && $page->query($abilityRow($write) . '//input[@type="checkbox" and not(@checked)]')->length === 1
            && $page->query($abilityRow($write) . '//p[contains(@class,"on-my-behalf-ability-id")]')
                ->item(0)->textContent === $write
            && $page->query($abilityRow($write) . '//td[@data-colname="Description"]')
                ->item(0)->textContent === $catalog[$write]->get_description(),
        'The native editor shows the selected approval and exact ability, with independent bulk and row forms.',
    );
    $allow = $hidden($page, $rowForm) + ['action' => $button->getAttribute('value')];
    $assert(
        $allow['on_my_behalf_selected_actions'] === [$write] && $allow['on_my_behalf_connection'] === $a
            && wp_verify_nonce($allow['on_my_behalf_access_nonce'], 'on_my_behalf_application_' . $editor . '_' . $a),
        'No-JavaScript row Allow submits an independent, application-bound form with only the exact ability.',
    );
    foreach (
        [
            [array_replace($allow, ['on_my_behalf_connection' => $b]), 403],
            [array_replace($allow, ['on_my_behalf_access_nonce' => ' ' . $allow['on_my_behalf_access_nonce']]), 403],
            [array_replace($allow, ['on_my_behalf_selected_actions' => [$unreviewed]]), 400],
            [$allow + ['filter_action' => 'Filter'], 400],
        ] as [$post, $status]
    ) {
        [, , $response] = $open($view, $post);
        $assert(
            $response['status'] === $status && $store->retainedRows() === $before,
            'Swapped application nonce, a private ability and mixed filter/write intent cannot save.'
        );
    }
    wp_set_current_user($admin);
    $foreignNonce = wp_create_nonce('on_my_behalf_application_' . $editor . '_' . $a);
    [, , $response] = $open($view, array_replace($allow, ['on_my_behalf_access_nonce' => $foreignNonce]));
    $assert(
        $response['status'] === 403 && $store->retainedRows() === $before,
        'A valid nonce does not give an administrator authority over another user’s personal approval.',
    );
    wp_set_current_user($editor);
    [, , $response] = $open(['view' => 'setup'], $allow);
    $assert(
        $response['status'] === 400 && $store->retainedRows() === $before,
        'Setup cannot dispatch an approval write.',
    );
    $_SERVER['HTTPS'] = 'off';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    [$blockedEditor] = $open($view);
    [, , $response] = $open($view, $allow);
    $assert(
        $blockedEditor->query('//button[@data-on-my-behalf-row-operation="allow"]')->length === 0
            && $blockedEditor->query('//button[@data-on-my-behalf-row-operation="disallow"]')->length > 0
            && $response['status'] === 400 && $store->retainedRows() === $before,
        'Blocked transport removes Allow without hiding saved Disallow controls or permitting a carried Allow.',
    );
    $_SERVER['HTTPS'] = $secure ? 'on' : 'off';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    [, , $response] = $open($view, $allow + ['wp_screen_options' => ['option' => 'on_my_behalf_actions_per_page']]);
    $assert(
        $response['status'] === null && $store->retainedRows() === $before,
        'The controller leaves native Screen Options POST to core even with carried approval intent.'
    );
    [, , $response] = $open($view, $allow);
    $saved = array_replace($alpha, ['abilities' => [$upload, $unreviewed, $write]]);
    $assert(
        $response['status'] === 302
            && wp_parse_url($response['location'], PHP_URL_FRAGMENT) === 'on-my-behalf-access-saved'
            && $store->get('grant', $a) === $saved && $store->get('grant', $b) === $beta
            && $store->get('client', $client['id']) === $client,
        'Native row save returns to its notice only after a fresh merge preserving off-page IDs and other records.',
    );
    [$afterAllow] = $open($args($response['location']));
    $allowedLabels = $afterAllow->query($abilityRow($write) . '//*[@data-on-my-behalf-action-status="allowed"]');
    $assert(
        $afterAllow->query('//*[@id="on-my-behalf-access-saved" and @role="status"]')->length === 1
            && $allowedLabels->length === 2,
        'Reopening shows the saved state in both native row presentations and an accessible result notice.',
    );
    [$bulkEditor] = $open($view + ['on_my_behalf_type' => 'resource']);
    $bulkForm = $bulkEditor->query('//form[@id="on-my-behalf-actions-form"]')->item(0);
    $assert($bulkForm !== null, 'The resource-filtered editor still shows its native bulk form.');
    $bulkAllow = $hidden($bulkEditor, $bulkForm) + [
        'action' => '-1', 'action2' => 'allow', 'bulk_action' => 'Apply',
        'on_my_behalf_selected_actions' => [$resource],
    ];
    [, , $response] = $open($view, $bulkAllow);
    $saved['abilities'][] = $resource;
    $assert(
        $response['status'] === 302 && $store->get('grant', $a) === $saved,
        'Bottom Apply adds an eligible resource to the exact approval without pruning other abilities.'
    );

    // Real WordPress role loss makes an existing saved choice unavailable but still removable.
    get_userdata($editor)->set_role('subscriber');
    wp_set_current_user(0);
    wp_set_current_user($editor);
    $demotedRow = $abilityRow($upload);
    [$mine] = $open($catalogQuery + ['s' => $upload]);
    $allLink = $mine->query('//li[@class="all"]/a')->item(0);
    $assert(
        $mine->query($demotedRow)->length === 0 && $allLink !== null
            && $mine->query('//li[@class="mine"]/a[@aria-current="page"]')->length === 1,
        'Capability loss hides the upload ability in the default personal catalog view.',
    );
    [$all] = $open($args($allLink->getAttribute('href')));
    $assert(
        $all->query($demotedRow . '//*[@data-on-my-behalf-unavailable]')->length === 1
            && $all->query($demotedRow . '//a[text()="Choose an application"]')->length === 0
            && $all->query($demotedRow . '//a[text()="View approvals"]')->length === 1,
        'All shows the unapprovable native ability while retaining navigation to existing approvals.',
    );
    [$demoted] = $open($view + ['on_my_behalf_status' => 'allowed', 's' => $upload]);
    $remove = $demoted->query($demotedRow . '//button[@data-on-my-behalf-row-operation="disallow"]')->item(0);
    $assert(
        $remove !== null && $demoted->query($demotedRow . '//input[@type="checkbox"]')->length === 0
            && $demoted->query($demotedRow . '//strong[@data-on-my-behalf-unavailable]')->length === 2
            && $demoted->query($demotedRow . '//span[@data-on-my-behalf-saved-approval]')->length === 2
            && $demoted->query('//li[@class="allowed"]/a[@aria-current="page" and starts-with(.,"Approved")]')
                ->length === 1,
        'Approved keeps the unavailable saved choice, with separate status text on desktop and mobile.',
    );
    $removeForm = $demoted->query('//form[@id="' . $remove->getAttribute('form') . '"]')->item(0);
    $demotedPost = $hidden($demoted, $removeForm);
    [, , $response] = $open($view, $demotedPost + ['action' => 'allow']);
    $assert(
        $response['status'] === 400 && $store->get('grant', $a) === $saved,
        'A carried Allow cannot reapprove a reviewed ability after the account loses its declared capability.',
    );
    [, , $response] = $open($view, $demotedPost + ['action' => 'disallow']);
    $saved['abilities'] = [$unreviewed, $write, $resource];
    $assert(
        $response['status'] === 302 && $store->get('grant', $a) === $saved,
        'Explicit Disallow still works after capability loss and preserves other saved IDs.'
    );
    [$afterDisallow] = $open($args($response['location']));
    $assert(
        $afterDisallow->query('//tr[@class="no-items"]')->length === 1
            && $afterDisallow->query('//li[@class="allowed"]/a[@aria-current="page"]')->length === 1,
        'Disallow returns to the bounded filter even when its last matching ability was removed.',
    );

    // Browser authentication is deliberately not substituted here: exercise the native consent renderer only.
    $candidates = array_intersect_key($catalog, array_fill_keys(AbilityAccess::allowedAbilities($editor), true));
    $tx = str_repeat('a', 64);
    $beforeConsent = $store->retainedRows();
    [, , $response] = $open(['view' => 'consent', 'noheader' => '1', 'transaction' => $tx]);
    $assert(
        $response['status'] === 400 && $store->retainedRows() === $beforeConsent,
        'The page controller rejects a consent destination that cannot render its native admin screen.',
    );
    $consent = $respond(static fn() => Consent::renderForm($tx, $application, $client['redirects'][0], $candidates));
    $consent = $dom($consent['html']);
    $form = $consent->query('//form[@id="on-my-behalf-consent-form" and @method="post"]')->item(0);
    $choices = $consent->query('.//input[@type="checkbox"]', $form);
    $choiceNames = [];
    foreach ($choices as $choice) {
        $name = $choice->getAttribute('value');
        $choiceNames[] = $name;
        [, $description] = explode(' ', $choice->getAttribute('aria-describedby'));
        $assert(
            $choice->getAttribute('name') === 'abilities[]' && !$choice->hasAttribute('checked')
                && !$choice->hasAttribute('form')
                && $consent->query('//label[@for="' . $choice->getAttribute('id') . '"]')->item(0)?->textContent
                    === $candidates[$name]->get_label()
                && $consent->query('//*[@id="' . $description . '"]')->item(0)?->textContent
                    === $candidates[$name]->get_description(),
            'Each consent choice starts unchecked with the exact native label and description.',
        );
    }
    $submitters = $consent->query('.//button[@type="submit"]', $form);
    $assert(
        count($choiceNames) === count($candidates) && count(array_unique($choiceNames)) === count($candidates)
            && in_array($resource, $choiceNames, true) && in_array($promptId, $choiceNames, true)
            && in_array($publicExternal, $choiceNames, true)
            && !in_array($upload, $choiceNames, true) && !in_array($unreviewed, $choiceNames, true)
            && $submitters->length === 3 && $submitters->item(0)->hasAttribute('disabled')
            && $submitters->item(0)->hasAttribute('hidden') && !$submitters->item(0)->hasAttribute('name')
            && $submitters->item(1)->getAttribute('value') === 'approve'
            && $submitters->item(2)->getAttribute('value') === 'deny' && $store->retainedRows() === $beforeConsent,
        'Consent has no aggregate permissions or implicit approval and does not create an OAuth record.',
    );
    $cancelForm = $consent->query('//form[@id="on-my-behalf-consent-cancel-form" and @method="post"]')->item(0);
    $assert(
        $cancelForm instanceof DOMElement
            && $cancelForm->getAttribute('action') === Server::authorizationUrl()
            && $submitters->item(2)->getAttribute('form') === $cancelForm->getAttribute('id')
            && $hidden($consent, $cancelForm) === $hidden($consent, $form)
            && $consent->query('./*', $cancelForm)->length === 2,
        'The native Cancel button submits only its own form with the same nonce and transaction.',
    );
    $assert(
        $form->getAttribute('action') === Server::authorizationUrl()
            && $consent->query('//details[summary="Connection details"]//code')->item(0)?->textContent
                === $client['redirects'][0]
            && $consent->query('//dl//code')->item(0)?->textContent === 'https://first.example.test'
            && $consent->query('//label[text()="Name in your Applications list (optional)"]')->length === 1
            && $consent->query('//input[@name="approval_name" and not(ancestor::details)]')->item(0)
                ?->getAttribute('value') === $application,
        'Consent shows unverified identity and exact callback details separately, with an optional personal label.',
    );
    $assert(
        $consent->query('//section[@data-on-my-behalf-group]/h3')->length >= 2
            && $consent->query('//details')->length === 1
            && $consent->query('//input[@data-on-my-behalf-select-all]')->length === 0
            && $consent->query('//label[text()="Filter abilities"]/parent::p[@hidden]')->length === 1,
        'Consent groups native offerings without collapsed choices or a bulk permission control.',
    );

    $customPresets = static fn(): array => [[
        'label' => 'Site review',
        'description' => 'Read the offered resource.',
        'abilities' => [$resource, $upload, $unreviewed],
    ]];
    add_filter('OnMyBehalf/consentAbilityPresets', $customPresets);
    try {
        $customConsent = $respond(
            static fn() => Consent::renderForm($tx, $application, $client['redirects'][0], $candidates),
        );
    } finally {
        remove_filter('OnMyBehalf/consentAbilityPresets', $customPresets);
    }
    $customConsent = $dom($customConsent['html']);
    $shortcut = $customConsent->query('//button[@data-on-my-behalf-add-preset and not(@name)]')->item(0);
    $customChoices = $customConsent->query('//input[@type="checkbox" and @name="abilities[]"]');
    $assert(
        $shortcut instanceof DOMElement && trim($shortcut->textContent) === 'Site review'
            && $shortcut->getAttribute('data-abilities') === $resource
            && $customChoices->length === count($choiceNames)
            && $customConsent->query('//input[@type="checkbox" and @checked]')->length === 0
            && $store->retainedRows() === $beforeConsent,
        'A site filter replaces shortcuts without expanding choices, checking boxes or changing stored access.',
    );

    // Real bulk and single review/POST, with exact-target confirmation and no write on review or rejection.
    [$list] = $open(['s' => 'Editorial']);
    $listForm = $list->query('//form[@id="on-my-behalf-approvals-search"]')->item(0);
    $bulk = $hidden($list, $listForm) + [
        'action' => '-1', 'action2' => 'revoke', 'bulk_action' => 'Apply', 's' => 'Editorial',
        'on_my_behalf_selected_approvals' => [$a, $b],
    ];
    $filterPost = $bulk;
    $filterPost['s'] = 'Editorial + R&D';
    unset($filterPost['bulk_action']);
    $filterPost += ['filter_action' => 'Filter', 'on_my_behalf_ability' => $resource, 'paged' => '3'];
    [, , $response] = $open(['view' => 'applications'], $filterPost);
    $assert(
        $response['status'] === 302
            && $args($response['location']) === [
                'page' => $slug, 'user_id' => (string) $editor, 'view' => 'applications',
                'orderby' => 'application', 'order' => 'asc', 'on_my_behalf_ability' => $resource,
                's' => $filterPost['s'],
            ] && $store->retainedRows() === $beforeConsent,
        'Filter with checked rows and selected Revoke resets paging without writing.',
    );
    [$review, , $response] = $open(['view' => 'applications'], $bulk);
    $confirmation = $review->query('//form[@id="on-my-behalf-revoke-confirmation"]')->item(0);
    $confirm = $hidden($review, $confirmation);
    $assert(
        $response['status'] === null && array_keys($confirm['on_my_behalf_connections']) === [$a, $b]
            && $review->query('//table | //a[contains(@class,"nav-tab")] | //textarea')->length === 0
            && $args($review->query('//a[text()="Cancel"]')->item(0)->getAttribute('href'))['s'] === 'Editorial'
            && $store->retainedRows() === $beforeConsent,
        'Bottom bulk Apply opens a read-only exact-target confirmation with one bounded way back.',
    );
    $tampered = $confirm;
    unset($tampered['on_my_behalf_connections'][$b]);
    $revokeAction = 'on_my_behalf_connections';
    $response = $adminPost($revokeAction, [], $tampered);
    $assert(
        $response['status'] === 403 && $store->retainedRows() === $beforeConsent,
        'Removing a selected target invalidates the real confirmation nonce before any write.'
    );
    $revokeLink = $list->query('//tr[@id="on-my-behalf-approval-' . $a . '"]//a[text()="Revoke"]')->item(0);
    [$single] = $open($args($revokeLink->getAttribute('href')));
    $singleConfirm = $hidden($single, $single->query('//form[@id="on-my-behalf-revoke-confirmation"]')->item(0));
    $assert(
        array_keys($singleConfirm['on_my_behalf_connections']) === [$a]
            && str_contains($single->document->textContent, $client['redirects'][0])
            && $store->retainedRows() === $beforeConsent,
        'Single review replaces the list with full callback context and one bound approval, without revoking it.',
    );
    $response = $adminPost($revokeAction, [], $confirm);
    $assert(
        $response['status'] === 302
            && wp_parse_url($response['location'], PHP_URL_FRAGMENT) === 'on-my-behalf-approval-revoked'
            && $store->get('grant', $a) === array_replace($saved, ['revoked' => true])
            && $store->get('grant', $b) === array_replace($beta, ['revoked' => true])
            && $store->get('grant', $empty['id']) === $empty && $store->get('grant', $foreign['id']) === $foreign,
        'Explicit confirmation revokes the exact selected set and preserves all other metadata and accounts.',
    );
    [$afterRevoke] = $open($args($response['location']));
    $assert(
        $afterRevoke->query('//*[@id="on-my-behalf-approval-revoked" and @role="status"]')->length === 1,
        'Applications reopens the specific success notice after confirmation.'
    );

    // Edit User is deliberately separate from personal MCP Access. Exercise the installed native profile hooks.
    $userReview = 'on_my_behalf_review_user_approvals';
    $userRevoke = 'on_my_behalf_revoke_user_approvals';
    $targetProfile = get_userdata($other);
    $profile = static fn(): array => $respond(static fn() => do_action('edit_user_profile', $targetProfile));
    $assert(!str_contains($profile()['html'], 'mcp-approvals'), 'An editor cannot inspect another user’s approvals.');
    $response = $adminPost($userReview, ['target' => (string) $other, 'mode' => 'all']);
    $assert($response['status'] === 403, 'An editor cannot enter the administrative revocation review directly.');
    wp_set_current_user($admin);
    $profileView = $dom($profile()['html']);
    $profileLink = $profileView->query('//a[text()="Revoke"]')->item(0);
    $assert(
        $profileView->query('//h2[@id="mcp-approvals"]')->length === 1 && $profileView->query('//form')->length === 0
            && $profileView->query('//a[text()="Revoke"]')->length === 2
            && !str_contains($profileView->document->textContent, 'private record marker'),
        'Administrator sees the exact foreign user approvals and read-only review links, not private records.',
    );
    $beforeUserReview = $store->retainedRows();
    $response = $adminPost($userReview, $args($profileLink->getAttribute('href')));
    $review = $dom($response['html']);
    $confirm = $hidden($review, $review->query('//form')->item(0)) + ['confirm' => '1'];
    $assert(
        $response['status'] === 200 && $confirm['mode'] === 'one' && $confirm['target'] === (string) $other
            && $review->query('//a[text()="Cancel"]')->length === 1 && $store->retainedRows() === $beforeUserReview,
        'Administrative review returns a bound one-target confirmation without writing.',
    );
    $response = $adminPost($userRevoke, [], $confirm);
    $chosen = $confirm['selection'] === $foreign['id'] ? $foreign : $foreignTwo;
    $untouched = $chosen === $foreign ? $foreignTwo : $foreign;
    $assert(
        $response['status'] === 303 && wp_parse_url($response['location'], PHP_URL_FRAGMENT) === 'mcp-approvals'
            && $store->get('grant', $chosen['id']) === array_replace($chosen, ['revoked' => true])
            && $store->get('grant', $untouched['id']) === $untouched
            && $store->get('grant', $empty['id']) === $empty,
        'Administrative confirmation revokes just the intended approval and returns to the target Edit User section.',
    );
    $response = $adminPost($userReview, ['target' => (string) $other, 'mode' => 'all']);
    $allReview = $dom($response['html']);
    $allConfirm = $hidden($allReview, $allReview->query('//form')->item(0)) + ['confirm' => '1'];
    $assert(
        $response['status'] === 200 && $allConfirm['mode'] === 'all' && strlen($allConfirm['selection']) === 64,
        'Revoke all reviews a snapshot of the current target selections.',
    );
    $new = $makeGrant(9, $other, []);
    $seed('grant', $new);
    $beforeStale = $store->retainedRows();
    $response = $adminPost($userRevoke, [], $allConfirm);
    $assert(
        $response['status'] === 409 && $store->retainedRows() === $beforeStale,
        'A new approval after review makes the administrative all-target confirmation stale without changing access.',
    );
    $response = $adminPost($userReview, ['target' => (string) $other, 'mode' => 'all']);
    $allReview = $dom($response['html']);
    $reopened = $hidden($allReview, $allReview->query('//form')->item(0)) + ['confirm' => '1'];
    $response = $adminPost($userRevoke, [], $reopened);
    $assert(
        $response['status'] === 303 && $store->get('grant', $new['id']) === array_replace($new, ['revoked' => true])
            && $store->get('grant', $untouched['id']) === array_replace($untouched, ['revoked' => true])
            && $store->get('grant', $empty['id']) === $empty,
        'A fresh all-approvals confirmation revokes the target user’s remaining approvals, not same-client peers.',
    );
    $assert(
        $store->readKeyOptions($keyOptions) === $keys,
        'Admin review and approval changes never replace OAuth identity.',
    );
} finally {
    wp_set_current_user($admin);
    global $wpdb;
    $removed = true;
    foreach ($records as $kind => $ids) {
        foreach (array_keys($ids) as $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No public deletion API; remove only IDs inserted by this fixture.
            $removed = $wpdb->delete($wpdb->prefix . 'on_my_behalf_oauth', ['kind' => $kind, 'id' => $id]) !== false
                && $removed;
        }
    }
    foreach ($users as $user) {
        $removed = wp_delete_user($user) && $removed;
    }
    $clean = $store->retainedRows() === [];
    $store->close();
    if (!$removed || !$clean) {
        throw new RuntimeException('The owned admin fixture did not return to empty OAuth storage and original users.');
    }
}
WP_CLI::success(sprintf('%d native MCP Access admin assertions passed.', $count));
