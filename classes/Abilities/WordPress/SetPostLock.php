<?php

/**
 * Registers verified native lock acquisition without other-user takeover.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PostLocks;

defined('ABSPATH') || exit;

final class SetPostLock
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/set-post-lock', [
            'label' => __('Set WordPress editing lock', 'on-my-behalf-mcp-access'),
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
                ],
                'required' => ['post_id'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer'],
                    'lock' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'minItems' => 2,
                        'maxItems' => 2,
                    ],
                ],
                'required' => ['post_id', 'lock'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [PostLocks::class, 'canEditPost'],
            'execute_callback' => [PostLocks::class, 'acquire'],
            'meta' => [
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            ],
        ]);
    }

    private static function description(): string
    {
        return implode(' ', [
            __('Set or refresh your account’s native advisory editing lock.', 'on-my-behalf-mcp-access'),
            __('Use an editable blog post, page or supported custom post type entry.', 'on-my-behalf-mcp-access'),
            __('Does not take over a lock detected for another user.', 'on-my-behalf-mcp-access'),

            __('Returns the verified lock timestamp and user ID.', 'on-my-behalf-mcp-access'),
            __(
                'Locks do not guarantee exclusive access or distinguish sessions on the same account.',
                'on-my-behalf-mcp-access',
            ),

            __(
                'If the write is uncertain, check the current lock state before trying another write.',
                'on-my-behalf-mcp-access',
            ),
            __('Do not automatically retry.', 'on-my-behalf-mcp-access'),
        ]);
    }
}
