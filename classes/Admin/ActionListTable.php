<?php

/** Native action catalog and application-bound access table for the current account. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\OAuth\Registration;
use OnMyBehalf\OAuth\Server;
use WP_Ability;
use WP_List_Table;

defined('ABSPATH') || exit;

final class ActionListTable extends WP_List_Table
{
    public const string APPLICATION_SEARCH = 'on_my_behalf_application_search';

    private array $categories = [];
    private array $availableGrants = [];
    private array $approvalCandidates = [];
    private bool $catalogEligibilityUnavailable = false;

    /**
     * @param array<string, WP_Ability> $catalog Complete native objects from AbilityAccess::catalog().
     * @param array $query Validated page parameters from navigation().
     * @param array|null $applications Complete own grants and their clients, or null when the optional lookup failed.
     */
    public function __construct(
        private array $catalog,
        private array $allowed,
        private bool $editable,
        private int $userId,
        private string $grantId,
        private array $query,
        private ?array $applications = null,
        private bool $accessSaved = false,
        private bool $canAllow = false,
    ) {
        $plural = 'on-my-behalf-application-actions';
        if (!$editable) {
            $plural = 'on-my-behalf-catalog-actions';
        }
        parent::__construct([
            'plural' => $plural,
            'singular' => 'on-my-behalf-action',
            'ajax' => false,
            'screen' => get_current_screen(),
        ]);

        foreach ($catalog as $ability) {
            $this->categories[$ability->get_category()] = self::categoryLabel($ability);
        }
        asort($this->categories, SORT_NATURAL | SORT_FLAG_CASE);

        foreach ($applications['grants'] ?? [] as $grant) {
            $client = $applications['clients'][$grant['client_id']] ?? null;
            if (
                $grant['resource'] === Server::resource()
                && $client
                && Registration::isLiveClient($client, $grant['client_id'])
            ) {
                $this->availableGrants[] = $grant;
            }
        }

        try {
            $this->approvalCandidates = array_intersect_key(
                array_fill_keys(AbilityAccess::allowedAbilities($userId), true),
                $catalog,
            );
        } catch (\Throwable $error) {
            if ($editable) {
                throw $error;
            }
            // Availability may be unknown even though the public catalog already loaded.
            $this->catalogEligibilityUnavailable = true;
            $this->query['on_my_behalf_status'] = 'all';
        }
        if ($editable) {
            // Keep saved public abilities visible even when the account can no longer approve them.
            $this->catalog = array_intersect_key(
                $catalog,
                $this->approvalCandidates + array_fill_keys($allowed, true),
            );
        } else {
            $this->query['on_my_behalf_status'] ??= $this->hasCatalogViews() ? 'mine' : 'all';
        }

        // Native search, headers and pagination read these globals. Supply only validated page navigation.
        unset($_REQUEST['post_mime_type'], $_REQUEST['detached']);
        foreach (['s' => '', 'orderby' => 'action', 'order' => 'asc', 'paged' => 1] as $key => $default) {
            $value = wp_slash($this->query[$key] ?? $default);
            $_GET[$key] = $value;
            $_REQUEST[$key] = $value;
        }
    }

    /** Only these read-only values may be carried into native list navigation. */
    public static function navigation(array $query, array $catalog, bool $editable = true): array
    {
        $valid = [];
        $choices = [
            'on_my_behalf_status' => $editable ? ['all', 'allowed', 'not-allowed'] : ['all', 'mine'],
            'orderby' => ['action', 'namespace', 'category', 'type'],
            'on_my_behalf_type' => ['', 'tool', 'resource', 'prompt'],
            'order' => ['asc', 'desc'],
        ];
        foreach ($choices as $key => $values) {
            if (is_string($query[$key] ?? null) && in_array($query[$key], $values, true)) {
                $valid[$key] = $query[$key];
            }
        }
        if ($editable) {
            // Return to the application search without applying it to the abilities list.
            $applicationSearch = $query[self::APPLICATION_SEARCH] ?? null;
            if (
                is_string($applicationSearch)
                && $applicationSearch !== ''
                && strlen($applicationSearch) <= 200
            ) {
                $valid[self::APPLICATION_SEARCH] = sanitize_text_field($applicationSearch);
            }
            // These ability IDs are only for returning to the Applications list.
            foreach (['on_my_behalf_ability', 'on_my_behalf_choose_ability'] as $key) {
                if (is_string($query[$key] ?? null) && isset($catalog[$query[$key]])) {
                    $valid[$key] = $query[$key];
                }
            }
            if (isset($valid['on_my_behalf_choose_ability'])) {
                // A pending review is not an already-approved access filter.
                unset($valid['on_my_behalf_ability']);
            }
        }
        $categories = array_map(static fn(WP_Ability $ability): string => $ability->get_category(), $catalog);
        if (
            is_string($query['on_my_behalf_category'] ?? null)
            && in_array($query['on_my_behalf_category'], $categories, true)
        ) {
            $valid['on_my_behalf_category'] = $query['on_my_behalf_category'];
        }
        if (is_string($query['s'] ?? null)) {
            $valid['s'] = sanitize_text_field($query['s']);
        }
        $page = filter_var($query['paged'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($page !== false && !isset($query['filter_action'])) {
            $valid['paged'] = $page;
        }
        return $valid;
    }

    private static function categoryLabel(WP_Ability $ability): string
    {
        return wp_get_ability_category($ability->get_category())?->get_label() ?? $ability->get_category();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function prepare_items(): void
    {
        $view = $this->query['on_my_behalf_status'] ?? 'all';
        $category = $this->query['on_my_behalf_category'] ?? '';
        $search = $this->query['s'] ?? '';
        $items = array_filter($this->catalog, function (WP_Ability $ability) use (
            $view,
            $category,
            $search,
        ): bool {
            $type = $this->query['on_my_behalf_type'] ?? '';
            if ($type !== '' && ($ability->get_meta()['mcp']['type'] ?? 'tool') !== $type) {
                return false;
            }
            $name = $ability->get_name();
            if ($view === 'mine' && !isset($this->approvalCandidates[$name])) {
                return false;
            }
            $allowed = in_array($name, $this->allowed, true);
            if (($view === 'allowed' && !$allowed) || ($view === 'not-allowed' && $allowed)) {
                return false;
            }
            if ($category !== '' && $ability->get_category() !== $category) {
                return false;
            }
            $text = implode(' ', [
                $ability->get_label(),
                $ability->get_name(),
                $ability->get_description(),
                $ability->get_category(),
                self::categoryLabel($ability),
            ]);
            return $search === '' || stripos($text, $search) !== false;
        });

        $orderby = $this->query['orderby'] ?? 'action';
        $descending = ($this->query['order'] ?? 'asc') === 'desc';
        usort($items, static function (WP_Ability $a, WP_Ability $b) use ($orderby, $descending): int {
            $order = 0;
            if ($orderby === 'namespace') {
                $order = strnatcasecmp($a->get_name(), $b->get_name());
            } elseif ($orderby === 'category') {
                $order = strnatcasecmp(self::categoryLabel($a), self::categoryLabel($b));
            } elseif ($orderby === 'type') {
                $order = strnatcasecmp(AbilitySelection::typeLabel($a), AbilitySelection::typeLabel($b));
            }
            $order = $order ?: strnatcasecmp($a->get_label(), $b->get_label());
            $order = $order ?: strcmp($a->get_name(), $b->get_name());
            if ($descending) {
                return -$order;
            }
            return $order;
        });

        $url = $this->url();
        $paginationUrl = $url;
        if ($this->accessSaved) {
            // Preserve the saved result if core redirects from a now-empty last page.
            $paginationUrl =
                add_query_arg('on_my_behalf_access_saved', '1', $url) . '#on-my-behalf-access-saved';
        }
        $_SERVER['REQUEST_URI'] = wp_slash(wp_make_link_relative($paginationUrl));
        $perPage = $this->get_items_per_page('on_my_behalf_actions_per_page');
        $this->set_pagination_args(['total_items' => count($items), 'per_page' => $perPage]);
        $_SERVER['REQUEST_URI'] = wp_slash(wp_make_link_relative($url));
        $this->items = array_slice($items, ($this->get_pagenum() - 1) * $perPage, $perPage);
    }

    public function currentNavigation(): array
    {
        return $this->query;
    }

    public function url(): string
    {
        return $this->navigationUrl($this->query);
    }

    private function navigationUrl(array $query): string
    {
        if (!$this->editable) {
            return McpAccess::url($this->userId, 'abilities', $query);
        }
        return McpAccess::url($this->userId, 'actions', ['on_my_behalf_connection' => $this->grantId] + $query);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function get_columns(): array
    {
        $columns = [];
        if ($this->hasBulkSelection()) {
            $columns['cb'] = __('Select for bulk changes', 'on-my-behalf-mcp-access');
        }
        $columns['title'] = __('Ability', 'on-my-behalf-mcp-access');
        $columns['type'] = __('Type', 'on-my-behalf-mcp-access');
        if ($this->editable) {
            $columns['status'] = __('Status', 'on-my-behalf-mcp-access');
        } else {
            $columns['applications'] = __('Your approvals', 'on-my-behalf-mcp-access');
            if (current_user_can('manage_options')) {
                $columns['required-capabilities'] = __('Required capabilities', 'on-my-behalf-mcp-access');
            }
        }
        return $columns + [
            'description' => __('Description', 'on-my-behalf-mcp-access'),
            'category' => __('Category', 'on-my-behalf-mcp-access'),
        ];
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function get_sortable_columns(): array
    {
        return [
            'type' => ['type', false, '', __('Type', 'on-my-behalf-mcp-access')],
            'title' => ['action', false, '', __('Ability', 'on-my-behalf-mcp-access'), 'asc'],
            'category' => ['category', false, '', __('Category', 'on-my-behalf-mcp-access')],
        ];
    }

    public function catalogEligibilityUnavailable(): bool
    {
        return $this->catalogEligibilityUnavailable;
    }

    public function hasCatalogViews(): bool
    {
        return !$this->editable
            && !$this->catalogEligibilityUnavailable
            && count($this->catalog) !== count($this->approvalCandidates);
    }

    private function catalogViews(): array
    {
        if (!$this->hasCatalogViews()) {
            return [];
        }
        $items = [
            'all' => [__('All', 'on-my-behalf-mcp-access'), count($this->catalog)],
            'mine' => [__('Mine', 'on-my-behalf-mcp-access'), count($this->approvalCandidates)],
        ];
        $query = $this->query;
        unset($query['paged']);
        $links = [];
        foreach ($items as $view => [$label, $count]) {
            $links[$view] = [
                'url' => $this->navigationUrl(['on_my_behalf_status' => $view] + $query),
                'label' => esc_html($label) . ' <span class="count">(' .
                    esc_html(number_format_i18n($count)) . ')</span>',
                'current' => $view === $this->query['on_my_behalf_status'],
            ];
        }
        return $this->get_views_links($links);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function get_views(): array
    {
        if (!$this->editable) {
            return $this->catalogViews();
        }
        $counts = ['all' => count($this->catalog), 'allowed' => 0, 'not-allowed' => 0];
        foreach ($this->catalog as $ability) {
            if (in_array($ability->get_name(), $this->allowed, true)) {
                ++$counts['allowed'];
            } else {
                ++$counts['not-allowed'];
            }
        }
        $labels = [
            'all' => __('All', 'on-my-behalf-mcp-access'),
            'allowed' => __('Approved', 'on-my-behalf-mcp-access'),
            'not-allowed' => __('Not approved', 'on-my-behalf-mcp-access'),
        ];
        $links = [];
        $filtered =
            ($this->query['s'] ?? '') !== ''
            || ($this->query['on_my_behalf_category'] ?? '') !== ''
            || ($this->query['on_my_behalf_type'] ?? '') !== '';
        foreach ($labels as $view => $label) {
            $current = $view === ($this->query['on_my_behalf_status'] ?? 'all');
            if ($view === 'all' && $filtered) {
                $current = false;
            }
            // Keep All as a reset, and keep the current status even when a save removed its last item.
            if ($view !== 'all' && $counts[$view] === 0 && !$current) {
                continue;
            }
            $query = $this->query;
            unset($query['paged']);
            if ($view === 'all') {
                unset(
                    $query['s'],
                    $query['on_my_behalf_category'],
                    $query['on_my_behalf_type'],
                    $query['on_my_behalf_status'],
                );
            } else {
                $query['on_my_behalf_status'] = $view;
            }
            $links[$view] = [
                'url' => $this->navigationUrl($query),
                'label' =>
                    esc_html($label) .
                    ' <span class="count">(' .
                    esc_html(number_format_i18n($counts[$view])) .
                    ')</span>',
                'current' => $current,
            ];
        }
        return $this->get_views_links($links);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function get_bulk_actions(): array
    {
        if (!$this->hasBulkSelection()) {
            return [];
        }
        $actions = $this->canAllow ? ['allow' => __('Allow', 'on-my-behalf-mcp-access')] : [];
        return $actions + ['disallow' => __('Disallow', 'on-my-behalf-mcp-access')];
    }

    private function hasBulkSelection(): bool
    {
        if ($this->editable) {
            foreach ($this->items as $ability) {
                if ($this->isBulkSelectable($ability->get_name())) {
                    return true;
                }
            }
        }
        return false;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function extra_tablenav(mixed $which): void
    {
        if ($which !== 'top') {
            return;
        }
        ?>
        <div class="alignleft actions on-my-behalf-list-filters">
            <label class="screen-reader-text" for="on-my-behalf-category"><?php
                esc_html_e('Filter by category', 'on-my-behalf-mcp-access');
            ?></label>
            <select name="on_my_behalf_category" id="on-my-behalf-category">
                <option value=""><?php esc_html_e('All categories', 'on-my-behalf-mcp-access'); ?></option>
                <?php foreach ($this->categories as $category => $label) : ?>
                    <option value="<?php echo esc_attr($category); ?>"
                        <?php selected($this->query['on_my_behalf_category'] ?? '', $category); ?>><?php
                        echo esc_html($label);
                        ?></option>
                <?php endforeach; ?>
            </select>
            <label class="screen-reader-text" for="on-my-behalf-type"><?php
                esc_html_e('Filter by type', 'on-my-behalf-mcp-access');
            ?></label>
            <select name="on_my_behalf_type" id="on-my-behalf-type">
                <option value=""><?php esc_html_e('All types', 'on-my-behalf-mcp-access'); ?></option>
                <?php
                $types = [
                    'tool' => __('Tools', 'on-my-behalf-mcp-access'),
                    'resource' => __('Resources', 'on-my-behalf-mcp-access'),
                    'prompt' => __('Prompts', 'on-my-behalf-mcp-access'),
                ];
                asort($types, SORT_NATURAL | SORT_FLAG_CASE);
                foreach ($types as $type => $label) :
                    ?>
                    <option value="<?php echo esc_attr($type); ?>"
                        <?php selected($this->query['on_my_behalf_type'] ?? '', $type); ?>><?php
                        echo esc_html($label);
                        ?></option>
                <?php endforeach; ?>
            </select>
            <?php submit_button(__('Filter', 'on-my-behalf-mcp-access'), 'secondary', 'filter_action', false); ?>
        </div>
        <?php
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function single_row(mixed $item): void
    {
        echo '<tr data-on-my-behalf-action data-on-my-behalf-id="' . esc_attr($item->get_name()) . '">';
        $this->single_row_columns($item);
        echo '</tr>';
    }

    private function isBulkSelectable(string $ability): bool
    {
        // Saved abilities that the account cannot approve can still be disallowed individually.
        return isset($this->approvalCandidates[$ability])
            && ($this->canAllow || in_array($ability, $this->allowed, true));
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function column_cb(mixed $item): void
    {
        if (!$this->isBulkSelectable($item->get_name())) {
            return;
        }
        /* translators: %s: ability label. */
        $label = sprintf(__('Select %s for bulk changes', 'on-my-behalf-mcp-access'), $item->get_label());
        $id = wp_unique_id('on-my-behalf-row-select-');
        echo '<input type="checkbox" id="' .
            esc_attr($id) .
            '" name="on_my_behalf_selected_actions[]" value="' .
            esc_attr($item->get_name()) .
            '" data-on-my-behalf-row-select><label for="' .
            esc_attr($id) .
            '"><span class="screen-reader-text">' .
            esc_html($label) .
            '</span></label>';
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function column_default(mixed $item, mixed $column_name): void
    {
        if ($column_name === 'title') {
            $name = $item->get_name();
            echo '<strong>' . esc_html($item->get_label()) . '</strong>';
            if (!$this->editable && !$this->catalogEligibilityUnavailable && !isset($this->approvalCandidates[$name])) {
                echo '<p class="description on-my-behalf-ability-id" data-on-my-behalf-unavailable>' .
                    esc_html__('Unavailable', 'on-my-behalf-mcp-access') .
                    '</p>';
            }
            echo '<p class="description on-my-behalf-ability-id">' . esc_html($name) . '</p>';
            if ($this->editable) {
                echo '<p class="on-my-behalf-mobile-status"><span class="screen-reader-text">' .
                    esc_html__('Status:', 'on-my-behalf-mcp-access') .
                    ' </span>';
                $this->renderStatus($item);
                echo '</p>';
            }
            return;
        }
        if ($column_name === 'applications') {
            $context = $this->applicationContext($item);
            if ($context === null) {
                esc_html_e('Unavailable', 'on-my-behalf-mcp-access');
                return;
            }
            $grants = $context;
            if ($grants === []) {
                esc_html_e('No approvals', 'on-my-behalf-mcp-access');
                return;
            }
            if (count($grants) === 1) {
                echo esc_html(
                    Applications::applicationName(
                        $grants[0],
                        $this->applications['clients'][$grants[0]['client_id']],
                    ),
                );
                return;
            }
            echo esc_html(
                sprintf(
                    /* translators: %s: number of this account's current-server approvals containing this ability. */
                    _n('%s approval', '%s approvals', count($grants), 'on-my-behalf-mcp-access'),
                    number_format_i18n(count($grants)),
                ),
            );
            return;
        }
        if ($column_name === 'type') {
            echo esc_html(AbilitySelection::typeLabel($item));
            return;
        }
        if ($column_name === 'status') {
            $this->renderStatus($item);
            return;
        }
        if ($column_name === 'required-capabilities') {
            $required = $item->get_required_capabilities();
            if ($required === []) {
                esc_html_e('None declared', 'on-my-behalf-mcp-access');
                return;
            }
            foreach (array_values($required) as $index => $capability) {
                if ($index > 0) {
                    echo ', ';
                }
                echo '<code>' . esc_html($capability) . '</code>';
            }
            return;
        }
        if ($column_name === 'description') {
            echo esc_html($item->get_description());
            return;
        }
        if ($column_name === 'category') {
            echo esc_html(self::categoryLabel($item));
        }
    }

    private function renderStatus(WP_Ability $ability): void
    {
        $name = $ability->get_name();
        if (!in_array($name, $this->allowed, true)) {
            echo '<span data-on-my-behalf-action-status="not-allowed">' .
                esc_html__('Not approved', 'on-my-behalf-mcp-access') .
                '</span>';
            return;
        }
        if (!isset($this->approvalCandidates[$name])) {
            echo '<strong data-on-my-behalf-unavailable>' .
                esc_html__('Unavailable', 'on-my-behalf-mcp-access') .
                '</strong> <span class="description" data-on-my-behalf-saved-approval>' .
                esc_html__('Approval saved', 'on-my-behalf-mcp-access') .
                '</span>';
            return;
        }
        echo '<strong data-on-my-behalf-action-status="allowed">' .
            esc_html__('Allowed', 'on-my-behalf-mcp-access') .
            '</strong>';
    }

    public function hasAvailableApprovals(): bool
    {
        return $this->availableGrants !== [];
    }

    /** Shared catalog context keeps the Applications summary and title navigation consistent. */
    private function applicationContext(WP_Ability $ability): ?array
    {
        if ($this->applications === null) {
            return null;
        }
        return array_values(
            array_filter(
                $this->availableGrants,
                static fn(array $grant): bool => in_array($ability->get_name(), $grant['abilities'], true),
            ),
        );
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    protected function handle_row_actions(mixed $item, mixed $column_name, mixed $primary): string
    {
        if ($column_name !== $primary) {
            return parent::handle_row_actions($item, $column_name, $primary);
        }
        if (!$this->editable) {
            $context = $this->applicationContext($item);
            if ($context === null || !$this->hasAvailableApprovals()) {
                return parent::handle_row_actions($item, $column_name, $primary);
            }
            $grants = $context;
            $url = McpAccess::url($this->userId, 'applications', ['on_my_behalf_ability' => $item->get_name()]);
            $label = __('View approvals', 'on-my-behalf-mcp-access');
            /* translators: %s: ability label. */
            $accessible = sprintf(__('View approvals for %s', 'on-my-behalf-mcp-access'), $item->get_label());
            if ($grants === []) {
                if (!isset($this->approvalCandidates[$item->get_name()])) {
                    return parent::handle_row_actions($item, $column_name, $primary);
                }
                $url = McpAccess::url($this->userId, 'applications', [
                    'on_my_behalf_choose_ability' => $item->get_name(),
                ]);
                $label = __('Choose an application', 'on-my-behalf-mcp-access');
                $accessible = sprintf(
                    /* translators: %s: ability label. */
                    __('Choose an application for %s', 'on-my-behalf-mcp-access'),
                    $item->get_label(),
                );
            } elseif (count($grants) === 1) {
                $label = __('Manage access', 'on-my-behalf-mcp-access');
                $grant = $grants[0];
                $name = Applications::applicationName(
                    $grant,
                    $this->applications['clients'][$grant['client_id']],
                );
                $url = McpAccess::url($this->userId, 'actions', [
                    'on_my_behalf_connection' => $grant['id'], 's' => $item->get_name(),
                ]);
                $accessible = sprintf(
                    /* translators: 1: ability label, 2: application name, 3: complete approval reference. */
                    __('Manage access for %1$s: %2$s (approval %3$s)', 'on-my-behalf-mcp-access'),
                    $item->get_label(),
                    $name,
                    $grant['id'],
                );
            }
            return $this->row_actions([
                'manage' =>
                    '<a href="' .
                    esc_url($url) .
                    '" aria-label="' .
                    esc_attr($accessible) .
                    '">' .
                    esc_html($label) .
                    '</a>',
            ]);
        }
        if (!in_array($item->get_name(), $this->allowed, true) && !$this->canAllow) {
            return parent::handle_row_actions($item, $column_name, $primary);
        }
        $operation = 'allow';
        $label = __('Allow', 'on-my-behalf-mcp-access');
        $class = 'button-link';
        if (in_array($item->get_name(), $this->allowed, true)) {
            $operation = 'disallow';
            $label = __('Disallow', 'on-my-behalf-mcp-access');
            $class .= ' button-link-delete';
        }
        /* translators: 1: Allow or Disallow, 2: action label. */
        $accessible = sprintf(__('%1$s %2$s', 'on-my-behalf-mcp-access'), $label, $item->get_label());
        $button =
            '<button type="submit" class="' .
            esc_attr($class) .
            '" form="' .
            esc_attr($this->rowFormId($item)) .
            '" name="action" value="' .
            esc_attr($operation) .
            '" data-on-my-behalf-row-operation="' .
            esc_attr($operation) .
            '" aria-label="' .
            esc_attr($accessible) .
            '">' .
            esc_html($label) .
            '</button>';
        return $this->row_actions([$operation => $button]);
    }

    private function rowFormId(WP_Ability $ability): string
    {
        return 'on-my-behalf-action-row-' .
            $this->userId .
            '-' .
            md5($this->grantId . ':' . $ability->get_name());
    }

    /** Row buttons belong to these independent POST forms, never the bulk selection form. */
    public function actionForms(): void
    {
        if (!$this->editable) {
            return;
        }
        foreach ($this->items as $ability) {
            if (!$this->canAllow && !in_array($ability->get_name(), $this->allowed, true)) {
                continue;
            }
            echo '<form id="' .
                esc_attr($this->rowFormId($ability)) .
                '" method="post" action="' .
                esc_url($this->url()) .
                '" data-on-my-behalf-row-form>';
            echo '<input type="hidden" name="user_id" value="' .
                esc_attr((string) $this->userId) .
                '"><input type="hidden" name="on_my_behalf_connection" value="' .
                esc_attr($this->grantId) .
                '"><input type="hidden" name="on_my_behalf_access_form" value="actions"><input type="hidden" ' .
                'name="on_my_behalf_apply" value="1">';
            echo '<input type="hidden" name="on_my_behalf_access_nonce" value="' .
                esc_attr(
                    wp_create_nonce('on_my_behalf_application_' . $this->userId . '_' . $this->grantId),
                ) .
                '"><input type="hidden" name="on_my_behalf_selected_actions[]" value="' .
                esc_attr($ability->get_name()) .
                '">';
            foreach ($this->query as $key => $value) {
                echo '<input type="hidden" name="' .
                    esc_attr($key) .
                    '" value="' .
                    esc_attr((string) $value) .
                    '">';
            }
            echo '</form>';
        }
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required WP_List_Table override.
    public function no_items(): void
    {
        esc_html_e('No matching abilities.', 'on-my-behalf-mcp-access');
    }
}
