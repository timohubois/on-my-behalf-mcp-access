<?php

/** Native checks for Flynt resources/prompts on an explicitly owned disposable development site. */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local fixture files directly, without the WordPress filesystem transport.

use OnMyBehalf\Abilities\Flynt\GetComponents;
use OnMyBehalf\Prompts\Flynt\ComposeContent\Prompt as ComposeContent;
use OnMyBehalf\Prompts\Flynt\EditContent\Prompt as EditContent;
use OnMyBehalf\Resources\Flynt\ContentGuide\ContentGuide;

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';

$root = $ownedRoot;
if (!defined('WP_CLI') || !WP_CLI || !current_user_can('manage_options')) {
    throw new RuntimeException('Run as an administrator on an explicitly owned disposable development site.');
}
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$actor = get_current_user_id();
$assert(current_user_can('edit_theme_options'), 'Select an existing theme manager.');
$readOnly = static function (string $query): string {
    if (!preg_match('/^\\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\\b/i', $query)) {
        throw new RuntimeException('A registry or guidance operation attempted non-read SQL.');
    }
    return $query;
};
add_filter('query', $readOnly, PHP_INT_MIN);
try {
    wp_set_current_user(0);
    $assert(
        !GetComponents::canReadComponents() && is_wp_error(GetComponents::execute([])),
        'Anonymous registry access denied.',
    );
    wp_set_current_user($actor);
    $deny = static function (array $caps): array {
        $caps['edit_theme_options'] = false;
        return $caps;
    };
    add_filter('user_has_cap', $deny);
    try {
        $assert(
            is_wp_error(GetComponents::execute([])),
            'Registry access requires theme-management capability.',
        );
    } finally {
        remove_filter('user_has_cap', $deny);
    }
    $registry = GetComponents::execute([]);
    if (GetComponents::isAvailable()) {
        $native = Flynt\ComponentManager::getInstance()->getAll();
        $assert($native === $registry['components'], 'Return the complete native registry.');
        $assert(
            $registry['theme'] === ['template' => get_template(), 'stylesheet' => get_stylesheet()],
            'Preserve native theme identifiers.',
        );
        $ability = wp_get_ability('on-my-behalf/get-flynt-components');
        $assert(
            $ability instanceof WP_Ability && $registry === $ability->execute([]),
            'Native schema preserves complete registry output.',
        );
        $assert(
            is_wp_error($ability->execute(['unexpected' => true])),
            'Native registry schema rejects unknown input.',
        );
        $assert('tool' === $ability->get_meta()['mcp']['type'], 'Registry is exposed as a tool.');
        $assert(
            $native === Flynt\ComponentManager::getInstance()->getAll(),
            'Registry read is non-mutating.',
        );
    } else {
        $assert(
            is_wp_error($registry) && $registry->get_error_code() === 'on_my_behalf_flynt_unavailable',
            'Absent or uninitialized registry fails explicitly.',
        );
    }
} finally {
    remove_filter('query', $readOnly, PHP_INT_MIN);
    wp_set_current_user($actor);
}
$names = [
    'flynt-content-guide' => 'resource',
    'edit-flynt-content' => 'prompt',
    'compose-flynt-content' => 'prompt',
];
foreach ($names as $name => $type) {
    $registered = wp_has_ability('on-my-behalf/' . $name);
    $assert($registered === GetComponents::isAvailable(), 'Flynt exposure follows native availability.');
    if (!$registered) {
        continue;
    }
    $ability = wp_get_ability('on-my-behalf/' . $name);
    $assert(
        $ability instanceof WP_Ability && $ability->get_meta()['mcp']['type'] === $type,
        'Native metadata selects the intended MCP surface.',
    );
    $assert(
        is_wp_error($ability->execute(['unexpected' => true])),
        'Native interface schema rejects unknown input.',
    );
}
if (!GetComponents::isAvailable()) {
    foreach ([ContentGuide::class, EditContent::class, ComposeContent::class] as $class) {
        $error = $class::execute([]);
        $assert(
            is_wp_error($error) && $error->get_error_code() === 'on_my_behalf_flynt_unavailable',
            'Unavailable Flynt cannot serve Markdown.',
        );
    }
    WP_CLI::success(sprintf('%d unavailable Flynt interface assertions passed.', $count));
    return;
}
$had_filesystem = array_key_exists('wp_filesystem', $GLOBALS);
$previous_filesystem = $GLOBALS['wp_filesystem'] ?? null;
$filesystem_sentinel = (object) ['method' => 'not-the-local-reader'];
$GLOBALS['wp_filesystem'] = $filesystem_sentinel;
$users = [];
try {
    foreach (['editor', 'subscriber'] as $role) {
        $id = wp_insert_user([
            'user_login' => 'interface-' . wp_generate_uuid4(),
            'user_pass' => wp_generate_password(),
            'role' => $role,
        ]);
        if (is_wp_error($id)) {
            throw new RuntimeException($id->get_error_message());
        }
        $users[$role] = $id;
    }
    add_filter('query', $readOnly, PHP_INT_MIN);
    try {
        foreach ([0, $users['subscriber']] as $id) {
            wp_set_current_user($id);
            $assert(is_wp_error(ContentGuide::execute()), 'Non-editors cannot read guidance.');
            $assert(is_wp_error(EditContent::execute([])), 'Non-editors cannot use edit workflows.');
            $assert(
                is_wp_error(ComposeContent::execute([])),
                'Non-editors cannot use composition workflows.',
            );
        }
        wp_set_current_user($users['editor']);
        $guide_ability = wp_get_ability('on-my-behalf/flynt-content-guide');
        $guide = $guide_ability->execute();
        $assert(!is_wp_error($guide), 'Editors can read the resource without theme-management permission.');
        $assert(
            $guide[0]['uri'] === 'on-my-behalf://flynt/guides/content-model'
                && $guide[0]['uri'] === ($guide_ability->get_meta()['mcp']['uri'] ?? null),
            'Native metadata and resource contents use the same provider-owned URI.',
        );
        $assert($guide[0]['mimeType'] === 'text/markdown', 'Resource contains Markdown.');
        $assert(str_contains($guide[0]['text'], "\n"), 'Markdown contains real line breaks.');
        $guide_file = dirname((new ReflectionClass(ContentGuide::class))->getFileName()) . '/content.md';
        $assert(
            $guide[0]['text'] === file_get_contents($guide_file),
            'Resource returns its sibling Markdown unchanged.',
        );
        $assert(
            $GLOBALS['wp_filesystem'] === $filesystem_sentinel,
            'Resource read leaves the global filesystem transport untouched.',
        );
        $assert(
            is_wp_error(GetComponents::execute([])),
            'Guidance permission does not widen registry access.',
        );
        foreach (['edit-flynt-content', 'compose-flynt-content'] as $name) {
            $ability = wp_get_ability('on-my-behalf/' . $name);
            $input = [
                'page' => 'Seite mit "Zitat"',
                'request' => 'Bitte nur den ersten Absatz ändern.',
                'language' => 'Deutsch',
            ];
            $result = $ability->execute($input);
            $assert(!is_wp_error($result), 'Editor can retrieve the workflow through native validation.');
            $class = $name === 'edit-flynt-content' ? EditContent::class : ComposeContent::class;
            $prompt_file = dirname((new ReflectionClass($class))->getFileName()) . '/prompt.md';
            $expected = [
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => ['type' => 'text', 'text' => file_get_contents($prompt_file)],
                    ],
                    [
                        'role' => 'user',
                        'content' => [
                            'type' => 'text',
                            'text' => wp_json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ],
                    ],
                ],
            ];
            $assert(
                $expected === $result,
                'Return the exact sibling Markdown and separate JSON request payload, without interpolation.',
            );

            $assert(
                $GLOBALS['wp_filesystem'] === $filesystem_sentinel,
                'Prompt read leaves the global filesystem transport untouched.',
            );
            $assert(
                is_wp_error($ability->execute(['page' => 'Example'])),
                'Native schema requires the editorial request.',
            );
            $assert(
                is_wp_error($ability->execute($input + ['unknown' => true])),
                'Unknown prompt arguments are rejected.',
            );
        }
        foreach (
            [
                ContentGuide::class => 'content.md',
                EditContent::class => 'prompt.md',
                ComposeContent::class => 'prompt.md',
            ] as $class => $name
        ) {
            $path = dirname((new ReflectionClass($class))->getFileName()) . '/' . $name;
            $file = realpath($path);
            $installedCopy = WP_PLUGIN_DIR . '/on-my-behalf-mcp-access/';
            if (
                !is_string($file)
                || !(str_starts_with($file, $root . '/runtime-plugin/')
                    || (str_starts_with($installedCopy, $root . '/sites/')
                        && str_starts_with($file, $installedCopy)))
            ) {
                throw new RuntimeException('File-failure probes require an owned frozen runtime copy.');
            }
            $original = file_get_contents($path);
            $mode = fileperms($path) & 0777;
            $backup = $path . '.interface-test-backup';
            if (file_exists($backup) || is_link($backup)) {
                throw new RuntimeException('Refusing to overwrite an existing backup or symlink.');
            }
            $invoke = static fn() => $class::execute(['page' => 'Example', 'request' => 'A focused change']);
            try {
                foreach (['', " \n\t"] as $empty) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Modify and restore the owned copy to exercise native filesystem failures.
                    file_put_contents($path, $empty);
                    $error = $invoke();
                    $assert(
                        is_wp_error($error)
                            && $error->get_error_code() === 'on_my_behalf_guidance_unavailable',
                        'Empty Markdown fails explicitly.',
                    );
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Modify and restore the owned copy to exercise native filesystem failures.
                chmod($path, 0000);
                clearstatcache(true, $path);
                if (!is_readable($path)) {
                    $error = $invoke();
                    $assert(
                        is_wp_error($error)
                            && $error->get_error_code() === 'on_my_behalf_guidance_unavailable',
                        'Unreadable Markdown fails explicitly.',
                    );
                } else {
                    throw new RuntimeException('Unreadable-file probe requires an unprivileged process.');
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Modify and restore the owned copy to exercise native filesystem failures.
                chmod($path, $mode);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Modify and restore the owned copy to exercise native filesystem failures.
                rename($path, $backup);
                clearstatcache(true, $path);
                $error = $invoke();
                $assert(
                    is_wp_error($error) && $error->get_error_code() === 'on_my_behalf_guidance_unavailable',
                    'Missing Markdown fails explicitly.',
                );
            } finally {
                if (file_exists($backup)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Modify and restore the owned copy to exercise native filesystem failures.
                    rename($backup, $path);
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Modify and restore the owned copy to exercise native filesystem failures.
                chmod($path, $mode);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Modify and restore the owned copy to exercise native filesystem failures.
                file_put_contents($path, $original);
                clearstatcache(true, $path);
            }
            $assert(
                !is_wp_error($invoke()),
                'Restored Markdown works without restarting or a stale content cache.',
            );
        }
        $assert(
            $GLOBALS['wp_filesystem'] === $filesystem_sentinel,
            'Failed and restored reads preserve the global filesystem transport.',
        );
    } finally {
        remove_filter('query', $readOnly, PHP_INT_MIN);
    }
} finally {
    if ($had_filesystem) {
        $GLOBALS['wp_filesystem'] = $previous_filesystem;
    } else {
        unset($GLOBALS['wp_filesystem']);
    }
    wp_set_current_user($actor);
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($users as $id) {
        wp_delete_user($id);
    }
}
WP_CLI::success(sprintf('%d Flynt resource/prompt interface assertions passed.', $count));
