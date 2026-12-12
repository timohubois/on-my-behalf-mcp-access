<?php

/** Scope the managed bearer to the Adapter's own HTTP permission check and request handler. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\Features\McpServer;
use WP\MCP\Transport\HttpTransport;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

final class ManagedHttpTransport extends HttpTransport
{
    private ?Server $access = null;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Override the Adapter transport contract.
    public function check_permission(WP_REST_Request $request): bool|WP_Error
    {
        if (!$this->owns($request)) {
            return $this->denied();
        }
        $access = Server::authenticate($request);
        if (is_wp_error($access)) {
            return $access;
        }
        $permission = $access->asSubject($request, fn() => parent::check_permission($request));
        if ($permission === true) {
            $this->access = $access;
        }
        return $permission === false ? $this->denied() : $permission;
    }

    private function denied(): WP_Error
    {
        return new WP_Error(
            'on_my_behalf_access_denied',
            __('This operation is not allowed for this application.', 'on-my-behalf-mcp-access'),
            ['status' => 403],
        );
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Override the Adapter transport contract.
    public function handle_request(WP_REST_Request $request): WP_REST_Response
    {
        if ($this->access === null || !$this->owns($request)) {
            return rest_convert_error_to_response(Server::invalidBearer());
        }
        $access = $this->access;
        $this->access = null;
        $response = $access->asSubject($request, fn() => parent::handle_request($request));
        return is_wp_error($response) ? rest_convert_error_to_response($response) : $response;
    }

    private function owns(WP_REST_Request $request): bool
    {
        $handler = $request->get_attributes();
        return wp_is_serving_rest_request()
            && strcasecmp($request->get_route(), McpServer::REST_PATH) === 0
            && ($handler['permission_callback'] ?? null) === [$this, 'check_permission']
            && ($handler['callback'] ?? null) === [$this, 'handle_request']
            && McpServer::owns($this->request_handler->get_transport_context()->mcp_server)
            && rest_get_server()->is_dispatching();
    }
}
