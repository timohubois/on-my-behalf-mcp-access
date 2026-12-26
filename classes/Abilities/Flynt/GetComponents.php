<?php

/**
 * Exposes the initialized theme registry to theme managers, not a page-layout catalogue.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\Flynt;

use Flynt\ComponentManager;
use WP_Error;

defined('ABSPATH') || exit;

final class GetComponents
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-flynt-components', [
            'label' => __('Get Flynt components', 'on-my-behalf-mcp-access'),
            'description' => __(
                'List registered Flynt components and the active parent/child theme identifiers.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __('Requires theme-management permission.', 'on-my-behalf-mcp-access') . ' ' .
                __('To choose page layouts, read the page’s ACF definitions.', 'on-my-behalf-mcp-access'),
            'category' => 'on-my-behalf-flynt',
            'input_schema' => ['type' => 'object', 'additionalProperties' => false],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'components' => ['type' => ['object', 'array']],
                    'theme' => [
                        'type' => 'object',
                        'properties' => [
                            'template' => ['type' => 'string'],
                            'stylesheet' => ['type' => 'string'],
                        ],
                        'required' => ['template', 'stylesheet'],
                        'additionalProperties' => false,
                    ],
                    'guidance' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['components', 'theme', 'guidance'],
                'additionalProperties' => false,
            ],
            'required_capabilities' => ['edit_theme_options'],
            'permission_callback' => [self::class, 'canReadComponents'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => false, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    public static function isAvailable(): bool
    {
        return did_action('Flynt/afterRegisterComponents')
            && is_callable([ComponentManager::class, 'getInstance'])
            && is_callable([ComponentManager::getInstance(), 'getAll']);
    }

    public static function canReadComponents(): bool
    {
        return current_user_can('edit_theme_options');
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canReadComponents()) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You cannot read theme definitions.', 'on-my-behalf-mcp-access'),
            );
        }
        if (!self::isAvailable()) {
            return new WP_Error(
                'on_my_behalf_flynt_unavailable',
                __('No initialized Flynt component registry is available.', 'on-my-behalf-mcp-access'),
            );
        }

        return [
            'components' => ComponentManager::getInstance()->getAll(),
            'theme' => ['template' => get_template(), 'stylesheet' => get_stylesheet()],
            'guidance' => [
                __(
                    'Use the selected page’s ACF definitions to discover its available layouts.',
                    'on-my-behalf-mcp-access',
                ),
                __(
                    'For the editing workflow, read on-my-behalf://flynt/guides/content-model.',
                    'on-my-behalf-mcp-access',
                ),
            ],
        ];
    }
}
