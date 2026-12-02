<?php

/**
 * Updates only supplied post fields through backend preparation and native save hooks.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PostLocks;
use OnMyBehalf\Utils\PostWrites;
use Throwable;
use WP_Error;
use WP_Post;

defined('ABSPATH') || exit;

final class UpdatePost
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/update-post', [
            'label' => __('Update WordPress content', 'on-my-behalf-mcp-access'),
            'description' => self::description(),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __(
                            'Use get-posts to find the ID of an editable post.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' .
                        __('Attachments and ACF field definitions are not supported.', 'on-my-behalf-mcp-access'),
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
                'required' => ['post_id'],
                'minProperties' => 2,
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
                'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
            ],
        ]);
    }

    private static function description(): string
    {
        return implode(' ', [
            __('Edit a blog post, page or supported custom post type entry.', 'on-my-behalf-mcp-access'),
            __('Publishing requires permission from your WordPress account.', 'on-my-behalf-mcp-access'),

            __('Fields you omit are not sent as changes.', 'on-my-behalf-mcp-access'),
            __(
                'Status rules, date handling, normalization and hooks can still change omitted values.',
                'on-my-behalf-mcp-access',
            ),

            __(
                'Returns the complete native post and an advisory lock, not exclusive access.',
                'on-my-behalf-mcp-access',
            ),
            __('Native permissions for the post still apply.', 'on-my-behalf-mcp-access'),

            __('An error can occur after some changes are saved.', 'on-my-behalf-mcp-access'),
            __(
                'Check the returned native ID and current saved state before attempting another write.',
                'on-my-behalf-mcp-access',
            ),
            __('Do not automatically retry.', 'on-my-behalf-mcp-access'),
        ]);
    }

    public static function canExecute(array $input): bool
    {
        // Keep generic attachment post changes in the dedicated media operations,
        // without narrowing the separate shared ACF field-saving scope.
        return PostWrites::canEditPost($input) && 'attachment' !== get_post_type($input['post_id']);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canExecute($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not update this post.', 'on-my-behalf-mcp-access'),
                [
                    'status' => 403,
                ],
            );
        }

        $id = (int) $input['post_id'];
        $may_be_partial = false;
        try {
            $result = PostWrites::run(static function () use ($input, $id, &$may_be_partial) {
                $post = get_post($id);
                $error = PostWrites::checkSaveStatus($post);
                if ($error !== null) {
                    return $error;
                }
                $GLOBALS['post'] = $post;
                $may_be_partial = true;
                $lock = PostLocks::acquire(['post_id' => $id]);
                if (is_wp_error($lock)) {
                    $may_be_partial = !empty($lock->get_error_data()['may_be_partial']);
                    return $lock;
                }

                $data = PostWrites::preparePost($input, get_post($id));
                if (is_wp_error($data)) {
                    return $data;
                }
                $data['ID'] = $id;
                $updated = wp_update_post(wp_slash($data), true);
                if (is_wp_error($updated)) {
                    return $updated;
                }

                $post = get_post($id);
                if (!($post instanceof WP_Post)) {
                    return new WP_Error(
                        'on_my_behalf_post_update_error',
                        __('The updated post could not be read back.', 'on-my-behalf-mcp-access'),
                    );
                }
                $result = ['post' => $post->to_array(), 'lock' => $lock['lock']];
                if (false === wp_json_encode($result)) {
                    return new WP_Error(
                        'on_my_behalf_json_error',
                        __('The updated native post cannot be encoded.', 'on-my-behalf-mcp-access'),
                        ['post_updated' => true],
                    );
                }
                return $result;
            }, get_post_type($id));
        } catch (Throwable $error) {
            $result = new WP_Error(
                'on_my_behalf_post_update_error',
                sprintf(
                    /* translators: %s: Native exception message. */
                    __('Content update failed: %s', 'on-my-behalf-mcp-access'),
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
