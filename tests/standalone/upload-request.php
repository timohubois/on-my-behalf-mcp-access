<?php

/** Real core request/hook behavior with controller and authorization doubles; no files or database writes. */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/../support/fail-on-diagnostics.php';
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
        throw new \RuntimeException('Run in a fresh standalone PHP process.');
    }
    require_once __DIR__ . '/../support/wordpress-source.php';
    $core = wordpressSourceRoot() . '/';
    define('ABSPATH', $core);
    require $core . 'wp-includes/plugin.php';
    require $core . 'wp-includes/load.php';
    require $core . 'wp-includes/class-wp-error.php';
    require $core . 'wp-includes/rest-api.php';
    require $core . 'wp-includes/rest-api/class-wp-rest-request.php';
    require $core . 'wp-includes/class-wp-http-response.php';
    require $core . 'wp-includes/rest-api/class-wp-rest-response.php';
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
    function is_user_logged_in(): bool
    {
        return true;
    }
    function current_user_can(string $cap): bool
    {
        return $cap === 'upload_files';
    }
    function wp_max_upload_size(): int
    {
        return 5 * 1024 * 1024;
    }
    function get_option(string $name): bool
    {
        if ($name !== 'permalink_structure') {
            throw new \RuntimeException('Unexpected option read.');
        }
        return false;
    }
    // phpcs:ignore Squiz.Classes.ValidClassName.NotCamelCaps -- This double uses the original API class name and namespace.
    class WP_REST_Attachments_Controller
    {
        public static string $mode = 'success';
        public static array $seen = [];
        // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
        public function create_item_permissions_check(WP_REST_Request $request): bool|WP_Error
        {
            $other = new WP_REST_Request('POST');
            $other->set_header('Content-Type', 'application/json');
            $other->set_body('{"title":"unrelated JSON arguments"}');
            self::$seen = [
                'params' => $request->get_params(),
                'bytes' => $request->get_body(),
                'mime' => $request->get_header('Content-Type'),
                'other_title' => $other->get_param('title'),
            ];
            if (self::$mode === 'permission-error') {
                return new WP_Error('native_permission_error', 'Native denial.');
            }
            return self::$mode !== 'permission-false';
        }
        // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
        public function create_item(WP_REST_Request $request): object
        {
            self::$seen['create_params'] = $request->get_params();
            if (self::$mode === 'throw') {
                throw new \RuntimeException('Owned controller failure.');
            }
            if (self::$mode === 'create-error') {
                return new WP_Error('native_create_error', 'Native write failure.');
            }
            return new WP_REST_Response(['id' => 41]);
        }
    }
}

namespace OnMyBehalf\Utils {
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- Keep related class doubles together in this isolated script.
    final class Media
    {
        public static ?int $known_id = null;
        public static function run(
            callable $callback,
            ?int &$attachment_id = null,
            bool &$may_be_partial = false,
        ): mixed {
            try {
                return $callback(new \WP_REST_Attachments_Controller());
            } finally {
                self::$known_id = $attachment_id;
            }
        }
        public static function request(
            array $params,
            \WP_REST_Attachments_Controller $controller,
            bool $create,
        ): \WP_REST_Request {
            $request = new \WP_REST_Request('POST');
            $request->set_body_params($params);
            return $request;
        }
        public static function read(\WP_REST_Attachments_Controller $controller, int $id): array|\WP_Error
        {
            if (\WP_REST_Attachments_Controller::$mode === 'read-error') {
                return new \WP_Error('native_read_error', 'Native read failure.');
            }
            return ['id' => $id];
        }
    }
}

namespace {
    require dirname(__DIR__, 2) . '/classes/Abilities/WordPress/UploadMedia.php';
    $count = 0;
    require_once __DIR__ . '/../support/assertions.php';
    $assert = \OnMyBehalf\Tests\assertions($count);
    $bytes = '{"title":"file content is not metadata","author":999,"post":1337,"meta":{"unexpected":true}}';
    $raw = new WP_REST_Request('POST');
    $raw->set_body_params(['title' => 'Validated metadata', 'post' => 17]);
    $raw->set_header('Content-Type', 'application/json');
    $raw->set_body($bytes);
    $assert(
        $raw->get_param('post') === 1337 && $raw->get_param('author') === 999,
        'Negative control: native JSON body parameters override POST metadata without upload isolation.',
    );
    foreach (['application/json', 'application/vnd.owned+json', 'text/plain'] as $mime) {
        foreach (
            ['success', 'permission-error', 'permission-false', 'create-error', 'read-error', 'throw'] as $mode
        ) {
            WP_REST_Attachments_Controller::$mode = $mode;
            $threw = false;
            try {
                $result = OnMyBehalf\Abilities\WordPress\UploadMedia::execute([
                    'filename' => 'owned-file.json',
                    'mime_type' => $mime,
                    'data_base64' => base64_encode($bytes),
                    'title' => 'Validated metadata',
                    'post' => 17,
                ]);
            } catch (\RuntimeException $error) {
                $assert(
                    $mode === 'throw' && $error->getMessage() === 'Owned controller failure.',
                    'Do not hide unexpected exceptions.',
                );
                $threw = true;
            }
            $seen = WP_REST_Attachments_Controller::$seen;
            $assert(
                $seen['params'] === ['title' => 'Validated metadata', 'post' => 17],
                'File bytes cannot add or override native controller arguments.',
            );
            $assert(
                $seen['bytes'] === $bytes && $seen['mime'] === $mime,
                'Native file handling receives the exact original bytes and MIME.',
            );
            $assert(
                $seen['other_title'] === 'unrelated JSON arguments',
                'Unrelated native REST requests retain their JSON parameter behavior.',
            );
            $assert(
                !has_filter('rest_request_parameter_order'),
                'The exact-request upload filter is removed on every return and throw.',
            );
            $expected_id = in_array($mode, ['success', 'read-error'], true) ? 41 : null;
            $assert(
                OnMyBehalf\Utils\Media::$known_id === $expected_id,
                'Only the successful native create response establishes the attachment target, including on ' .
                'read-back failure.',
            );
            if (!in_array($mode, ['permission-error', 'permission-false'], true)) {
                $assert(
                    $seen['create_params'] === ['title' => 'Validated metadata', 'post' => 17],
                    'Native write sees only the already validated arguments.',
                );
            }
            if ($mode === 'success') {
                $assert(
                    $result === ['media' => ['id' => 41]],
                    'Successful native read-back keeps its result.',
                );
            } elseif ($mode !== 'throw') {
                $assert(
                    $result instanceof WP_Error,
                    'Native denials/errors propagate without execution substitution.',
                );
            }
            $assert(
                $threw === ($mode === 'throw'),
                'Only the deliberately throwing controller branch throws.',
            );
        }
    }
    \OnMyBehalf\Tests\report(
        "Success: {$count} upload byte/argument boundary assertions passed "
        . "with core request/hooks and controller doubles.\n",
    );
}
