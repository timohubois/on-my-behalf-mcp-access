<?php

/** Native Trash lifecycle. Only fresh, owned private development fixtures may be mutated. */

use OnMyBehalf\Abilities\WordPress\TrashPost;
use OnMyBehalf\Abilities\WordPress\UntrashPost;
use OnMyBehalf\Utils\PostWrites;

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';

$root = $ownedRoot;
$allowed = array_map(static fn($slug) => realpath($root . '/sites/' . $slug), ['classic', 'block', 'flynt']);
if (
    !str_starts_with($root, '/tmp/on-my-behalf-')
    || !defined('WP_CLI')
    || !WP_CLI
    || 'development' !== wp_get_environment_type()
    || !current_user_can('manage_options')
    || !in_array(realpath(ABSPATH), array_filter($allowed), true)
) {
    throw new RuntimeException('Private development fixture WP-CLI only.');
}
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$ok = static function ($result) use ($assert): array {
    $assert(
        !is_wp_error($result),
        is_wp_error($result) ? $result->get_error_message() : 'Operation succeeded.',
    );
    return $result;
};
$owner = 'on-my-behalf-' . wp_generate_uuid4();
$assert(strlen($owner) <= 60, 'Synthetic identity fits the native user_login limit.');
$ids = [];
$comments = [];
$lock_user = 0;
$hooks = [];
$initial_user = get_current_user_id();
$add = static function ($name, $callback, $arguments = 1) use (&$hooks): void {
    add_filter($name, $callback, PHP_INT_MAX, $arguments);
    $hooks[] = [$name, $callback];
};
$create = static function ($type = 'post', $status = 'publish') use (&$ids, $owner, $assert): int {
    $id = wp_insert_post(
        wp_slash([
            'post_type' => $type,
            'post_status' => $status,
            'post_title' => $owner,
            'post_content' => str_repeat('Native complete content. ', 200),
            'meta_input' => ['_on_my_behalf_trash_test_owner' => $owner],
        ]),
        true,
    );
    $assert(!is_wp_error($id) && $id > 0, 'Fresh synthetic fixture created.');
    $ids[] = $id;
    return $id;
};
$assert(
    !post_type_exists('mcp_trash_test') && !post_type_exists('mcp_trash_hidden'),
    'Native fixture type names must be unused.',
);
try {
    $assert(
        $initial_user > 0 && current_user_can('manage_options'),
        'Validated initial fixture administrator required.',
    );
    register_post_type('mcp_trash_test', [
        'show_ui' => true,
        'public' => false,
        'supports' => ['title', 'editor'],
    ]);
    register_post_type('mcp_trash_hidden', ['show_ui' => false, 'public' => false]);
    $trash = wp_get_ability('on-my-behalf/trash-post');
    $untrash = wp_get_ability('on-my-behalf/untrash-post');
    $assert($trash instanceof WP_Ability && $untrash instanceof WP_Ability, 'Both operations registered.');
    $id = $create();
    foreach ([$trash, $untrash] as $ability) {
        foreach (
            [
                [],
                ['post_id' => 0],
                ['post_id' => -1],
                ['post_id' => 'invalid'],
                ['post_id' => PHP_INT_MAX],
                ['post_id' => $id, 'force' => true],
            ] as $input
        ) {
            $assert(is_wp_error($ability->execute($input)), 'Invalid input rejected.');
        }
        $assert(false === $ability->get_meta()['annotations']['readonly'], 'Write annotation.');
    }
    // Run this same file in an isolated CLI process with --exec='define("EMPTY_TRASH_DAYS", 0);'.
    if (!EMPTY_TRASH_DAYS) {
        $before = get_post($id)->to_array();
        $meta = get_post_meta($id);
        $called = false;
        $add('before_delete_post', static function ($target) use ($id, &$called): void {
            if ($id === (int) $target) {
                $called = true;
            }
        });
        $result = $trash->execute(['post_id' => $id]);
        $assert(
            is_wp_error($result) && 'on_my_behalf_trash_disabled' === $result->get_error_code(),
            'Disabled Trash explicitly rejected.',
        );
        $assert(
            !$called && $before === get_post($id)->to_array() && $meta === get_post_meta($id),
            'Disabled Trash never deletes, changes metadata or acquires a lock.',
        );
    } else {
        $lock_user = wp_insert_user([
            'user_login' => $owner,
            'user_pass' => wp_generate_password(40),
            'role' => 'subscriber',
        ]);
        $assert(!is_wp_error($lock_user), 'Fresh synthetic lock identity created.');
        $events = [];
        foreach (['wp_trash_post', 'trashed_post', 'untrash_post', 'untrashed_post'] as $event) {
            $add($event, static function ($target) use (&$events, &$ids, $event): void {
                if (in_array((int) $target, $ids, true)) {
                    $events[] = $event;
                }
            });
        }
        $update = wp_get_ability('on-my-behalf/update-post');
        $assert($update instanceof WP_Ability, 'Ordinary content update is registered.');
        foreach (['post', 'page'] as $type) {
            $target = $create($type);
            $comment = wp_insert_comment([
                'comment_post_ID' => $target,
                'comment_content' => $owner,
                'comment_approved' => 1,
            ]);
            $comments[] = $comment;
            $before = get_post($target)->to_array();
            $events = [];
            $result = $ok($trash->execute(['post_id' => $target]));
            $assert(
                $result['post'] === get_post($target)->to_array()
                    && 'trash' === $result['post']['post_status'],
                'Complete actual trashed native record for ' . $type,
            );
            $assert(
                'publish' === get_post_meta($target, '_wp_trash_meta_status', true)
                    && (int) get_post_meta($target, '_wp_trash_meta_time', true) > 0,
                'Native Trash metadata retained.',
            );
            $assert('post-trashed' === get_comment($comment)->comment_approved, 'Native comments trashed.');
            $assert(
                implode(':', $result['lock']) === get_post_meta($target, '_edit_lock', true),
                'Separate verified native lock retained.',
            );
            $assert(is_wp_error($trash->execute(['post_id' => $target])), 'Already trashed status rejected.');
            $trashed = get_post($target)->to_array();
            $meta = get_post_meta($target);
            foreach ([['post_status' => 'draft'], ['post_title' => 'Do not edit Trash']] as $changes) {
                $error = $update->execute(['post_id' => $target] + $changes);
                $assert(
                    is_wp_error($error) && 'on_my_behalf_wrong_post_status' === $error->get_error_code()
                        && ['status' => 409] === $error->get_error_data(),
                    'Ordinary post updates require restoring a trashed record first.',
                );
            }
            $assert(
                $trashed === get_post($target)->to_array() && $meta === get_post_meta($target)
                    && 'post-trashed' === get_comment($comment)->comment_approved,
                'Denied updates leave the trashed post, metadata, lock and comment unchanged.',
            );
            $result = $ok($untrash->execute(['post_id' => $target]));
            $assert(
                $result['post'] === get_post($target)->to_array()
                    && 'draft' === $result['post']['post_status'],
                'Native untrash defaults to draft, not previous publication.',
            );
            $assert(
                array_keys($before) === array_keys($result['post']),
                'Complete native fields retained; active theme save hooks may change content.',
            );
            $assert(
                '' === get_post_meta($target, '_wp_trash_meta_status', true)
                    && '' === get_post_meta($target, '_wp_trash_meta_time', true),
                'Native untrash metadata removed.',
            );
            $assert('1' === get_comment($comment)->comment_approved, 'Native comment approval restored.');
            $assert(
                ['wp_trash_post', 'trashed_post', 'untrash_post', 'untrashed_post'] === $events,
                'Native lifecycle hooks fired in order.',
            );
            $assert(is_wp_error($untrash->execute(['post_id' => $target])), 'Non-trash status rejected.');
        }
        $filtered = $create();
        $ok($trash->execute(['post_id' => $filtered]));
        $add(
            'wp_untrash_post_status',
            static function ($status, $target) use ($filtered) {
                if ($filtered === (int) $target) {
                    return 'private';
                }
                return $status;
            },
            2,
        );
        $result = $ok($untrash->execute(['post_id' => $filtered]));
        $assert('private' === $result['post']['post_status'], 'Native filtered untrash status preserved.');

        foreach (
            [[$trash, 'pre_trash_post', false], [$untrash, 'pre_untrash_post', true]] as [$ability, $hook, $prepare]
        ) {
            $target = $create();
            if ($prepare) {
                $ok($trash->execute(['post_id' => $target]));
            }
            $before = get_post($target)->to_array();
            $veto = static function ($value, $post) use ($target) {
                if ($target === $post->ID) {
                    return false;
                }
                return $value;
            };
            add_filter($hook, $veto, PHP_INT_MAX, 2);
            try {
                $result = $ability->execute(['post_id' => $target]);
                $assert(
                    is_wp_error($result)
                        && !empty($result->get_error_data()['may_be_partial'])
                        && $target === $result->get_error_data()['post_id']
                        && str_contains($result->get_error_message(), 'Post ID: ' . $target . '.')
                        && str_contains($result->get_error_message(), 'do not automatically retry'),
                    'Native veto after locking reports the target and possible persisted state.',
                );
                $assert($before === get_post($target)->to_array(), 'Native veto did not change post.');
                $assert(
                    '' !== get_post_meta($target, '_edit_lock', true),
                    'Veto does not release native lock.',
                );
            } finally {
                remove_filter($hook, $veto, PHP_INT_MAX);
            }
        }
        foreach (
            [[$trash, 'trashed_post', false], [$untrash, 'untrashed_post', true]] as [$ability, $hook, $prepare]
        ) {
            $target = $create();
            if ($prepare) {
                $ok($trash->execute(['post_id' => $target]));
            }
            $throw = static function ($changed) use ($target): void {
                if ($target === (int) $changed) {
                    throw new RuntimeException('Synthetic hook exception.');
                }
            };
            add_action($hook, $throw, PHP_INT_MAX);
            try {
                $result = $ability->execute(['post_id' => $target]);
                $assert(
                    is_wp_error($result) && !empty($result->get_error_data()['may_be_partial'])
                        && !str_contains($result->get_error_message(), 'Synthetic hook exception'),
                    'Hook exception reports possible persistence without exposing private detail.',
                );
                $assert(
                    ($prepare ? 'draft' : 'trash') === get_post_status($target),
                    'Persisted native changes not rolled back on exception.',
                );
            } finally {
                remove_action($hook, $throw, PHP_INT_MAX);
            }
        }
        foreach ([$trash, $untrash] as $ability) {
            $target = $create();
            if ($ability === $untrash) {
                $ok($trash->execute(['post_id' => $target]));
            }
            $stored = time() + DAY_IN_SECONDS . ':' . $lock_user;
            update_post_meta($target, '_edit_lock', $stored);
            $before = get_post($target)->to_array();
            $result = $ability->execute(['post_id' => $target]);
            $assert(
                is_wp_error($result) && 'on_my_behalf_post_locked' === $result->get_error_code(),
                'Foreign native lock blocks write.',
            );
            $assert(
                $stored === get_post_meta($target, '_edit_lock', true)
                    && $before === get_post($target)->to_array(),
                'Lock conflict neither takes over nor changes post.',
            );
        }
        $target = $create();
        $nested = PostWrites::run(static function () use ($trash, $target) {
            return $trash->execute(['post_id' => $target]);
        }, 'post');
        $assert(
            is_wp_error($nested) && 'on_my_behalf_nested_write' === $nested->get_error_code(),
            'Shared write reentrancy guard applies.',
        );
    }
    foreach ([$trash, $untrash] as $ability) {
        $target = $create();
        if ($ability === $untrash) {
            if (EMPTY_TRASH_DAYS) {
                $ok($trash->execute(['post_id' => $target]));
            } else {
                // No wp_trash_post() here: with Trash disabled it would permanently delete.
                wp_update_post(['ID' => $target, 'post_status' => 'trash']);
            }
            $assert(
                'trash' === get_post_status($target),
                'Authorization probes use an actually trashed target.',
            );
        }
        $input = ['post_id' => $target];
        $before = get_post($target)->to_array();
        $lock = get_post_meta($target, '_edit_lock', true);
        $denied = static function () use ($ability, $input, $assert, $target, $before, $lock): void {
            $native = $ability->check_permissions($input);
            $result = $ability->execute($input);
            $assert(
                false === $native || is_wp_error($native),
                'Native ability permission callback denies this actor.',
            );
            $expected_code = 'ability_invalid_permissions';
            if (is_wp_error($native)) {
                $expected_code = $native->get_error_code();
            }
            $assert(
                is_wp_error($result) && $expected_code === $result->get_error_code(),
                'Registered execution returns the intended native authorization error.',
            );
            $direct = TrashPost::class;
            if ($ability->get_name() === 'on-my-behalf/untrash-post') {
                $direct = UntrashPost::class;
            }
            $error = $direct::execute($input);
            $assert(
                is_wp_error($error) && 'on_my_behalf_forbidden' === $error->get_error_code(),
                'Direct execution reports the intended authorization error, not a status/lock error.',
            );
            $assert(
                $before === get_post($target)->to_array()
                    && $lock === get_post_meta($target, '_edit_lock', true),
                'Authorization denial changes neither post nor lock.',
            );
        };
        wp_set_current_user(0);
        try {
            $denied();
        } finally {
            wp_set_current_user($initial_user);
        }
        foreach (['delete_post', 'edit_post'] as $capability) {
            $deny = static function ($caps, $cap, $user, $args) use ($target, $capability) {
                if ($capability === $cap && $target === (int) ($args[0] ?? 0)) {
                    return ['do_not_allow'];
                }
                return $caps;
            };
            add_filter('map_meta_cap', $deny, PHP_INT_MAX, 4);
            try {
                $denied();
            } finally {
                remove_filter('map_meta_cap', $deny, PHP_INT_MAX);
            }
        }
    }
    $operations = [[$trash, TrashPost::class, 'publish'], [$untrash, UntrashPost::class, 'trash']];
    foreach (['attachment', 'revision', 'mcp_trash_test', 'mcp_trash_hidden'] as $type) {
        foreach ($operations as [$ability, $direct, $status]) {
            $target = $create($type, $status);
            $input = ['post_id' => $target];
            $before = get_post($target)->to_array();
            $meta = get_post_meta($target);
            $result = $ability->execute($input);
            $assert(
                is_wp_error($result) && 'ability_invalid_permissions' === $result->get_error_code(),
                'Native scope rejects unsupported type even for administrators: ' . $type,
            );
            $result = $direct::execute($input);
            $assert(
                is_wp_error($result) && 'on_my_behalf_forbidden' === $result->get_error_code()
                    && $before === get_post($target)->to_array() && $meta === get_post_meta($target),
                'Direct scope denial leaves the post and metadata, including the lock, unchanged: ' . $type,
            );
        }
    }
    foreach ($ids as $target) {
        $assert(get_post($target) instanceof WP_Post, 'No operation permanently deleted a synthetic post.');
    }
} finally {
    foreach (array_reverse($hooks) as [$hook, $callback]) {
        remove_filter($hook, $callback, PHP_INT_MAX);
    }
    wp_set_current_user($initial_user);
    foreach ($comments as $comment) {
        $record = get_comment($comment);
        if (
            $record
            && in_array((int) $record->comment_post_ID, $ids, true)
            && $owner === $record->comment_content
            && $owner === get_post_meta((int) $record->comment_post_ID, '_on_my_behalf_trash_test_owner', true)
        ) {
            wp_delete_comment($comment, true);
        }
    }
    foreach (array_reverse($ids) as $target) {
        if (
            $owner === get_post_meta($target, '_on_my_behalf_trash_test_owner', true)
            && $owner === get_post($target)->post_title
        ) {
            wp_delete_post($target, true);
        }
    }
    if (is_int($lock_user) && $lock_user > 0 && $owner === get_userdata($lock_user)->user_login) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($lock_user);
    }
    unregister_post_type('mcp_trash_test');
    unregister_post_type('mcp_trash_hidden');
    wp_set_current_user($initial_user);
}
WP_CLI::success("{$count} native Trash assertions passed; owned synthetic fixtures cleaned.");
