<?php

/** Native approved-application tables and target-bound revocation submissions. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\OAuth\Registration;
use OnMyBehalf\OAuth\Store;
use Throwable;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class Applications
{
    private ?ApprovedApplicationListTable $table = null;
    private ?string $connectionLoadError = null;
    private ?int $connectionUserId = null;
    private bool $hasApprovals = false;
    private array $reviewGrants = [];
    private array $reviewClients = [];
    private array $returnNavigation = [];

    /** Personal display metadata never changes client identity or approval authority. */
    public static function applicationName(array $grant, ?array $client): string
    {
        if (is_string($grant['label'] ?? null) && $grant['label'] !== '') {
            return $grant['label'];
        }
        if (is_string($client['name'] ?? null)) {
            return $client['name'];
        }
        return __('Unknown application', 'on-my-behalf-mcp-access');
    }

    /** Registered metadata, not necessarily the address used by this particular approval. */
    public static function applicationDetails(array $grant, ?array $client, bool $originsOnly = false): void
    {
        if (!$client || !Registration::isLiveClient($client, $grant['client_id'])) {
            return;
        }
        if (self::applicationName($grant, $client) !== $client['name']) {
            echo '<p class="description">' .
                /* translators: %s: the application’s self-reported name. */
                esc_html(sprintf(__('Application name: %s', 'on-my-behalf-mcp-access'), $client['name'])) .
                '</p>';
        }
        $addresses = $client['redirects'];
        if ($originsOnly) {
            $addresses = array_unique(array_map([Consent::class, 'returnOrigin'], $addresses));
        } else {
            echo '<p>' . esc_html__('Registered return addresses:', 'on-my-behalf-mcp-access') . '</p>';
        }
        echo '<ul class="on-my-behalf-addresses">';
        foreach ($addresses as $address) {
            echo '<li><code>' . esc_html($address) . '</code></li>';
        }
        echo '</ul>';
    }

    public static function approvalReference(array $grant): void
    {
        echo '<p class="description">' .
            esc_html__('Approval reference:', 'on-my-behalf-mcp-access') .
            ' <code>' .
            esc_html($grant['id']) .
            '</code></p>';
    }

    private function connectionUser(mixed $raw): \WP_User
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id || !Approvals::canManage($id)) {
            wp_die(
                esc_html__('You may not manage connections for this user.', 'on-my-behalf-mcp-access'),
                '',
                ['response' => 403],
            );
        }
        return get_userdata($id);
    }

    /** Prepare from unslashed navigation before admin-header so native pagination can redirect safely. */
    public function prepareConnections(\WP_User $user, array $query): void
    {
        if (!Approvals::canManage($user->ID)) {
            return;
        }
        if (!class_exists('WP_List_Table')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        }

        $this->connectionUserId = $user->ID;
        $this->table = null;
        $this->hasApprovals = false;
        $this->reviewGrants = [];
        $this->reviewClients = [];
        $this->returnNavigation = [];

        if (($query['on_my_behalf_view'] ?? null) === 'revoke') {
            $this->connectionLoadError = 'approval';
            $this->returnNavigation = ApprovedApplicationListTable::navigation($query);
            $this->prepareRevocation($user, [$query['on_my_behalf_connection'] ?? null]);
            return;
        }

        $this->connectionLoadError = 'database';
        $store = new Store();
        $hasTable = $store->hasTable();
        if (
            !$hasTable
            && (Approvals::hasSetupMarker() || get_option('on_my_behalf_oauth_key_fingerprint', null) !== null)
        ) {
            $this->connectionLoadError = 'missing';
            return;
        }

        $grants = [];
        $clients = [];
        if ($hasTable) {
            try {
                $grants = Approvals::readOwnGrants($store, $user->ID);
                foreach ($grants as $grant) {
                    $clients[$grant['client_id']] = $store->get('client', $grant['client_id']);
                }
            } catch (\JsonException | \TypeError | \UnexpectedValueException $error) {
                $this->connectionLoadError = 'invalid';
                throw $error;
            }
        }

        $this->connectionLoadError = 'display';
        $this->table = new ApprovedApplicationListTable(
            $grants,
            $clients,
            $user->ID,
            $query,
            ($query['on_my_behalf_access_updated'] ?? null) === '1',
        );
        $this->table->prepare_items();
        $this->hasApprovals = $grants !== [];
        $this->connectionLoadError = null;
    }

    public function isShowingList(\WP_User $user): bool
    {
        return $this->connectionUserId === $user->ID
            && $this->table !== null
            && $this->connectionLoadError === null;
    }

    public function hasApprovals(): bool
    {
        return $this->hasApprovals;
    }

    /** Native bulk Apply opens a read-only confirmation; only the final target-bound POST can revoke. */
    public function prepareBulkRevocation(array $post): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html__('Application updates require a POST request.', 'on-my-behalf-mcp-access'), '', [
                'response' => 405,
            ]);
        }
        $user = $this->connectionUser($post['user_id'] ?? null);
        if (
            ($post['on_my_behalf_connections_form'] ?? null) !== 'bulk'
            || ($post['view'] ?? null) !== 'applications'
        ) {
            wp_die(
                esc_html__(
                    'Invalid application revocation request. Nothing was saved.',
                    'on-my-behalf-mcp-access',
                ),
                '',
                ['response' => 400],
            );
        }
        if (!class_exists('WP_List_Table')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        }

        $navigation = ApprovedApplicationListTable::navigation($post);
        if (!array_key_exists('bulk_action', $post)) {
            // Search, Filter and pagination remain navigation, even with checked rows or a selected operation.
            wp_safe_redirect(add_query_arg($navigation, McpAccess::url($user->ID, 'applications')));
            exit;
        }

        check_admin_referer('bulk-on-my-behalf-approvals');
        $operation = $post['action'] ?? '-1';
        $secondary = $post['action2'] ?? '-1';
        $selected = $post['on_my_behalf_selected_approvals'] ?? null;
        if (
            array_key_exists('filter_action', $post)
            || !is_string($post['bulk_action'])
            || $post['bulk_action'] === ''
            || !in_array($operation, ['-1', 'revoke'], true)
            || !in_array($secondary, ['-1', 'revoke'], true)
            || ($operation !== 'revoke' && $secondary !== 'revoke')
            || !is_array($selected)
            || !array_is_list($selected)
            || $selected === []
            || count($selected) > 128
        ) {
            wp_die(
                esc_html__(
                    'Select between 1 and 128 applications to revoke. No changes were saved.',
                    'on-my-behalf-mcp-access',
                ),
                '',
                ['response' => 400],
            );
        }

        $this->connectionUserId = $user->ID;
        $this->returnNavigation = $navigation;
        $this->connectionLoadError = 'approval';
        try {
            $this->prepareRevocation($user, $selected);
        } catch (Throwable) {
            // Keep the bounded confirmation error and validated return navigation.
        }
    }

    private function prepareRevocation(\WP_User $user, array $selected): void
    {
        $store = new Store();
        $grants = [];
        $clients = [];
        foreach ($selected as $id) {
            if (!is_string($id) || $id === '' || strlen($id) > 128 || isset($grants[$id])) {
                throw new InvalidArgumentException('Invalid approval selection.');
            }
            $grant = Approvals::readOwnGrant($store, $user->ID, $id);
            if ($grant['revoked']) {
                throw new InvalidArgumentException('Approval already revoked.');
            }
            $grants[$id] = $grant;
            $clients[$grant['client_id']] = $store->get('client', $grant['client_id']);
        }

        $this->reviewGrants = $grants;
        $this->reviewClients = $clients;
        $this->connectionLoadError = null;
    }

    /** Preserve the existing single-target nonce; bulk confirmation binds the exact canonical target set. */
    private static function revocationNonce(int $userId, array $ids): string
    {
        if (count($ids) === 1) {
            return 'on_my_behalf_connections_' . $userId . '_' . $ids[0];
        }
        sort($ids, SORT_STRING);
        return 'on_my_behalf_connections_' . $userId . '_bulk_' . hash('sha256', wp_json_encode($ids));
    }

    /** Includes the bounded failure state so it cannot fall back to the approvals list. */
    public function revocationHeading(): ?string
    {
        if ($this->connectionLoadError === 'approval') {
            return __('Revoke approval', 'on-my-behalf-mcp-access');
        }
        if ($this->reviewGrants === []) {
            return null;
        }
        if (count($this->reviewGrants) > 1) {
            return __('Revoke these application approvals?', 'on-my-behalf-mcp-access');
        }
        $grant = reset($this->reviewGrants);
        return sprintf(
            /* translators: %s: the application name shown in Applications. */
            __('Revoke approval for %s?', 'on-my-behalf-mcp-access'),
            self::applicationName($grant, $this->reviewClients[$grant['client_id']] ?? null),
        );
    }

    private function returnUrl(int $userId): string
    {
        return add_query_arg($this->returnNavigation, McpAccess::url($userId, 'applications'));
    }

    private function renderRevocation(\WP_User $user): void
    {
        $count = count($this->reviewGrants);
        echo '<div class="card on-my-behalf-task-card">';
        echo '<p>' .
            /* translators: %s: the WordPress account name. */
            esc_html(sprintf(__('WordPress account: %s', 'on-my-behalf-mcp-access'), $user->user_login)) .
            '</p><ul class="on-my-behalf-review-list">';
        foreach ($this->reviewGrants as $grant) {
            $client = $this->reviewClients[$grant['client_id']] ?? null;
            echo '<li>';
            if ($count > 1) {
                echo '<strong>' . esc_html(self::applicationName($grant, $client)) . '</strong>';
            }
            self::applicationDetails($grant, $client);
            self::approvalReference($grant);
            echo '</li>';
        }
        echo '</ul><p>' .
            esc_html(
                _n(
                    'This approval will no longer give the application access to your account.',
                    'These approvals will no longer give the applications access to your account.',
                    $count,
                    'on-my-behalf-mcp-access',
                ),
            ) .
            '</p>';
        echo '<p>' .
            esc_html__('Any other approvals for the same applications stay in place.', 'on-my-behalf-mcp-access') .
            ' ' . esc_html__(
                'Work already running may finish. Completed edits are not undone.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            esc_html(
                _n(
                    'To replace this approval, reconnect from the application.',
                    'To replace these approvals, reconnect from each application.',
                    $count,
                    'on-my-behalf-mcp-access',
                ),
            ) .
            '</p>';
        echo '<form method="post" action="' .
            esc_url(admin_url('admin-post.php')) .
            '" id="on-my-behalf-revoke-confirmation">';
        echo '<input type="hidden" name="action" value="on_my_behalf_connections"><input type="hidden" ' .
            'name="user_id" value="' .
            esc_attr((string) $user->ID) .
            '"><input type="hidden" name="on_my_behalf_connections_form" value="1">';
        foreach ($this->returnNavigation as $key => $value) {
            echo '<input type="hidden" name="' .
                esc_attr($key) .
                '" value="' .
                esc_attr((string) $value) .
                '">';
        }
        foreach ($this->reviewGrants as $grant) {
            echo '<input type="hidden" name="on_my_behalf_connections[' .
                esc_attr($grant['id']) .
                '][present]" value="1"><input type="hidden" name="on_my_behalf_connections[' .
                esc_attr($grant['id']) .
                '][revoke]" value="1">';
        }
        wp_nonce_field(
            self::revocationNonce($user->ID, array_keys($this->reviewGrants)),
            'on_my_behalf_connections_nonce',
            false,
        );
        echo '<p class="on-my-behalf-toolbar">';
        submit_button(
            _n('Revoke approval', 'Revoke approvals', $count, 'on-my-behalf-mcp-access'),
            'delete',
            'submit',
            false,
        );
        echo ' <a href="' .
            esc_url($this->returnUrl($user->ID)) .
            '">' .
            esc_html__('Cancel', 'on-my-behalf-mcp-access') .
            '</a></p></form></div>';
    }

    public function connectionSection(\WP_User $user, bool $canConnect = false): void
    {
        if ($this->connectionUserId !== $user->ID || !Approvals::canManage($user->ID)) {
            return;
        }
        if ($this->connectionLoadError !== null) {
            if ($this->connectionLoadError === 'approval') {
                wp_admin_notice(
                    esc_html__(
                        'The selected approval could not be loaded. No changes were made.',
                        'on-my-behalf-mcp-access',
                    ),
                    ['type' => 'error'],
                );
                echo '<p><a href="' .
                    esc_url($this->returnUrl($user->ID)) .
                    '">' .
                    esc_html__('Back to Applications', 'on-my-behalf-mcp-access') .
                    '</a></p>';
                return;
            }
            self::dataError($this->connectionLoadError);
            return;
        }
        if ($this->reviewGrants !== []) {
            $this->renderRevocation($user);
            return;
        }
        if (!$this->hasApprovals) {
            Settings::connectionGuide($canConnect);
            return;
        }
        echo '<form method="post" action="' .
            esc_url(McpAccess::url($user->ID, 'applications') . '#on-my-behalf-page-heading') .
            '" id="on-my-behalf-approvals-search">';
        echo '<input type="hidden" name="page" value="on-my-behalf-access"><input type="hidden" name="view" ' .
            'value="applications"><input type="hidden" name="user_id" value="' .
            esc_attr((string) $user->ID) .
            '"><input type="hidden" name="on_my_behalf_connections_form" value="bulk">';
        $this->table->search_box(
            esc_html__('Search approved applications', 'on-my-behalf-mcp-access'),
            'on-my-behalf-approvals',
        );
        $this->table->display();
        echo '</form>';
    }

    /** Shared read-failure guidance, never raw SQL, record contents or key material. */
    public static function dataError(string $reason): void
    {
        $message = __(
            'An unexpected error prevented the application list from being displayed.',
            'on-my-behalf-mcp-access',
        );
        $guidance = __('The website maintainer needs to investigate this error.', 'on-my-behalf-mcp-access');
        if ($reason === 'database') {
            $message = __(
                'Saved application data cannot be read from the website’s database.',
                'on-my-behalf-mcp-access',
            );
            $guidance = __('Check the database connection and access permissions.', 'on-my-behalf-mcp-access');
        } elseif ($reason === 'missing') {
            $message = __(
                'The database table for application connections is missing or inaccessible.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __('Existing registrations and approvals cannot be read.', 'on-my-behalf-mcp-access');
            $guidance = __(
                'Check the database configuration and restore missing connection data if needed.',
                'on-my-behalf-mcp-access',
            );
        } elseif ($reason === 'invalid') {
            $message = __(
                'Saved application connection data is invalid and cannot be displayed safely.',
                'on-my-behalf-mcp-access',
            );
            $guidance = __(
                'Check the saved connection data and restore a valid backup if needed.',
                'on-my-behalf-mcp-access',
            );
        }
        if (current_user_can('manage_options')) {
            $message = esc_html($message) . ' ' . esc_html($guidance);
        } else {
            $message =
                esc_html($message) .
                ' ' .
                esc_html__('Contact a website administrator for help.', 'on-my-behalf-mcp-access');
        }
        wp_admin_notice($message, [
            'type' => 'error',
            'additional_classes' => ['inline'],
            'attributes' => ['role' => 'alert'],
        ]);
    }

    public function saveConnections(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html__('Application updates require a POST request.', 'on-my-behalf-mcp-access'), '', [
                'response' => 405,
            ]);
        }
        $post = wp_unslash($_POST);
        $user = $this->connectionUser($post['user_id'] ?? null);
        $input = $post['on_my_behalf_connections'] ?? null;
        if (
            ($post['on_my_behalf_connections_form'] ?? null) !== '1'
            || !is_array($input)
            || $input === []
            || count($input) > 128
        ) {
            wp_die(
                esc_html__(
                    'Invalid application revocation request. Nothing was saved.',
                    'on-my-behalf-mcp-access',
                ),
                '',
                ['response' => 400],
            );
        }
        $grantIds = array_keys($input);
        foreach ($grantIds as $grantId) {
            if (!is_string($grantId) || $grantId === '' || strlen($grantId) > 128) {
                wp_die(
                    esc_html__('Invalid application revocation request. Nothing was saved.', 'on-my-behalf-mcp-access'),
                    '',
                    ['response' => 400],
                );
            }
        }
        check_admin_referer(self::revocationNonce($user->ID, $grantIds), 'on_my_behalf_connections_nonce');
        $message = null;
        try {
            foreach ($input as $change) {
                if (
                    !is_array($change)
                    || count($change) !== 2
                    || ($change['present'] ?? null) !== '1'
                    || ($change['revoke'] ?? null) !== '1'
                ) {
                    throw new InvalidArgumentException('Invalid revocation request.');
                }
            }
            Approvals::revokeConnections($user->ID, $grantIds);
        } catch (InvalidArgumentException) {
            $message = esc_html__(
                'Application revocation was rejected before saving. No changes were made.',
                'on-my-behalf-mcp-access',
            );
        } catch (Throwable) {
            $message = esc_html__(
                'The connection update could not be confirmed. Reload to inspect current access before trying again.',
                'on-my-behalf-mcp-access',
            );
        }
        if ($message !== null) {
            $message .=
                ' <a href="' .
                esc_url(McpAccess::url($user->ID, 'applications')) .
                '">' .
                esc_html__('Reload your applications', 'on-my-behalf-mcp-access') .
                '</a>';
            wp_die(wp_kses_post($message), '', ['response' => 400]);
        }
        if (!class_exists('WP_List_Table')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        }
        $navigation = ApprovedApplicationListTable::navigation($post) + [
            'on_my_behalf_access_updated' => '1',
        ];
        wp_safe_redirect(
            add_query_arg($navigation, McpAccess::url($user->ID, 'applications')) .
                '#on-my-behalf-approval-revoked',
        );
        exit;
    }
}
