<?php

/**
 * Returns a complete native attachment record after object authorization.
 * Cleans up only the filters installed by its own controller instance.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\EditorialContent;
use Throwable;
use WP_Error;
use WP_REST_Attachments_Controller;
use WP_REST_Request;

defined('ABSPATH') || exit;

final class GetMedia
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/get-media', [
            'label' => __('Get WordPress media', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Read details about a media item your WordPress account can edit, without changing it.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __(
                    'Returns the complete native attachment REST record in edit context.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __(
                    'Returned URLs and metadata do not prove file availability or visual suitability.',
                    'on-my-behalf-mcp-access',
                ),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'description' => __(
                            'Attachment ID from saved references or search-media.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => ['media' => ['type' => 'object']],
                'required' => ['media'],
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
        $id = $input['id'] ?? 0;
        if (!is_int($id) || $id < 1 || !is_user_logged_in()) {
            return false;
        }
        return EditorialContent::supportsAttachment(get_post($id)) && current_user_can('edit_post', $id);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canExecute($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not inspect this attachment.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        $controller = null;
        try {
            $server = rest_get_server();
            $request = new WP_REST_Request('GET', '/wp/v2/media/' . $input['id']);
            $request->set_param('context', 'edit');
            $controller = new WP_REST_Attachments_Controller('attachment');
            $response = $controller->prepare_item_for_response(get_post($input['id']), $request);
            if (is_wp_error($response)) {
                return $response;
            }
            $result = ['media' => $server->response_to_data($response, false)];
        } catch (Throwable) {
            return new WP_Error(
                'on_my_behalf_media_error',
                __('WordPress could not prepare this attachment.', 'on-my-behalf-mcp-access'),
            );
        } finally {
            if ($controller) {
                remove_filter('post_password_required', [$controller, 'check_password_required'], 10);
                remove_filter('protected_title_format', [$controller, 'protected_title_format'], 10);
                remove_filter('private_title_format', [$controller, 'protected_title_format'], 10);
            }
        }
        if (false === wp_json_encode($result)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native attachment cannot be encoded as JSON.', 'on-my-behalf-mcp-access'),
            );
        }
        return $result;
    }
}
