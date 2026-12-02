<?php

/**
 * Restores native Trash entries with edit/delete permission and advisory locking.
 * Core's resulting status is authoritative; previous publication is not forced.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PostLocks;
use OnMyBehalf\Utils\PostWrites;
use Throwable;
use WP_Error;
use WP_Post;

defined('ABSPATH') || exit;

final class UntrashPost
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/untrash-post', [
            'label' => __('Restore WordPress content from Trash', 'on-my-behalf-mcp-access'),
            'description' => self::description(),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __('Post ID; resolve with get-posts.', 'on-my-behalf-mcp-access'),
                    ],
                ],
                'required' => ['post_id'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post' => ['type' => 'object'],
                    'lock' => ['type' => 'array', 'items' => ['type' => 'integer']],
                ],
                'required' => ['post', 'lock'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [PostWrites::class, 'canDeletePost'],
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
            __('Restore a blog post, page or supported custom post type entry from Trash.', 'on-my-behalf-mcp-access'),
            __('Your account must have permission to delete and edit the post.', 'on-my-behalf-mcp-access'),

            __('Restored posts are normally drafts. Check the status WordPress saved.', 'on-my-behalf-mcp-access'),
            __(
                'Native status filters apply. Restoring does not force the previous published status.',
                'on-my-behalf-mcp-access',
            ),
            __(
                'Returns the complete saved post and an advisory lock, not exclusive access.',
                'on-my-behalf-mcp-access',
            ),

            __('Native hooks can save changes even when the action fails.', 'on-my-behalf-mcp-access'),
            __(
                'Check the returned native ID and current saved state before attempting another write.',
                'on-my-behalf-mcp-access',
            ),
            __('Do not automatically retry.', 'on-my-behalf-mcp-access'),
        ]);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!PostWrites::canDeletePost($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You need delete and edit permission for this supported post.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        $id = (int) $input['post_id'];
        $post = get_post($id);
        if ('trash' !== $post->post_status) {
            return new WP_Error(
                'on_my_behalf_wrong_post_status',
                __('This post is not in Trash.', 'on-my-behalf-mcp-access'),
                ['status' => 409],
            );
        }
        $may_be_partial = false;
        try {
            $result = PostWrites::run(static function () use ($id, &$may_be_partial) {
                $may_be_partial = true;
                $lock = PostLocks::acquire(['post_id' => $id]);
                if (is_wp_error($lock)) {
                    $may_be_partial = !empty($lock->get_error_data()['may_be_partial']);
                    return $lock;
                }
                $GLOBALS['post'] = get_post($id);
                $changed = wp_untrash_post($id);
                if (is_wp_error($changed)) {
                    return $changed;
                }
                if (!($changed instanceof WP_Post)) {
                    return new WP_Error(
                        'on_my_behalf_untrash_error',
                        __('WordPress did not confirm the operation.', 'on-my-behalf-mcp-access'),
                    );
                }
                // Core returns the old object; read the actual record after all native hooks.
                $actual = get_post($id);
                if (!($actual instanceof WP_Post)) {
                    return new WP_Error(
                        'on_my_behalf_untrash_error',
                        __('The post could not be read back after native hooks.', 'on-my-behalf-mcp-access'),
                    );
                }
                $result = ['post' => $actual->to_array(), 'lock' => $lock['lock']];
                if (false === wp_json_encode($result)) {
                    return new WP_Error(
                        'on_my_behalf_json_error',
                        __('The resulting native post cannot be encoded.', 'on-my-behalf-mcp-access'),
                    );
                }
                return $result;
            }, $post->post_type);
        } catch (Throwable $error) {
            $result = new WP_Error(
                'on_my_behalf_untrash_error',
                sprintf(
                    /* translators: %s: Native exception message. */
                    __('The Trash operation failed: %s', 'on-my-behalf-mcp-access'),
                    $error->getMessage(),
                ),
                ['status' => 500],
            );
        }
        if (is_wp_error($result) && $may_be_partial) {
            return PostWrites::uncertainError($result, ['post_id' => $id]);
        }
        return $result;
    }
}
