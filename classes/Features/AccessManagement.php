<?php

/** Restricts On My Behalf – MCP Access's official-Adapter server without replacing native authorization. */

declare(strict_types=1);

namespace OnMyBehalf\Features;

use OnMyBehalf\OAuth\Grant;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Utils\PreviewLinks;
use OnMyBehalf\Utils\UserAccess;
use WP_Ability;
use WP_CLI\Fetchers\User as CliUser;
use WP_Error;
use WP_REST_Request;
use WP\MCP\Core\McpAdapter;

defined('ABSPATH') || exit;

final class AccessManagement
{
    private int $httpDepth = 0;

    public function __construct()
    {
        add_filter('rest_request_before_callbacks', [$this, 'beginRequest'], 10, 3);
        add_filter('rest_request_after_callbacks', [$this, 'endRequest'], 10, 3);
        add_filter('rest_post_dispatch', [$this, 'challenge'], 10, 3);
        add_filter('wp_pre_execute_ability', [$this, 'beforeAbility'], 100, 4);
        add_filter('wp_ability_permission_result', [$this, 'permission'], 100, 4);
        add_filter('wp_ability_execute_result', [$this, 'abilityResult'], 100, 4);
        add_filter('mcp_adapter_tools_list', [$this, 'tools'], 100, 2);
        add_filter('mcp_adapter_resources_list', [$this, 'resources'], 100, 2);
        add_filter('mcp_adapter_prompts_list', [$this, 'prompts'], 100, 2);
        add_filter('mcp_adapter_pre_tool_call', [$this, 'beforeTool'], 100, 4);
        add_filter('mcp_adapter_tool_call_result', [$this, 'toolResult'], 100, 5);
        add_filter('mcp_adapter_pre_resource_read', [$this, 'beforeResource'], 100, 4);
        add_filter('mcp_adapter_pre_prompt_get', [$this, 'beforePrompt'], 100, 4);
    }

    public function beginRequest(mixed $response, array $handler, WP_REST_Request $request): mixed
    {
        if (strcasecmp($request->get_route(), McpServer::REST_PATH) !== 0) {
            return $response;
        }
        ++$this->httpDepth;
        if ($response !== null) {
            return $response;
        }
        if (!Runtime::isReady()) {
            return $this->denied();
        }
        $permission = Server::requestPermission();
        if (is_wp_error($permission)) {
            return $permission;
        }
        $userId = get_current_user_id();
        $connection = Server::connection();
        if (
            !$userId
            || $connection === null
            || !preg_match('/^Bearer\s+\S/i', trim((string) $request->get_header('authorization')))
        ) {
            return new WP_Error(
                'on_my_behalf_authentication_required',
                __(
                    'A valid OAuth access token is required. Connect through your MCP application.',
                    'on-my-behalf-mcp-access',
                ),
                ['status' => 401],
            );
        }
        if (!$this->eligible($connection)) {
            return $this->denied();
        }
        return $response;
    }

    public function endRequest(mixed $response, array $handler, WP_REST_Request $request): mixed
    {
        if (strcasecmp($request->get_route(), McpServer::REST_PATH) === 0) {
            $this->httpDepth = max(0, $this->httpDepth - 1);
        }
        return $response;
    }

