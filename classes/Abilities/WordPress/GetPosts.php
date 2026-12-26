<?php

/**
 * Resolves editable content by search, same-site URL or configured front page.
 * Returns complete native records; pagination precedes edit-permission filtering.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\EditorialContent;
use WP_Error;
use WP_Query;

defined('ABSPATH') || exit;

final class GetPosts
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-posts', [
            'label' => __('Find WordPress content', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Find editable WordPress posts and pages.',
                'on-my-behalf-mcp-access',
            ) . ' ' . __(
                'Supply post_type for listing or search; a site URL or configured front page identifies its own type.',
                'on-my-behalf-mcp-access',
            ) . ' ' . __(
                'Returns complete native post records with WordPress ordering and pagination.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __('Ask the user to choose if more than one result could be the right post.', 'on-my-behalf-mcp-access'),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    's' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __(
                            'Native WordPress search text; do not combine with url or front_page=true.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'url' => [
                        'type' => 'string',
                        'format' => 'uri',
                        'description' => __(
                            'Frontend URL on the connected site; do not combine with s or front_page=true.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'front_page' => [
                        'type' => 'boolean',
                        'description' => __(
                            'Set true to resolve the configured static front page; do not combine with s or url.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'post_type' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'description' => __(
                            'Use post or page for listing and search.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' .
                            __(
                                'Optional for URL/front-page lookup; if supplied, must match the resolved content.',
                                'on-my-behalf-mcp-access',
                            ),
                    ],
                    'post_status' => [
                        'type' => 'string',
                        'enum' => array_values(get_post_stati(['show_in_admin_status_list' => true])),
                        'description' => __('Optional native list/search status.', 'on-my-behalf-mcp-access') . ' ' .
                            __(
                                'Use trash to find content for restoration; omit for the normal admin-list statuses.',
                                'on-my-behalf-mcp-access',
                            ) . ' ' .
                            __('Does not apply to URL/front-page resolution.', 'on-my-behalf-mcp-access'),
                    ],
                    'paged' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                        'description' => __('Native list/search page number.', 'on-my-behalf-mcp-access'),
                    ],
                    'posts_per_page' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __(
                            'Maximum list/search matches per page before edit-permission filtering.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' .
                            __('Omit to use the native WordPress query page size.', 'on-my-behalf-mcp-access'),
                    ],
                ],
                'anyOf' => [
                    ['required' => ['post_type']],
                    ['required' => ['url']],
                    [
                        'required' => ['front_page'],
                        'properties' => ['front_page' => ['type' => 'boolean', 'enum' => [true]]],
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'posts' => [
                        'type' => 'array',
                        'items' => ['type' => 'object'],
                        'description' => __(
                            'Complete native WP_Post array exports for posts the caller may edit.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'paged' => ['type' => 'integer'],
                    'max_num_pages' => [
                        'type' => 'integer',
                        'description' => __(
                            'Native query page count before edit-permission filtering.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['posts', 'paged', 'max_num_pages', 'notes'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [self::class, 'canExecute'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => false, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    public static function canExecute(array $input): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }
        if (isset($input['url']) || rest_sanitize_boolean($input['front_page'] ?? false)) {
            // Native resolution determines the target; authorize that object before exporting it.
            return true;
        }
        $type = get_post_type_object($input['post_type'] ?? '');
        return null !== $type
            && $type->show_ui
            && EditorialContent::supportsType($type->name)
            && current_user_can($type->cap->edit_posts);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canExecute($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not discover this content.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        $front_page = rest_sanitize_boolean($input['front_page'] ?? false);
        $selectors = (int) isset($input['s']) + (int) isset($input['url']) + (int) $front_page;
        if ($selectors > 1) {
            return new WP_Error(
                'on_my_behalf_invalid_selector',
                __('Use only one of s, url, or front_page=true.', 'on-my-behalf-mcp-access'),
            );
        }
        $paged = (int) ($input['paged'] ?? 1);
        $result = ['posts' => [], 'paged' => $paged, 'max_num_pages' => 0, 'notes' => []];

        if ($front_page || isset($input['url'])) {
            if ($front_page) {
                if ('page' !== get_option('show_on_front')) {
                    $result['notes'][] = __(
                        'The front page is a posts index, not a static page with its own composition.',
                        'on-my-behalf-mcp-access',
                    );
                    return $result;
                }
                $post_id = (int) get_option('page_on_front');
            } else {
                $url = wp_parse_url($input['url']);
                $home = wp_parse_url(home_url('/'));
                if (
                    !is_array($url)
                    || !in_array($url['scheme'] ?? '', ['http', 'https'], true)
                    || strtolower($url['host'] ?? '') !== strtolower($home['host'] ?? '')
                    || ($url['port'] ?? null) !== ($home['port'] ?? null)
                ) {
                    return new WP_Error(
                        'on_my_behalf_external_url',
                        __('Use a frontend URL on the connected site.', 'on-my-behalf-mcp-access'),
                    );
                }
                // Native URL resolution only; never fetch a user-supplied URL.
                $post_id = url_to_postid($input['url']);
            }
            $post = null;
            if ($post_id > 0) {
                $post = get_post($post_id);
            }
            $type = null;
            if ($post) {
                $type = get_post_type_object($post->post_type);
            }
            if (
                !$post
                || !$type
                || !$type->show_ui
                || !EditorialContent::supportsType($post->post_type)
                || !current_user_can('edit_post', $post->ID)
            ) {
                $result['notes'][] = __(
                    'No editable post was resolved; search by title if this URL is an archive or route.',
                    'on-my-behalf-mcp-access',
                );
                return $result;
            }
            if (isset($input['post_type']) && $input['post_type'] !== $post->post_type) {
                return new WP_Error(
                    'on_my_behalf_post_type_mismatch',
                    __('The resolved content does not match the requested post_type.', 'on-my-behalf-mcp-access'),
                    ['status' => 400],
                );
            }
            $result['posts'][] = $post->to_array();
            $result['max_num_pages'] = 1;
            if (false === wp_json_encode($result)) {
                return new WP_Error(
                    'on_my_behalf_json_error',
                    __('The native posts cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
                );
            }
            return $result;
        }

        // This is an editable-content list, not a public-only frontend query.
        $args =
            [
                'post_type' => $input['post_type'],
                'post_status' => $input['post_status'] ?? get_post_stati(['show_in_admin_all_list' => true]),
                'perm' => 'readable',
                // Frontend sticky placement can insert published rows outside this editorial status and page scope.
                'ignore_sticky_posts' => true,
            ] + array_intersect_key($input, array_flip(['s', 'posts_per_page', 'paged']));
        $query = new WP_Query($args);
        foreach ($query->posts as $post) {
            if (!EditorialContent::supportsType($post->post_type) || !current_user_can('edit_post', $post->ID)) {
                continue;
            }
            $result['posts'][] = $post->to_array();
        }
        $result['max_num_pages'] = (int) $query->max_num_pages;
        $result['notes'][] =
            __(
                'Only editable matches are returned; a page can be empty after permission filtering.',
                'on-my-behalf-mcp-access',
            ) .
            ' ' .
            __('max_num_pages refers to the underlying WordPress query.', 'on-my-behalf-mcp-access');
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native posts cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
