<?php

/** Exercise the editorial layout guard through SaveFields with isolated write and provider doubles. */

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses -- Keep the related class doubles together in this isolated script.

namespace OnMyBehalf\Utils {
    final class PostWrites
    {
        public static function canEditPost(array $input): bool
        {
            return true;
        }

        public static function run(callable $save, string $post_type): mixed
        {
            $GLOBALS['events'][] = 'editor context';
            return $save();
        }

        public static function preparePost(array $input, \WP_Post $post): array
        {
            return array_intersect_key($input, ['post_title' => true]);
        }

        public static function checkSaveStatus(?\WP_Post $post): ?\WP_Error
        {
            // Layout tests use editable drafts; native tests cover the Trash boundary.
            return null;
        }
    }

    final class PostLocks
    {
        public static function acquire(array $input): array
        {
            $GLOBALS['events'][] = 'lock';
            return [];
        }
    }
}

namespace OnMyBehalf\Abilities\Acf {
    final class GetField
    {
        public static function read(array $input, array $scope): array
        {
            $GLOBALS['events'][] = 'read ' . $input['field_key'];
            return $input;
        }
    }
}

namespace {
    use OnMyBehalf\Abilities\Acf\SaveFields;

    require_once __DIR__ . '/../support/fail-on-diagnostics.php';
    require_once __DIR__ . '/../support/fixture-json.php';

    if (defined('ABSPATH')) {
        throw new RuntimeException('Run in a fresh standalone PHP process.');
    }
    define('ABSPATH', __DIR__ . '/');
    $root = dirname(__DIR__, 2);
    require_once __DIR__ . '/../support/wordpress-source.php';
    $core = wordpressSourceRoot() . '/wp-includes';
    require $core . '/plugin.php';
    require $core . '/class-wp-error.php';
    require $core . '/formatting.php';
    require $root . '/classes/Utils/EditorialContent.php';
    require $root . '/classes/Utils/AcfFields.php';
    require $root . '/classes/Abilities/Acf/SaveFields.php';

    // phpcs:ignore Squiz.Classes.ValidClassName.NotCamelCaps -- This double uses the original API class name and namespace.
    class WP_Post
    {
        public string $post_status = 'publish';

        // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
        public function to_array(): array
        {
            return ['ID' => 41, 'post_type' => 'page'];
        }
    }

    function __(string $text, string $domain): string
    {
        return $text;
    }

    function is_wp_error(mixed $value): bool
    {
        return $value instanceof WP_Error;
    }

    function get_post(int $id): WP_Post
    {
        return new WP_Post();
    }

    function get_post_type(int $id): string
    {
        return 'page';
    }

    function current_user_can(string $capability, int $id): bool
    {
        return true;
    }


    function wp_revisions_enabled(WP_Post $post): bool
    {
        return true;
    }

    function wp_update_post(array $post, bool $wp_error, bool $fire_after_hooks): int
    {
        $GLOBALS['events'][] = ['update', $post, $wp_error, $fire_after_hooks];
        return $post['ID'];
    }

    function wp_after_insert_post(int $id, bool $updated, WP_Post $before): void
    {
        $GLOBALS['events'][] = 'after insert';
    }

    function acf_format_value_for_rest(): void
    {
    }

    function acf_get_field_groups(array $context): array
    {
        return [['key' => 'group_layout_test']];
    }

    function acf_get_fields(array $parent): array
    {
        return $GLOBALS['field_definitions'];
    }

    function acf_get_field_type(string $type): object
    {
        return new class {
            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
            public function get_layout(string $name, array $field): array|false
            {
                foreach ($field['layouts'] as $layout) {
                    if ($layout['name'] === $name) {
                        return $layout;
                    }
                }
                return false;
            }
        };
    }

    function acf_get_store(string $name): object
    {
        static $store;
        return $store ??= new class {
            private array $values = [];

            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
            public function get_data(): array
            {
                return $this->values;
            }

            public function remove(string $key): void
            {
                unset($this->values[$key]);
            }

            public function set(array $values): void
            {
                $this->values = $values;
            }
        };
    }

    function acf_set_form_data(string $name, int|string $value): void
    {
        $store = acf_get_store('form');
        $store->set([$name => $value] + $store->get_data());
    }

    function acf_get_validation_errors(): array
    {
        return $GLOBALS['acf_errors'];
    }

    function acf_reset_validation_errors(): void
    {
        $GLOBALS['acf_errors'] = [];
    }

    function acf_add_validation_error(string $input, string $message): void
    {
        $GLOBALS['acf_errors'][] = ['input' => $input, 'message' => $message];
    }

