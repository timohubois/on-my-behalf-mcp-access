<?php

/** Native Plugins navigation, connection guidance and administrator maintenance. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\OAuth\Setup;
use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\Features\AgentInstructions;
use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\Utils\UserAccess;

defined('ABSPATH') || exit;

final class Settings
{
    public const string CONNECTION_GUIDE_ID = 'on-my-behalf-connect-application';

    public const string MAINTENANCE = 'on_my_behalf_setup_maintenance';

    public function __construct()
    {
        add_filter(
            'plugin_action_links_' . plugin_basename(dirname(__DIR__, 2) . '/on-my-behalf-mcp-access.php'),
            [$this, 'pluginActionLinks'],
        );
    }

    /** Preserve core's actions and link only to the current user's native MCP Access page. */
    public function pluginActionLinks(array $links): array
    {
        $url = self::url();
        if ($url === '') {
            return $links;
        }
        return [
            'settings' =>
                '<a href="' .
                esc_url($url) .
                '">' .
                esc_html__('Settings', 'on-my-behalf-mcp-access') .
                '</a>',
        ] + $links;
    }

    public static function url(array $query = []): string
    {
        return McpAccess::url(get_current_user_id(), 'setup', $query);
    }

    /** Native secondary navigation for the current user's MCP Access screen. */
    public static function navigation(string $current): void
    {
        $applications = McpAccess::url(get_current_user_id(), 'applications');
        if ($applications === '') {
            return;
        }
        $tabs = [
            'applications' => [__('Applications', 'on-my-behalf-mcp-access'), $applications],
            'abilities' => [
                __('Abilities', 'on-my-behalf-mcp-access'),
                McpAccess::url(get_current_user_id(), 'abilities'),
            ],
            'setup' => [__('Setup', 'on-my-behalf-mcp-access'), self::url()],
        ];
        echo '<nav class="nav-tab-wrapper wp-clearfix on-my-behalf-navigation" aria-label="' .
            esc_attr__('MCP Access', 'on-my-behalf-mcp-access') .
            '">';
        foreach ($tabs as $id => [$label, $url]) {
            $class = 'nav-tab';
            if ($id === $current) {
                $class .= ' nav-tab-active';
            }
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '"';
            if ($id === $current) {
                echo ' aria-current="page"';
            }
            echo '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    /** Verify readiness only when the empty Applications page could offer a connection. */
    public static function connectionGuide(bool $canConnect): void
    {
        if ($canConnect && McpServer::registrationIssue() === null && Runtime::isReady()) {
            self::connectionInstructions(__('Connect your first application', 'on-my-behalf-mcp-access'));
            return;
        }
        echo '<section class="card on-my-behalf-task-card" aria-labelledby="' .
            esc_attr(self::CONNECTION_GUIDE_ID) .
            '">';
        echo '<h2 class="title" id="' .
            esc_attr(self::CONNECTION_GUIDE_ID) .
            '">' .
            esc_html__('No applications approved yet', 'on-my-behalf-mcp-access') .
            '</h2>';
        if ($canConnect) {
            wp_admin_notice(self::blockedConnectionMessage(), [
                'type' => 'warning',
                'attributes' => ['id' => 'on-my-behalf-oauth-setup'],
            ]);
        }
        echo '<p><a href="' .
            esc_url(self::url()) .
            '">' .
            esc_html__('See setup help', 'on-my-behalf-mcp-access') .
            '</a></p></section>';
    }

    public static function setup(?array $maintenance = null): void
    {
        $canMaintain = self::canMaintainSetup();
        $result = $canMaintain ? ($maintenance['result'] ?? null) : null;
        if ($result !== null && $maintenance['confirm_reset']) {
            self::resetReview($result);
            return;
        }

        $issue = self::setupIssue();
        $eligible = $issue === null && UserAccess::isAvailable(wp_get_current_user());
        $hasMarker = $issue === null || ($canMaintain && Approvals::hasSetupMarker());
        if ($canMaintain && !$hasMarker && $result === null) {
            // Only unpublished setups need a read-only inspection to find the available recovery action.
            $result = self::inspectSetup();
        }

        $mayInitialize = $result !== null && Server::allowsWebsiteRequest()
            && in_array('initialize', $result['actions'], true);
        $serverIssue = ($eligible || $mayInitialize) ? McpServer::registrationIssue() : null;
        if ($serverIssue !== null) {
            $issue = __('The MCP server is unavailable on this website.', 'on-my-behalf-mcp-access');
            if ($canMaintain && $serverIssue === 'unsupported') {
                $issue = sprintf(
                    /* translators: %s: Minimum supported MCP Adapter version. */
                    __('Update the official WordPress MCP Adapter to version %s or later.', 'on-my-behalf-mcp-access'),
                    McpServer::MIN_ADAPTER_VERSION,
                );
            }
        }
        $ready = $eligible && $serverIssue === null && ($result === null
            ? Runtime::isReady()
            : $result['state'] === 'ready' && $result['transport_available']);
        $initialization = $mayInitialize && $serverIssue === null ? $result['binding'] : null;

        if ($canMaintain) {
            self::maintenanceNotice();
        }
        if ($ready) {
            self::connectionInstructions(__('Connect an application', 'on-my-behalf-mcp-access'));
        } else {
            self::unavailableConnection($issue, $eligible, $initialization);
        }
        if ($canMaintain && $ready) {
            $accessUrl = menu_page_url('ai-mcp-access', false);
            echo '<p>' . esc_html__('Bundled abilities are off by default for MCP.', 'on-my-behalf-mcp-access') . ' ';
            if ($accessUrl !== '') {
                echo '<a href="' . esc_url($accessUrl) . '">' .
                    esc_html__('Choose site-wide abilities in Tools → MCP Access', 'on-my-behalf-mcp-access') .
                    '</a>. ' .
                    esc_html__(
                        'For app approvals, use the address above.',
                        'on-my-behalf-mcp-access',
                    );
            } else {
                esc_html_e(
                    'You can enable them with the optional MCP Access experiment in WordPress AI.',
                    'on-my-behalf-mcp-access',
                );
            }
            echo '</p>';
        }
        if ($canMaintain && ($result === null ? $hasMarker : in_array('reset', $result['actions'], true))) {
            self::resetOption();
        }
    }

    private static function unavailableConnection(?string $issue, bool $eligible, ?string $initialization): void
    {
        echo '<section class="card on-my-behalf-connection-card" aria-labelledby="' .
            esc_attr(self::CONNECTION_GUIDE_ID) .
            '"><h2 class="title" id="' .
            esc_attr(self::CONNECTION_GUIDE_ID) .
            '">' .
            esc_html__('Application connections unavailable', 'on-my-behalf-mcp-access') .
            '</h2>';
        if ($initialization !== null) {
            echo '<p id="on-my-behalf-oauth-setup">' .
                esc_html__('Use the button below to let people connect their apps.', 'on-my-behalf-mcp-access') .
                '</p>';
            self::maintenanceForm(
                'initialize',
                $initialization,
                __('Set up application connections', 'on-my-behalf-mcp-access'),
            );
        } elseif ($issue !== null || $eligible) {
            $message = self::connectionIssueMessage($issue);
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- connectionIssueMessage escapes its HTML.
            echo '<p id="on-my-behalf-oauth-setup">' . $message . '</p>';
        } else {
            echo '<p>' .
                esc_html__(
                    'Your account cannot connect applications. Ask a website administrator for help.',
                    'on-my-behalf-mcp-access',
                ) .
                '</p>';
        }
        echo '</section>';
    }

    private static function maintenanceNotice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fixed informational message after a confirmed operation; never dispatches maintenance.
        $notice = wp_unslash($_GET);
        if (($notice['mcp_setup_result'] ?? null) === 'reset') {
            wp_admin_notice(
                esc_html__('All app connections were reset.', 'on-my-behalf-mcp-access'),
                ['type' => 'success', 'additional_classes' => ['inline']],
            );
        } elseif (($notice['mcp_setup_result'] ?? null) === 'initialize') {
            wp_admin_notice(
                esc_html__('Users can now connect and approve their apps.', 'on-my-behalf-mcp-access'),
                ['type' => 'success', 'additional_classes' => ['inline']],
            );
        }
    }

    private static function resetOption(): void
    {
        echo '<details class="on-my-behalf-connection-maintenance"><summary>' .
            esc_html__('Reset all app connections', 'on-my-behalf-mcp-access') .
            '</summary><p>' .
            esc_html__('Use this option if you suspect unauthorized app access.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__(
                'You can also reset to rotate credentials or recover connections.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            esc_html__('Resetting disconnects every approved app on this site.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__(
                'To withdraw specific approvals, use Revoke on the Applications tab.',
                'on-my-behalf-mcp-access',
            ) .
            '</p>';
        self::maintenanceForm(
            'review_reset',
            '',
            __('Review reset', 'on-my-behalf-mcp-access'),
        );
        echo '</details>';
    }

    private static function connectionInstructions(string $heading): void
    {
        $instructions = sprintf(
            /* translators: %s: the public agent instructions URL. */
            __(
                'Read %s and help me connect this application to the WordPress MCP server using OAuth.',
                'on-my-behalf-mcp-access',
            ),
            AgentInstructions::url(),
        ) . ' ' .
            __('Let me complete WordPress sign-in and approval.', 'on-my-behalf-mcp-access') . ' ' .
            __(
                'If you cannot read the URL or configure MCP connections, explain what I need to do.',
                'on-my-behalf-mcp-access',
            );
        echo '<section class="card on-my-behalf-connection-card" aria-labelledby="' .
            esc_attr(self::CONNECTION_GUIDE_ID) .
            '">';
        echo '<h2 class="title" id="' .
            esc_attr(self::CONNECTION_GUIDE_ID) .
            '">' .
            esc_html($heading) .
            '</h2>';
        echo '<p id="on-my-behalf-agent-instructions-description">' .
            esc_html__(
                'Paste the setup instructions into the agent you want to connect.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            esc_html__('It can help add this website to your MCP settings.', 'on-my-behalf-mcp-access') .
            '</p>';
        echo '<button type="button" class="button button-primary" ' .
            'data-on-my-behalf-copy="on-my-behalf-agent-instructions" data-on-my-behalf-copied="' .
            esc_attr__('Copied!', 'on-my-behalf-mcp-access') .
            '" data-on-my-behalf-copy-error="' .
            esc_attr__('Copy failed. Select and copy the prompt manually.', 'on-my-behalf-mcp-access') .
            '" hidden>' .
            esc_html__('Copy setup instructions', 'on-my-behalf-mcp-access') .
            '</button>';
        echo '<p class="description">' .
            esc_html__(
                'You’ll sign in to WordPress if prompted and choose what the application can do.',
                'on-my-behalf-mcp-access',
            ) .
            '</p>';
        echo '<details><summary>' .
            esc_html__('View setup instructions', 'on-my-behalf-mcp-access') .
            '</summary><label class="screen-reader-text" for="on-my-behalf-agent-instructions">' .
            esc_html__('Setup instructions', 'on-my-behalf-mcp-access') .
            '</label>';
        echo '<textarea id="on-my-behalf-agent-instructions" class="large-text code" rows="3" readonly ' .
            'aria-describedby="on-my-behalf-agent-instructions-description">' .
            esc_textarea($instructions) .
            '</textarea></details>';
        echo '<div class="on-my-behalf-manual-setup"><h3>' .
            esc_html__('Set up manually', 'on-my-behalf-mcp-access') .
            '</h3>';
        echo '<p>' .
            esc_html__(
                'Add this address in your application’s MCP settings, then start the connection there.',
                'on-my-behalf-mcp-access',
            ) .
            '</p>';
        echo '<p><strong><label for="on-my-behalf-server-address">' .
            esc_html__('Server address', 'on-my-behalf-mcp-access') .
            '</label></strong></p>';
        echo '<p><input type="url" readonly class="large-text code" id="on-my-behalf-server-address" ' .
            'aria-describedby="on-my-behalf-server-address-description" value="' .
            esc_attr(Server::resource()) .
            '"></p>';
        echo '<button type="button" class="button" data-on-my-behalf-copy="on-my-behalf-server-address" ' .
            'data-on-my-behalf-copied="' .
            esc_attr__('Copied!', 'on-my-behalf-mcp-access') .
            '" data-on-my-behalf-copy-error="' .
            esc_attr__('Copy failed. Select and copy the address manually.', 'on-my-behalf-mcp-access') .
            '" hidden>' .
            esc_html__('Copy address', 'on-my-behalf-mcp-access') .
            '</button>';
        echo '<p class="description" id="on-my-behalf-server-address-description">' .
            esc_html__(
                'This is a connection address, not a web page. Use it in your MCP application.',
                'on-my-behalf-mcp-access',
            ) .
            '</p></div></section>';
    }

    private static function canMaintainSetup(): bool
    {
        return !is_multisite() && !is_network_admin() && current_user_can('manage_options');
    }

    private static function inspectSetup(): array
    {
        $result = Setup::check();
        return is_wp_error($result) ? [
            'state' => 'unavailable',
            'actions' => [],
            'transport_available' => false,
        ] : $result;
    }

    /** Escaped guidance for a blocked connection, without exposing setup diagnostics. */
    public static function blockedConnectionMessage(): string
    {
        if (is_multisite()) {
            return esc_html__(
                'Application connections are not available on WordPress Multisite.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            esc_html__('Use a single-site WordPress website instead.', 'on-my-behalf-mcp-access');
        }
        $message = esc_html__(
            'Applications cannot connect right now. This website’s connection setup needs attention.',
            'on-my-behalf-mcp-access',
        );
        return $message . ' ' . self::troubleshootingLink();
    }

    private static function troubleshootingLink(): string
    {
        if (!SiteHealth::canView()) {
            return esc_html__(
                'Ask a website administrator to check application connections.',
                'on-my-behalf-mcp-access',
            );
        }
        $url = admin_url('site-health.php');
        $text = esc_html__('Check application connections in Tools → Site Health.', 'on-my-behalf-mcp-access');
        return Server::matchesAuthorizationOrigin($url) ? '<a href="' . esc_url($url) . '">' . $text . '</a>' : $text;
    }

    private static function connectionIssueMessage(?string $issue): string
    {
        if ($issue === null) {
            return self::blockedConnectionMessage();
        }
        $message = esc_html($issue);
        if (is_multisite() || !Server::allowsWebsiteRequest()) {
            if (!self::canMaintainSetup()) {
                $message .= ' ' . esc_html__('Ask a website administrator for help.', 'on-my-behalf-mcp-access');
            } elseif (!Server::usesLocalHttp()) {
                $message .= ' ' . esc_html__(
                    'Open WordPress at its HTTPS address, or ask your hosting provider to enable HTTPS.',
                    'on-my-behalf-mcp-access',
                );
            }
            return $message;
        }
        return $message . ' ' . self::troubleshootingLink();
    }

    private static function maintenanceForm(string $operation, string $binding, string $label): void
    {
        echo '<form method="post" action="' . esc_url(self::url()) . '">';
        foreach (
            ['action' => self::MAINTENANCE, 'operation' => $operation, 'binding' => $binding] as $key => $value
        ) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        }
        wp_nonce_field(self::MAINTENANCE . "_{$operation}_{$binding}", '_wpnonce', false);
        echo '<p>';
        if ($operation === 'reset') {
            echo '<button class="button button-primary" type="submit" name="confirm" value="1">' .
                esc_html($label) .
                '</button> ';
            echo '<a class="button" href="' .
                esc_url(self::url()) .
                '">' .
                esc_html__('Cancel', 'on-my-behalf-mcp-access') .
                '</a>';
        } else {
            $class = $operation === 'review_reset' ? 'button-link' : 'button button-primary';
            echo '<button class="' . esc_attr($class) . '" type="submit" name="confirm" value="1">' .
                esc_html($label) .
                '</button>';
        }
        echo '</p></form>';
    }

    /** Validate and handle the POST in the load hook, before core outputs the admin header. */
    public static function maintenance(): array
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html__('Setup actions require a POST request.', 'on-my-behalf-mcp-access'), '', [
                'response' => 405,
            ]);
        }
        if (!self::canMaintainSetup()) {
            wp_die(esc_html__('You cannot manage website setup.', 'on-my-behalf-mcp-access'), '', [
                'response' => 403,
            ]);
        }
        $post = wp_unslash($_POST);
        $operation = $post['operation'] ?? null;
        $binding = $post['binding'] ?? null;
        if (
            ($post['action'] ?? null) !== self::MAINTENANCE
            || ($post['confirm'] ?? null) !== '1'
            || !in_array($operation, ['initialize', 'review_reset', 'reset'], true)
            || !is_string($binding)
            || ($operation === 'review_reset' ? $binding !== '' : !preg_match('/^[a-f0-9]{64}$/D', $binding))
        ) {
            wp_die(esc_html__('Invalid setup action.', 'on-my-behalf-mcp-access'), '', ['response' => 400]);
        }
        $rawNonce = $post['_wpnonce'] ?? null;
        $nonce = is_string($rawNonce) ? sanitize_text_field($rawNonce) : '';
        if (
            $nonce === '' || $nonce !== $rawNonce
            || !wp_verify_nonce($nonce, self::MAINTENANCE . "_{$operation}_{$binding}")
        ) {
            wp_die(esc_html__('Review Setup again before continuing.', 'on-my-behalf-mcp-access'), '', [
                'response' => 403,
            ]);
        }
        if ($operation === 'reset') {
            $result = Setup::reset($binding);
        } elseif ($operation === 'initialize') {
            $result = Setup::initialize($binding);
        } else {
            $result = self::inspectSetup();
            return [
                'result' => $result,
                'confirm_reset' => in_array('reset', $result['actions'], true),
            ];
        }
        if (is_wp_error($result)) {
            $errors = [
                'on_my_behalf_setup_forbidden' => __('You cannot manage website setup.', 'on-my-behalf-mcp-access'),
                'on_my_behalf_setup_stale' => __(
                    'Setup changed. Return to Setup to see what you can do next.',
                    'on-my-behalf-mcp-access',
                ),
                'on_my_behalf_setup_restore_required' => __(
                    'This action is unavailable. Check Tools → Site Health for recovery steps.',
                    'on-my-behalf-mcp-access',
                ),
                'on_my_behalf_setup_uncertain' => __(
                    'We couldn’t confirm whether this action completed. Check Tools → Site Health before trying again.',
                    'on-my-behalf-mcp-access',
                ),
            ];
            $status = match ($result->get_error_code()) {
                'on_my_behalf_setup_forbidden' => 403,
                'on_my_behalf_setup_stale', 'on_my_behalf_setup_restore_required' => 409,
                default => 503,
            };
            wp_die(
                esc_html(
                    $errors[$result->get_error_code()] ??
                        __(
                            'We couldn’t check the connection settings. Check Tools → Site Health for details.',
                            'on-my-behalf-mcp-access',
                        ),
                ),
                '',
                ['response' => (int) $status],
            );
        }
        wp_safe_redirect(self::url(['mcp_setup_result' => $operation]), 303);
        exit;
    }

    private static function resetReview(array $result): void
    {
        echo '<section class="card" aria-labelledby="on-my-behalf-reset-connections">';
        echo '<h2 class="title" id="on-my-behalf-reset-connections">' .
            esc_html__('Reset all app connections?', 'on-my-behalf-mcp-access') .
            '</h2>';
        echo '<p>' .
            esc_html__(
                'This disconnects every approved app for everyone on this site. It doesn’t undo changes apps made.',
                'on-my-behalf-mcp-access',
            ) .
            '</p>';
        echo '<p>' .
            esc_html__('App connections stay off after the reset.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__(
                'When you’re ready, click Set up application connections in Setup.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            esc_html__('Users can then reconnect and approve their apps again.', 'on-my-behalf-mcp-access') .
            '</p>';
        self::maintenanceForm(
            'reset',
            $result['binding'],
            __('Reset all app connections', 'on-my-behalf-mcp-access'),
        );
        echo '</section>';
    }

    /** Lightweight prerequisites for browsing; a null result does not verify readiness. */
    public static function setupIssue(): ?string
    {
        if (is_multisite()) {
            return __(
                'Application connections are not available on WordPress Multisite.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __('Use a single-site WordPress website instead.', 'on-my-behalf-mcp-access');
        }
        if (!Server::allowsWebsiteRequest()) {
            if (Server::usesLocalHttp()) {
                return __(
                    'Open this local website on the same computer as the server, using its localhost address.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                    __('To connect from another computer, use HTTPS.', 'on-my-behalf-mcp-access');
            }
            return __('Applications need an HTTPS website address.', 'on-my-behalf-mcp-access') . ' ' .
                __('For testing on this computer, a localhost address can be used instead.', 'on-my-behalf-mcp-access');
        }
        if (!Approvals::hasSetupMarker()) {
            return __(
                'Applications cannot connect yet. Connection setup is unavailable on this website.',
                'on-my-behalf-mcp-access',
            );
        }
        return null;
    }

    public static function setupNotice(bool $showIssue = true): void
    {
        $issue = $showIssue ? self::setupIssue() : null;
        if ($issue !== null) {
            wp_admin_notice(self::connectionIssueMessage($issue), [
                'type' => 'warning',
                'attributes' => ['id' => 'on-my-behalf-oauth-setup'],
            ]);
        }
        if (!is_multisite() && Server::usesLocalHttp() && Server::allowsWebsiteRequest()) {
            wp_admin_notice(
                esc_html__('Local HTTP testing only.', 'on-my-behalf-mcp-access') . ' ' .
                esc_html__(
                    'Keep this site private to this computer; do not use a public URL or tunnel.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__('Some applications require HTTPS.', 'on-my-behalf-mcp-access'),
                ['type' => 'warning', 'attributes' => ['id' => 'on-my-behalf-local-http']],
            );
        }
    }

    /** Task-based native Help for the person using this screen, not an implementation reference. */
    public static function help(string $view = 'applications'): void
    {
        $screen = get_current_screen();
        if (!$screen) {
            return;
        }
        $tabs = [];
        if (in_array($view, ['applications', 'actions'], true)) {
            $tabs[] = [
                'id' => 'on-my-behalf-change-actions',
                'title' => __('Change abilities', 'on-my-behalf-mcp-access'),
                'content' =>
                    '<p>' .
                    esc_html__(
                        'In Applications, choose Manage access beneath an application to see what it may use.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'The Type column identifies tools, resources and prompts.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Use All types to see everything, or select a type and use Filter.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Search finds individual items; use All to clear the search and ability filters.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p><p>' .
                    esc_html__(
                        'Selecting a checkbox only selects that row; it does not change access.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Choose Allow or Disallow and click Apply, or use the Allow or Disallow action beneath a row.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Other abilities stay unchanged.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__('Allowed and Not allowed show the saved result.', 'on-my-behalf-mcp-access') .
                    '</p><p>' .
                    esc_html__(
                        'Allowing an ability does not give the application more WordPress permissions than you have.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Content restrictions and editing locks still apply.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'Disallow prevents future use of that ability; it does not undo earlier changes.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p>',
            ];
            $tabs[] = [
                'id' => 'on-my-behalf-approved-applications',
                'title' => __('Applications', 'on-my-behalf-mcp-access'),
                'content' =>
                    '<p>' .
                    esc_html__(
                        'Start the connection in your application, then sign in to WordPress and approve access.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'This list shows only applications you approved for your own account.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p><p>' .
                    esc_html__(
                        'Use Revoke to withdraw a specific approval. Other approvals for the same app stay in place.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Review the approval and confirm, or use Cancel to return without changes.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'To revoke several approvals, select their rows and choose Revoke.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Click Apply to review them together.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__('This does not undo completed edits.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'To replace a revoked approval, reconnect from the application and approve again.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p><p>' .
                    esc_html__(
                        'Being listed here means you approved the application, not that it is currently connected.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Registered is when the application registered with this website, not its last use.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Use Approved ability to find approvals that already allow a particular item.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Choices include all three types and are alphabetical.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Choose All abilities to clear the filter.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'Use Review access for to choose an application to review.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'The application does not need to allow the item yet.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Filtering never changes access.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'If an application asks you to sign in again, reconnect from that application.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p><p>' .
                    esc_html__(
                        'If names match, compare the return origins, approval references and Registered dates.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Do this before choosing Manage access or Revoke.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'A return address helps tell approvals apart. It does not prove who made the application.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'If you are unsure, revoke those approvals and reconnect the application you meant to use.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p>',
            ];
        } elseif ($view === 'setup') {
            $tabs[] = [
                'id' => 'on-my-behalf-connect',
                'title' => __('Connect an application', 'on-my-behalf-mcp-access'),
                'content' =>
                    '<p>' .
                    esc_html__(
                        'Use Copy setup instructions and paste the text into your agent for help connecting.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'You can also select the text under View setup instructions.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p><p>' .
                    esc_html__(
                        'To connect manually, add the address in your application’s MCP connection settings.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Start the connection in that application.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'If setup is blocked, follow the message on the page before connecting.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p><p>' .
                    esc_html__(
                        'When WordPress opens, sign in and review the application name.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Choose the abilities it needs, then review and approve your selection.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Only approve an application you meant to connect.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__('Its name is not proof of who made it.', 'on-my-behalf-mcp-access') .
                    '</p>',
            ];
        } else {
            $tabs[] = [
                'id' => 'on-my-behalf-available-actions',
                'title' => __('Website offerings', 'on-my-behalf-mcp-access'),
                'content' =>
                    '<p>' .
                    esc_html__(
                        'Applications use tools to find information or make changes on your website.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Resources provide information like content guides or website details.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Prompts give you ready-made instructions for tasks such as writing or reviewing content.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Abilities includes all three types from this website and its plugins.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Use the Type filter or search to narrow the list.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__('Browsing does not give any application access.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__('Retrieving a prompt does not run its suggested tools.', 'on-my-behalf-mcp-access') .
                    '</p><p>' .
                    esc_html__(
                        'Your approvals shows saved approvals for each ability.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'It does not show active connections or apps that only registered.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Manage access finds the ability in the one approval that allows it.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'View approvals lists all approvals that already allow the ability.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'If none allows it, use Choose an application to review access.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'If there are no approvals, use the Setup link above the list.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('None of these links changes access.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'Your WordPress permissions and content restrictions still apply.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p><p>' .
                    esc_html__('Use Setup to connect an application.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'In Applications, use Manage access to change approved abilities.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Each ability’s technical ID appears below its title.', 'on-my-behalf-mcp-access') .
                    '</p>',
            ];
        }
        $tabs[] = [
            'id' => 'on-my-behalf-connection-problems',
            'title' => __('Connection problems', 'on-my-behalf-mcp-access'),
            'content' =>
                '<p><strong>' .
                esc_html__('The application is not listed', 'on-my-behalf-mcp-access') .
                '</strong><br>' .
                esc_html__(
                    'Start the connection in the application and finish the WordPress approval screen.',
                    'on-my-behalf-mcp-access',
                ) .
                '</p><p><strong>' .
                esc_html__('Opening the server address shows an authentication error', 'on-my-behalf-mcp-access') .
                '</strong><br>' .
                esc_html__('The address is for MCP applications, not browser pages.', 'on-my-behalf-mcp-access') . ' ' .
                esc_html__(
                    'Add it in your application’s MCP connection settings and connect there.',
                    'on-my-behalf-mcp-access',
                ) .
                '</p><p><strong>' .
                esc_html__('The application cannot connect or asks you to sign in again', 'on-my-behalf-mcp-access') .
                '</strong><br>' .
                esc_html__(
                    'Use the server address from Setup and reconnect from the application.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'If this page shows a setup warning, resolve it first or ask a website administrator for help.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'If the problem continues, keep the error message when asking for support.',
                    'on-my-behalf-mcp-access',
                ) .
                '</p><p><strong>' .
                esc_html__('A local HTTP address is refused', 'on-my-behalf-mcp-access') .
                '</strong><br>' .
                esc_html__(
                    'HTTP is only for testing on the same computer, using a localhost or loopback address.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'It cannot be used by an application on another computer or a cloud service.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'Some applications require HTTPS or reject names such as site.localhost.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'Ask your website administrator about HTTPS or a configured local MCP address.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__('Changing only the application’s URL is not enough.', 'on-my-behalf-mcp-access') .
                '</p><p><strong>' .
                esc_html__('An allowed ability still fails', 'on-my-behalf-mcp-access') .
                '</strong><br>' .
                esc_html__(
                    'Check that your WordPress account can access the content.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'If another person is editing it, wait until they finish.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__(
                    'An application cannot use its approval to bypass those restrictions.',
                    'on-my-behalf-mcp-access',
                ) .
                '</p>',
        ];
        if (current_user_can('manage_options')) {
            $setup =
                '<p>' .
                esc_html__(
                    'Before connecting an application, use HTTPS for a website that other computers can reach.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                esc_html__('HTTP is only for local testing on the same computer.', 'on-my-behalf-mcp-access') . ' ' .
                esc_html__(
                    'Keep a local HTTP site private; do not publish it through a public URL or tunnel.',
                    'on-my-behalf-mcp-access',
                ) .
                '</p>';
            if (is_multisite()) {
                $setup =
                    '<p>' .
                    esc_html__(
                        'Application connections are not available on WordPress Multisite.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__('Activating the plugin again will not change this.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__('Use a single-site WordPress website instead.', 'on-my-behalf-mcp-access') .
                    '</p>';
            } elseif (!Server::allowsWebsiteRequest()) {
                $setup .=
                    '<p>' .
                    esc_html__(
                        'Open WordPress at its HTTPS address, or ask your hosting provider to enable HTTPS.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'For a local website, open its localhost address on the same computer as the server.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    esc_html__(
                        'Activating the plugin again will not fix an unsupported website address.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p>';
            } else {
                $setup .=
                    '<p>' .
                    esc_html__('Check Tools → Site Health if apps can’t connect.', 'on-my-behalf-mcp-access') . ' ' .
                    sprintf(
                        /* translators: %s: The setup button label. */
                        esc_html__(
                            'If Setup shows %s, use that button to let users connect their apps.',
                            'on-my-behalf-mcp-access',
                        ),
                        esc_html__('Set up application connections', 'on-my-behalf-mcp-access'),
                    ) .
                    '</p><p>' .
                    sprintf(
                        /* translators: %1$s: The reset section label. %2$s: The reset review button label. */
                        esc_html__(
                            'To disconnect every app on the site, open %1$s in Setup and choose %2$s.',
                            'on-my-behalf-mcp-access',
                        ),
                        esc_html__('Reset all app connections', 'on-my-behalf-mcp-access'),
                        esc_html__('Review reset', 'on-my-behalf-mcp-access'),
                    ) . ' ' .
                    esc_html__('The review doesn’t disconnect anyone.', 'on-my-behalf-mcp-access') . ' ' .
                    esc_html__(
                        'If you suspect a breach, secure the site before turning app connections back on.',
                        'on-my-behalf-mcp-access',
                    ) .
                    '</p>';
            }
            $tabs[] = [
                'id' => 'on-my-behalf-oauth-setup',
                'title' => __('Connection setup', 'on-my-behalf-mcp-access'),
                'content' => $setup,
            ];
        }
        foreach ($tabs as $tab) {
            $screen->add_help_tab($tab);
        }
    }
}
