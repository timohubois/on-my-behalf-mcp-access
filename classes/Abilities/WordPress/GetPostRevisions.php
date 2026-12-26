<?php

/**
 * Lists complete parent-scoped revision records and identifies stored autosaves.
 * Does not imply historical ACF metadata coverage or a complete audit log.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PostLocks;
use WP_Error;
use WP_Query;

defined('ABSPATH') || exit;

final class GetPostRevisions
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-post-revisions', [
            'label' => __('Get WordPress content revisions', 'on-my-behalf-mcp-access'),
            'description' => __('Read earlier saved versions, including autosaves.', 'on-my-behalf-mcp-access') . ' ' .
            __(
                'Use an editable WordPress post, page or supported media item.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __(
                    'Returns complete native revision records, newest first, and identifies autosaves.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __(
                    'Records exclude ACF metadata and do not establish historical ACF coverage or a full audit log.',
                    'on-my-behalf-mcp-access',
                ),
            'category' => 'on-my-behalf-wordpress',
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
                    'page' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __('Page number when per_page is supplied.', 'on-my-behalf-mcp-access'),
                    ],
                    'per_page' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __(
                            'Matches per page; omit to retrieve the native full history.',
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
                    'revisions_enabled' => ['type' => 'boolean'],
                    'revisions' => ['type' => 'array', 'items' => ['type' => 'object']],
                    'autosave_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'description' => __('Autosave revision IDs in the returned page.', 'on-my-behalf-mcp-access'),
                    ],
                    'page' => ['type' => 'integer'],
                    'max_num_pages' => [
                        'type' => 'integer',
                        'description' => __(
                            'Native query page count before parent/type scope filtering.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => [
                    'post_id',
                    'revisions_enabled',
                    'revisions',
                    'autosave_ids',
                    'page',
                    'max_num_pages',
                    'notes',
                ],
                'additionalProperties' => false,
            ],
            'permission_callback' => [PostLocks::class, 'canEditPost'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => false, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!PostLocks::canEditPost($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not inspect these revisions.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        $post = get_post($input['post_id']);
        $result = [
            'post_id' => $post->ID,
            'revisions_enabled' => wp_revisions_enabled($post),
            'revisions' => [],
            'autosave_ids' => [],
            'page' => (int) ($input['page'] ?? 1),
            'max_num_pages' => 0,
            'notes' => [
                __(
                    'Complete native revision post records only; ACF metadata is not included.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __(
                    'max_num_pages describes the underlying native query before parent/type scope filtering.',
                    'on-my-behalf-mcp-access',
                ),
            ],
        ];
        if (!$result['revisions_enabled']) {
            $result['notes'][] = __(
                'Normal revisions are disabled; only stored native autosaves are returned.',
                'on-my-behalf-mcp-access',
            );
        }
        // WordPress revision history is unpaged unless the caller asks for a page size.
        $args = [
            'post_parent' => $post->ID,
            'post_type' => 'revision',
            'post_status' => 'inherit',
            'posts_per_page' => $input['per_page'] ?? -1,
            'orderby' => 'date ID',
            'order' => 'DESC',
        ];
        if (isset($input['page'])) {
            $args['paged'] = $input['page'];
        }
        $query = new WP_Query($args);
        foreach ($query->posts as $revision) {
            if ('revision' !== $revision->post_type || $post->ID !== (int) $revision->post_parent) {
                continue;
            }
            if (!$result['revisions_enabled'] && !wp_is_post_autosave($revision)) {
                continue;
            }
            $result['revisions'][] = $revision->to_array();
            if (wp_is_post_autosave($revision)) {
                $result['autosave_ids'][] = $revision->ID;
            }
        }
        if ($query->get('nopaging')) {
            $result['page'] = 1;
            $result['max_num_pages'] = (int) ($query->posts !== []);
        } else {
            $result['max_num_pages'] = (int) $query->max_num_pages;
        }
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native revisions cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
