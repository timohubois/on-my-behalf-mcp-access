<?php

/**
 * Adapts attachment-controller validation and readback, with partial-write observation.
 * Removes controller-owned filters without undoing native save effects.
 */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use Throwable;
use WP_Error;
use WP_REST_Attachments_Controller;
use WP_REST_Request;
use WP_REST_Server;

defined('ABSPATH') || exit;

final class Media
{
    /** Native writable editorial fields, without executable endpoint callbacks in JSON schemas. */
    public static function fieldsSchema(): array
    {
        $controller = new WP_REST_Attachments_Controller('attachment');
        $args = $controller->get_endpoint_args_for_item_schema(WP_REST_Server::EDITABLE);
        $fields = array_intersect_key(
            $args,
            array_flip(['title', 'caption', 'description', 'alt_text', 'post']),
        );
        foreach ($fields as &$field) {
            unset(
                $field['validate_callback'],
                $field['sanitize_callback'],
                $field['default'],
                $field['required'],
            );
        }
        unset($field);
        // Native raw-value sanitizers accept either text or an object with a raw property.
        foreach (['title', 'caption', 'description'] as $name) {
            $fields[$name]['type'] = ['string', 'object'];
        }
        return $fields;
    }

    /** Apply the public controller's argument validation and sanitation, without REST dispatch. */
    public static function request(
        array $params,
        WP_REST_Attachments_Controller $controller,
        bool $create,
    ): WP_REST_Request|WP_Error {
        $method = WP_REST_Server::EDITABLE;
        if ($create) {
            $method = WP_REST_Server::CREATABLE;
        }
        $args = $controller->get_endpoint_args_for_item_schema($method);
        $args['id'] = [
            'type' => 'integer',
            'minimum' => 1,
            'validate_callback' => 'rest_validate_request_arg',
            'sanitize_callback' => 'absint',
        ];
        $request = new WP_REST_Request('POST');
        $request->set_body_params($params + ['context' => 'edit']);
        $request->set_attributes(['args' => $args]);
        $valid = $request->has_valid_params();
        if (is_wp_error($valid)) {
            return $valid;
        }
        $valid = $request->sanitize_params();
        if (is_wp_error($valid)) {
            return $valid;
        }
        if ($request->has_param('post') && !EditorialContent::supportsMediaParent((int) $request['post'])) {
            return new WP_Error(
                'on_my_behalf_media_parent',
                __('Media can only be attached to a WordPress post or page.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        return $request;
    }

    /** Fresh, complete, authorized native read after save hooks have run. */
    public static function read(WP_REST_Attachments_Controller $controller, int $id): array|WP_Error
    {
        $request = new WP_REST_Request('GET', '/wp/v2/media/' . $id);
        $request->set_query_params(['id' => $id, 'context' => 'edit']);
        $permission = $controller->get_item_permissions_check($request);
        if (is_wp_error($permission)) {
            return $permission;
        }
        if (!$permission) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You cannot read this attachment.', 'on-my-behalf-mcp-access'),
            );
        }
        $response = $controller->get_item($request);
        if (is_wp_error($response)) {
            return $response;
        }
        $record = rest_get_server()->response_to_data($response, false);
        if (false === wp_json_encode($record)) {
            return new WP_Error(
                'on_my_behalf_json_error',
                __('The native attachment cannot be encoded.', 'on-my-behalf-mcp-access'),
            );
        }
        return $record;
    }

    /** Observe native effects; the callback may populate a known target only from a successful create response. */
    public static function run(
        callable $callback,
        ?int &$attachment_id = null,
        bool &$may_be_partial = false,
    ): mixed {
        $created = [];
        $entered = false;
        $run = static function () use ($callback, &$created, &$entered) {
            $entered = true;
            $capture = static function ($id) use (&$created): void {
                $created[] = (int) $id;
            };
            add_action('add_attachment', $capture, PHP_INT_MIN);
            $controller = null;
            try {
                rest_get_server();
                $controller = new WP_REST_Attachments_Controller('attachment');
                return $callback($controller);
            } finally {
                remove_action('add_attachment', $capture, PHP_INT_MIN);
                if ($controller) {
                    remove_filter('post_password_required', [$controller, 'check_password_required'], 10);
                    remove_filter('protected_title_format', [$controller, 'protected_title_format'], 10);
                    remove_filter('private_title_format', [$controller, 'protected_title_format'], 10);
                }
            }
        };
        try {
            $result = PostWrites::run($run, 'attachment');
        } catch (Throwable $error) {
            $result = new WP_Error(
                'on_my_behalf_media_exception',
                sprintf(
                    /* translators: %s: Native exception message. */
                    __('Attachment operation failed: %s', 'on-my-behalf-mcp-access'),
                    $error->getMessage(),
                ),
            );
        }
        if (!is_wp_error($result) || !$entered) {
            return $result;
        }
        if (null !== $attachment_id && !$may_be_partial && !$created) {
            return $result;
        }
        $data = ['observed_attachment_ids' => $created];
        $details = __('Check for uploaded files and attachment records.', 'on-my-behalf-mcp-access');
        if (null !== $attachment_id) {
            $data['attachment_id'] = $attachment_id;
            $details = sprintf(
                /* translators: %d: Known attachment ID. */
                __('Attachment ID: %d.', 'on-my-behalf-mcp-access'),
                $attachment_id,
            );
        }
        if ($created) {
            $details .=
                ' ' .
                sprintf(
                    /* translators: %s: Comma-separated observed attachment IDs, including possible hook effects. */
                    __('Observed new attachment IDs: %s.', 'on-my-behalf-mcp-access'),
                    implode(', ', $created),
                );
        }
        return PostWrites::uncertainError($result, $data, $details);
    }
}