    public function challenge(mixed $response, object $server, WP_REST_Request $request): mixed
    {
        if (
            strcasecmp($request->get_route(), McpServer::REST_PATH) !== 0
            || !($response instanceof \WP_HTTP_Response)
            || $response->get_status() !== 401
            || !Runtime::isReady()
        ) {
            return $response;
        }
        $response->header(
            'WWW-Authenticate',
            'Bearer resource_metadata="' . Server::resourceMetadataUrl() . '", scope="mcp"',
        );
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /** Deny outside-grant execution before invoking provider callbacks. */
    public function beforeAbility(mixed $pre, string $name, mixed $input, WP_Ability $ability): mixed
    {
        if (!$this->active() || $this->authorized($name, $input)) {
            return $pre;
        }
        return $this->denied();
    }

    /** Never turn a native denial into an approval. */
    public function permission(mixed $permission, string $name, mixed $input, WP_Ability $ability): mixed
    {
        if (!$this->active() || $this->authorized($name, $input)) {
            return $permission;
        }
        return $this->denied();
    }

    /** Keep native discovery records intact; remove only records outside the grant. */
    public function abilityResult(mixed $result, string $name, mixed $input, WP_Ability $ability): mixed
    {
        if (!$this->active() || $name !== 'mcp-adapter/discover-abilities' || !is_array($result)) {
            return $result;
        }
        if (!is_array($result['abilities'] ?? null)) {
            return $result;
        }
        $discoverable = $this->discoverable($this->approvedAbilities() ?? []);
        $result['abilities'] = array_values(
            array_filter(
                $result['abilities'],
                static fn(mixed $record): bool => is_array($record)
                    && is_string($record['name'] ?? null)
                    && isset($discoverable[$record['name']]),
            ),
        );
        return $result;
    }

    public function tools(array $records, object $server): array
    {
        if (!$this->managed($server)) {
            return $records;
        }
        $approved = $this->approvedAbilities();
        if ($approved === null) {
            return [];
        }
        $discoverable = $this->discoverable($approved);
        return array_values(
            array_filter($records, static function (object $record) use ($server, $discoverable): bool {
                $tool = $server->get_mcp_tool($record->getName());
                if ($tool === null) {
                    return false;
                }
                $name = $tool->get_adapter_meta()['ability'] ?? null;
                if (in_array($name, McpServer::INFRASTRUCTURE, true)) {
                    return true;
                }
                return is_string($name) && isset($discoverable[$name]);
            }),
        );
    }

    public function resources(array $records, object $server): array
    {
        if (!$this->managed($server)) {
            return $records;
        }
        $approved = $this->approvedAbilities();
        if ($approved === null) {
            return [];
        }
        $discoverable = $this->discoverable($approved);
        return array_values(
            array_filter($records, static function (object $record) use ($server, $discoverable): bool {
                $resource = $server->get_mcp_resource($record->getUri());
                if ($resource === null) {
                    return false;
                }
                $name = $resource->get_adapter_meta()['ability'] ?? null;
                return is_string($name) && isset($discoverable[$name]);
            }),
        );
    }

    public function prompts(array $records, object $server): array
    {
        if (!$this->managed($server)) {
            return $records;
        }
        $approved = $this->approvedAbilities();
        if ($approved === null) {
            return [];
        }
        $discoverable = $this->discoverable($approved);
        return array_values(
            array_filter($records, static function (object $record) use ($server, $discoverable): bool {
                $prompt = $server->get_mcp_prompt($record->getName());
                if ($prompt === null) {
                    return false;
                }
                $name = $prompt->get_adapter_meta()['ability'] ?? null;
                return is_string($name) && isset($discoverable[$name]);
            }),
        );
    }

    /** Direct, non-ability components are not implicitly authorized by an ability grant. */
    public function beforeTool(mixed $arguments, string $name, object $tool, object $server): mixed
    {
        if (!$this->managed($server) || is_wp_error($arguments)) {
            return $arguments;
        }
        $ability = $tool->get_adapter_meta()['ability'] ?? null;
        if (!is_string($ability) || !$this->authorized($ability, $arguments)) {
            return $this->denied();
        }
        return $arguments;
    }

    /** Prepare schema-declared values for presentation after the already authorized call. */
    public function toolResult(
        mixed $result,
        mixed $arguments,
        string $name,
        object $tool,
        object $server,
    ): mixed {
        if (!$this->managed($server) || !is_array($result)) {
            return $result;
        }
        $meta = $tool->get_adapter_meta();
        $abilityName = $meta['ability'] ?? null;
        if ($abilityName === 'mcp-adapter/execute-ability') {
            $target = null;
            if (is_array($arguments)) {
                $target = $arguments['ability_name'] ?? null;
            }
            if (($result['success'] ?? null) !== true || !array_key_exists('data', $result)) {
                return $result;
            }
            $schema = $this->outputSchema($target);
            if ($schema !== null) {
                $result['data'] = wp_prepare_json_value_for_client($result['data'], $schema);
            }
            return $result;
        }
        if (
            in_array($abilityName, McpServer::INFRASTRUCTURE, true)
            || in_array($result['type'] ?? null, ['image', 'resource'], true)
        ) {
            return $result;
        }
        $schema = $this->outputSchema($abilityName);
        if ($schema === null) {
            return $result;
        }
        if (($meta['output_schema_transformed'] ?? null) === true) {
            $wrapper = $meta['output_schema_wrapper'] ?? null;
            if (is_string($wrapper) && array_key_exists($wrapper, $result)) {
                $result[$wrapper] = wp_prepare_json_value_for_client($result[$wrapper], $schema);
            }
            return $result;
        }
        return wp_prepare_json_value_for_client($result, $schema);
    }

    public function beforeResource(mixed $arguments, string $uri, object $resource, object $server): mixed
    {
        if (!$this->managed($server) || is_wp_error($arguments)) {
            return $arguments;
        }
        $ability = $resource->get_adapter_meta()['ability'] ?? null;
        if (!is_string($ability) || !isset($this->approvedAbilities()[$ability])) {
            return $this->denied();
        }
        return $arguments;
    }

    public function beforePrompt(mixed $arguments, string $name, object $prompt, object $server): mixed
    {
        if (!$this->managed($server) || is_wp_error($arguments)) {
            return $arguments;
        }
        $ability = $prompt->get_adapter_meta()['ability'] ?? null;
        if (!is_string($ability) || !isset($this->approvedAbilities()[$ability])) {
            return $this->denied();
        }
        return $arguments;
    }

    private function active(): bool
    {
        if ($this->httpDepth > 0) {
            return true;
        }
        $runner = $this->cliRunner();
        if ($runner === null) {
            return false;
        }
        $serverId = $runner->assoc_args['server'] ?? null;
        if (!$serverId) {
            if (!class_exists(McpAdapter::class)) {
                return false;
            }
            // Match the Adapter's documented first-server selection when --server is omitted.
            $serverId = array_key_first(McpAdapter::instance()->get_servers());
        }
        return $serverId === McpServer::ID;
    }

    private function cliRunner(): ?object
    {
        if (!defined('WP_CLI') || !WP_CLI || !class_exists('WP_CLI', false)) {
            return null;
        }
        // The public runner identifies the actual serve command, not arbitrary CLI work.
        $runner = \WP_CLI::get_runner();
        if (array_slice($runner->arguments, 0, 2) !== ['mcp-adapter', 'serve']) {
            return null;
        }
        return $runner;
    }

    private function managed(object $server): bool
    {
        return $server->get_server_id() === McpServer::ID;
    }

    private function authorized(string $name, mixed $input): bool
    {
        $approved = $this->approvedAbilities();
        if ($approved === null) {
            return false;
        }
        if ($name === 'mcp-adapter/discover-abilities') {
            return true;
        }
        if (!in_array($name, McpServer::INFRASTRUCTURE, true)) {
            return isset($approved[$name]);
        }
        if (!is_array($input)) {
            return false;
        }
        $target = $input['ability_name'] ?? null;
        if (!is_string($target) || !isset($approved[$target])) {
            return false;
        }
        if ($name === 'mcp-adapter/get-ability-info') {
            return isset($this->discoverable($approved)[$target]);
        }
        return true;
    }

    /** Null means no managed principal. An empty set can still use infrastructure discovery. */
    private function approvedAbilities(): ?array
    {
        $connection = null;
        if ($this->httpDepth > 0) {
            $connection = Server::connection();
        }
        if (!$this->eligible($connection)) {
            return null;
        }
        $catalog = AbilityAccess::catalog();
        if ($connection === null) {
            // A shareable draft preview must be tied to a live HTTP application approval.
            unset($catalog[PreviewLinks::ABILITY]);
            return $catalog;
        }
        return array_intersect_key($catalog, array_fill_keys($connection['abilities'], true));
    }

    private function discoverable(array $approved): array
    {
        if ($approved === []) {
            return [];
        }
        return array_intersect_key($approved, wp_get_abilities(['has_required_capabilities' => true]));
    }

    private function eligible(?array $connection): bool
    {
        if ($this->httpDepth > 0) {
            return $connection !== null
                && $this->validConnection($connection)
                && UserAccess::isAvailable(wp_get_current_user());
        }
        $runner = $this->cliRunner();
        $selector = $runner->runtime_config['user'] ?? null;
        if (!is_string($selector) || $selector === '' || !Runtime::isReady()) {
            return false;
        }
        // WP-CLI separates command-line global arguments from YAML and resolves user IDs, logins and emails natively.
        $selected = (new CliUser())->get($selector);
        return $selected && $selected->ID === get_current_user_id() && UserAccess::isAvailable($selected);
    }

    private function validConnection(array $connection): bool
    {
        return Grant::isLive($connection)
            && $connection['user_id'] === get_current_user_id()
            && $connection['resource'] === Server::resource();
    }

    private function outputSchema(mixed $name): ?array
    {
        if (!is_string($name) || !wp_has_ability($name)) {
            return null;
        }
        return wp_get_ability($name)?->get_output_schema() ?: null;
    }

    private function denied(): WP_Error
    {
        return new WP_Error(
            'on_my_behalf_access_denied',
            __('This operation is not allowed for this application.', 'on-my-behalf-mcp-access'),
            ['status' => 403],
        );
    }
}
