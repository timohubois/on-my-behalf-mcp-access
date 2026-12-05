<?php

/** Exercise error contracts with isolated write doubles and WordPress's native error and hook APIs. */

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses -- Keep the related class doubles together in this isolated script.

namespace OnMyBehalf\Utils {
    final class EditorContext
    {
        public static function run(string $type, callable $callback): mixed
        {
            return $callback();
        }
    }

    final class PostLocks
    {
        public static int $acquisitions = 0;

        public static function acquire(array $input): array
        {
            ++self::$acquisitions;
            return ['post_id' => $input['post_id'], 'lock' => [12000, 1]];
        }
    }
}

namespace {
    use OnMyBehalf\Abilities\WordPress\RestorePostRevision;
    use OnMyBehalf\Abilities\WordPress\TrashPost;
    use OnMyBehalf\Utils\Media;
    use OnMyBehalf\Utils\PostLocks;
    use OnMyBehalf\Utils\PostWrites;

    require_once __DIR__ . '/../support/fail-on-diagnostics.php';
    require_once __DIR__ . '/../support/fixture-json.php';

    if (defined('ABSPATH')) {
        throw new RuntimeException('Run in a fresh standalone PHP process.');
    }
    define('ABSPATH', __DIR__ . '/');
    define('EMPTY_TRASH_DAYS', 30);
    $root = dirname(__DIR__, 2);
    require_once __DIR__ . '/../support/wordpress-source.php';
    $core = wordpressSourceRoot() . '/wp-includes';
    require $core . '/plugin.php';
    require $core . '/class-wp-error.php';
    require $core . '/class-wp-post.php';
    $rest = $core . '/rest-api';
    require $rest . '/fields/class-wp-rest-meta-fields.php';
    require $rest . '/fields/class-wp-rest-post-meta-fields.php';
    require $rest . '/endpoints/class-wp-rest-controller.php';
    require $rest . '/endpoints/class-wp-rest-posts-controller.php';
    require $rest . '/endpoints/class-wp-rest-attachments-controller.php';
    require $root . '/classes/Utils/EditorialContent.php';
    require $root . '/classes/Utils/PostWrites.php';
    require $root . '/classes/Utils/Media.php';
    require $root . '/classes/Abilities/WordPress/TrashPost.php';
    require $root . '/classes/Abilities/WordPress/RestorePostRevision.php';

    function __(string $text, string $domain): string
    {
        return $text;
    }

    function is_wp_error(mixed $error): bool
    {
        return $error instanceof WP_Error;
    }

    function get_post(int $id): WP_Post
    {
        return $GLOBALS['posts'][$id];
    }

    function get_post_type(int $id): string
    {
        return get_post($id)->post_type;
    }

    function get_post_type_object(string $type): object
    {
        return (object) ['name' => $type, 'show_ui' => true];
    }

    function is_user_logged_in(): bool
    {
        return true;
    }

    function current_user_can(string $cap, ?int $id = null): bool
    {
        return true;
    }

    function wp_trash_post(int $id): WP_Error
    {
        return $GLOBALS['native_error'];
    }

    function wp_get_post_revision(int $id): object
    {
        return (object) ['ID' => $id, 'post_parent' => 41];
    }

    function wp_revisions_enabled(WP_Post $post): bool
    {
        return true;
    }

    function wp_restore_post_revision(int $revision_id): never
    {
        get_post(41)->post_excerpt = 'Restored excerpt';
        do_action('_wp_put_post_revision', 81, 41);
        throw new RuntimeException('Restore hook failed after synthetic persistence.');
    }

    function rest_get_server(): void
    {
    }

    $posts = [41 => new WP_Post((object) [
        'ID' => 41,
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_excerpt' => 'Original excerpt',
    ])];
    $count = 0;
    require_once __DIR__ . '/../support/assertions.php';
    $assert = \OnMyBehalf\Tests\assertions($count);
    $uncertain = static function (mixed $result, string $code, string $id_text) use ($assert): WP_Error {
        $assert(
            $result instanceof WP_Error && $code === $result->get_error_code(),
            'The expected error code is preserved.',
        );
        $assert(
            true === $result->get_error_data()['may_be_partial'],
            'Persistence uncertainty is recorded in error data.',
        );
        $assert(
            str_contains($result->get_error_message(), $id_text)
                && str_contains(
                    $result->get_error_message(),
                    'Inspect current state; do not automatically retry',
                ),
            'The primary error message carries the real identifier and next action.',
        );
        return $result;
    };

