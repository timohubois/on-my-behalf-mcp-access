<?php

/**
 * Registers read-only issuance of a secret URL to the current saved draft.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\PreviewLinks;

defined('ABSPATH') || exit;

final class CreatePreviewLink
{
    public function __construct()
    {
        wp_register_ability(PreviewLinks::ABILITY, [
            'label' => __('Create agent preview link', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Create a link to review the current saved draft in a browser.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __(
                    'Anyone with the link can view the draft without signing in for up to one hour.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __(
                    'The app’s preview approval and the approving account’s edit permission must still be in effect.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __('Use it only with the user’s permission to share.', 'on-my-behalf-mcp-access') . ' ' .
                __(
                    'After expiry, request a fresh link or sign in with permission to edit the draft.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __('This is not a snapshot or permission to edit or publish.', 'on-my-behalf-mcp-access'),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __(
                            'Saved draft post ID resolved from its title or URL.',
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
                    'post' => ['type' => 'object'],
                    'preview_url' => ['type' => 'string'],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['post', 'preview_url', 'notes'],
                'additionalProperties' => false,
            ],
            'permission_callback' => [PreviewLinks::class, 'canManage'],
            'execute_callback' => [PreviewLinks::class, 'create'],
            'meta' => [
                'mcp' => ['public' => false, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => false],
            ],
        ]);
    }
}
