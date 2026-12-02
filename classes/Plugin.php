<?php

/**
 * Connects the plugin’s WordPress hook owners.
 */

declare(strict_types=1);

namespace OnMyBehalf;

defined('ABSPATH') || exit;

final class Plugin
{
    public function __construct()
    {
        new Admin\McpAccess();
        if (!is_multisite()) {
            new Admin\UserApprovals();
        }

        new Features\AbilitySelectors();
        new Features\AccessManagement();
        new Features\AgentInstructions();
        new Features\DraftPreviews();
        new Features\McpServer();
        new Features\OAuth();

        new Admin\Settings();
        new Admin\SiteHealth();
        $consent = new Admin\Consent();
        $applications = new Admin\Applications();
        add_action('admin_post_on_my_behalf_oauth_authorize', [$consent, 'authorize']);
        add_action('admin_post_nopriv_on_my_behalf_oauth_authorize', [$consent, 'authorize']);
        add_action('admin_post_on_my_behalf_connections', [$applications, 'saveConnections']);

        new Integrations\Acf();
        new Integrations\Flynt();
        new Integrations\WordPress();
    }
}
