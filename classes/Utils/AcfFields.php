<?php

/**
 * Resolves applicable ACF roots and child definitions under native edit permission.
 */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use WP_Error;

defined('ABSPATH') || exit;

final class AcfFields
{
    public static function canEditPost(array $input): bool
    {
        $post_id = $input['post_id'] ?? 0;
        if (!is_int($post_id) || $post_id < 1) {
            return false;
        }
        if (null === get_post($post_id)) {
            return false;
        }
        return current_user_can('edit_post', $post_id);
    }

    public static function getForPost(array $input): array|WP_Error
    {
        if (!self::canEditPost($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not inspect this post.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        if (!function_exists('acf_format_value_for_rest')) {
            return new WP_Error(
                'on_my_behalf_missing_dependencies',
                __('The On My Behalf – MCP Access dependencies are unavailable.', 'on-my-behalf-mcp-access'),
            );
        }
        $fields = [];
        foreach (acf_get_field_groups(['post_id' => $input['post_id']]) as $group) {
            $group_fields = acf_get_fields($group);
            if (!$group_fields) {
                continue;
            }
            foreach ($group_fields as $field) {
                $fields[$field['key']] = [
                    'field_group' => $group,
                    'field' => $field,
                ];
            }
        }
        return $fields;
    }

    /** Check submitted layout names against the resolved definitions before ACF can replace rows. */
    public static function validateLayouts(array $field, mixed $value, string $input): true|WP_Error
    {
        if (!is_array($value)) {
            return true;
        }
        if ('group' === $field['type'] || 'clone' === $field['type']) {
            // ACF has already resolved Clone children; both writers use key then original name.
            return self::validateChildLayouts($field['sub_fields'] ?? [], $value, $input, true);
        }
        $is_flexible = 'flexible_content' === $field['type'];
        if (!$is_flexible && 'repeater' !== $field['type']) {
            return true;
        }
        $flexible = null;
        if ($is_flexible) {
            $flexible = acf_get_field_type('flexible_content');
        }
        if (isset($value['acfcloneindex'])) {
            // ACF ignores the editor's template row.
            unset($value['acfcloneindex']);
        }
        foreach ($value as $index => $row) {
            $row_input = $input . '[' . $index . ']';
            $children = $field['sub_fields'] ?? [];
            if ($is_flexible) {
                $selector = null;
                if (is_array($row)) {
                    $selector = $row['acf_fc_layout'] ?? null;
                }
                $layout = false;
                if (
                    is_string($selector)
                    && '' !== $selector
                    && $flexible
                    && method_exists($flexible, 'get_layout')
                ) {
                    $layout = $flexible->get_layout($selector, $field);
                }
                if (!$layout) {
                    $selector_input = $row_input . '[acf_fc_layout]';
                    return new WP_Error(
                        'on_my_behalf_invalid_acf_layout',
                        sprintf(
                            /* translators: %s: ACF form path to the layout selector. */
                            __('Submit an available Flexible Content layout name at %s.', 'on-my-behalf-mcp-access'),
                            $selector_input,
                        ),
                        ['input' => $selector_input, 'status' => 400],
                    );
                }
                $children = $layout['sub_fields'] ?? [];
            }
            if (!is_array($row)) {
                continue;
            }
            $valid = self::validateChildLayouts($children, $row, $row_input);
            if (is_wp_error($valid)) {
                return $valid;
            }
        }
        return true;
    }

    private static function validateChildLayouts(
        array $fields,
        array $values,
        string $input,
        bool $group = false,
    ): true|WP_Error {
        foreach ($fields as $field) {
            $key = $field['key'];
            if ($group && !isset($values[$key])) {
                // ACF Group falls back to the unprefixed name when the key is absent or null.
                $key = $field['_name'];
            } elseif (!array_key_exists($key, $values)) {
                // Repeater and Flexible Content writers prefer the key even when its value is null.
                $key = $field['name'];
            }
            if (!isset($values[$key])) {
                continue;
            }
            $valid = self::validateLayouts($field, $values[$key], $input . '[' . $key . ']');
            if (is_wp_error($valid)) {
                return $valid;
            }
        }
        return true;
    }

    /** Resolve a definition inside an applicable root, never a saved child occurrence. */
    public static function select(array $fields, string $key): array|WP_Error
    {
        $field = acf_get_field($key);
        if (!$field || $field['key'] !== $key) {
            return new WP_Error(
                'on_my_behalf_unknown_field',
                __('That field definition is unavailable for this post.', 'on-my-behalf-mcp-access'),
            );
        }
        foreach (array_merge([$key], acf_get_field_ancestors($field)) as $selector) {
            $ancestor = acf_get_field($selector);
            if ($ancestor && isset($fields[$ancestor['key']])) {
                return $field;
            }
        }
        return new WP_Error(
            'on_my_behalf_unknown_field',
            __('That field definition is unavailable for this post.', 'on-my-behalf-mcp-access'),
        );
    }
}