    function acf_validate_save_post(bool $show_errors): bool
    {
        $GLOBALS['events'][] = 'native validation';
        if ($GLOBALS['reject_native']) {
            acf_add_validation_error('acf[field_title]', 'A native field error.');
            return false;
        }
        return true;
    }

    function acf_save_post(int $id): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Use test-supplied request state, not unverified HTTP input.
        $GLOBALS['events'][] = ['save', $id, $_POST['acf']];
        return true;
    }

    $text = ['key' => 'field_title', 'name' => 'title', '_name' => 'title', 'type' => 'text'];
    $inner = [
        'key' => 'field_inner',
        'name' => 'inner',
        'type' => 'flexible_content',
        'layouts' => [['key' => 'layout_inner', 'name' => 'image', 'sub_fields' => [$text]]],
    ];
    $outer = [
        'key' => 'field_outer',
        'name' => 'outer',
        'type' => 'flexible_content',
        'layouts' => [
            ['key' => 'layout_outer', 'name' => 'article', 'sub_fields' => [$inner]],
            ['key' => 'layout_empty', 'name' => 'divider', 'sub_fields' => []],
        ],
    ];
    $repeater = [
        'key' => 'field_items',
        'name' => 'prefixed_items',
        '_name' => 'items',
        'type' => 'repeater',
        'sub_fields' => [$outer],
    ];
    $clone = [
        'key' => 'field_clone',
        'name' => 'copy',
        '_name' => 'copy',
        'type' => 'clone',
        'sub_fields' => [array_replace($outer, ['name' => 'copy_outer', '_name' => 'outer'])],
    ];
    $field_definitions = [
        ['key' => 'field_group', 'name' => 'bundle', 'type' => 'group', 'sub_fields' => [$repeater]],
        $outer,
        $text,
        $clone,
        ['key' => 'field_copies', 'name' => 'copies', 'type' => 'repeater', 'sub_fields' => [$clone]],
    ];
    $events = [];
    $acf_errors = [];
    $reject_native = false;
    $count = 0;
    require_once __DIR__ . '/../support/assertions.php';
    $assert = \OnMyBehalf\Tests\assertions($count);
    $execute = static function (array $fields) use (&$events): array|WP_Error {
        $events = [];
        return SaveFields::execute(['post_id' => 41, 'post_title' => "Editor's title", 'fields' => $fields]);
    };
    $reject = static function (array $fields, string $path) use ($execute, $assert, &$events): void {
        $result = $execute($fields);
        $selector = $path . '[acf_fc_layout]';
        $assert(
            is_wp_error($result) && 'on_my_behalf_invalid_acf_layout' === $result->get_error_code(),
            'Reject invalid layout.',
        );
        $assert(
            ['input' => $selector, 'status' => 400] === $result->get_error_data(),
            'Locate the invalid row selector.',
        );
        $assert(
            str_contains($result->get_error_message(), $selector),
            'Locate the invalid row in the client message.',
        );
        $assert([] === $events, 'Reject before editor context, native validation, lock or write dispatch.');
    };
    foreach (
        [
            ['acf_fc_layout' => 'missing'],
            ['acf_fc_layout' => 'image'],
            ['acf_fc_layout' => 'layout_outer'],
            ['acf_fc_layout' => 'Article'],
            ['acf_fc_layout' => ''],
            ['acf_fc_layout' => null],
            ['acf_fc_layout' => ['article']],
            ['acf_fc_layout' => 7],
            ['field_title' => 'Missing selector'],
            ['acf_fc_layout_disabled' => '1', 'acf_fc_layout' => 'typo'],
            ['acf_fc_layout_disabled' => '1'],
            'not a row',
            (object) ['acf_fc_layout' => 'article'],
        ] as $row
    ) {
        $reject(['field_outer' => ['row-2' => $row]], 'acf[field_outer][row-2]');
    }

    $inner_path = 'acf[field_group][items][row-3][outer][row-4][inner][row-5]';
    $nested = static function (array $row): array {
        return [
            'field_group' => [
                'items' => [
                    'row-3' => [
                        'outer' => [
                            'row-4' => [
                                'acf_fc_layout' => 'article',
                                'acf_fc_layout_disabled' => '1',
                                'inner' => ['row-5' => $row],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    };
    $reject($nested(['acf_fc_layout' => 'article']), $inner_path);
    $reject($nested(['acf_fc_layout_disabled' => '1']), $inner_path);

    $null_group_key = $nested(['acf_fc_layout' => 'article']);
    $null_group_key['field_group']['field_items'] = null;
    $reject($null_group_key, $inner_path);
    $reject(
        ['field_clone' => ['field_outer' => [['acf_fc_layout' => 'typo']]]],
        'acf[field_clone][field_outer][0]',
    );
    $reject(
        ['field_clone' => ['outer' => [['acf_fc_layout_disabled' => '1']]]],
        'acf[field_clone][outer][0]',
    );
    $reject(
        ['field_clone' => ['field_outer' => null, 'outer' => [['acf_fc_layout' => 'typo']]]],
        'acf[field_clone][outer][0]',
    );
    $reject(
        ['field_copies' => [['field_clone' => ['outer' => [['acf_fc_layout' => 'typo']]]]]],
        'acf[field_copies][0][field_clone][outer][0]',
    );

    $write = static function (array $fields) use ($execute, $assert, &$events): void {
        $result = $execute($fields);
        $assert(
            is_array($result) && true === $result['acf_save_post_result'],
            'Valid editorial input reaches read-back.',
        );
        $expected = [
            'editor context',
            'native validation',
            'lock',
            ['update', wp_slash(['post_title' => "Editor's title", 'ID' => 41]), true, false],
            ['save', 41, wp_slash($fields)],
            'after insert',
        ];
        foreach (array_keys($fields) as $key) {
            $expected[] = 'read ' . $key;
        }
        $assert(
            $expected === $events,
            'Forward the unchanged selected payload and keep the native save sequence.',
        );
    };

    $valid_row = [
        'acf_fc_layout' => 'image',
        'acf_fc_layout_disabled' => '1',
        'acf_fc_layout_custom_label' => "Editor's label",
        'acf_hide_layout' => '1',
        'field_title' => 'Picture',
    ];
    $name_values = $nested($valid_row);
    $name_values['field_group']['items']['acfcloneindex'] = ['outer' => [[]]];
    $name_values['field_group']['items']['row-3']['outer']['acfcloneindex'] = [];
    $name_values['field_group']['items']['row-3']['outer']['row-4']['inner']['acfcloneindex'] = [];
    $write($name_values);
    $write([
        'field_group' => [
            'field_items' => [
                [
                    'field_outer' => [['acf_fc_layout' => 'article', 'field_inner' => [$valid_row]]],
                ],
            ],
        ],
    ]);
    $write([
        'field_outer' => [
            [
                'acf_fc_layout' => 'article',
                'field_inner' => null,
                'inner' => [[]],
            ],
        ],
    ]);
    $write(['field_outer' => [['acf_fc_layout' => 'divider', 'field_inner' => [[]]]]]);
    $write(['field_outer' => [['acf_fc_layout' => 'article']]]);
    $write(['field_outer' => []]);
    $write(['field_outer' => '']);
    $write(['field_outer' => ['acfcloneindex' => []]]);
    $write(['field_title' => ['opaque' => ['acf_fc_layout' => 'unrelated']]]);
    $write([
        'field_clone' => ['field_outer' => [['acf_fc_layout' => 'article', 'field_inner' => [$valid_row]]]],
    ]);
    $write(['field_clone' => ['outer' => [['acf_fc_layout' => 'divider']]]]);
    $write(['field_clone' => ['field_outer' => null, 'outer' => [['acf_fc_layout' => 'divider']]]]);
    $write(['field_clone' => []]);
    $write(['field_copies' => [['field_clone' => ['outer' => [['acf_fc_layout' => 'divider']]]]]]);

    $out_of_scope = $execute(['field_outer' => [[]], 'not_exposed' => []]);
    $assert(
        is_wp_error($out_of_scope) && 'on_my_behalf_unknown_field' === $out_of_scope->get_error_code(),
        'Preserve root scope rejection.',
    );
    $assert([] === $events, 'Reject unknown roots before dispatch.');

    $reject_native = true;
    $result = $execute(['field_outer' => [['acf_fc_layout' => 'article']]]);
    $errors = [['input' => 'acf[field_title]', 'message' => 'A native field error.']];
    $assert(
        is_wp_error($result) && 'on_my_behalf_acf_validation' === $result->get_error_code(),
        'Preserve native value validation errors.',
    );
    $assert(
        ['post_id' => 41, 'errors' => $errors, 'status' => 400] === $result->get_error_data(),
        'Preserve native validation error data.',
    );
    $assert(
        'ACF rejected the submitted values: ' . wp_json_encode($errors) === $result->get_error_message(),
        'Preserve the native validation client message.',
    );
    $assert(
        ['editor context', 'native validation'] === $events,
        'Native validation denial precedes locks and writes.',
    );

    \OnMyBehalf\Tests\report(sprintf("%d ACF layout input assertions passed.\n", $count));
}
