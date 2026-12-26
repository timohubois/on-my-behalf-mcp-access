<?php

/**
 * Discovers applicable ACF roots and layout choices without loading saved values.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\Acf;

use OnMyBehalf\Utils\AcfFields;
use WP_Error;

defined('ABSPATH') || exit;

final class GetFields
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-fields', [
            'label' => __('Get ACF fields', 'on-my-behalf-mcp-access'),
            'description' => __(
                'List all applicable top-level ACF fields for an editable post using saved post context.',
                'on-my-behalf-mcp-access',
            ) . ' ' . __(
                'Returns complete native field groups and a lightweight field/layout inventory, without saved values.',
                'on-my-behalf-mcp-access',
            ),
            'category' => 'on-my-behalf-acf',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __(
                            'Editable parent post ID; resolve with get-posts.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                ],
                'required' => ['post_id'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer'],
                    'fields' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'field_group' => [
                                    'type' => 'object',
                                    'description' => __(
                                        'Complete native ACF field-group record.',
                                        'on-my-behalf-mcp-access',
                                    ),
                                ],
                                'field' => [
                                    'type' => 'object',
                                    'description' => __(
                                        'Lists field keys, names, labels and types.',
                                        'on-my-behalf-mcp-access',
                                    ) . ' ' .
                                    __(
                                        'Includes available Flexible Content layouts, not saved values.',
                                        'on-my-behalf-mcp-access',
                                    ),
                                ],
                            ],
                            'required' => ['field_group', 'field'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['post_id', 'fields'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [AcfFields::class, 'canEditPost'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => false, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    public static function execute(array $input): array|WP_Error
    {
        $available = AcfFields::getForPost($input);
        if (is_wp_error($available)) {
            return $available;
        }
        $fields = [];
        foreach ($available as $entry) {
            $definition = $entry['field'];
            $field = array_intersect_key($definition, array_flip(['key', 'name', 'label', 'type']));
            if ('flexible_content' === $definition['type']) {
                $field['layouts'] = [];
                foreach ($definition['layouts'] ?? [] as $layout) {
                    $field['layouts'][] = array_intersect_key($layout, array_flip(['key', 'name', 'label']));
                }
            }
            $fields[] = ['field_group' => $entry['field_group'], 'field' => $field];
        }
        $result = ['post_id' => $input['post_id'], 'fields' => $fields];
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native field inventory cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
