<?php

/**
 * Loads a complete root through native editor context and REST-light formatting.
 * Revision selection remains parent-scoped; layout controls are returned separately.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\Acf;

use OnMyBehalf\Utils\EditorContext;
use OnMyBehalf\Utils\AcfFields;
use WP_Error;
use Throwable;

defined('ABSPATH') || exit;

final class GetField
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-field', [
            'label' => __('Get complete ACF field value', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Read the complete saved REST light value of an applicable top-level ACF field.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __('Includes all child values without separate redaction.', 'on-my-behalf-mcp-access') . ' ' .
            __('Revisions use current field definitions and post context.', 'on-my-behalf-mcp-access') . ' ' .
            __('Native Flexible Content controls appear separately in layout_meta.', 'on-my-behalf-mcp-access'),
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
                    'revision_id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __('Revision ID for post_id.', 'on-my-behalf-mcp-access') . ' ' .
                        __(
                            'Uses current field definitions and post context, not a historical schema.',
                            'on-my-behalf-mcp-access',
                        ),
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
                    'revision_id' => ['type' => 'integer'],
                    'value' => [
                        // WordPress requires a type even when every native JSON value is valid.
                        'type' => ['array', 'object', 'string', 'number', 'integer', 'boolean', 'null'],
                        'description' => __(
                            'Complete native ACF REST light editor value; type depends on field.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'layout_meta' => [
                        'type' => 'array',
                        'items' => ['type' => 'object'],
                        'description' => __(
                            'Native Flexible Content control records: field_key, expanded field_name and value.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' . sprintf(
                            /* translators: %1$s and %2$s: Exact ACF row property names. */
                            __(
                                'Preserve disabled/custom-label controls as %1$s and %2$s row properties when saving.',
                                'on-my-behalf-mcp-access',
                            ),
                            'acf_fc_layout_disabled',
                            'acf_fc_layout_custom_label',
                        ),
                    ],
                ],
                'required' => ['post_id', 'field_key', 'value'],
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
        return self::read($input, $available);
    }

    /** Load within the definition scope already authorized by the calling ability. @internal */
    public static function read(array $input, array $available): array|WP_Error
    {
        $key = $input['field_key'];
        if (!isset($available[$key])) {
            return new WP_Error(
                'on_my_behalf_unknown_field',
                __('That top-level ACF field is unavailable for this post.', 'on-my-behalf-mcp-access'),
            );
        }
        $field = $available[$key]['field'];
        $storage_id = $input['post_id'];
        if (isset($input['revision_id'])) {
            $revision = wp_get_post_revision($input['revision_id']);
            if (!$revision || (int) $input['post_id'] !== (int) $revision->post_parent) {
                return new WP_Error(
                    'on_my_behalf_unknown_revision',
                    __('That revision does not belong to this post.', 'on-my-behalf-mcp-access'),
                );
            }
            $storage_id = $revision->ID;
        }
        $layout_meta = [];
        $flexible = acf_get_field_type('flexible_content');
        $collect = static function (
            $value,
            $target,
            $loaded
        ) use (
            $storage_id,
            $available,
            $key,
            $flexible,
            &$layout_meta,
        ) {
            if (
                (string) $storage_id !== (string) $target
                || is_wp_error(AcfFields::select([$key => $available[$key]], $loaded['key']))
                || !$flexible
                || !method_exists($flexible, 'get_layout_meta')
            ) {
                return $value;
            }
            // Use the getter's public metadata path, not its long-lived field-type cache.
            $meta = acf_get_metadata($target, '_' . $loaded['name'] . '_layout_meta');
            if (!is_array($meta)) {
                $meta = [];
            }
            $layout_meta[$loaded['name']] = [
                'field_key' => $loaded['key'],
                'field_name' => $loaded['name'],
                'value' => $meta,
            ];
            return $value;
        };
        try {
            $post_type = get_post_type($input['post_id']);
            $value = EditorContext::run($post_type, static function () use (
                $key,
                $storage_id,
                $field,
                $collect,
            ) {
                add_filter('acf/load_value/type=flexible_content', $collect, PHP_INT_MIN, 3);
                try {
                    if ('flexible_content' === $field['type']) {
                        $collect(null, $storage_id, $field);
                    }
                    return acf_format_value_for_rest(
                        get_field($key, $storage_id, false),
                        $storage_id,
                        $field,
                        'light',
                    );
                } finally {
                    remove_filter('acf/load_value/type=flexible_content', $collect, PHP_INT_MIN);
                }
            });
        } catch (Throwable) {
            return new WP_Error(
                'on_my_behalf_rest_format_error',
                __(
                    'ACF could not load/format this field in native editor context; check field-type/filter support.',
                    'on-my-behalf-mcp-access',
                ),
            );
        }
        $result = [
            'post_id' => $input['post_id'],
            'field_key' => $key,
            'value' => $value,
        ];
        if ($layout_meta) {
            $result['layout_meta'] = array_values($layout_meta);
        }
        if (isset($input['revision_id'])) {
            $result['revision_id'] = $storage_id;
        }
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native field cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
