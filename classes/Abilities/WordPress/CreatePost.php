<?php

/**
 * Creates native content with backend status handling and a verified advisory lock.
 * A failure after insertion does not imply that the post was removed.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PostLocks;
use OnMyBehalf\Utils\PostWrites;
use Throwable;
use WP_Error;
use WP_Post;

defined('ABSPATH') || exit;

final class CreatePost
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/create-post', [
            'label' => __('Create WordPress content', 'on-my-behalf-mcp-access'),
            'description' => self::description(),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_type' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __(
                            'Native UI-visible content post type name; excludes attachments and ACF definitions.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'post_title' => [
                        'type' => 'string',
                        'description' => __('Native post title.', 'on-my-behalf-mcp-access'),
                    ],
                    'post_content' => [
                        'type' => 'string',
                        'description' => __(
                            'Native post content, including markup or block serialization.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'post_excerpt' => [
                        'type' => 'string',
                        'description' => __('Native post excerpt.', 'on-my-behalf-mcp-access'),
                    ],
                    'post_name' => [
                        'type' => 'string',
                        'description' => __('Native post slug.', 'on-my-behalf-mcp-access'),
                    ],
                    'post_status' => [
                        'type' => 'string',
                        'enum' => array_values(get_post_stati(['internal' => false])),
                        'description' => __(
                            'Requested native status; capabilities and normalization determine the saved status.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'post_date' => [
                        'type' => 'string',
                        'description' => __(
                            'Publication date in site-local time, in YYYY-MM-DD HH:MM:SS format.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'post_date_gmt' => [
                        'type' => 'string',
                        'description' => __(
                            'Publication date in UTC, in YYYY-MM-DD HH:MM:SS format.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                ],
                'required' => ['post_type'],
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
            'permission_callback' => [self::class, 'canExecute'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            ],
        ]);
    }

    private static function description(): string
    {
        return implode(' ', [
            __('Create a blog post, page or supported custom post type entry.', 'on-my-behalf-mcp-access'),
            __('It may go live only if your WordPress account can publish it.', 'on-my-behalf-mcp-access'),
            __('WordPress status rules and permissions determine the saved status.', 'on-my-behalf-mcp-access'),

            __(
                'Returns the complete native post and an advisory lock, not exclusive access.',
                'on-my-behalf-mcp-access',
            ),

            __('An error can occur after saving but before the new post ID is known.', 'on-my-behalf-mcp-access'),
            __('Check any returned post ID or observed IDs and the current saved state.', 'on-my-behalf-mcp-access'),
            __('Never automatically retry or delete.', 'on-my-behalf-mcp-access'),
        ]);
    }

    public static function canExecute(array $input): bool
    {
        $name = $input['post_type'] ?? '';
        if (
            !is_user_logged_in()
            || !is_string($name)
            || 'attachment' === $name
            || !PostWrites::supportsType($name)
        ) {
            return false;
        }
        return current_user_can(get_post_type_object($name)->cap->create_posts);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canExecute($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not create this content type.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }

        $id = 0;
        $observed = [];
        $inserting = false;
        try {
            $result = PostWrites::run(static function () use ($input, &$id, &$observed, &$inserting) {
                $data = PostWrites::preparePost($input);
                if (is_wp_error($data)) {
                    return $data;
                }
                $data['post_type'] = $input['post_type'];
                $data['post_author'] = get_current_user_id();

                // Hooks may insert related posts too. Public insert events do not identify the primary target.
                $capture = static function ($post_id, WP_Post $post, $update) use ($input, &$observed): void {
                    if (!$update && $input['post_type'] === $post->post_type) {
                        $observed[] = (int) $post_id;
                    }
                };
                add_action('wp_insert_post', $capture, PHP_INT_MIN, 3);
                try {
                    $inserting = true;
                    $inserted = wp_insert_post(wp_slash($data), true);
                } finally {
                    remove_action('wp_insert_post', $capture, PHP_INT_MIN);
                }

                if (is_wp_error($inserted)) {
                    // These native validation errors occur before the post write.
                    $inserting =
                        $observed
                        || !in_array($inserted->get_error_code(), ['empty_content', 'invalid_date'], true);
                    return $inserted;
                }
                $id = $inserted;
                $lock = PostLocks::acquire(['post_id' => $id]);
                if (is_wp_error($lock)) {
                    return $lock;
                }

                $post = get_post($id);
                if (!($post instanceof WP_Post)) {
                    return new WP_Error(
                        'on_my_behalf_post_create_error',
                        __('The created post could not be read back.', 'on-my-behalf-mcp-access'),
                    );
                }
                $result = ['post' => $post->to_array(), 'lock' => $lock['lock']];
                if (false === wp_json_encode($result)) {
                    return new WP_Error(
                        'on_my_behalf_json_error',
                        __('The created native post cannot be encoded.', 'on-my-behalf-mcp-access'),
                    );
                }
                return $result;
            }, $input['post_type']);
        } catch (Throwable $error) {
            $result = new WP_Error(
                'on_my_behalf_post_create_error',
                sprintf(
                    /* translators: %s: Native exception message. */
                    __('Content creation failed: %s', 'on-my-behalf-mcp-access'),
                    $error->getMessage(),
                ),
                ['status' => 500],
            );
        }

        if (!is_wp_error($result) || !$inserting) {
            return $result;
        }
        $context = ['observed_post_ids' => $observed];
        $details = '';
        if ($id) {
            $context += ['post_id' => $id, 'post_created' => true];
        }
        if ($observed) {
            $details = sprintf(
                /* translators: %s: Comma-separated observed new post IDs, including possible hook effects. */
                __('Observed new post IDs (including possible hook effects): %s.', 'on-my-behalf-mcp-access'),
                implode(', ', $observed),
            );
        }
        return PostWrites::uncertainError($result, $context, $details);
    }
}
