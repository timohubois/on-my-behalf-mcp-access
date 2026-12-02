<?php

/** Public connection guidance shared with Setup, never account data or authorization. */

declare(strict_types=1);

namespace OnMyBehalf\Features;

use OnMyBehalf\OAuth\Server;
use WP_REST_Response;

defined('ABSPATH') || exit;

final class AgentInstructions
{
    public function __construct()
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public static function url(): string
    {
        return rest_url(McpServer::REST_NAMESPACE . '/agent-instructions');
    }

    public function routes(): void
    {
        register_rest_route(McpServer::REST_NAMESPACE, '/agent-instructions', [
            'methods' => 'GET',
            'permission_callback' => [Server::class, 'websiteRequestPermission'],
            'callback' => [$this, 'read'],
        ]);
    }

    public function read(): WP_REST_Response
    {
        return new WP_REST_Response(['instructions' => self::text()], 200, ['Cache-Control' => 'no-store']);
    }

    /** Plugin-owned public text and the canonical address only; no request or account input. */
    public static function text(): string
    {
        $text = sprintf(
            /* translators: %s: the exact advertised MCP server address. */
            __(
                "Add this server address in your application’s MCP connection settings:\n%s",
                'on-my-behalf-mcp-access',
            ),
            Server::resource(),
        );

        $text .=
            "\n\n" .
            __('Connect using OAuth.', 'on-my-behalf-mcp-access') . ' ' .
            __('Before opening the browser, explain what will happen.', 'on-my-behalf-mcp-access') . ' ' .
            __(
                'Cover sign-in if needed, ability approval, and the return to the application.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __(
                'Let the user sign in to WordPress and choose which abilities to approve.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __(
                'After approval, verify that the application connects; report any remaining error.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __('If you cannot configure the connection, explain the manual steps.', 'on-my-behalf-mcp-access') . ' ' .
            __('Do not ask for passwords, client secrets or tokens in chat.', 'on-my-behalf-mcp-access');

        $text .=
            "\n\n" .
            __('This is a connection endpoint, not a web page.', 'on-my-behalf-mcp-access') . ' ' .
            __('Opening it directly in a browser normally returns an authentication error.', 'on-my-behalf-mcp-access');

        if (Server::usesLocalHttp()) {
            $text .=
                "\n\n" .
                __('Local HTTP is for testing on the same computer as the server.', 'on-my-behalf-mcp-access') . ' ' .
                __('Cloud applications cannot use this address.', 'on-my-behalf-mcp-access') . ' ' .
                __('Some applications require HTTPS or reject localhost subdomains.', 'on-my-behalf-mcp-access') . ' ' .
                __(
                    'If you know the application will reject this address, stop before sign-in.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __(
                    'Ask the user about HTTPS or a local MCP address configured by an administrator.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __(
                    'Repeating sign-in or recreating the connection will not fix that restriction.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __('Changing only the application’s URL is not enough.', 'on-my-behalf-mcp-access') . ' ' .
                __(
                    'Do not bypass security checks or change the website address without approval.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __('Do not expose this site through a public URL or tunnel.', 'on-my-behalf-mcp-access');
        }

        return $text;
    }
}
