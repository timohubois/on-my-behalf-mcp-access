<?php

/**
 * Validates and saves complete selected roots through the native ACF/post lifecycle.
 * Forwards selected roots and reports native read-back.
 */

declare(strict_types=1);

namespace OnMyBehalf\Abilities\Acf;

use OnMyBehalf\Utils\AcfFields;
use OnMyBehalf\Utils\PostLocks;
use OnMyBehalf\Utils\PostWrites;
use Throwable;
use WP_Error;
use WP_Post;

defined('ABSPATH') || exit;

final class SaveFields
{
    public function __construct()
    {
        wp_register_ability('on-my-behalf/save-acf-fields', [
            'label' => __('Save ACF fields', 'on-my-behalf-mcp-access'),
            'description' => self::description(),
            'category' => 'on-my-behalf-acf',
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
                    'fields' => [
                        'type' => 'object',
                        'minProperties' => 1,
                        'additionalProperties' => true,
                        'description' =>
                            __(
                                'Complete values keyed by the applicable ACF root field keys from get-fields.',
                                'on-my-behalf-mcp-access',
                            ) . ' ' .
                            __('Omitted roots are not forwarded.', 'on-my-behalf-mcp-access') . ' ' .
                            __('Native hooks can still affect their values.', 'on-my-behalf-mcp-access') .
                            ' ' .
                            __(
                                'Nested children use native field keys, not REST light read names.',
                                'on-my-behalf-mcp-access',
                            ) .
                            ' ' .
                            sprintf(
                                /* translators: %s: The exact ACF layout selector key. */
                                __(
                                    'Set %s to an available layout name for each Flexible Content row.',
                                    'on-my-behalf-mcp-access',
                                ),
                                'acf_fc_layout',
                            ) . ' ' .
                            sprintf(
                                /* translators: 1 and 2: Exact ACF layout controls. 3: Tool and result key. */
                                __('Preserve the %1$s and %2$s controls from %3$s.', 'on-my-behalf-mcp-access'),
                                'acf_fc_layout_disabled',
                                'acf_fc_layout_custom_label',
                                'get-field layout_meta',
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
                'required' => ['post_id', 'fields'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer'],
                    'post' => ['type' => 'object'],
                    'acf_save_post_result' => [
                        'type' => 'boolean',
                        'description' => __(
                            'Native save-action result, not a per-field write receipt.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'fields' => [
                        'type' => 'array',
                        'items' => ['type' => 'object'],
                        'description' => __(
                            'Complete read-back of the submitted roots.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' .
                        __('Includes native layout controls separately when present.', 'on-my-behalf-mcp-access'),
                    ],
                    'revision_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'description' => __(
                            'Revision IDs observed during this save; native support and retention apply.',
                            'on-my-behalf-mcp-access',
                        ),
                    ],
                    'revisions_enabled' => ['type' => 'boolean'],
                    'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => [
                    'post_id',
                    'post',
                    'acf_save_post_result',
                    'fields',
                    'revision_ids',
                    'revisions_enabled',
                    'notes',
                ],
                'additionalProperties' => false,
            ],
            'permission_callback' => [PostWrites::class, 'canEditPost'],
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
                'Save complete selected ACF roots, with optional WordPress post fields.',
                'on-my-behalf-mcp-access',
            ),

            __('Omitted roots and post fields are not sent as changes.', 'on-my-behalf-mcp-access'),
            __('Native normalization and hooks may still affect their values.', 'on-my-behalf-mcp-access'),
            __('Only posts and pages are supported.', 'on-my-behalf-mcp-access'),
            __('Draft saves skip ACF value validation, like Save Draft in WordPress.', 'on-my-behalf-mcp-access'),

            __('Returns the native save result, complete read-back and observed revisions.', 'on-my-behalf-mcp-access'),
            __('This is not a transaction and does not report individual field receipts.', 'on-my-behalf-mcp-access'),

            __('Native ACF relationships and hooks can affect related records.', 'on-my-behalf-mcp-access'),
            __('Advisory locks still apply.', 'on-my-behalf-mcp-access'),
            __('Inspect the saved state if a save is partial or uncertain.', 'on-my-behalf-mcp-access'),
            __('Do not automatically retry.', 'on-my-behalf-mcp-access'),
        ]);
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!PostWrites::canEditPost($input)) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You may not save fields on this post.', 'on-my-behalf-mcp-access'),
                [
                    'status' => 403,
                ],
            );
        }
        $scope = AcfFields::getForPost($input);
        if (is_wp_error($scope)) {
            return $scope;
        }
        foreach (array_keys($input['fields']) as $key) {
            if (!isset($scope[$key])) {
                return new WP_Error(
                    'on_my_behalf_unknown_field',
                    __(
                        'Submit applicable root field keys from this post\'s field inventory.',
                        'on-my-behalf-mcp-access',
                    ),
                );
            }
        }

        foreach ($input['fields'] as $key => $value) {
            $valid = AcfFields::validateLayouts($scope[$key]['field'], $value, 'acf[' . $key . ']');
            if (is_wp_error($valid)) {
                return $valid;
            }
        }

        $id = (int) $input['post_id'];
        $may_be_partial = false;
        $revisions = [];
        $field_key = null;
        $save = static function () use ($input, $scope, $id, &$may_be_partial, &$revisions, &$field_key) {
            $form = acf_get_store('form');
            $form_before = $form->get_data();
            $errors_before = acf_get_validation_errors();
            $skip_form = static fn() => true;
            $capture_revision = static function ($revision_id, $parent_id) use ($id, &$revisions): void {
                if ($id !== (int) $parent_id) {
                    return;
                }
                $revisions[] = $revision_id;
            };
            add_action('_wp_put_post_revision', $capture_revision, PHP_INT_MAX, 2);
            add_filter('acf/form-post/skip_save', $skip_form, PHP_INT_MAX);
            try {
                foreach (array_keys($form->get_data()) as $name) {
                    $form->remove($name);
                }
                acf_set_form_data('post_id', $id);
                acf_set_form_data('screen', 'post');
                acf_reset_validation_errors();
                $post = get_post($id);
                if (!$post instanceof WP_Post) {
                    return new WP_Error(
                        'on_my_behalf_forbidden',
                        __('You may not save fields on this post.', 'on-my-behalf-mcp-access'),
                        ['status' => 403],
                    );
                }
                $GLOBALS['post'] = $post;
                $post_data = PostWrites::preparePost($input, $post);
                if (is_wp_error($post_data)) {
                    return $post_data;
                }
                $form_data = wp_slash(
                    $post_data + [
                        'post_ID' => $id,
                        '_acf_post_id' => $id,
                        '_acf_screen' => 'post',
                        'post_type' => get_post_type($id),
                        '_acf_changed' => 1,
                        'acf' => $input['fields'],
                    ],
                );
                $_POST = $form_data;
                $_REQUEST = $form_data;
                // The native ACF editor skips value validation on Save Draft.
                $status = $post_data['post_status'] ?? $post->post_status;
                if (!in_array($status, ['draft', 'auto-draft'], true) && !acf_validate_save_post(false)) {
                    $errors = acf_get_validation_errors();
                    return new WP_Error(
                        'on_my_behalf_acf_validation',
                        sprintf(
                            /* translators: %s: Native ACF validation errors encoded as JSON. */
                            __('ACF rejected the submitted values: %s', 'on-my-behalf-mcp-access'),
                            wp_json_encode($errors),
                        ),
                        ['post_id' => $id, 'errors' => $errors, 'status' => 400],
                    );
                }

                $error = PostWrites::checkSaveStatus(get_post($id));
                if ($error !== null) {
                    return $error;
                }
                $may_be_partial = true;
                $lock = PostLocks::acquire(['post_id' => $id]);
                if (is_wp_error($lock)) {
                    $may_be_partial = !empty($lock->get_error_data()['may_be_partial']);
                    return $lock;
                }

                $post_before = get_post($id);
                // Native REST uses the same deferred-after-hooks boundary around additional field saves.
                $post_data['ID'] = $id;
                $updated = wp_update_post(wp_slash($post_data), true, false);
                if (is_wp_error($updated)) {
                    return $updated;
                }
                $saved = acf_save_post($id);
                wp_after_insert_post($id, true, $post_before);

                $values = [];
                foreach (array_keys($input['fields']) as $key) {
                    // Saving can change native location matching; retain the authorized input scope.
                    $value = GetField::read(['post_id' => $id, 'field_key' => $key], $scope);
                    if (is_wp_error($value)) {
                        $field_key = $key;
                        return $value;
                    }
                    $values[] = $value;
                }
                $post = get_post($id);
                if (!($post instanceof WP_Post)) {
                    return new WP_Error(
                        'on_my_behalf_acf_save_error',
                        __('The saved post could not be read back.', 'on-my-behalf-mcp-access'),
                    );
                }
                $result = [
                    'post_id' => $id,
                    'post' => $post->to_array(),
                    'acf_save_post_result' => $saved,
                    'fields' => $values,
                    'revision_ids' => $revisions,
                    'revisions_enabled' => wp_revisions_enabled($post),
                    'notes' => [
                        __(
                            'Native save-action result and current values, not per-field write receipts.',
                            'on-my-behalf-mcp-access',
                        ) .
                        ' ' .
                        __('Failures may be partial; do not auto-retry.', 'on-my-behalf-mcp-access') .
                        ' ' .
                        __('Revisions obey native support/retention.', 'on-my-behalf-mcp-access') .
                        ' ' .
                        __(
                            'Native hooks can also change post fields and related records.',
                            'on-my-behalf-mcp-access',
                        ) . ' ' .
                        __('This read-back does not audit those effects.', 'on-my-behalf-mcp-access'),
                    ],
                ];
                if (false === wp_json_encode($result)) {
                    return new WP_Error(
                        'on_my_behalf_json_error',
                        __('The native save response cannot be encoded.', 'on-my-behalf-mcp-access'),
                    );
                }
                return $result;
            } finally {
                remove_action('_wp_put_post_revision', $capture_revision, PHP_INT_MAX);
                remove_filter('acf/form-post/skip_save', $skip_form, PHP_INT_MAX);
                foreach (array_keys($form->get_data()) as $name) {
                    $form->remove($name);
                }
                $form->set($form_before);
                acf_reset_validation_errors();
                foreach ($errors_before ?: [] as $error) {
                    acf_add_validation_error($error['input'], $error['message']);
                }
            }
        };

        try {
            $result = PostWrites::run($save, get_post_type($input['post_id']));
        } catch (Throwable $error) {
            $result = new WP_Error(
                'on_my_behalf_acf_save_error',
                sprintf(
                    /* translators: %s: Native exception message. */
                    __('ACF save failed: %s', 'on-my-behalf-mcp-access'),
                    $error->getMessage(),
                ),
                ['status' => 500],
            );
        }

        if (!is_wp_error($result) || (!$may_be_partial && !$revisions)) {
            return $result;
        }
        $context = ['post_id' => $id, 'revision_ids' => $revisions];
        $details = '';
        if (null !== $field_key) {
            $context['field_key'] = $field_key;
            $details = sprintf(
                /* translators: %s: ACF root field key. */
                __('Read-back failed for ACF root field %s.', 'on-my-behalf-mcp-access'),
                $field_key,
            );
        }
        return PostWrites::uncertainError($result, $context, $details);
    }
}
