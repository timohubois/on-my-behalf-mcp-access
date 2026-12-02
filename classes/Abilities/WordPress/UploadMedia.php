<?php

/**
 * Uploads bounded client-supplied bytes through the native attachment controller.
 * Accepts neither server paths nor remote downloads and never rolls back native effects.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\WordPress;

use OnMyBehalf\Utils\Media;
use WP_Error;
use WP_REST_Attachments_Controller;

defined('ABSPATH') || exit;

final class UploadMedia
{
    public const int MAX_BYTES = 5 * 1024 * 1024;
    public const int MAX_BASE64_LENGTH = 6990508;

    public function __construct()
    {
        wp_register_ability('on-my-behalf/upload-media', [
            'label' => __('Upload WordPress media', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Upload one client-supplied file and return its complete native attachment record.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __(
                    'Requires upload permission; native file policies and hooks apply.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __(
                    'An error can leave uploaded files or attachment records in place.',
                    'on-my-behalf-mcp-access',
                ) . ' ' .
                __('Check what was saved.', 'on-my-behalf-mcp-access') . ' ' .
                __('Never retry an uncertain upload automatically.', 'on-my-behalf-mcp-access'),
            'category' => 'on-my-behalf-wordpress',
            'input_schema' => [
                'type' => 'object',
                'properties' =>
                    [
                        'filename' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'maxLength' => 255,
                            'description' => __(
                                'Filename with extension, without directories or control characters.',
                                'on-my-behalf-mcp-access',
                            ),
                        ],
                        'mime_type' => [
                            'type' => 'string',
                            'minLength' => 3,
                            'maxLength' => 255,
                            'pattern' => '^[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+$',
                            'description' => __(
                                'Claimed MIME type; WordPress validates the actual file.',
                                'on-my-behalf-mcp-access',
                            ),
                        ],
                        'data_base64' => [
                            'type' => 'string',
                            'minLength' => 4,
                            'maxLength' => self::MAX_BASE64_LENGTH,
                            'description' => __(
                                'Canonical base64 of the actual file bytes, not a URL or data URI.',
                                'on-my-behalf-mcp-access',
                            ) . ' ' .
                                __(
                                    'Maximum 5 MiB decoded, further restricted by the site’s native upload limit.',
                                    'on-my-behalf-mcp-access',
                                ) . ' ' .
                                __('Do not invent file bytes.', 'on-my-behalf-mcp-access'),
                        ],
                    ] + Media::fieldsSchema(),
                'required' => ['filename', 'mime_type', 'data_base64'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => ['media' => ['type' => 'object']],
                'required' => ['media'],
                'additionalProperties' => false,
            ],
            'required_capabilities' => ['upload_files'],
            'permission_callback' => [self::class, 'canExecute'],
            'execute_callback' => [self::class, 'execute'],
            'meta' => [
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            ],
        ]);
    }

    public static function canExecute(): bool
    {
        return is_user_logged_in() && current_user_can('upload_files');
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!self::canExecute()) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You cannot upload media.', 'on-my-behalf-mcp-access'),
            );
        }

        $filename = $input['filename'] ?? '';
        if (
            !is_string($filename)
            || '' === $filename
            || strlen($filename) > 255
            || in_array($filename, ['.', '..'], true)
            || preg_match('/[\x00-\x1f\x7f"\\\\\/]/', $filename)
        ) {
            return new WP_Error(
                'on_my_behalf_filename',
                __('Supply a filename without paths or control characters.', 'on-my-behalf-mcp-access'),
            );
        }

        $encoded = $input['data_base64'] ?? null;
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BASE64_LENGTH) {
            return new WP_Error(
                'on_my_behalf_upload_size',
                __('The encoded file exceeds the upload limit.', 'on-my-behalf-mcp-access'),
            );
        }
        $bytes = base64_decode($encoded, true);
        if (false === $bytes || '' === $bytes || base64_encode($bytes) !== $encoded) {
            return new WP_Error(
                'on_my_behalf_upload_encoding',
                __('Supply canonical base64 file bytes.', 'on-my-behalf-mcp-access'),
            );
        }
        if (strlen($bytes) > min(self::MAX_BYTES, wp_max_upload_size())) {
            return new WP_Error(
                'on_my_behalf_upload_size',
                __('The file exceeds the native or MCP upload limit.', 'on-my-behalf-mcp-access'),
            );
        }

        $attachment_id = null;
        $may_be_partial = false;
        return Media::run(
            static function (WP_REST_Attachments_Controller $controller) use (
                $input,
                $filename,
                $bytes,
                &$attachment_id,
                &$may_be_partial,
            ) {
                $params = array_diff_key($input, [
                    'filename' => true,
                    'mime_type' => true,
                    'data_base64' => true,
                ]);
                $request = Media::request($params, $controller, true);
                if (is_wp_error($request)) {
                    return $request;
                }
                $request->set_header('Content-Type', $input['mime_type']);
                $request->set_header('Content-Disposition', 'attachment; filename="' . $filename . '"');
                $request->set_body($bytes);

                // A JSON file is upload data, not a second source of controller arguments.
                // Preserve the actual MIME/body and native argument order, excluding only this request's JSON source.
                $fileParams = static function (
                    array $order,
                    \WP_REST_Request $candidate
                ) use (
                    $request,
                ): array {
                    if ($candidate !== $request) {
                        return $order;
                    }
                    return array_values(array_diff($order, ['JSON']));
                };
                add_filter('rest_request_parameter_order', $fileParams, PHP_INT_MAX, 2);
                try {
                    $permission = $controller->create_item_permissions_check($request);
                    if (is_wp_error($permission)) {
                        return $permission;
                    }
                    if (!$permission) {
                        return new WP_Error(
                            'on_my_behalf_forbidden',
                            __('You cannot upload media.', 'on-my-behalf-mcp-access'),
                        );
                    }

                    $may_be_partial = true;
                    $response = $controller->create_item($request);
                    if (is_wp_error($response)) {
                        return $response;
                    }

                    $response_id = (int) $response->get_data()['id'];
                    if ($response_id > 0) {
                        $attachment_id = $response_id;
                    }
                    $record = Media::read($controller, $response_id);
                    if (is_wp_error($record)) {
                        return $record;
                    }
                    return ['media' => $record];
                } finally {
                    remove_filter('rest_request_parameter_order', $fileParams, PHP_INT_MAX);
                }
            },
            $attachment_id,
            $may_be_partial,
        );
    }
}
