<?php

/**
 * Returns a complete applicable root definition and its native REST value schema.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\Acf;

use OnMyBehalf\Utils\AcfFields;
use WP_Error;
use Throwable;

defined('ABSPATH') || exit;

final class GetFieldDefinition
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-field-definition', [
            'label' => __('Get complete ACF field definition', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Read the native definition and REST light value schema of a top-level ACF field.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __('The field must apply to the editable post.', 'on-my-behalf-mcp-access') . ' ' .
            __('Includes all children and layouts, but not saved values.', 'on-my-behalf-mcp-access'),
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
                    'field_key' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __('Top-level field key from get-fields.', 'on-my-behalf-mcp-access'),
                    ],
                ],
                'required' => ['post_id', 'field_key'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer'],
                    'field_key' => ['type' => 'string'],
                    'field' => [
                        'type' => 'object',
                        'description' => __(
                            'Complete native ACF field definition, including children and layouts.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'rest_schema' => [
                        'type' => ['object', 'null'],
                        'description' => __(
                            'Native REST light value schema, or null if unavailable.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' .
                        __('It is not a complete portable validator.', 'on-my-behalf-mcp-access'),
                    ],
                ],
                'required' => ['post_id', 'field_key', 'field', 'rest_schema'],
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
        $key = $input['field_key'];
        if (!isset($available[$key])) {
            return new WP_Error(
                'on_my_behalf_unknown_field',
                __('That top-level ACF field is unavailable for this post.', 'on-my-behalf-mcp-access'),
            );
        }
        $field = $available[$key]['field'];
        try {
            $schema = acf_get_field_rest_schema($field);
        } catch (Throwable) {
            return new WP_Error(
                'on_my_behalf_rest_format_error',
                __(
                    'ACF could not describe this field through its REST schema API; check field-type/filter support.',
                    'on-my-behalf-mcp-access',
                ),
            );
        }
        if (!$schema) {
            $schema = null;
        }
        $result = [
            'post_id' => $input['post_id'],
            'field_key' => $key,
            'field' => $field,
            'rest_schema' => $schema,
        ];
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native field definition cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
