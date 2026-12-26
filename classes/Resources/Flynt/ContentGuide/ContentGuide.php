<?php

/**
 * Serves editorial guidance without granting theme-registry or content-write access.
 */

declare(strict_types=1);

namespace OnMyBehalf\Resources\Flynt\ContentGuide;

use OnMyBehalf\Abilities\Flynt\GetComponents;
use WP_Error;

defined('ABSPATH') || exit;

final class ContentGuide
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/flynt-content-guide', [
            'label' => __('Flynt content guide', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Understand Flynt components, discover page layouts, and prepare safe ACF edits.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __('Requires content-editing permission.', 'on-my-behalf-mcp-access'),
            'category' => 'on-my-behalf-flynt',
            'input_schema' => [],
            'output_schema' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'uri' => ['type' => 'string'],
                        'mimeType' => ['type' => 'string'],
                        'text' => ['type' => 'string'],
                    ],
                    'required' => ['uri', 'mimeType', 'text'],
                    'additionalProperties' => false,
                ],
            ],
            'required_capabilities' => ['edit_posts'],
            'permission_callback' => [self::class, 'canRead'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => [
                    'public' => false,
                    'type' => 'resource',
                    'uri' => 'on-my-behalf://flynt/guides/content-model',
                    'mimeType' => 'text/markdown',
                ],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    public static function canRead(): bool
    {
        return is_user_logged_in() && current_user_can('edit_posts');
    }

    public static function execute(): array|WP_Error
    {
        if (!self::canRead()) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You cannot read editorial guidance.', 'on-my-behalf-mcp-access'),
            );
        }
        if (!GetComponents::isAvailable()) {
            return new WP_Error(
                'on_my_behalf_flynt_unavailable',
                __('No initialized Flynt component registry is available.', 'on-my-behalf-mcp-access'),
            );
        }

        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        $filesystem = new \WP_Filesystem_Direct(null);
        $text = $filesystem->get_contents(__DIR__ . '/content.md');
        if (false === $text || trim($text) === '') {
            return new WP_Error(
                'on_my_behalf_guidance_unavailable',
                __('The editorial guidance file is missing, unreadable or empty.', 'on-my-behalf-mcp-access'),
            );
        }

        return [
            [
                'uri' => 'on-my-behalf://flynt/guides/content-model',
                'mimeType' => 'text/markdown',
                'text' => $text,
            ],
        ];
    }
}
