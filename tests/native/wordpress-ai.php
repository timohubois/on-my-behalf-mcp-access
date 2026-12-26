<?php

/** Check registration-time exposure in fresh processes, then opt in through WordPress AI. */

declare(strict_types=1);

use OnMyBehalf\Abilities\Flynt\GetComponents;
use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\Utils\AbilityAccess;
use WP\MCP\Abilities\McpAbilityExposure;

use function OnMyBehalf\Tests\aiSettings;

require __DIR__ . '/../support/native-fixture.php';
require_once __DIR__ . '/../support/native-ai-settings.php';
$count = 0;
$assert = \OnMyBehalf\Tests\assertions($count);
$assert(current_user_can('manage_options'), 'Only the disposable administrator changes site exposure.');
$core = 'core/settings-get';
$catalog = AbilityAccess::catalog();
$assert(isset($catalog[$core]), 'Core retains its native exposure.');
if (getenv('ON_MY_BEHALF_EXPECT_DEFAULTS')) {
    $assert(McpServer::registrationIssue() === null, 'The managed server needs only the official Adapter.');
    $routes = rest_get_server()->get_routes();
    $posts = wp_get_ability('on-my-behalf/get-posts');
    // WP-CLI does not supply the HTTPS request context of this fixture's configured URL.
    $_SERVER['HTTPS'] = 'on';
    $assert(
        isset($routes['/mcp/mcp-adapter-default-server'], $routes[McpServer::REST_PATH])
            && Server::requestPermission() === true && Server::websiteRequestPermission() === true,
        'Both servers and OAuth remain available without WordPress AI overrides.',
    );
    $assert(
        McpAbilityExposure::is_public(wp_get_ability($core)) && $posts instanceof WP_Ability
            && !McpAbilityExposure::is_public($posts) && !isset($catalog[$posts->get_name()]),
        'The managed catalog follows public Core and private bundled defaults.',
    );
    WP_CLI::success('Managed access follows provider defaults without WordPress AI overrides.');
    return;
}

$items = aiSettings();
$optIn = [];
$flynt = GetComponents::isAvailable();
foreach (wp_get_abilities() as $ability) {
    $name = $ability->get_name();
    if (!str_starts_with($name, 'on-my-behalf/')) {
        continue;
    }
    // Activating Flynt on the fields site retains the earlier WordPress and SCF choices.
    $alreadyEnabled = $flynt && $ability->get_category() !== 'on-my-behalf-flynt';
    $assert(
        $items[$name]['default'] === false && $items[$name]['exposed'] === $alreadyEnabled
            && McpAbilityExposure::is_public($ability) === $alreadyEnabled
            && isset($catalog[$name]) === $alreadyEnabled,
        'Private by default; only the earlier opt-ins are public: ' . $name,
    );
    $optIn[$name] = true;
}
$assert(
    isset($optIn['on-my-behalf/get-posts']) && wp_get_ability('on-my-behalf/get-posts')
        ->check_permissions(['post_type' => 'page']) === true,
    'Private MCP defaults do not disable native editorial permissions.',
);
$saved = aiSettings($optIn);
foreach (array_keys($optIn) as $name) {
    $assert($saved[$name]['exposed'] === true, 'The official screen saves the opt-in: ' . $name);
}
WP_CLI::success(sprintf('%d WordPress AI exposure assertions passed; verify opted-in catalog next request.', $count));
