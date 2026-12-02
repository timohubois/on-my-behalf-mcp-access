<?php

/** Reports application connection readiness through WordPress Site Health. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Setup;

defined('ABSPATH') || exit;

final class SiteHealth
{
    private const string TEST_ID = 'on_my_behalf_connections';

    public function __construct()
    {
        add_filter('site_status_tests', [$this, 'registerTests']);
    }

    public static function canView(): bool
    {
        return !is_multisite() && !is_network_admin()
            && current_user_can('manage_options') && current_user_can('view_site_health_checks');
    }

    public function registerTests(array $tests): array
    {
        if (self::canView()) {
            $tests['direct'][self::TEST_ID] = [
                'label' => __('MCP application connections', 'on-my-behalf-mcp-access'),
                'test' => [$this, 'checkConnections'],
            ];
        }
        return $tests;
    }

    public function checkConnections(): array
    {
        $health = [
            'label' => __('MCP application connection status is unavailable', 'on-my-behalf-mcp-access'),
            'status' => 'recommended',
            'badge' => ['label' => __('MCP Access', 'on-my-behalf-mcp-access'), 'color' => 'blue'],
            'description' => '',
            'actions' => '',
            'test' => self::TEST_ID,
        ];
        if (!self::canView()) {
            return $health;
        }
        $result = Setup::check();
        $addressAvailable = Server::allowsWebsiteRequest();
        if (is_wp_error($result)) {
            $result = [
                'state' => 'unavailable',
                'actions' => [],
                'findings' => ['storage_unavailable'],
                'transport_available' => $addressAvailable,
            ];
        }
        $addressAvailable = $result['transport_available'] && $addressAvailable;
        $serverIssue = McpServer::registrationIssue();
        $ready = $result['state'] === 'ready' && $addressAvailable && $serverIssue === null;
        $health['label'] = $ready
            ? __('MCP application connections are ready', 'on-my-behalf-mcp-access')
            : __('MCP application connections need attention', 'on-my-behalf-mcp-access');
        $health['status'] = $ready ? 'good' : 'recommended';
        $health['description'] = self::description($result, $addressAvailable, $serverIssue);
        $label = match (true) {
            in_array('initialize', $result['actions'], true) && $addressAvailable && $serverIssue === null =>
                __('Open Setup to turn on app connections', 'on-my-behalf-mcp-access'),
            in_array('reset', $result['actions'], true) && $result['state'] !== 'ready' =>
                __('Open Setup to review a site-wide reset', 'on-my-behalf-mcp-access'),
            default => '',
        };
        $url = Settings::url();
        if ($label !== '' && $url !== '') {
            $health['actions'] = '<p><a href="' . esc_url($url) . '">' . esc_html($label) . '</a></p>';
        }
        return $health;
    }

    private static function description(array $result, bool $addressAvailable, ?string $serverIssue): string
    {
        $summary = match ($result['state']) {
            'ready' => $addressAvailable && $serverIssue === null
                ? __(
                    'This site is ready for MCP connections. This check doesn’t test whether apps can reach the site.',
                    'on-my-behalf-mcp-access',
                )
                : __('Apps can’t connect yet.', 'on-my-behalf-mcp-access'),
            'fresh', 'resumable' => __('App connections aren’t set up yet.', 'on-my-behalf-mcp-access'),
            'reset_complete' => __('App connections are off after a site-wide reset.', 'on-my-behalf-mcp-access'),
            'reset_in_progress' => __('The reset hasn’t finished. Apps can’t connect.', 'on-my-behalf-mcp-access'),
            default => __('WordPress couldn’t verify the app connection settings.', 'on-my-behalf-mcp-access'),
        };
        $description = '<p>' . esc_html($summary) . '</p>';
        $diagnostics = [
            'credential_prerequisites_unavailable' => __(
                'The credential libraries or configured WordPress authentication keys and salts are unavailable.',
                'on-my-behalf-mcp-access',
            ),
            'original_credentials_unverified' => __(
                'The stored credentials could not be verified with the current server configuration.',
                'on-my-behalf-mcp-access',
            ),
            'restore_required' => __(
                'Only attempt recovery if you still trust the original database and WordPress configuration.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __(
                'Recover existing connections with that database and its matching configuration.',
                'on-my-behalf-mcp-access',
            ),
            'storage_unavailable' => __('WordPress couldn’t read the app connection data.', 'on-my-behalf-mcp-access'),
        ];
        foreach ($result['findings'] as $finding) {
            if (isset($diagnostics[$finding])) {
                $description .= '<p>' . esc_html($diagnostics[$finding]) . '</p>';
            }
        }
        if (!$addressAvailable) {
            $description .= '<p>' .
                esc_html__('The configured connection address is unavailable.', 'on-my-behalf-mcp-access') .
                '</p>';
        }
        $serverMessage = match ($serverIssue) {
            'missing' => __('Install and activate the official WordPress MCP Adapter.', 'on-my-behalf-mcp-access'),
            'unsupported' => sprintf(
                /* translators: %s: Minimum supported MCP Adapter version. */
                __('Update the official WordPress MCP Adapter to version %s or later.', 'on-my-behalf-mcp-access'),
                McpServer::MIN_ADAPTER_VERSION,
            ),
            'not_registered' => __(
                'MCP Adapter did not register the On My Behalf MCP server. Check your WordPress error log.',
                'on-my-behalf-mcp-access',
            ),
            default => '',
        };
        if ($serverMessage !== '') {
            $description .= '<p>' . esc_html($serverMessage) . '</p>';
        }
        return $description;
    }
}
