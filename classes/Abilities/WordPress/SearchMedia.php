<?php

/**
 * Searches editable attachments with complete native records and query pagination.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use WP_Error;
use WP_Query;

defined('ABSPATH') || exit;

final class SearchMedia
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/search-media', [
            'label' => __('Search WordPress media', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Find media items your WordPress account can edit, without changing them.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __(
                    'Returns complete native attachment REST records in edit context with pagination.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __('Returned URLs and metadata are not visual inspection.', 'on-my-behalf-mcp-access'),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'search' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __('Native attachment search text.', 'on-my-behalf-mcp-access'),
                    ],
                    'mime_type' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __('Attachment MIME type, such as image/jpeg.', 'on-my-behalf-mcp-access'),
                    ],
                    'page' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                        'description' => __('Collection page number.', 'on-my-behalf-mcp-access'),
                    ],
                    'per_page' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => 100,
                        'default' => 10,
                        'description' => __('Maximum query matches per page.', 'on-my-behalf-mcp-access'),
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'media' => ['type' => 'array', 'items' => ['type' => 'object']],
                    'page' => ['type' => 'integer'],
                    'max_num_pages' => [
                        'type' => 'integer',
                        'description' => __(
                            'Native query page count before edit-permission filtering.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['media', 'page', 'max_num_pages', 'notes'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [self::class, 'canExecute'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    public static function canExecute(): bool
    {
        $type = get_post_type_object('attachment');
        return is_user_logged_in() && null !== $type && current_user_can($type->cap->edit_posts);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canExecute()) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not search media.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        $page = (int) ($input['page'] ?? 1);
        // Bounded media collection with stable page boundaries; not WP_Query's frontend defaults.
        $args = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'perm' => 'readable',
            'paged' => $page,
            'posts_per_page' => $input['per_page'] ?? 10,
            'orderby' => ['date' => 'DESC', 'ID' => 'DESC'],
            'fields' => 'ids',
        ];
        if (isset($input['search'])) {
            $args['s'] = $input['search'];
        }
        if (isset($input['mime_type'])) {
            $args['post_mime_type'] = $input['mime_type'];
        }
        $query = new WP_Query($args);
        $media = [];
        foreach ($query->posts as $id) {
            if (!GetMedia::canExecute(['id' => (int) $id])) {
                continue;
            }
            $item = GetMedia::execute(['id' => (int) $id]);
            if (is_wp_error($item)) {
                return $item;
            }
            $media[] = $item['media'];
        }
        $result = [
            'media' => $media,
            'page' => $page,
            'max_num_pages' => (int) $query->max_num_pages,
            'notes' => [
                __(
                    'Only editable attachments are returned; max_num_pages describes the underlying query.',
                    'on-my-behalf-mcp-access',
                ),
            ],
        ];
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native media collection cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
