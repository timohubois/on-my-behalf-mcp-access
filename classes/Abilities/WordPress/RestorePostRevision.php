<?php

/**
 * Restores whole-post native history, including active ACF revision hooks.
 * Current field exposure does not narrow the authorized historical restore.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PostLocks;
use OnMyBehalf\Utils\PostWrites;
use Throwable;
use WP_Error;
use WP_Post;

defined('ABSPATH') || exit;

final class RestorePostRevision
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/restore-post-revision', [
            'label' => __('Restore WordPress revision', 'on-my-behalf-mcp-access'),
            'description' => self::description(),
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
                    'revision_id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __('Revision ID belonging to post_id.', 'on-my-behalf-mcp-access'),
                    ],
                ],
                'required' => ['post_id', 'revision_id'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post' => ['type' => 'object'],
                    'restored_revision_id' => ['type' => 'integer'],
                    'revision_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['post', 'restored_revision_id', 'revision_ids', 'notes'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [PostWrites::class, 'canEditPost'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
            ],
        ]);
    }

    private static function description(): string
    {
        return implode(' ', [
            __('Replace the current content with a saved revision of a post you can edit.', 'on-my-behalf-mcp-access'),

            __('Permission to edit the parent post covers the entire native restore.', 'on-my-behalf-mcp-access'),
            __('This includes revision metadata and active ACF hooks.', 'on-my-behalf-mcp-access'),
            __('Current ACF exposure does not filter historical metadata.', 'on-my-behalf-mcp-access'),

            __('Returns the complete native post and any observed revision IDs.', 'on-my-behalf-mcp-access'),
            __('Uses an advisory lock, not exclusive access.', 'on-my-behalf-mcp-access'),

            __('An error can occur after some changes are saved.', 'on-my-behalf-mcp-access'),
            __(
                'Check the returned native ID and current saved state before attempting another write.',
                'on-my-behalf-mcp-access',
            ),
            __('Do not automatically retry.', 'on-my-behalf-mcp-access'),

            __(
                'WordPress may remove registered revision metadata absent from the selected revision.',
                'on-my-behalf-mcp-access',
            ),
            __('ACF copies metadata through its own hooks.', 'on-my-behalf-mcp-access'),
            __(
                'The plugin does not add any deletion of missing keys or roll back related records.',
                'on-my-behalf-mcp-access',
            ),
        ]);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!PostWrites::canEditPost($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not restore this post.', 'on-my-behalf-mcp-access'),
                [
                    'status' => 403,
                ],
            );
        }

        $id = (int) $input['post_id'];
        $revision = wp_get_post_revision($input['revision_id']);
        if (!$revision || $id !== (int) $revision->post_parent) {
            return new WP_Error(
                'on_my_behalf_unknown_revision',
                __('That revision does not belong to this post.', 'on-my-behalf-mcp-access'),
            );
        }
        if (!wp_revisions_enabled(get_post($id)) && !wp_is_post_autosave($revision)) {
            return new WP_Error(
                'on_my_behalf_revisions_disabled',
                __('Only autosaves may be restored while history is disabled.', 'on-my-behalf-mcp-access'),
            );
        }

        $may_be_partial = false;
        $revisions = [];
        $restore = static function () use ($id, $revision, &$may_be_partial, &$revisions) {
            $may_be_partial = true;
            $lock = PostLocks::acquire(['post_id' => $id]);
            if (is_wp_error($lock)) {
                $may_be_partial = !empty($lock->get_error_data()['may_be_partial']);
                return $lock;
            }

            $GLOBALS['post'] = get_post($id);
            $observe = static function ($revision_id, $parent_id) use ($id, &$revisions): void {
                if ($id === (int) $parent_id) {
                    $revisions[] = $revision_id;
                }
            };
            add_action('_wp_put_post_revision', $observe, PHP_INT_MAX, 2);
            try {
                $restored = wp_restore_post_revision($revision->ID);
                if (is_wp_error($restored)) {
                    return $restored;
                }
                if (!$restored) {
                    return new WP_Error(
                        'on_my_behalf_restore_error',
                        __('WordPress did not return a restored post ID.', 'on-my-behalf-mcp-access'),
                    );
                }

                $post = get_post($id);
                if (!($post instanceof WP_Post)) {
                    return new WP_Error(
                        'on_my_behalf_restore_error',
                        __('The restored post could not be read back.', 'on-my-behalf-mcp-access'),
                    );
                }
                $result = [
                    'post' => $post->to_array(),
                    'restored_revision_id' => $revision->ID,
                    'revision_ids' => $revisions,
                    'notes' => [
                        __(
                            'WordPress may clear registered revision meta that is absent in the selected revision.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' .
                        __('Active ACF hooks copy metadata according to ACF rules.', 'on-my-behalf-mcp-access') . ' ' .
                        __(
                            'This plugin adds no missing-key deletion or rollback of related records.',
                            'on-my-behalf-mcp-access',
                        ) .
                        ' ' .
                        __('Native retention applies.', 'on-my-behalf-mcp-access') .
                        ' ' .
                        __('Inspect actual state; do not automatically retry failures.', 'on-my-behalf-mcp-access'),
                    ],
                ];
                if (false === wp_json_encode($result)) {
                    return new WP_Error(
                        'on_my_behalf_json_error',
                        __('The restored native post cannot be encoded.', 'on-my-behalf-mcp-access'),
                    );
                }
                return $result;
            } finally {
                remove_action('_wp_put_post_revision', $observe, PHP_INT_MAX);
            }
        };

        try {
            $result = PostWrites::run($restore, get_post_type($input['post_id']));
        } catch (Throwable $error) {
            $result = new WP_Error(
                'on_my_behalf_restore_error',
                sprintf(
                    /* translators: %s: Native exception message. */
                    __('Revision restore failed: %s', 'on-my-behalf-mcp-access'),
                    $error->getMessage(),
                ),
                ['status' => 500],
            );
        }

        if (is_wp_error($result) && $may_be_partial) {
            return PostWrites::uncertainError(
                $result,
                [
                    'post_id' => $id,
                    'revision_id' => $revision->ID,
                    'revision_ids' => $revisions,
                ],
                sprintf(
                    /* translators: %d: Selected revision ID. */
                    __('Selected revision ID: %d.', 'on-my-behalf-mcp-access'),
                    $revision->ID,
                ),
            );
        }
        return $result;
    }
}
