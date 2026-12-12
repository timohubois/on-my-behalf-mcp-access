<?php

/** Native link tabs and human, task-based Help; isolated controllers only, no site or services. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require __DIR__ . '/../support/admin-access-fixture.php';
use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\Admin\Settings;

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$dom = static function (string $html): DOMXPath {
    $doc = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($old);
    return new DOMXPath($doc);
};
$query = static function (string $url): array {
    parse_str(wp_parse_url($url, PHP_URL_QUERY) ?? '', $args);
    return $args;
};
$records = SelfServiceAdminDB::$rows;
$writes = SelfServiceAdminDB::$writes;
foreach ([false, true] as $administrator) {
    $state['edit_users'] = $administrator;
    $state['manage_options'] = $administrator;
    foreach (['abilities', 'applications', 'actions', 'setup', ''] as $view) {
        $getArgs = [
            'page' => 'on-my-behalf-access',
            'user_id' => '7',
            's' => '',
            'redirect_to' => 'https://evil.test',
            'on_my_behalf_access_nonce' => 'do-not-carry',
            'operation' => 'revoke-client',
        ];
        if ($view !== '') {
            $getArgs['view'] = $view;
        }
        if ($view === 'actions') {
            $getArgs['on_my_behalf_connection'] = 'alpha';
        }
        $_POST = [];
        $_GET = $getArgs;
        $_REQUEST = $getArgs;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        get_current_screen()->remove_help_tabs();
        $beforeOptionReads = count(SelfServiceAdminDB::$optionReads);
        ob_start();
        $page = new McpAccess();
        $page->menu();
        $page->load();
        $page->page();
        $html = ob_get_clean();
        $x = $dom($html);
        $checked = in_array($view, ['actions', 'setup'], true);
        $assert(
            count(SelfServiceAdminDB::$optionReads) - $beforeOptionReads === ($checked ? 6 : 0),
            'Only Setup and the dedicated access editor verify OAuth credentials, once per page.',
        );
        $screen = get_current_screen();
        $base = 'profile_page_on-my-behalf-access';
        $parent = 'profile';
        if ($administrator) {
            $base = 'users_page_on-my-behalf-access';
            $parent = 'users';
        }
        $screenId = $base;
        if (in_array($view, ['abilities', 'actions'], true)) {
            $screenId .= '-' . $view;
        }
        $assert(
            $screen->id === $screenId
                && $screen->base === $base
                && $screen->parent_file === $parent . '.php'
                && $screen->parent_base === $parent,
            'Only the native column-preference ID varies; screen base and Users/Profile parentage stay intact.',
        );
        $options = [];
        if ($view !== 'setup') {
            $option = 'on_my_behalf_approvals_per_page';
            if (in_array($view, ['abilities', 'actions'], true)) {
                $option = 'on_my_behalf_actions_per_page';
            }
            $options = ['per_page' => ['default' => 20, 'option' => $option]];
        }
        $assert(
            get_current_screen()->get_options() === $options,
            'View-specific column ownership leaves the existing native per-page option keys and defaults unchanged.',
        );
        if (in_array($view, ['abilities', 'actions'], true)) {
            $table = (new ReflectionProperty(McpAccess::class, 'table'))->getValue($page);
            $assert(
                $table->screen === $screen,
                'The list table uses the same current native screen that owns Screen Options.',
            );
        }
        $nav = $x->query('//nav[contains(@class,"on-my-behalf-navigation") and @aria-label="MCP Access"]');
        // Shared markup and script wiring once per native parent, not once per view.
        if ($view === 'abilities') {
            $assert(
                $x->query('//h1')->length === 1
                    && $x->query('//hr[@class="wp-header-end"]')->length === 1
                    && $nav->length === 1
                    && $x->query('.//a', $nav->item(0))->length === 3,
                'The page has one native heading/notice boundary and three navigation links.',
            );
            $assert(
                str_contains($nav->item(0)->getAttribute('class'), 'nav-tab-wrapper wp-clearfix')
                    && $x->query('./a[contains(@class,"nav-tab")]', $nav->item(0))->length === 3,
                'Navigation uses native core link tabs.',
            );
            $headerEnd = $x->query('//hr[@class="wp-header-end"]')->item(0);
            $assert(
                $headerEnd->nextSibling === $nav->item(0)
                    && $nav->item(0)->parentNode->getAttribute('id') === 'on-my-behalf-access',
                'Tabs follow the native heading and notice boundary in the same admin wrap.',
            );
            $assert(
                $x->query('//nav//form | //form//nav | //form//form')->length === 0,
                'Native tabs and forms are independent.',
            );
            $state['assets'] = [];
            $state['script_translations'] = [];
            $page->assets('unrelated_page');
            $assert(
                $state['assets'] === [] && $state['script_translations'] === [],
                'Unrelated admin screens load neither owned assets nor translations.',
            );
            $page->assets($base);
            $assert(
                $state['assets'][0][0] === 'on-my-behalf-admin',
                'The native page hook loads the owned assets without the legacy edit stylesheet.',
            );
            $assert(
                $state['script_translations'] === [['on-my-behalf-admin', 'on-my-behalf-mcp-access']],
                'The owned script uses its exact native language-pack domain.',
            );
        }
        if ($view === 'actions') {
            $back = $x->query('//h1/preceding-sibling::*[1][@class="on-my-behalf-back"]/a')->item(0);
            $assert(
                $nav->length === 0 && $back?->getAttribute('href') === McpAccess::url(7, 'applications'),
                'Manage access has the native return link above the title instead of top-level tabs.',
            );
            $assert(
                $back->textContent === 'Back to Applications' && $x->query('./*', $back)->length === 0,
                'Back is a plain link without an icon or decoration.',
            );
        } else {
            $expected = [
                ['Applications', McpAccess::url(7, 'applications')],
                ['Abilities', McpAccess::url(7, 'abilities')],
                ['Setup', McpAccess::url(7, 'setup')],
            ];
            $active = 0;
            if ($view === 'abilities') {
                $active = 1;
            }
            if ($view === 'setup') {
                $active = 2;
            }
            $assert(
                $nav->length === 1 && $x->query('./a', $nav->item(0))->length === 3,
                'Top-level views retain all three tabs.',
            );
            foreach ($x->query('./a', $nav->item(0)) as $index => $link) {
                $assert(
                    $link->textContent === $expected[$index][0]
                        && $link->getAttribute('href') === $expected[$index][1],
                    'Tabs use canonical own-account URLs under the correct Users/Profile parent.',
                );
                $args = $query($link->getAttribute('href'));
                $assert(
                    !array_intersect(array_keys($args), [
                        'redirect_to',
                        's',
                        'paged',
                        'operation',
                        'action',
                        'on_my_behalf_access_nonce',
                        'on_my_behalf_connection',
                        'on_my_behalf_register',
                    ]) && !$link->hasAttribute('role'),
                    'Tab navigation carries no search, mutation, app selection or secret-handoff intent; these ' .
                    'are links, not scripted ARIA widgets.',
                );
                $assert(
                    $link->hasAttribute('aria-current') === ($index === $active)
                        && str_contains($link->getAttribute('class'), ' nav-tab-active') ===
                            ($index === $active),
                    'Exactly the current top-level view is active.',
                );
            }
        }
        $help = get_current_screen()->get_help_tabs();
        $assert(
            isset($help['on-my-behalf-connection-problems'])
                && isset($help['on-my-behalf-oauth-setup']) === $administrator,
            'Connection troubleshooting is shared; Website setup guidance appears only to administrators.',
        );
        $contents = implode(' ', array_column($help, 'content'));
        if ($view === 'abilities') {
            $problems = $help['on-my-behalf-connection-problems']['content'];
            $assert(
                str_contains($problems, 'require HTTPS or reject names such as site.localhost')
                    && str_contains(
                        $problems,
                        'Ask your website administrator about HTTPS or a configured local MCP address',
                    )
                    && str_contains($problems, 'Changing only the application’s URL is not enough'),
                'Troubleshooting explains configured local transport, not a client-only URL substitution.',
            );
        }
        if ($view === 'abilities') {
            $assert(
                array_key_first($help) === 'on-my-behalf-available-actions'
                    && str_contains($contents, 'Use Setup')
                    && str_contains($contents, 'Your approvals shows saved approvals'),
                'Actions Help explains the catalog and points to Setup rather than duplicating connection steps.',
            );
        } elseif ($view === 'setup') {
            $assert(
                array_key_first($help) === 'on-my-behalf-connect'
                    && str_contains($contents, 'Copy setup instructions')
                    && str_contains($contents, 'View setup instructions')
                    && str_contains($contents, 'MCP connection settings')
                    && str_contains($contents, 'review and approve your selection'),
                'Setup Help describes the card’s two connection paths and leaves selection and approval to the user.',
            );
        } else {
            $assert(
                array_key_first($help) === 'on-my-behalf-change-actions'
                    && str_contains($contents, 'checkbox only selects')
                    && str_contains($contents, 'click Apply')
                    && str_contains($contents, 'does not undo'),
                'Application Help explains selection, explicit saving and the limits of revocation.',
            );
        }
        if ($view === 'applications') {
            $identity = $help['on-my-behalf-approved-applications']['content'];
            $assert(
                str_contains($identity, 'If names match')
                    && str_contains($identity, 'does not prove who made the application')
                    && str_contains($identity, 'Other approvals for the same app stay in place')
                    && str_contains($identity, 'To replace a revoked approval'),
                'Help distinguishes callback context from verified identity and describes revocation per approval.',
            );
        }
    }
}
$beforeOptionReads = SelfServiceAdminDB::$optionReads;
foreach ([7, 8] as $actor) {
    $GLOBALS['actor'] = $actor;
    $_GET = ['user_id' => '99', 'redirect_to' => 'https://evil.test'];
    ob_start();
    Settings::navigation('applications');
    $html = ob_get_clean();
    $x = $dom($html);
    $assert(
        $x->query('//nav//a')->length === 3,
        'Direct navigation retains exactly three links inside the unchanged core tab wrapper.',
    );
    foreach ($x->query('//nav//a') as $link) {
        $args = $query($link->getAttribute('href'));
        $assert(
            !isset($args['user_id']) || $args['user_id'] === (string) $actor,
            'Even direct tab rendering cannot inherit a foreign account from GET.',
        );
    }
}
$GLOBALS['actor'] = 7;
$state['read'] = false;
ob_start();
Settings::navigation('catalog');
$html = ob_get_clean();
$assert($html === '', 'No native read permission means no management navigation.');
$state['read'] = true;
$state['network'] = true;
ob_start();
Settings::navigation('catalog');
$html = ob_get_clean();
$assert($html === '', 'No network-admin management navigation is introduced.');
$state['network'] = false;
$state['ready'] = false;
$state['manage_options'] = true;
$state['view_site_health_checks'] = true;
ob_start();
Settings::setupNotice();
$notice = ob_get_clean();
$assert(
    str_contains($notice, 'Applications cannot connect yet')
        && str_contains($notice, 'Check application connections in Tools → Site Health.')
        && str_contains($notice, 'site-health.php')
        && !str_contains($notice, 'After checking')
        && !str_contains($notice, 'Browsing actions'),
    'The administrator notice explains the impact, exact next step and retained data without sending the user ' .
    'to read prerequisites.',
);
$state['manage_options'] = false;
ob_start();
Settings::setupNotice();
$notice = ob_get_clean();
$assert(
    str_contains($notice, 'Ask a website administrator')
        && !str_contains($notice, 'Deactivate')
        && !str_contains($notice, '/plugins.php'),
    'Other people get an actionable administrator request, never controls they cannot use.',
);
$state['ssl'] = false;
$state['manage_options'] = true;
get_current_screen()->remove_help_tabs();
Settings::help();
$setup = get_current_screen()->get_help_tab('on-my-behalf-oauth-setup')['content'];
$assert(
    str_contains($setup, 'will not fix an unsupported website address')
        && !str_contains($setup, '/plugins.php'),
    'Transport Help gives the correct HTTPS/local-address remedy rather than activation instructions.',
);
$state['ssl'] = true;
$state['ready'] = false;
$getArgs = ['page' => 'on-my-behalf-access', 'user_id' => '7'];
$_POST = [];
$_GET = $getArgs;
$_REQUEST = $getArgs;
$controller = new McpAccess();
$controller->menu();
$controller->load();
ob_start();
$controller->page();
$html = ob_get_clean();
$x = $dom($html);
$assert(
    $x->query('//div[@id="on-my-behalf-access"]/nav/following-sibling::div[@id="on-my-behalf-oauth-setup"]')
        ->length === 1 && $x->query('//*[@id="on-my-behalf-oauth-setup"]')->length === 1,
    'Setup feedback is rendered exactly once below the native nav without relying on JavaScript notice relocation.',
);
$assert(
    !array_filter(
        $state['hooks']['admin_notices'] ?? [],
        static fn($callback): bool => is_array($callback) && $callback[0] instanceof McpAccess,
    ),
    'Own-page feedback is not duplicated through the global admin-notices hook.',
);
$state['multisite'] = true;
$state['manage_options'] = true;
get_current_screen()->remove_help_tabs();
Settings::help('catalog');
$setup = get_current_screen()->get_help_tab('on-my-behalf-oauth-setup')['content'];
$assert(
    str_contains($setup, 'Activating the plugin again will not change this')
        && !str_contains($setup, '/plugins.php'),
    'Unsupported multisite Help does not suggest an activation remedy.',
);
$assert(
    SelfServiceAdminDB::$writes === $writes
        && SelfServiceAdminDB::$rows === $records
        && SelfServiceAdminDB::$optionReads === $beforeOptionReads,
    'Rendering navigation, Help and lightweight notices never verifies credentials or changes records.',
);
\OnMyBehalf\Tests\report("Native navigation / human Help checks passed ($count assertions).\n");
