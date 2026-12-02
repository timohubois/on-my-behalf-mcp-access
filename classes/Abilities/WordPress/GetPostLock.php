<?php

/**
 * Registers read-only inspection of other-user locks without acquiring or refreshing them.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PostLocks;

defined('ABSPATH') || exit;

final class GetPostLock
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-post-lock', [
            'label' => __('Check WordPress editing lock', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Check for another user’s editing lock without changing it.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __(
                'Use an editable blog post, page or supported custom post type entry.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __(
                'Returns the other user’s ID, or false if WordPress detects no lock held by another user.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __(
                'Native advisory locks do not distinguish sessions on the same account.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
            __('They do not guarantee exclusive access.', 'on-my-behalf-mcp-access'),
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
                ],
                'required' => ['post_id'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer'],
                    'lock' => [
                        'description' =>
                            __(
                                'Another editing user’s ID, or false when no other-user lock is detected.',
                                'on-my-behalf-mcp-access',
                            ) .
                            ' ' .
                            __(
                                'False also covers your own lock, expired locks and invalid locks.',
                                'on-my-behalf-mcp-access',
                            ) . ' ' .
                            __('It does not prove that no lock is stored.', 'on-my-behalf-mcp-access'),
                        'anyOf' => [
                            ['type' => 'integer', 'minimum' => 1],
                            ['type' => 'boolean', 'enum' => [false]],
                        ],
                    ],
                ],
                'required' => ['post_id', 'lock'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [PostLocks::class, 'canEditPost'],
            'execute_callback' => [PostLocks::class, 'read'],
            'meta' => [
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }
}
