<?php

/**
 * Updates supplied attachment metadata without replacing file bytes.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\Media;
use OnMyBehalf\Utils\PostLocks;
use WP_Error;
use WP_REST_Attachments_Controller;

defined('ABSPATH') || exit;

final class UpdateMedia
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/update-media', [
            'label' => __('Update WordPress media', 'on-my-behalf-mcp-access'),
            'description' => self::description(),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' =>
                    [
                        'id' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => __(
                                'Attachment ID from media search or saved references.',
                                'on-my-behalf-mcp-access',
                            ),
                        ],
                    ] + Media::fieldsSchema(),
                'required' => ['id'],
                'minProperties' => 2,
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => ['media' => ['type' => 'object'], 'lock' => ['type' => 'object']],
                'required' => ['media', 'lock'],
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
            __(
                'Edit a media item’s text or change its associated post without replacing the file.',
                'on-my-behalf-mcp-access',
            ),
            __('Your WordPress account must have permission to edit the item.', 'on-my-behalf-mcp-access'),

            __('You can set alt text, title, caption, description or parent.', 'on-my-behalf-mcp-access'),
            __('Fields you omit are not sent to the save.', 'on-my-behalf-mcp-access'),
            __('WordPress normalization and hooks may still change their values.', 'on-my-behalf-mcp-access'),

            __('Returns the complete native saved record.', 'on-my-behalf-mcp-access'),
            __('Native permissions, hooks and advisory locks apply.', 'on-my-behalf-mcp-access'),
            __('These locks do not guarantee exclusive access.', 'on-my-behalf-mcp-access'),

            __('An error can occur after changes are saved.', 'on-my-behalf-mcp-access'),
            __(
                'Check the returned native ID and current saved state before attempting another write.',
                'on-my-behalf-mcp-access',
            ),
            __('Do not automatically retry.', 'on-my-behalf-mcp-access'),
        ]);
    }

    public static function canExecute(array $input): bool
    {
        $id = $input['id'] ?? 0;
        return is_int($id)
            && $id > 0
            && is_user_logged_in()
            && get_post_type($id) === 'attachment'
            && current_user_can('edit_post', $id);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canExecute($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You cannot edit this attachment.', 'on-my-behalf-mcp-access'),
            );
        }
        $may_be_partial = false;
        return Media::run(
            static function (WP_REST_Attachments_Controller $controller) use ($input, &$may_be_partial) {
                $request = Media::request($input, $controller, false);
                if (is_wp_error($request)) {
                    return $request;
                }
                $permission = $controller->update_item_permissions_check($request);
                if (is_wp_error($permission)) {
                    return $permission;
                }
                if (!$permission) {
                    return new WP_Error(
                        'on_my_behalf_forbidden',
                        __('You cannot edit this attachment.', 'on-my-behalf-mcp-access'),
                    );
                }

                $may_be_partial = true;
                $lock = PostLocks::acquire(['post_id' => $input['id']]);
                if (is_wp_error($lock)) {
                    $may_be_partial = !empty($lock->get_error_data()['may_be_partial']);
                    return $lock;
                }

                $response = $controller->update_item($request);
                if (is_wp_error($response)) {
                    return $response;
                }

                $record = Media::read($controller, $input['id']);
                if (is_wp_error($record)) {
                    return $record;
                }
                return ['media' => $record, 'lock' => $lock];
            },
            $input['id'],
            $may_be_partial,
        );
    }
}