    $native_error = new WP_Error('native_veto', 'Native veto.', 'earlier scalar data');
    $native_error->add('native_veto', 'Additional explanation.', ['status' => 409, 'reason' => 'fixture']);
    $native_error->add('related_error', 'Secondary error code.', ['extra' => 7]);
    $error = $uncertain(TrashPost::execute(['post_id' => 41]), 'native_veto', 'Post ID: 41.');
    $assert(
        1 === PostLocks::$acquisitions && 41 === $error->get_error_data()['post_id'],
        'Returned veto follows lock and identifies its target.',
    );
    $assert(
        $error->get_error_data()['status'] === 409 && $error->get_error_data()['reason'] === 'fixture',
        'Native status and extra fields remain directly accessible.',
    );
    $assert(
        $error->get_all_error_data()[0] === 'earlier scalar data',
        'Native non-array error history survives enrichment.',
    );
    $assert(
        $error->get_error_codes() === ['native_veto', 'related_error']
            && $error->get_error_messages('native_veto')[1] === 'Additional explanation.'
            && $error->get_error_data('related_error') === ['extra' => 7]
            && $native_error->get_error_message() === 'Native veto.',
        'All native codes, messages and data survive without mutating the original error.',
    );

    $error = $uncertain(
        RestorePostRevision::execute(['post_id' => 41, 'revision_id' => 80]),
        'on_my_behalf_restore_error',
        'Post ID: 41.',
    );
    $assert(
        80 === $error->get_error_data()['revision_id']
            && [81] === $error->get_error_data()['revision_ids']
            && str_contains($error->get_error_message(), 'Selected revision ID: 80.')
            && str_contains($error->get_error_message(), 'Observed new revision IDs: 81.')
            && 'Restored excerpt' === get_post(41)->post_excerpt,
        'Restore reports the selected and observed revision IDs after a synthetic post-mutation throw.',
    );
    $assert(
        false === has_action('_wp_put_post_revision'),
        'The scoped revision observer is removed on exception.',
    );

    $may_be_partial = false;
    $attachment_id = 70;
    $result = Media::run(static fn() => $native_error, $attachment_id, $may_be_partial);
    $assert(
        $result === $native_error,
        'Media permission or validation denials before its write phase pass through intact.',
    );
    $error = Media::run(
        static function () use (&$may_be_partial) {
            $may_be_partial = true;
            do_action('add_attachment', 71);
            throw new RuntimeException('A native attachment hook failed.');
        },
        $attachment_id,
        $may_be_partial,
    );
    $error = $uncertain($error, 'on_my_behalf_media_exception', 'Attachment ID: 70.');
    $assert(
        70 === $error->get_error_data()['attachment_id']
            && [71] === $error->get_error_data()['observed_attachment_ids']
            && str_contains($error->get_error_message(), 'Observed new attachment IDs: 71.')
            && false === has_action('add_attachment'),
        'Media preserves target and observed IDs separately and removes its observer.',
    );

    $attachment_id = null;
    $may_be_partial = false;
    $error = Media::run(
        static function () use (&$attachment_id, &$may_be_partial) {
            $may_be_partial = true;
            do_action('add_attachment', 74);
            $attachment_id = 73;
            return new WP_Error(
                'native_read_back_failure',
                'The native create succeeded but read-back failed.',
                ['status' => 500],
            );
        },
        $attachment_id,
        $may_be_partial,
    );
    $error = $uncertain($error, 'native_read_back_failure', 'Attachment ID: 73.');
    $assert(
        73 === $error->get_error_data()['attachment_id']
            && [74] === $error->get_error_data()['observed_attachment_ids']
            && str_contains($error->get_error_message(), 'Observed new attachment IDs: 74.')
            && 1 === substr_count($error->get_error_message(), 'do not automatically retry'),
        'An upload read-back failure retains the exact returned ID, separates hook observations and warns once.',
    );

    $result = Media::run(static fn() => ['media' => ['id' => 75]]);
    $assert(
        ['media' => ['id' => 75]] === $result,
        'Callable-only media success remains compatible and unchanged.',
    );
    $error = Media::run(static fn() => $native_error);
    $error = $uncertain($error, 'native_veto', 'Check for uploaded files and attachment records.');
    $assert(
        !isset($error->get_error_data()['attachment_id'])
            && [] === $error->get_error_data()['observed_attachment_ids'],
        'Callable-only failure remains conservative without inventing a target or insertion.',
    );

    \OnMyBehalf\Tests\report("Write failure contracts: {$count} checks passed.\n");
}
