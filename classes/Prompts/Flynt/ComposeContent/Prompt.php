<?php

/**
 * Builds composition instructions grounded in the selected page's available layouts.
 * Does not invent assets, execute writes or call a model.
 */

declare(strict_types=1);

namespace OnMyBehalf\Prompts\Flynt\ComposeContent;

use OnMyBehalf\Abilities\Flynt\GetComponents;
use OnMyBehalf\Resources\Flynt\ContentGuide\ContentGuide;
use WP_Error;

defined('ABSPATH') || exit;

final class Prompt
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/compose-flynt-content', [
            'label' => __('Compose Flynt content', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Plan a page’s structure and copy from an editorial brief.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __('Use only layouts available on the selected page.', 'on-my-behalf-mcp-access') . ' ' .
            __('Requires permission to edit the page.', 'on-my-behalf-mcp-access'),
            'category' => 'on-my-behalf-flynt',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'page' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __('Title or URL of the page to work on.', 'on-my-behalf-mcp-access'),
                    ],
                    'request' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __(
                            'The editorial brief, intended audience, desired content and any approved assets.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'language' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __('Preferred language for the proposal and copy.', 'on-my-behalf-mcp-access'),
                    ],
                ],
                'required' => ['page', 'request'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'messages' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'role' => ['type' => 'string', 'enum' => ['user']],
                                'content' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'type' => ['type' => 'string', 'enum' => ['text']],
                                        'text' => ['type' => 'string'],
                                    ],
                                    'required' => ['type', 'text'],
                                    'additionalProperties' => false,
                                ],
                            ],
                            'required' => ['role', 'content'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['messages'],
                'additionalProperties' => false,
            ],
            'required_capabilities' => ['edit_posts'],
            'permission_callback' => [ContentGuide::class, 'canRead'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => false, 'type' => 'prompt'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!ContentGuide::canRead()) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You cannot use editorial workflows.', 'on-my-behalf-mcp-access'),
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
        $text = $filesystem->get_contents(__DIR__ . '/prompt.md');
        if (false === $text || trim($text) === '') {
            return new WP_Error(
                'on_my_behalf_guidance_unavailable',
                __('The editorial guidance file is missing, unreadable or empty.', 'on-my-behalf-mcp-access'),
            );
        }

        $request = wp_json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (false === $request) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The editorial request cannot be encoded.', 'on-my-behalf-mcp-access'),
            );
        }

        return [
            'messages' => [
                [
                    'role' => 'user',
                    'content' => ['type' => 'text', 'text' => $text],
                ],
                [
                    'role' => 'user',
                    'content' => ['type' => 'text', 'text' => $request],
                ],
            ],
        ];
    }
}
