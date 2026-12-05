<?php

/** Native lock/history abilities. Read-only SQL and request-local fixtures only. */

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';
if (!defined('WP_CLI') || !WP_CLI || 'development' !== wp_get_environment_type()) {
    throw new RuntimeException('Development WP-CLI only.');
}
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$ok = static function ($value) use ($assert): array {
    $assert(!is_wp_error($value), is_wp_error($value) ? $value->get_error_message() : 'Call succeeded.');
    return $value;
};
$attempts = 0;
$guard = static function ($sql) use (&$attempts) {
    if (!preg_match('/^\s*(SELECT\b|SHOW\b|DESCRIBE\b|DESC\b|EXPLAIN\b)/i', $sql)) {
        ++$attempts;
        throw new RuntimeException('Non-read SQL refused.');
    }
    return $sql;
};
add_filter('query', $guard, PHP_INT_MAX);
$initial_user = get_current_user_id();
$hooks = [];
$fixtures = [];
$synthetic_ids = [];
$add = static function ($name, $callback, $arguments = 1) use (&$hooks): void {
    add_filter($name, $callback, PHP_INT_MAX, $arguments);
    $hooks[] = [$name, $callback];
};
try {
    $post_id = (int) get_option('page_on_front');
    $parent = get_post($post_id);
    $assert(null !== $parent, 'Existing homepage required.');
    $before_post = $parent->to_array();
    $before_meta = get_post_meta($post_id);
    $admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
    $assert(!empty($admins), 'Existing administrator required.');
    $actor = (int) $admins[0];
    $others = get_users(['exclude' => [$actor], 'number' => 1, 'fields' => 'ID']);
    $assert(!empty($others), 'Existing second lock identity required.');
    wp_set_current_user($actor);
    $lock = wp_get_ability('on-my-behalf/get-post-lock');
    $history = wp_get_ability('on-my-behalf/get-post-revisions');
    $set = wp_get_ability('on-my-behalf/set-post-lock');
    $assert(
        $set instanceof WP_Ability && false === $set->get_meta()['annotations']['readonly'],
        'Lock setter is a registered write ability.',
    );
    foreach ([$lock, $history] as $ability) {
        $assert($ability instanceof WP_Ability, 'Ability registered.');
        $assert('on-my-behalf-wordpress' === $ability->get_category(), 'WordPress ownership.');
        $assert(true === $ability->get_meta()['annotations']['readonly'], 'Read-only annotation.');
        foreach (
            [
                [],
                ['post_id' => 0],
                ['post_id' => 'not-an-id'],
                ['post_id' => PHP_INT_MAX],
                ['post_id' => $post_id, 'take_over' => true],
            ] as $input
        ) {
            $assert(
                is_wp_error($ability->execute($input)),
                'Invalid targets and unsupported actions rejected.',
            );
        }
        $assert(
            !is_wp_error($ability->execute(['post_id' => (string) $post_id])),
            'Native WordPress numeric-string input validation is authoritative for lock/history reads.',
        );
    }
    foreach ([['page' => 0], ['per_page' => 0], ['per_page' => 'many'], ['revision_id' => 1]] as $input) {
        $assert(
            is_wp_error($history->execute(['post_id' => $post_id] + $input)),
            'Invalid revision parameters rejected.',
        );
    }
    $real_lock = $ok($lock->execute(['post_id' => $post_id]));
    $assert(wp_check_post_lock($post_id) === $real_lock['lock'], 'Exact native lock result.');
    $assert(['post_id', 'lock'] === array_keys($real_lock), 'No raw metadata dump or invented ownership.');
    $real_history = $ok($history->execute(['post_id' => $post_id, 'per_page' => 2]));
    $native = wp_get_post_revisions($parent, ['posts_per_page' => 2, 'paged' => 1]);
    $assert(
        array_values(array_map(static fn($revision) => $revision->to_array(), $native)) ===
            $real_history['revisions'],
        'Real revision records equal complete native revision helper output.',
    );
    $assert(
        wp_revisions_enabled($parent) === $real_history['revisions_enabled'],
        'Native revision availability.',
    );

    $numeric_lock = $ok($lock->execute(['post_id' => (string) $post_id]));
    $assert(
        $numeric_lock['post_id'] === $post_id,
        'Numeric-string lock target is returned as a native integer ID.',
    );
    $record = '';
    $add(
        'get_post_metadata',
        static function ($check, $id, $key) use ($post_id, &$record) {
            if ((int) $id === $post_id && '_edit_lock' === $key) {
                return $record;
            }
            return $check;
        },
        3,
    );
    foreach (
        [
            '' => false,
            '1:' . (int) $others[0] => false,
            time() + DAY_IN_SECONDS . ':' . $actor => false,
            time() + DAY_IN_SECONDS . ':' . (int) $others[0] => (int) $others[0],
        ] as $stored => $expected
    ) {
        $record = $stored;
        $result = $ok($lock->execute(['post_id' => $post_id]));
        $assert(
            $expected === $result['lock'],
            'Native absent, expired, own and other-user lock semantics preserved.',
        );
    }
    $record = '';
    $enabled = 10;
    $add(
        'wp_revisions_to_keep',
        static function ($number, $post) use ($post_id, &$enabled) {
            if ($post->ID === $post_id) {
                return $enabled;
            }
            return $number;
        },
        2,
    );
    $assert(!wp_using_ext_object_cache(), 'Synthetic revisions require a request-local object cache.');
    foreach (
        [PHP_INT_MAX - 100, PHP_INT_MAX - 101, PHP_INT_MAX - 102, PHP_INT_MAX - 200, PHP_INT_MAX - 201] as $target
    ) {
        foreach (['posts', 'post_meta'] as $group) {
            wp_cache_get($target, $group, false, $found);
            $assert(!$found, 'Synthetic revision cache slot must be unused.');
        }
        $assert(
            null === get_post($target) && [] === get_post_meta($target),
            'Synthetic revision ID has no native post or metadata.',
        );
        $synthetic_ids[] = $target;
    }
    foreach ([0, 1, 2] as $index) {
        $revision = clone $parent;
        $revision->ID = PHP_INT_MAX - 100 - $index;
        $revision->post_type = 'revision';
        $revision->post_status = 'inherit';
        $revision->post_parent = $post_id;
        $revision->post_name = $post_id . '-revision-v1';
        $revision->post_title = 'Request-local revision ' . $index;
        $revision->post_content = str_repeat('Complete history content. ', 1000);
        $revision->post_date = '2026-01-0' . (3 - $index) . ' 00:00:00';
        $fixtures[] = $revision;
    }
    $fixtures[1]->post_name = $post_id . '-autosave-v1';
    $foreign = clone $fixtures[0];
    $foreign->ID = PHP_INT_MAX - 200;
    $foreign->post_parent = $post_id + 1;
    $wrong_type = clone $fixtures[0];
    $wrong_type->ID = PHP_INT_MAX - 201;
    $wrong_type->post_type = 'page';
    $inject_foreign = false;
    $target_query = static fn($query) => 'revision' === $query->get('post_type')
        && $post_id === (int) $query->get('post_parent');
    $add(
        'posts_pre_query',
        static function (
            $posts,
            $query
        ) use (
            &$fixtures,
            &$inject_foreign,
            $foreign,
            $wrong_type,
            $target_query,
        ) {
            if (!$target_query($query)) {
                return $posts;
            }
            // Native posts_pre_query contract: a short-circuit supplies pagination totals too.
            $query->found_posts = count($fixtures);
            $size = (int) $query->get('posts_per_page');
            $query->max_num_pages = $query->get('nopaging') ? 1 : (int) ceil(count($fixtures) / $size);
            if ($inject_foreign) {
                return [$foreign, $wrong_type];
            }
            if ($query->get('nopaging')) {
                return $fixtures;
            }
            return array_slice($fixtures, (max(1, (int) $query->get('paged')) - 1) * $size, $size);
        },
        2,
    );
    $first = $ok($history->execute(['post_id' => $post_id, 'per_page' => 2]));
    $assert(
        [$fixtures[0]->to_array(), $fixtures[1]->to_array()] === $first['revisions'],
        'Complete native records retained, including long content and native properties.',
    );
    $assert(
        [$fixtures[1]->ID] === $first['autosave_ids'],
        'Native autosave identification stays outside native records.',
    );
    $assert(2 === $first['max_num_pages'], 'Native collection page count retained.');
    $second = $ok($history->execute(['post_id' => (string) $post_id, 'page' => '2', 'per_page' => 2]));
    $assert(
        2 === $second['page']
            && [$fixtures[2]->to_array()] === $second['revisions']
            && [] === $second['autosave_ids'],
        'Numeric-string pagination returns an integer page and its native autosave scope.',
    );
    $empty = $ok($history->execute(['post_id' => $post_id, 'page' => 50, 'per_page' => 2]));
    $assert([] === $empty['revisions'], 'Out-of-range native query is an empty collection.');
    $all = $ok($history->execute(['post_id' => $post_id, 'per_page' => 101]));
    $assert(count($all['revisions']) === count($fixtures), 'There is no separate MCP page-size cap.');
    $assert(
        !isset($first['acf']) && !isset($first['revisions'][0]['acf']),
        'No current ACF values masquerade as historical values.',
    );
    $enabled = 0;
    $disabled = $ok($history->execute(['post_id' => $post_id]));
    $assert(
        false === $disabled['revisions_enabled'] && [$fixtures[1]->to_array()] === $disabled['revisions'],
        'Disabled normal history retains native autosaves without enabling revisions.',
    );
    $enabled = 10;
    $inject_foreign = true;
    $filtered = $ok($history->execute(['post_id' => $post_id]));
    $assert(
        [] === $filtered['revisions'],
        'Query filters cannot export foreign-parent or non-revision records.',
    );
    $inject_foreign = false;
    $fixtures[0]->post_title = NAN;
    $error = $history->execute(['post_id' => $post_id]);
    $assert(
        is_wp_error($error) && 'on_my_behalf_json_error' === $error->get_error_code(),
        'Unencodable native records fail explicitly without plugin truncation or fallback.',
    );
    wp_cache_set($fixtures[0]->ID, $fixtures[0], 'posts');
    foreach ([$lock, $history, $set] as $ability) {
        $assert(
            is_wp_error($ability->execute(['post_id' => $fixtures[0]->ID])),
            'Revision IDs cannot masquerade as editing parents.',
        );
        wp_set_current_user(0);
        $assert(is_wp_error($ability->execute(['post_id' => $post_id])), 'Anonymous access denied.');
        wp_set_current_user($actor);
    }
    $denial = static function ($caps, $cap, $user, $args) use ($post_id) {
        if ('edit_post' === $cap && $post_id === (int) ($args[0] ?? 0)) {
            return ['do_not_allow'];
        }
        return $caps;
    };
    $add('map_meta_cap', $denial, 4);
    foreach ([$lock, $history, $set] as $ability) {
        $assert(
            is_wp_error($ability->execute(['post_id' => $post_id])),
            'Native target edit denial enforced.',
        );
    }
} catch (Throwable $error) {
    WP_CLI::warning($error->getMessage());
    throw $error;
} finally {
    foreach (array_reverse($hooks) as [$name, $callback]) {
        remove_filter($name, $callback, PHP_INT_MAX);
    }
    foreach ($synthetic_ids as $target) {
        wp_cache_delete($target, 'posts');
        wp_cache_delete($target, 'post_meta');
    }
    wp_set_current_user($initial_user);
    remove_filter('query', $guard, PHP_INT_MAX);
}
$assert(
    $before_post === get_post($post_id)->to_array() && $before_meta === get_post_meta($post_id),
    'Real post, metadata and lock remain unchanged.',
);
$assert(0 === $attempts, 'No non-read SQL attempted.');
WP_CLI::success("{$count} post lock/history assertions passed. No locks or content were changed.");
