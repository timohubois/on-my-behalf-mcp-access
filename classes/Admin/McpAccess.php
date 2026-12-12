<?php

/** Native, current-user application management and application-bound action submissions. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Utils\UserAccess;
use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Store;
use InvalidArgumentException;
use Throwable;
use WP_Ability;
use WP_User;

defined('ABSPATH') || exit;

final class McpAccess
{
    private const array VIEWS = ['applications', 'abilities', 'actions', 'setup'];

    private ?Applications $applicationAdmin = null;
    private ?WP_User $user = null;
    private ?array $consent = null;
    private ?array $setupMaintenance = null;
    private ?string $pageHook = null;
    private ?ActionListTable $table = null;
    private ?array $grant = null;
    private ?WP_Ability $chosenAbility = null;
    private string $search = '';
    private string $view = 'applications';
    private bool $accessSaved = false;
    private bool $accessRevoked = false;
    private bool $canAllow = false;
    private bool $allowSetupBlocked = false;
    private string $applicationName = '';
    private ?array $applicationClient = null;
    private ?string $actionLoadError = null;
    private bool $applicationLookupFailed = false;
    private array $applicationFilters = [];

    public function __construct()
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        $screenOptions = new ScreenOptions();
        add_filter('set_screen_option_on_my_behalf_actions_per_page', [$screenOptions, 'perPage'], 10, 3);
        add_filter('set_screen_option_on_my_behalf_approvals_per_page', [$screenOptions, 'perPage'], 10, 3);
    }

    public function menu(): void
    {
        $hook = add_users_page(
            __('MCP access', 'on-my-behalf-mcp-access'),
            __('MCP Access', 'on-my-behalf-mcp-access'),
            'read',
            'on-my-behalf-access',
            [$this, 'page'],
        );
        if (is_string($hook)) {
            $this->pageHook = $hook;
            add_action('load-' . $hook, [$this, 'load']);
        }
    }

    public static function url(int $userId, string $view = '', array $navigation = []): string
    {
        if (!Approvals::canManage($userId)) {
            return '';
        }
        $parent = 'profile.php';
        if (current_user_can('edit_users')) {
            $parent = 'users.php';
        }
        $query = ['page' => 'on-my-behalf-access', 'user_id' => $userId];
        if (in_array($view, self::VIEWS, true)) {
            $query['view'] = $view;
        }
        // add_query_arg() does not encode new values. Preserve each exact approval ID and search term.
        $query = array_map(static fn(string|int $value): string => rawurlencode((string) $value), $query + $navigation);
        return add_query_arg($query, admin_url($parent));
    }

    public function load(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation; ownership is checked before any record is read. POST intent is checked separately.
        $query = wp_unslash($_GET);
        $id = filter_var($query['user_id'] ?? get_current_user_id(), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if (!$id || !Approvals::canManage($id)) {
            wp_die(
                esc_html__('You may only manage your own MCP applications.', 'on-my-behalf-mcp-access'),
                '',
                ['response' => 403],
            );
        }
        $this->user = get_userdata($id);

        $view = $query['view'] ?? null;
        if ($view === 'consent') {
            if (isset($query['noheader'])) {
                wp_die(
                    esc_html__(
                        'This request cannot display the application approval screen.',
                        'on-my-behalf-mcp-access',
                    ),
                    '',
                    ['response' => 400],
                );
            }
            $this->consent = Consent::loadScreen($query['transaction'] ?? null);
            add_filter('admin_body_class', [$this, 'bodyClass']);
            global $title;
            $title = __('Authorize Application', 'on-my-behalf-mcp-access');
            return;
        }

        if (!in_array($view, self::VIEWS, true)) {
            $view = 'applications';
        }
        $this->view = $view;
        // Before table construction and admin-header.php publishes the native pagenow save target.
        ScreenOptions::setView($view);

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact method dispatch below must reject malformed methods, not sanitize them into accepted ones.
        $method = wp_unslash($_SERVER['REQUEST_METHOD'] ?? '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core processes its nonce-protected Screen Options operation, not an application mutation.
        if ($method !== 'GET' && ($method !== 'POST' || !isset($_POST['wp_screen_options']))) {
            if ($this->view === 'setup') {
                if (
                    $method !== 'POST'
                    || isset($query['noheader'])
                    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Match the exact action before the handler verifies the operation-bound nonce; sanitizing could accept malformed intent.
                    || wp_unslash($_POST['action'] ?? '') !== Settings::MAINTENANCE
                ) {
                    wp_die(
                        esc_html__('Invalid setup action. No changes were saved.', 'on-my-behalf-mcp-access'),
                        '',
                        ['response' => 400],
                    );
                }
                $this->setupMaintenance = Settings::maintenance();
            } else {
                $this->save();
            }
        }
        add_filter('admin_body_class', [$this, 'bodyClass']);

        $this->accessSaved =
            $this->view === 'actions' && ($query['on_my_behalf_access_saved'] ?? null) === '1';
        $this->accessRevoked =
            $this->view === 'applications' && ($query['on_my_behalf_access_updated'] ?? null) === '1';
        if (
            $this->view !== 'setup'
            && is_string($query['s'] ?? null)
            && ($this->view !== 'applications' || strlen($query['s']) <= 200)
        ) {
            $this->search = sanitize_text_field($query['s']);
        }
        if ($this->view === 'applications' && is_string($query['on_my_behalf_choose_ability'] ?? null)) {
            try {
                $this->chosenAbility =
                    AbilityAccess::catalog()[$query['on_my_behalf_choose_ability']] ?? null;
            } catch (Throwable) {
                // Optional navigation context never hides the application storage error.
            }
        }

        if ($this->view === 'actions') {
            try {
                $this->prepareActions($query);
                add_screen_option('per_page', ['default' => 20, 'option' => 'on_my_behalf_actions_per_page']);
            } catch (Throwable) {
                $this->grant = null;
                $this->table = null;
                $this->actionLoadError = __(
                    'This application approval is unavailable.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                    __('Return to your applications to inspect its current access.', 'on-my-behalf-mcp-access');
            }
        } elseif ($this->view === 'applications') {
            $this->prepareApplications($query);
        }

        if ($this->view === 'abilities') {
            add_screen_option('per_page', ['default' => 20, 'option' => 'on_my_behalf_actions_per_page']);
            try {
                if (!class_exists('WP_List_Table')) {
                    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
                }
                $catalog = AbilityAccess::catalog();
                $navigation = ActionListTable::navigation($query, $catalog, false);
                $_GET = wp_slash($navigation);
                $_REQUEST = wp_slash($navigation);

                $applications = ['grants' => [], 'clients' => []];
                try {
                    $store = new Store();
                    if ($store->hasTable()) {
                        $applications['grants'] = Approvals::readOwnGrants($store, $id);
                        foreach ($applications['grants'] as $grant) {
                            $applications['clients'][$grant['client_id']] = $store->get(
                                'client',
                                $grant['client_id'],
                            );
                        }
                    } elseif (
                        Approvals::hasSetupMarker()
                        || get_option('on_my_behalf_oauth_key_fingerprint', null) !== null
                    ) {
                        $applications = null;
                    }
                } catch (Throwable) {
                    // Approval context is optional: a failed read must not hide the native action catalog.
                    $applications = null;
                }

                $this->applicationLookupFailed = $applications === null;
                $this->table = new ActionListTable($catalog, [], false, $id, '', $navigation, $applications);
                $this->table->prepare_items();
            } catch (Throwable) {
                $this->table = null;
                $this->actionLoadError = __(
                    'The ability catalog could not be loaded. A website administrator needs to investigate.',
                    'on-my-behalf-mcp-access',
                );
            }
        }

        nocache_headers();
        // Keep core's admin referrer policy: Screen Options needs the same-origin return URL.
        $this->help();
    }

    private function prepareApplications(array $query): void
    {
        $this->applicationAdmin ??= new Applications();
        if ($this->applicationAdmin->revocationHeading() !== null) {
            // A bulk review was already prepared during POST handling.
            return;
        }

        try {
            $this->applicationAdmin->prepareConnections($this->user, $query);
        } catch (Throwable) {
            // Keep the bounded error recorded during preparation. Rendering never retries the read.
        }

        if ($this->applicationAdmin->revocationHeading() !== null) {
            return;
        }
        add_screen_option('per_page', [
            'default' => 20,
            'option' => 'on_my_behalf_approvals_per_page',
        ]);
    }

    private function prepareActions(array $query): void
    {
        if (!class_exists('WP_List_Table')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        }
        $this->applicationFilters = ApprovedApplicationListTable::navigation([
            's' => $query[ActionListTable::APPLICATION_SEARCH] ?? null,
            'on_my_behalf_ability' => $query['on_my_behalf_ability'] ?? null,
            'on_my_behalf_choose_ability' => $query['on_my_behalf_choose_ability'] ?? null,
        ]);
        $id = $query['on_my_behalf_connection'] ?? null;
        if (!is_string($id) || $id === '' || strlen($id) > 128) {
            throw new InvalidArgumentException('An exact application approval is required.');
        }
        ['grant' => $this->grant, 'client' => $this->applicationClient] = Approvals::loadConnection(
            $this->user->ID,
            $id,
        );
        $this->applicationName = Applications::applicationName($this->grant, $this->applicationClient);
        $catalog = AbilityAccess::catalog();
        $allowed = array_values(array_intersect($this->grant['abilities'], array_keys($catalog)));
        if (Approvals::canAllow($this->user->ID)) {
            // Verify only on this dedicated editor, not on the Applications list or Abilities catalog.
            $this->canAllow = Runtime::isReady();
            $this->allowSetupBlocked = !$this->canAllow;
        }
        $this->table = new ActionListTable(
            $catalog,
            $allowed,
            true,
            $this->user->ID,
            $id,
            ActionListTable::navigation($query, $catalog),
            accessSaved: $this->accessSaved,
            canAllow: $this->canAllow,
        );
        $this->table->prepare_items();
    }

    public function page(): void
    {
        if ($this->user === null) {
            $this->load();
        }
        if ($this->consent !== null) {
            Consent::renderForm(...$this->consent);
            return;
        }
        $this->render($this->user);
    }

    public function bodyClass(string $classes): string
    {
        return $classes . ' on-my-behalf-access-page';
    }

    public function notices(): void
    {
        if ($this->user === null || !Approvals::canManage($this->user->ID)) {
            return;
        }
        if ($this->accessSaved) {
            wp_admin_notice(esc_html__('Application access updated.', 'on-my-behalf-mcp-access'), [
                'id' => 'on-my-behalf-access-saved',
                'type' => 'success',
                'dismissible' => true,
                'attributes' => ['role' => 'status', 'tabindex' => '-1'],
            ]);
        }
        if ($this->accessRevoked) {
            wp_admin_notice(esc_html__('Selected approvals revoked.', 'on-my-behalf-mcp-access'), [
                'id' => 'on-my-behalf-approval-revoked',
                'type' => 'success',
                'dismissible' => true,
                'attributes' => ['role' => 'status', 'tabindex' => '-1'],
            ]);
        }
        Settings::setupNotice($this->view !== 'setup');
    }

    public function assets(string $hook): void
    {
        if ($hook === $this->pageHook) {
            AbilitySelection::enqueue();
        }
    }

    public function help(): void
    {
        Settings::help($this->view);
    }

    public function render(WP_User $user): void
    {
        if (!Approvals::canManage($user->ID)) {
            return;
        }
        $heading = __('Abilities', 'on-my-behalf-mcp-access');
        $revocationHeading = null;
        if ($this->view === 'applications') {
            $revocationHeading = $this->applicationAdmin?->revocationHeading();
            $heading = $revocationHeading ?? __('Applications', 'on-my-behalf-mcp-access');
        } elseif ($this->view === 'setup') {
            $heading = __('Setup', 'on-my-behalf-mcp-access');
        }
        if ($this->view === 'actions' && $this->grant !== null) {
            /* translators: %s: application name. */
            $heading = sprintf(__('Manage access: %s', 'on-my-behalf-mcp-access'), $this->applicationName);
        } elseif ($this->view === 'actions') {
            $heading = __('Application access', 'on-my-behalf-mcp-access');
        }
        $revoking = $revocationHeading !== null;
        $setupAvailable =
            $this->view === 'applications'
            && !$revoking
            && $this->applicationAdmin?->isShowingList($user)
            && Settings::setupIssue() === null;
        $canConnect = $setupAvailable && UserAccess::isAvailable($user);
        echo '<div class="wrap on-my-behalf-admin" id="on-my-behalf-access">';
        if ($this->view === 'actions') {
            $back = self::url($user->ID, 'applications', $this->applicationFilters);
            echo '<p class="on-my-behalf-back"><a href="' .
                esc_url($back) .
                '">' .
                esc_html__('Back to Applications', 'on-my-behalf-mcp-access') .
                '</a></p>';
        }
        echo '<h1 class="wp-heading-inline" id="on-my-behalf-page-heading" tabindex="-1">' .
            esc_html($heading) .
            '</h1>';
        if (!$revoking && $this->view === 'applications' && $this->chosenAbility !== null) {
            echo '<span class="subtitle">' .
                sprintf(
                    /* translators: %s: chosen ability label. */
                    esc_html__('Choose an application for: %s', 'on-my-behalf-mcp-access'),
                    '<strong>' . esc_html($this->chosenAbility->get_label()) . '</strong>',
                ) .
                '</span>';
        }
        if (!$revoking && $this->search !== '') {
            echo '<span class="subtitle">' .
                sprintf(
                    /* translators: %s: the validated search term. */
                    esc_html__('Search results for: %s', 'on-my-behalf-mcp-access'),
                    '<strong>' . esc_html($this->search) . '</strong>',
                ) .
                '</span>';
        }
        echo '<hr class="wp-header-end">';
        if (!$revoking) {
            if ($this->view !== 'actions') {
                Settings::navigation($this->view);
            }
            $this->notices();
        }
        if ($this->view === 'setup') {
            Settings::setup($this->setupMaintenance);
        } elseif ($this->view === 'actions') {
            if ($this->actionLoadError !== null) {
                wp_admin_notice(esc_html($this->actionLoadError), ['type' => 'error']);
            } elseif ($this->grant !== null) {
                $this->actions();
            }
        } elseif ($this->view === 'applications') {
            if (!$revoking) {
                if ($this->chosenAbility !== null) {
                    echo '<p>' .
                        esc_html__('Choose an application to review its access.', 'on-my-behalf-mcp-access') . ' ' .
                        esc_html__('It does not need to allow this item yet.', 'on-my-behalf-mcp-access') . ' ' .
                        esc_html__('Use Allow or Disallow in the editor to change access.', 'on-my-behalf-mcp-access') .
                        '</p>';
                } elseif ($this->applicationAdmin?->hasApprovals()) {
                    echo '<p>' .
                        esc_html__(
                            'These are your saved approvals, not a list of active connections.',
                            'on-my-behalf-mcp-access',
                        ) .
                        '</p>';
                }
            }
            if ($setupAvailable && !$canConnect) {
                echo '<p>' .
                    esc_html__(
                        'Your account cannot connect applications. Ask a website administrator for help.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p>';
            }
            $this->applicationAdmin?->connectionSection($user, $canConnect);
        } else {
            $catalogGuide = __('Browse the abilities your site offers to applications.', 'on-my-behalf-mcp-access');
            if ($this->table?->hasCatalogViews()) {
                $catalogGuide = __(
                    'Mine shows what your account can approve. All shows what the site offers to applications.',
                    'on-my-behalf-mcp-access',
                );
            } elseif ($this->table !== null && !$this->table->catalogEligibilityUnavailable()) {
                $catalogGuide = __(
                    'Browse the abilities your account can approve for applications.',
                    'on-my-behalf-mcp-access',
                );
            }
            echo '<p>' .
                esc_html($catalogGuide) . ' ' .
                esc_html__('Looking at an ability here does not grant access.', 'on-my-behalf-mcp-access') .
                '</p>';
            if ($this->actionLoadError !== null) {
                wp_admin_notice(esc_html($this->actionLoadError), ['type' => 'error']);
            } elseif ($this->table !== null) {
                if ($this->table->catalogEligibilityUnavailable()) {
                    wp_admin_notice(
                        esc_html__(
                            'WordPress could not check which abilities your account can approve.',
                            'on-my-behalf-mcp-access',
                        ),
                        ['type' => 'warning'],
                    );
                }
                if ($this->applicationLookupFailed) {
                    wp_admin_notice(
                        esc_html__('Application approvals could not be loaded.', 'on-my-behalf-mcp-access') . ' ' .
                        esc_html__(
                            'The ability catalog is still available; use Applications to inspect the problem.',
                            'on-my-behalf-mcp-access',
                        ),
                        ['type' => 'warning'],
                    );
                } elseif (!$this->table->hasAvailableApprovals()) {
                    echo '<p><a class="button" href="' .
                        esc_url(Settings::url()) .
                        '">' .
                        esc_html__('Connection setup', 'on-my-behalf-mcp-access') .
                        '</a></p>';
                }
                echo '<form method="get" action="' .
                    esc_url(self::url($user->ID, 'abilities')) .
                    '" id="on-my-behalf-catalog-form"><input type="hidden" name="page" ' .
                    'value="on-my-behalf-access"><input type="hidden" name="view" value="abilities"><input ' .
                    'type="hidden" name="user_id" value="' .
                    esc_attr((string) $user->ID) .
                    '">';
                echo '<input type="hidden" name="on_my_behalf_status" value="' .
                    esc_attr($this->table->currentNavigation()['on_my_behalf_status']) .
                    '">';
                $this->table->views();
                $this->table->search_box(
                    esc_html__('Search abilities', 'on-my-behalf-mcp-access'),
                    'on-my-behalf-catalog',
                );
                $this->table->display();
                echo '</form>';
            }
        }
        echo '</div>';
    }

    private function actions(): void
    {
        echo '<section id="on-my-behalf-panel-actions" aria-label="' .
            esc_attr__('Application abilities', 'on-my-behalf-mcp-access') .
            '">';
        Applications::applicationDetails($this->grant, $this->applicationClient);
        Applications::approvalReference($this->grant);
        if ($this->allowSetupBlocked) {
            wp_admin_notice(Settings::blockedConnectionMessage(), [
                'type' => 'warning',
                'attributes' => ['id' => 'on-my-behalf-oauth-setup'],
            ]);
        }
        $guidance = $this->canAllow
            ? __('Use Allow or Disallow to change this approval.', 'on-my-behalf-mcp-access') . ' ' .
            __(
                'Checkboxes select rows for a bulk change; they don’t change access on their own.',
                'on-my-behalf-mcp-access',
            )
            : __('You can still use Disallow to remove saved access.', 'on-my-behalf-mcp-access');
        echo '<p>' . esc_html($guidance) . '</p>';
        if ($this->canAllow) {
            echo '<p>' . esc_html__(
                'Allowing another ability lets the application use it as you, even while you’re signed out.',
                'on-my-behalf-mcp-access',
            ) . ' ' . esc_html__(
                'It may receive private data or make changes, including to site settings, depending on the ability.',
                'on-my-behalf-mcp-access',
            ) . '</p>';
        }
        if (array_diff($this->grant['abilities'], array_keys(AbilityAccess::catalog())) !== []) {
            wp_admin_notice(
                esc_html__(
                    'Some previously approved abilities are no longer offered.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'They cannot be used now but may be allowed again if the provider offers them under the same ID.',
                    'on-my-behalf-mcp-access',
                ) . ' ' . esc_html__(
                    'Revoke this approval to remove those saved choices.',
                    'on-my-behalf-mcp-access',
                ),
                ['type' => 'warning'],
            );
        }
        $this->table->views();
        echo '<form method="post" action="' .
            esc_url($this->table->url()) .
            '" id="on-my-behalf-actions-form">';
        echo '<input type="hidden" name="page" value="on-my-behalf-access"><input type="hidden" name="view" ' .
            'value="actions"><input type="hidden" name="user_id" value="' .
            esc_attr((string) $this->user->ID) .
            '"><input type="hidden" name="on_my_behalf_connection" value="' .
            esc_attr($this->grant['id']) .
            '">';
        $navigation = $this->table->currentNavigation();
        $returnKeys = [
            'on_my_behalf_status',
            'on_my_behalf_ability',
            'on_my_behalf_choose_ability',
            ActionListTable::APPLICATION_SEARCH,
        ];
        foreach ($returnKeys as $key) {
            if (isset($navigation[$key])) {
                echo '<input type="hidden" name="' .
                    esc_attr($key) .
                    '" value="' .
                    esc_attr($navigation[$key]) .
                    '">';
            }
        }
        wp_nonce_field(
            'on_my_behalf_application_' . $this->user->ID . '_' . $this->grant['id'],
            'on_my_behalf_access_nonce',
            false,
        );
        echo '<input type="hidden" name="on_my_behalf_access_form" value="actions">';
        $this->table->search_box(
            esc_html__('Search abilities', 'on-my-behalf-mcp-access'),
            'on-my-behalf-actions',
        );
        $this->table->display();
        echo '</form>';
        $this->table->actionForms();
        echo '</section>';
    }

    public function save(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- updateAccess validates POST, exact current-user/application authority, nonce and strict operation shapes without transforming IDs.
        $post = wp_unslash($_POST);
        if (($post['on_my_behalf_connections_form'] ?? null) === 'bulk') {
            $this->applicationAdmin ??= new Applications();
            $this->applicationAdmin->prepareBulkRevocation($post);
            return;
        }
        $result = $this->updateAccess($post);
        if (is_wp_error($result)) {
            $message = esc_html($result->get_error_message());
            if ($result->get_error_code() === 'on_my_behalf_uncertain') {
                $url = self::actionUrl(get_current_user_id(), $post['on_my_behalf_connection']);
                $message .=
                    ' <a href="' .
                    esc_url($url) .
                    '">' .
                    esc_html__('Reload and check saved access', 'on-my-behalf-mcp-access') .
                    '</a>';
            }
            wp_die(wp_kses_post($message), '', ['response' => absint($result->get_error_data()['status'])]);
        }
        $navigation = $result['navigation'] + ['on_my_behalf_access_saved' => '1'];
        $url = self::actionUrl($result['id'], $result['grant']['id'], $navigation);
        wp_safe_redirect($url . '#on-my-behalf-access-saved');
        exit;
    }

    private static function actionUrl(int $id, string $grantId, array $navigation = []): string
    {
        return self::url($id, 'actions', ['on_my_behalf_connection' => $grantId] + $navigation);
    }

    private function updateAccess(array $post): array|\WP_Error
    {
        $id = filter_var($post['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $grantId = $post['on_my_behalf_connection'] ?? null;
        $rawNonce = $post['on_my_behalf_access_nonce'] ?? null;
        $nonce = is_string($rawNonce) ? sanitize_text_field($rawNonce) : '';
        if (
            !isset($_SERVER['REQUEST_METHOD'])
            || $_SERVER['REQUEST_METHOD'] !== 'POST'
            || !$id
            || !Approvals::canManage($id)
            || !is_string($grantId)
            || $grantId === ''
            || strlen($grantId) > 128
            || ($this->user !== null && $this->user->ID !== $id)
            || $nonce !== $rawNonce
            || !wp_verify_nonce($nonce, 'on_my_behalf_application_' . $id . '_' . $grantId)
        ) {
            return new \WP_Error(
                'on_my_behalf_authorization',
                __(
                    'Application access could not be authorized. Reload MCP Access and try again.',
                    'on-my-behalf-mcp-access',
                ),
                ['status' => 403],
            );
        }
        try {
            if (
                ($post['on_my_behalf_access_form'] ?? null) !== 'actions'
                || array_key_exists('on_my_behalf_access_enabled', $post)
                || array_key_exists('on_my_behalf_access_abilities', $post)
            ) {
                throw new InvalidArgumentException('Invalid application form.');
            }
            Approvals::loadConnection($id, $grantId);
            if (!class_exists('WP_List_Table')) {
                require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
            }
            if (
                array_key_exists('filter_action', $post)
                && (array_key_exists('on_my_behalf_apply', $post) || array_key_exists('bulk_action', $post))
            ) {
                throw new InvalidArgumentException('Conflicting filter and mutation.');
            }
            if (
                array_key_exists('filter_action', $post)
                || (!array_key_exists('bulk_action', $post) && !array_key_exists('on_my_behalf_apply', $post))
            ) {
                $navigation = ActionListTable::navigation($post, AbilityAccess::catalog());
                if (array_key_exists('filter_action', $post)) {
                    unset($navigation['paged']);
                }
                wp_safe_redirect(self::actionUrl($id, $grantId, $navigation));
                exit;
            }
            if (
                array_key_exists('on_my_behalf_apply', $post)
                && ($post['on_my_behalf_apply'] !== '1'
                    || array_key_exists('bulk_action', $post)
                    || array_key_exists('action2', $post))
            ) {
                throw new InvalidArgumentException('Invalid row submission.');
            }
            if (
                array_key_exists('bulk_action', $post)
                && (!is_string($post['bulk_action']) || $post['bulk_action'] === '')
            ) {
                throw new InvalidArgumentException('Invalid bulk submission.');
            }
            $operation = $post['action'] ?? '-1';
            $secondary = $post['action2'] ?? '-1';
            if (
                !in_array($operation, ['-1', 'allow', 'disallow'], true)
                || !in_array($secondary, ['-1', 'allow', 'disallow'], true)
            ) {
                throw new InvalidArgumentException('Invalid operation.');
            }
            if ($operation === '-1') {
                $operation = $secondary;
            } elseif ($secondary !== '-1' && $secondary !== $operation) {
                throw new InvalidArgumentException('Conflicting operations.');
            }
            if (!in_array($operation, ['allow', 'disallow'], true)) {
                throw new InvalidArgumentException('No operation.');
            }
            $catalog = AbilityAccess::catalog();
            $navigation = ActionListTable::navigation($post, $catalog);
            $selected = Approvals::selectedAbilities(
                $post['on_my_behalf_selected_actions'] ?? null,
                array_keys($catalog),
            );
            if ($selected === [] || (isset($post['on_my_behalf_apply']) && count($selected) !== 1)) {
                throw new InvalidArgumentException('Invalid row/selection count.');
            }
        } catch (Throwable) {
            return new \WP_Error(
                'on_my_behalf_invalid',
                __('Invalid application access settings. Nothing was saved.', 'on-my-behalf-mcp-access'),
                ['status' => 400],
            );
        }
        try {
            $grant = Approvals::updateAbilities($id, $grantId, $selected, $operation);
        } catch (InvalidArgumentException) {
            return new \WP_Error(
                'on_my_behalf_invalid',
                __('Invalid application access settings. Nothing was saved.', 'on-my-behalf-mcp-access'),
                ['status' => 400],
            );
        } catch (Throwable) {
            return new \WP_Error(
                'on_my_behalf_uncertain',
                __('Application access could not be confirmed.', 'on-my-behalf-mcp-access') . ' ' .
                __('Reload MCP Access to inspect current access before trying again.', 'on-my-behalf-mcp-access'),
                ['status' => 400],
            );
        }
        return ['id' => $id, 'grant' => $grant, 'navigation' => $navigation];
    }
}
