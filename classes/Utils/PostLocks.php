<?php

/**
 * Inspects and acquires native advisory locks without taking over another user's lock.
 */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use Throwable;
use WP_Error;

defined('ABSPATH') || exit;

final class PostLocks
{
    public static function canEditPost(array $input): bool
    {
        if (!is_user_logged_in() || empty($input['post_id'])) {
            return false;
        }
        $post = get_post($input['post_id'] ?? 0);
        return null !== $post
            && (EditorialContent::supportsType($post->post_type) || EditorialContent::supportsAttachment($post))
            && current_user_can('edit_post', $post->ID);
    }

    public static function read(array $input): array|WP_Error
    {
        if (!self::canEditPost($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not inspect this post lock.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        require_once ABSPATH . 'wp-admin/includes/post.php';
        return ['post_id' => (int) $input['post_id'], 'lock' => wp_check_post_lock($input['post_id'])];
    }

    public static function acquire(array $input): array|WP_Error
    {
        if (!self::canEditPost($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not set this post lock.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        require_once ABSPATH . 'wp-admin/includes/post.php';
        // Native check/set are separate; this is advisory participation, not atomic exclusion.
        $post_id = (int) $input['post_id'];
        try {
            $user_id = wp_check_post_lock($post_id);
            if (false !== $user_id) {
                return new WP_Error(
                    'on_my_behalf_post_locked',
                    __('Another user is currently editing this post.', 'on-my-behalf-mcp-access'),
                    [
                        'status' => 409,
                        'user_id' => $user_id,
                    ],
                );
            }
            $lock = wp_set_post_lock($post_id);
            if (false === $lock || implode(':', $lock) !== get_post_meta($post_id, '_edit_lock', true)) {
                return new WP_Error(
                    'on_my_behalf_lock_error',
                    __('WordPress could not verify the stored post lock.', 'on-my-behalf-mcp-access') . ' ' .
                    __(
                        'Changes may already be persisted; inspect state and do not automatically retry.',
                        'on-my-behalf-mcp-access',
                    ),
                    [
                        'status' => 500,
                        'post_id' => $post_id,
                        'may_be_partial' => true,
                    ],
                );
            }
            return ['post_id' => $post_id, 'lock' => $lock];
        } catch (Throwable $error) {
            return new WP_Error(
                'on_my_behalf_lock_error',
                sprintf(
                    /* translators: 1: Post ID, 2: Native exception message. */
                    __('The lock for post %1$d may already be persisted: %2$s.', 'on-my-behalf-mcp-access'),
                    $post_id,
                    $error->getMessage(),
                ) . ' ' . __(
                    'Inspect state; do not automatically retry. No rollback was attempted.',
                    'on-my-behalf-mcp-access',
                ),
                ['status' => 500, 'post_id' => $post_id, 'may_be_partial' => true],
            );
        }
    }
}
