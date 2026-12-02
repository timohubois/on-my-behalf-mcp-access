<?php

/** Native account approval list with a separate exact-target revocation review. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\OAuth\Grant;
use OnMyBehalf\OAuth\Registration;
use OnMyBehalf\OAuth\Server;
use WP_List_Table;

defined('ABSPATH') || exit;

final class ApprovedApplicationListTable extends WP_List_Table
{
    private array $query;
    private array $nameCounts = [];
    private ?array $offeredAbilities = null;
    private ?array $approvalCandidates = null;

    /** Keep complete native grants, clients and abilities; presentation metadata stays separate. */
    public function __construct(
        private array $grants,
        private array $clients,
        private int $userId,
        array $query,
        private bool $accessRevoked = false,
    ) {
        parent::__construct([
            'plural' => 'on-my-behalf-approvals',
            'singular' => 'on-my-behalf-approval',
            'ajax' => false,
            'screen' => get_current_screen(),
        ]);

        // Compare the full set so references stay available across filters and pages.
        foreach ($this->grants as $grant) {
            $name = $this->applicationName($grant);
            $this->nameCounts[$name] = ($this->nameCounts[$name] ?? 0) + 1;
        }

        $this->query = self::navigation($query);
        // Core search also knows unrelated media parameters; they are not navigation on these pages.
        unset($_REQUEST['post_mime_type'], $_REQUEST['detached']);
        foreach (
            ['s' => '', 'orderby' => 'application', 'order' => 'asc', 'paged' => 1] as $key => $default
        ) {
            $value = wp_slash($this->query[$key] ?? $default);
            $_GET[$key] = $value;
            $_REQUEST[$key] = $value;
        }
    }

    public static function navigation(array $query): array
    {
        $valid = [];
        foreach (
            ['orderby' => ['application', 'actions', 'registered'], 'order' => ['asc', 'desc']] as $key => $values
        ) {
            if (is_string($query[$key] ?? null) && in_array($query[$key], $values, true)) {
                $valid[$key] = $query[$key];
            }
        }

        try {
            $catalog = AbilityAccess::catalog();
            $ability = $query['on_my_behalf_ability'] ?? null;
            if (is_string($ability) && isset($catalog[$ability])) {
                $valid['on_my_behalf_ability'] = $ability;
            }
            $chosen = $query['on_my_behalf_choose_ability'] ?? null;
            if (is_string($chosen) && isset($catalog[$chosen])) {
                $valid['on_my_behalf_choose_ability'] = $chosen;
                // Reviewing access does not require the application to allow the item already.
                unset($valid['on_my_behalf_ability']);
            }
        } catch (\Throwable) {
            // A failed catalog lookup cannot turn navigation into an uncertain revocation.
        }

        if (is_string($query['s'] ?? null) && strlen($query['s']) <= 200) {
            $valid['s'] = sanitize_text_field($query['s']);
        }
        $page = filter_var($query['paged'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX],
        ]);
        if ($page !== false) {
            $valid['paged'] = $page;
        }
        if (isset($query['filter_action'])) {
            unset($valid['paged']);
        }
        return $valid;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function prepare_items(): void
    {
        $search = $this->query['s'] ?? '';
        $ability = $this->query['on_my_behalf_ability'] ?? null;
        $items = array_filter($this->grants, function (array $grant) use ($search, $ability): bool {
            if ($ability !== null && !in_array($ability, $grant['abilities'], true)) {
                return false;
            }
            if ($ability !== null || isset($this->query['on_my_behalf_choose_ability'])) {
                $client = $this->clients[$grant['client_id']] ?? null;
                if (
                    $grant['resource'] !== Server::resource()
                    || !$client
                    || !Registration::isLiveClient($client, $grant['client_id'])
                ) {
                    return false;
                }
            }
            return $search === '' || stripos($this->applicationName($grant), $search) !== false;
        });

        $orderby = $this->query['orderby'] ?? 'application';
        $descending = ($this->query['order'] ?? 'asc') === 'desc';
        usort($items, function (array $a, array $b) use ($orderby, $descending): int {
            $order = 0;
            if ($orderby === 'actions') {
                $order = count($a['abilities']) <=> count($b['abilities']);
            } elseif ($orderby === 'registered') {
                $order = ($this->registeredAt($a) ?? 0) <=> ($this->registeredAt($b) ?? 0);
            }
            $order = $order ?: strnatcasecmp($this->applicationName($a), $this->applicationName($b));
            $order = $order ?: strcmp($a['id'], $b['id']);
            if ($descending) {
                return -$order;
            }
            return $order;
        });

        $perPage = $this->get_items_per_page('on_my_behalf_approvals_per_page');
        // Native pagination uses only this tab's validated navigation.
        $url = $this->url();
        $paginationUrl = $url;
        if ($this->accessRevoked) {
            $paginationUrl =
                add_query_arg('on_my_behalf_access_updated', '1', $url) . '#on-my-behalf-approval-revoked';
        }
        $_SERVER['REQUEST_URI'] = wp_slash(wp_make_link_relative($paginationUrl));
        $this->set_pagination_args(['total_items' => count($items), 'per_page' => $perPage]);
        $_SERVER['REQUEST_URI'] = wp_slash(wp_make_link_relative($url));
        $this->items = array_slice($items, ($this->get_pagenum() - 1) * $perPage, $perPage);
    }

    public function url(): string
    {
        return add_query_arg($this->query, McpAccess::url($this->userId, 'applications'));
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function get_columns(): array
    {
        $columns = [];
        if ($this->items !== []) {
            $columns['cb'] = '<input type="checkbox">';
        }
        return $columns + [
            'name' => __('Application', 'on-my-behalf-mcp-access'),
            'actions' => __('Approved abilities', 'on-my-behalf-mcp-access'),
            'registered' => __('Registered', 'on-my-behalf-mcp-access'),
        ];
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function get_bulk_actions(): array
    {
        if ($this->items === []) {
            return [];
        }
        return ['revoke' => __('Revoke', 'on-my-behalf-mcp-access')];
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function column_cb(mixed $item): void
    {
        $label = sprintf(
            /* translators: 1: application name, 2: complete approval reference. */
            __('Select %1$s (approval %2$s)', 'on-my-behalf-mcp-access'),
            $this->applicationName($item),
            $item['id'],
        );
        $id = wp_unique_id('on-my-behalf-approval-select-');
        echo '<input type="checkbox" id="' .
            esc_attr($id) .
            '" name="on_my_behalf_selected_approvals[]" value="' .
            esc_attr($item['id']) .
            '"><label for="' .
            esc_attr($id) .
            '"><span class="screen-reader-text">' .
            esc_html($label) .
            '</span></label>';
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function extra_tablenav(mixed $which): void
    {
        if ($which !== 'top') {
            return;
        }
        $catalog = AbilitySelection::sorted(AbilityAccess::catalog());
        $key = 'on_my_behalf_ability';
        $label = __('Approved ability', 'on-my-behalf-mcp-access');
        if (isset($this->query['on_my_behalf_choose_ability'])) {
            $key = 'on_my_behalf_choose_ability';
            $label = __('Review access for', 'on-my-behalf-mcp-access');
        }
        echo '<div class="alignleft actions on-my-behalf-list-filters">';
        echo '<label class="screen-reader-text" for="on-my-behalf-approval-ability">' .
            esc_html($label) .
            '</label>';
        echo '<select name="' .
            esc_attr($key) .
            '" id="on-my-behalf-approval-ability"><option value="">' .
            esc_html__('All abilities', 'on-my-behalf-mcp-access') .
            '</option>';
        foreach ($catalog as $name => $ability) {
            $option = sprintf(
                /* translators: 1: ability label, 2: MCP type label. */
                __('%1$s (%2$s)', 'on-my-behalf-mcp-access'),
                $ability->get_label(),
                AbilitySelection::typeLabel($ability),
            );
            echo '<option value="' .
                esc_attr($name) .
                '" ' .
                selected($this->query[$key] ?? '', $name, false) .
                '>' .
                esc_html($option) .
                '</option>';
        }
        echo '</select> ';
        submit_button(__('Filter', 'on-my-behalf-mcp-access'), 'secondary', 'filter_action', false);
        echo '</div>';
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function get_sortable_columns(): array
    {
        return [
            'name' => ['application', false, '', __('Application', 'on-my-behalf-mcp-access'), 'asc'],
            'actions' => ['actions', false, '', __('Approved abilities', 'on-my-behalf-mcp-access')],
            'registered' => ['registered', true, '', __('Registered', 'on-my-behalf-mcp-access')],
        ];
    }

    private function registeredAt(array $grant): ?int
    {
        $issued = $this->clients[$grant['client_id']]['issued_at'] ?? null;
        if (!is_int($issued) || $issued <= 0) {
            return null;
        }
        return $issued;
    }

    private function applicationName(array $grant): string
    {
        return Applications::applicationName($grant, $this->clients[$grant['client_id']] ?? null);
    }

    private function abilityAvailability(array $grant): ?array
    {
        $client = $this->clients[$grant['client_id']] ?? null;
        if (
            !Grant::isLive($grant)
            || !$client
            || !Registration::isLiveClient($client, $grant['client_id'])
            || !Approvals::canAllow($this->userId)
            || $grant['resource'] !== Server::resource()
        ) {
            // Connection problems are explained under Application, not as missing abilities.
            return null;
        }
        $this->offeredAbilities ??= array_keys(AbilityAccess::catalog());
        $this->approvalCandidates ??= AbilityAccess::allowedAbilities($this->userId);
        $offered = array_intersect($grant['abilities'], $this->offeredAbilities);
        return [
            count($grant['abilities']) - count($offered),
            count(array_diff($offered, $this->approvalCandidates)),
        ];
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function column_default(mixed $item, mixed $column_name): void
    {
        if ($column_name === 'registered') {
            $issued = $this->registeredAt($item);
            if ($issued === null) {
                esc_html_e('Unknown', 'on-my-behalf-mcp-access');
                return;
            }
            echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $issued));
            return;
        }
        if ($column_name === 'name') {
            $name = $this->applicationName($item);
            echo '<strong>' . esc_html($name) . '</strong>';
            $client = $this->clients[$item['client_id']] ?? null;
            if (!$client || !Registration::isLiveClient($client, $item['client_id'])) {
                echo '<p class="description">' .
                    esc_html__('Application unavailable', 'on-my-behalf-mcp-access') .
                    '</p>';
                Applications::approvalReference($item);
                return;
            }
            Applications::applicationDetails($item, $client, originsOnly: true);
            if ($this->nameCounts[$name] > 1) {
                Applications::approvalReference($item);
            }
            if ($item['resource'] !== Server::resource()) {
                echo '<p class="description">' .
                    esc_html__('MCP address changed. Reconnect from your application.', 'on-my-behalf-mcp-access') .
                    '</p>';
            } elseif (!Approvals::canAllow($this->userId)) {
                echo '<p class="description">' .
                    esc_html__(
                        'Application access is currently unavailable for this account or website.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p>';
            }
            return;
        }
        if ($column_name === 'actions') {
            echo esc_html(
                sprintf(
                    /* translators: %s: number of originally approved actions. */
                    _n('%s ability', '%s abilities', count($item['abilities']), 'on-my-behalf-mcp-access'),
                    number_format_i18n(count($item['abilities'])),
                ),
            );
            $availability = $this->abilityAvailability($item);
            if ($availability === null) {
                return;
            }
            [$noLongerOffered, $unavailableForAccount] = $availability;
            if ($noLongerOffered > 0) {
                echo '<p class="description">' .
                    esc_html(
                        sprintf(
                            /* translators: %s: number of approved abilities no longer offered. */
                            _n(
                                '%s no longer available',
                                '%s no longer available',
                                $noLongerOffered,
                                'on-my-behalf-mcp-access',
                            ),
                            number_format_i18n($noLongerOffered),
                        ),
                    ) .
                    '</p>';
            }
            if ($unavailableForAccount > 0) {
                echo '<p class="description">' .
                    esc_html(
                        sprintf(
                            /* translators: %s: number of abilities unavailable to this account. */
                            _n(
                                '%s currently unavailable for this account',
                                '%s currently unavailable for this account',
                                $unavailableForAccount,
                                'on-my-behalf-mcp-access',
                            ),
                            number_format_i18n($unavailableForAccount),
                        ),
                    ) .
                    '</p>';
            }
            return;
        }
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function handle_row_actions(mixed $item, mixed $column_name, mixed $primary): string
    {
        if ($column_name !== $primary) {
            return '';
        }
        $actions = [];
        $client = $this->clients[$item['client_id']] ?? null;
        $name = $this->applicationName($item);
        if (
            $item['resource'] === Server::resource()
            && $client
            && Registration::isLiveClient($client, $item['client_id'])
        ) {
            $context = array_intersect_key($this->query, [
                'on_my_behalf_ability' => true,
                'on_my_behalf_choose_ability' => true,
            ]);
            if (($this->query['s'] ?? '') !== '') {
                $context[ActionListTable::APPLICATION_SEARCH] = $this->query['s'];
            }
            $ability = $context['on_my_behalf_choose_ability'] ?? ($context['on_my_behalf_ability'] ?? null);
            if ($ability !== null) {
                $context['s'] = $ability;
            }
            $url = add_query_arg(
                ['on_my_behalf_connection' => $item['id']] + $context,
                McpAccess::url($this->userId, 'actions'),
            );
            $accessible = sprintf(
                /* translators: 1: application name, 2: complete approval reference. */
                __('Manage access: %1$s (approval %2$s)', 'on-my-behalf-mcp-access'),
                $name,
                $item['id'],
            );
            $actions['edit'] =
                '<a href="' .
                esc_url($url) .
                '" aria-label="' .
                esc_attr($accessible) .
                '">' .
                esc_html__('Manage access', 'on-my-behalf-mcp-access') .
                '</a>';
        }
        $url =
            add_query_arg(
                ['on_my_behalf_connection' => $item['id'], 'on_my_behalf_view' => 'revoke'],
                $this->url(),
            ) . '#on-my-behalf-page-heading';
        $accessible = sprintf(
            /* translators: 1: application name, 2: complete approval reference. */
            __('Revoke: %1$s (approval %2$s)', 'on-my-behalf-mcp-access'),
            $name,
            $item['id'],
        );
        $actions['delete'] =
            '<a aria-label="' .
            esc_attr($accessible) .
            '" class="submitdelete" href="' .
            esc_url($url) .
            '">' .
            esc_html__('Revoke', 'on-my-behalf-mcp-access') .
            '</a>';
        return $this->row_actions($actions);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function single_row(mixed $item): void
    {
        echo '<tr id="on-my-behalf-approval-' . esc_attr($item['id']) . '" data-on-my-behalf-approval>';
        $this->single_row_columns($item);
        echo '</tr>';
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function no_items(): void
    {
        esc_html_e('No matching approved applications.', 'on-my-behalf-mcp-access');
    }
}
