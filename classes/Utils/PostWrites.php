<?php

/**
 * Prepares backend post data and isolates request globals for native writes.
 * Restores transient context, never persisted changes.
 */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use WP_Error;
use WP_Post;

defined('ABSPATH') || exit;

final class PostWrites
{
    private static bool $running = false;

    public static function supportsType(string $name): bool
    {
        // ACF's own registry identifies definitions, not ordinary content or field values.
        if (
            function_exists('acf_get_internal_post_type_instance')
            && acf_get_internal_post_type_instance($name)
        ) {
            return false;
        }
        $type = get_post_type_object($name);
        return null !== $type && $type->show_ui;
    }

    public static function canEditPost(array $input): bool
    {
        if (!is_user_logged_in() || empty($input['post_id'])) {
            return false;
        }
        $post = get_post($input['post_id']);
        return null !== $post
            && self::supportsType($post->post_type)
            && current_user_can('edit_post', $post->ID);
    }

    public static function canDeletePost(array $input): bool
    {
        if (!self::canEditPost($input)) {
            return false;
        }
        $post = get_post($input['post_id']);
        return $post instanceof WP_Post
            && !in_array($post->post_type, ['attachment', 'revision'], true)
            && current_user_can('delete_post', $post->ID);
    }

    public static function checkSaveStatus(?WP_Post $post): ?WP_Error
    {
        if ($post?->post_status !== 'trash') {
            return null;
        }
        // Only native restoration runs the Trash hooks and restores related state.
        return new WP_Error(
            'on_my_behalf_wrong_post_status',
            __('Restore this post from Trash before editing it.', 'on-my-behalf-mcp-access'),
            ['status' => 409],
        );
    }

    /** Reuse the backend translator's native capability/status handling. */
    public static function preparePost(array $input, ?WP_Post $post = null): array|WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/post.php';
        $data = array_intersect_key(
            $input,
            array_flip([
                'post_title',
                'post_content',
                'post_excerpt',
                'post_name',
                'post_status',
                'post_date',
                'post_date_gmt',
            ]),
        );
        $context = $data;
        if ($post) {
            $context += $post->to_array();
            $context['post_ID'] = $post->ID;
        } else {
            $context += [
                'post_type' => $input['post_type'],
                'post_status' => 'draft',
                'post_author' => get_current_user_id(),
            ];
        }
        $translated = _wp_translate_postdata(null !== $post, wp_slash($context));
        if (is_wp_error($translated)) {
            return $translated;
        }
        // Do not apply unrelated backend form defaults to omitted properties.
        $prepared = wp_unslash(array_intersect_key($translated, $data + ['post_status' => true]));
        if (!isset($data['post_date']) && !isset($data['post_date_gmt'])) {
            return $prepared;
        }
        // wp_update_post() needs explicit date intent, but the backend translator above
        // interprets edit_date as date-component form controls, not these native strings.
        $prepared['edit_date'] = true;
        if (!isset($data['post_date']) || !isset($data['post_date_gmt'])) {
            // Resolve only the missing counterpart, never merge a stale stored date.
            // Core owns empty/zero dates and validation, including its GMT compatibility behavior.
            $date = wp_resolve_post_date($prepared['post_date'] ?? '', $prepared['post_date_gmt'] ?? '');
            if (false === $date) {
                return new WP_Error('invalid_date', __('Invalid date.', 'on-my-behalf-mcp-access'));
            }
            if (!isset($data['post_date'])) {
                $prepared['post_date'] = $date;
            } else {
                $prepared['post_date_gmt'] = get_gmt_from_date($date);
            }
        }
        return $prepared;
    }

    /** Preserve native error details and put the write outcome in the primary client-facing message. */
    public static function uncertainError(WP_Error $error, array $context, string $details = ''): WP_Error
    {
        $error = clone $error;
        $code = $error->get_error_code();
        if (isset($context['post_id'])) {
            $details =
                sprintf(
                    /* translators: %d: Known post ID. */
                    __('Post ID: %d.', 'on-my-behalf-mcp-access'),
                    $context['post_id'],
                ) .
                ' ' .
                $details;
        }
        if (!empty($context['revision_ids'])) {
            $details .=
                ' ' .
                sprintf(
                    /* translators: %s: Comma-separated observed new revision IDs. */
                    __('Observed new revision IDs: %s.', 'on-my-behalf-mcp-access'),
                    implode(', ', $context['revision_ids']),
                );
        }
        // WP_Error::add() appends a message. The Adapter can surface only the first message.
        $error->errors[$code][0] =
            $error->get_error_message() .
            ' ' .
            trim(
                $details .
                    ' ' .
                    __('Changes may already be persisted.', 'on-my-behalf-mcp-access') . ' ' .
                    __('Inspect current state; do not automatically retry.', 'on-my-behalf-mcp-access') . ' ' .
                    __('No rollback was attempted.', 'on-my-behalf-mcp-access'),
            );
        $native_data = $error->get_error_data();
        $data = $context + ['may_be_partial' => true];
        if (is_array($native_data)) {
            $data += $native_data;
        }
        // Native add_data() retains all previous values, including non-array data.
        $error->add_data($data, $code);
        return $error;
    }

    /** Restore request/editor context; intentionally keep native persisted changes. */
    public static function run(callable $callback, string $post_type): mixed
    {
        if (self::$running) {
            return new WP_Error(
                'on_my_behalf_nested_write',
                __('A content write is already running.', 'on-my-behalf-mcp-access'),
                ['status' => 409],
            );
        }
        self::$running = true;
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Preserve context only; no submitted values are processed.
        $post_data = $_POST;
        $get_data = $_GET;
        $request_data = $_REQUEST;
        // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
        $had_post = array_key_exists('post', $GLOBALS);
        $post = $GLOBALS['post'] ?? null;
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        unset($GLOBALS['post']);
        try {
            return EditorContext::run($post_type, $callback);
        } finally {
            $_POST = $post_data;
            $_GET = $get_data;
            $_REQUEST = $request_data;
            if ($had_post) {
                $GLOBALS['post'] = $post;
            } else {
                unset($GLOBALS['post']);
            }
            self::$running = false;
        }
    }
}
