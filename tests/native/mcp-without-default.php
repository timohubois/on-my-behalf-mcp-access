<?php

/** Verify the installed Adapter still projects managed abilities when its default server is off. */

use OnMyBehalf\Features\McpServer;
use WP\MCP\Core\McpAdapter;
use WP\McpSchema\Schemas;

require __DIR__ . '/../support/native-fixture.php';
require_once __DIR__ . '/../support/assertions.php';

$count = 0;
$assert = \OnMyBehalf\Tests\assertions($count);
$adapter = McpAdapter::instance();
$assert(McpServer::registrationIssue() === null, 'The managed server registers without the default server.');
$assert(array_keys($adapter->get_servers()) === [McpServer::ID], 'Only the managed server is registered.');

$server = $adapter->get_server(McpServer::ID);
$schema = $server->get_schemas()->forVersion(Schemas::V2025_11_25);
$toolIds = [];
foreach ($server->get_tools($schema) as $record) {
    $toolIds[] = $server->get_mcp_tool($record->getName())->get_adapter_meta()['ability'];
}
$assert(
    in_array('on-my-behalf/get-posts', $toolIds, true)
        && array_intersect(McpServer::INFRASTRUCTURE, $toolIds) === [],
    'Reviewed direct tools remain available without registering absent default helpers.',
);
$assert(
    wp_has_ability('on-my-behalf/get-flynt-components')
        && !in_array('on-my-behalf/get-flynt-components', $toolIds, true),
    'The excluded Flynt registry stays natively registered but is not a managed tool.',
);
foreach (McpServer::INFRASTRUCTURE as $helper) {
    $assert(!wp_has_ability($helper), 'The disabled default does not register ' . $helper . '.');
}

$guideUri = 'on-my-behalf://flynt/guides/content-model';
$resources = $server->get_resources($schema);
$assert(
    array_keys($resources) === [$guideUri]
        && $resources[$guideUri]->getUri() === $guideUri
        && $server->get_mcp_resource($guideUri)->get_adapter_meta()['ability'] === 'on-my-behalf/flynt-content-guide',
    'The Flynt resource keeps its native ability ID without default helpers.',
);
$promptIds = [];
foreach ($server->get_prompts($schema) as $record) {
    $promptIds[] = $server->get_mcp_prompt($record->getName())->get_adapter_meta()['ability'];
}
sort($promptIds);
$assert(
    $promptIds === ['on-my-behalf/compose-flynt-content', 'on-my-behalf/edit-flynt-content'],
    'Both Flynt prompts keep their native ability IDs without default helpers.',
);

WP_CLI::success(sprintf('%d native Adapter assertions passed with the default server disabled.', $count));
