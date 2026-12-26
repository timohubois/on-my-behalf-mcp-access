<?php

/**
 * Returns one layout definition within an applicable root, not a saved row occurrence.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\Acf;

use OnMyBehalf\Utils\AcfFields;
use WP_Error;

defined('ABSPATH') || exit;

final class GetLayout
{
    public function __construct()
    {
        $key = ['type' => 'string', 'minLength' => 1];
        wp_register_ability('on-my-behalf/get-layout', [
            'label' => __('Get ACF layout', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Read the native Flexible Content layout definition within an applicable root.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __('Includes all direct sub-fields, their REST schemas and metadata.', 'on-my-behalf-mcp-access') . ' ' .
            __('Does not retrieve a saved row or value.', 'on-my-behalf-mcp-access'),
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
                    'field_key' => $key + [
                        'description' => __(
                            'Flexible Content field key within an applicable root; not a saved child occurrence.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'layout' => $key + [
                        'description' => __(
                            'Native layout key or name within the selected field.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                ],
                'required' => ['post_id', 'field_key', 'layout'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer'],
                    'field_key' => ['type' => 'string'],
                    'layout' => ['type' => 'object'],
                    'rest_schemas' => [
                        'type' => 'array',
                        'description' => __(
                            'Native ACF REST value schemas for all direct layout sub-fields.',
                            'on-my-behalf-mcp-access',
                        ),
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'field_key' => ['type' => 'string'],
                                'schema' => [
                                    'type' => ['object', 'null'],
                                    'description' => __(
                                        'Native REST value schema, or null when unavailable.',
                                        'on-my-behalf-mcp-access',
                                    ),
                                ],
                            ],
                            'required' => ['field_key', 'schema'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['post_id', 'field_key', 'layout', 'rest_schemas'],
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
        $field = AcfFields::select($available, $input['field_key']);
        if (is_wp_error($field)) {
            return $field;
        }
        $layout = acf_search_fields($input['layout'], $field['layouts'] ?? []);
        if (!$layout) {
            return new WP_Error(
                'on_my_behalf_unknown_layout',
                __('This layout is unavailable in that field.', 'on-my-behalf-mcp-access'),
            );
        }
        $schemas = array_map(static function (array $field): array {
            $schema = acf_get_field_rest_schema($field);
            if (!$schema) {
                $schema = null;
            }
            return ['field_key' => $field['key'], 'schema' => $schema];
        }, array_values($layout['sub_fields'] ?? []));
        $result = [
            'post_id' => $input['post_id'],
            'field_key' => $input['field_key'],
            'layout' => $layout,
            'rest_schemas' => $schemas,
        ];
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native layout cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
