<?php

/** Standalone lifecycle, registration, guidance and declaration contracts; no WordPress site. */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local fixture files directly, without the WordPress filesystem transport.

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/assertions.php';

use function OnMyBehalf\Tests\fail;
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Run in a fresh standalone PHP process, without WordPress.');
}
define('ABSPATH', __DIR__ . '/');
$hooks = [];
$activationHooks = [];
$deactivationHooks = [];
$categories = [];
$abilities = [];
$count = 0;
if (!function_exists('add_action')) {
    function add_action(string $hook, $callback, int $priority = 10, int $accepted_args = 1): void
    {
        $GLOBALS['hooks'][$hook][] = $callback;
        $GLOBALS['hook_args'][$hook][] = [$priority, $accepted_args];
    }
    function add_filter(string $hook, $callback, int $priority = 10, int $accepted_args = 1): void
    {
        add_action($hook, $callback, $priority, $accepted_args);
    }
    function plugin_basename(string $file): string
    {
        return basename($file);
    }
    function register_activation_hook(string $file, callable $callback): void
    {
        $GLOBALS['activationHooks'][] = [$file, $callback];
    }
    function register_deactivation_hook(string $file, callable $callback): void
    {
        $GLOBALS['deactivationHooks'][] = [$file, $callback];
    }
    function get_option(string $name, mixed $default = false): never
    {
        fail('Construction must not read setup state: ' . $name);
    }
    function update_option(string $name, mixed $value, mixed $autoload = null): never
    {
        fail('Construction must not initialize options: ' . $name);
    }
    function __(string $text, string $domain): string
    {
        return $text;
    }
    function is_multisite(): bool
    {
        return false;
    }
    function did_action(string $hook): int
    {
        return 0;
    }
    function wp_register_ability_category(string $name, array $definition): void
    {
        $GLOBALS['categories'][$name] = $definition;
    }
    function wp_register_ability(string $name, array $definition): void
    {
        $GLOBALS['abilities'][$name] = $definition;
    }
}
$assert = \OnMyBehalf\Tests\assertions($count);
$file = $argv[1] ?? dirname(__DIR__, 2) . '/on-my-behalf-mcp-access.php';
require $file;
$assert(
    $activationHooks === [[$file, [OnMyBehalf\Features\OAuth::class, 'activate']]],
    'Entry attaches exactly one static native activation callback; it does not invoke setup.',
);
$assert(
    $deactivationHooks === [[$file, [OnMyBehalf\Features\OAuth::class, 'deactivate']]],
    'Entry attaches one native deactivation callback without clearing events or changing data during construction.',
);
foreach (['Runtime', 'Secrets', 'Store'] as $setupClass) {
    $assert(
        !class_exists('OnMyBehalf\\OAuth\\' . $setupClass, false),
        'Construction never loads OAuth setup dependency ' . $setupClass . '.',
    );
}
foreach (
    [
        'admin_post_on_my_behalf_oauth_authorize' => [OnMyBehalf\Admin\Consent::class, 'authorize'],
        'admin_post_nopriv_on_my_behalf_oauth_authorize' => [OnMyBehalf\Admin\Consent::class, 'authorize'],
        'admin_post_on_my_behalf_connections' => [OnMyBehalf\Admin\Applications::class, 'saveConnections'],
        'site_status_tests' => [OnMyBehalf\Admin\SiteHealth::class, 'registerTests'],
        'wp_ability_validate_input' => [OnMyBehalf\Features\AbilitySelectors::class, 'validate'],
        'on_my_behalf_oauth_cleanup' => [OnMyBehalf\Features\OAuth::class, 'cleanup'],
        'deleted_user' => [OnMyBehalf\Features\OAuth::class, 'deleteUser'],
        'wpmu_delete_user' => [OnMyBehalf\Features\OAuth::class, 'deleteUser'],
        'edit_user_profile' => [OnMyBehalf\Admin\UserApprovals::class, 'profile'],
        'admin_post_on_my_behalf_review_user_approvals' => [OnMyBehalf\Admin\UserApprovals::class, 'review'],
        'admin_post_on_my_behalf_revoke_user_approvals' => [OnMyBehalf\Admin\UserApprovals::class, 'revoke'],
    ] as $hook => [$owner, $method]
) {
    $assert(
        count($hooks[$hook]) === 1
            && $hooks[$hook][0][0] instanceof $owner
            && $hooks[$hook][0][1] === $method,
        'The existing hook has exactly one callback with its explicit responsibility owner: ' . $hook,
    );
}
$assert(
    !class_exists('OnMyBehalf\\OAuth\\Approvals', false),
    'Approval storage and permissions remain lazy during hook registration.',
);
foreach (
    [
        'application_password_is_api_request' => [[30, 1]],
        'rest_allowed_cors_headers' => [[10, 2]],
        'rest_authentication_errors' => [[110, 1]],
        'rest_pre_dispatch' => [[PHP_INT_MIN, 3], [PHP_INT_MAX, 3]],
        'rest_request_after_callbacks' => [[PHP_INT_MAX, 3]],
        'wp_ability_validate_input' => [[10, 3]],
        'wp_pre_execute_ability' => [[100, 4]],
        'parse_request' => [[0, 1], [0, 1]],
        'wp_abilities_api_init' => [[10, 1], [10, 1], [10, 1]],
    ] as $hook => $arguments
) {
    $assert(
        ($hook_args[$hook] ?? []) === $arguments,
        'Explicit startup preserves priority and accepted arguments for ' . $hook . '.',
    );
}
$assert(
    $hooks['parse_request'][0][0] instanceof OnMyBehalf\Features\DraftPreviews
        && $hooks['parse_request'][1][0] instanceof OnMyBehalf\OAuth\Server,
    'Draft preview and OAuth metadata keep their relative parse_request order at the same priority.',
);
$assert(!isset($hooks['determine_current_user']), 'Bearer authentication leaves global user resolution alone.');
$assert(!isset($hooks['admin_init']), 'No Settings API toggle or automatic admin initialization remains.');
$translationHooks = array_filter(
    $hooks['init'] ?? [],
    static fn(array $callback): bool => $callback[0] instanceof OnMyBehalf\Plugin,
);
$assert($translationHooks === [], 'Core language packs load on demand without a plugin-owned init callback.');
$instructionsRoutes = array_values(
    array_filter(
        $hooks['rest_api_init'],
        static fn(array $callback): bool => $callback[0] instanceof OnMyBehalf\Features\AgentInstructions,
    ),
);
$assert(
    count($instructionsRoutes) === 1 && $instructionsRoutes[0][1] === 'routes',
    'Public agent guidance attaches one lazy native REST registration callback without loading storage or ' .
    'provisioning.',
);
$assert(
    isset($hooks['plugin_action_links_' . plugin_basename($file)]),
    'The plugin-specific native row filter registers Settings without running its callback during construction.',
);
$owners = [];
foreach (['wp_abilities_api_init', 'wp_abilities_api_categories_init'] as $hook) {
    // Deliberately reverse discovery order: assertions and execution must use ownership, not indexes.
    foreach (array_reverse($hooks[$hook]) as $callback) {
        $owner = get_class($callback[0]);
        $assert(!isset($owners[$hook][$owner]), 'Each integration attaches one callback per native hook.');
        $owners[$hook][$owner] = $callback;
    }
    $assert(count($owners[$hook]) === 3, 'WordPress, ACF and Flynt each own a native hook callback.');
}
foreach (
    [
        OnMyBehalf\Integrations\WordPress::class,
        OnMyBehalf\Integrations\Acf::class,
        OnMyBehalf\Integrations\Flynt::class,
    ] as $owner
) {
    $assert(
        isset($owners['wp_abilities_api_init'][$owner])
            && isset($owners['wp_abilities_api_categories_init'][$owner]),
        'Each provider owns registration and category hooks.',
    );
    $assert(
        $owners['wp_abilities_api_init'][$owner][0] ===
            $owners['wp_abilities_api_categories_init'][$owner][0],
        'One constructed integration owns both hook callbacks.',
    );
}
$assert(!isset($hooks['admin_notices']), 'No duplicate dependency notices.');
foreach (['admin_menu', 'admin_enqueue_scripts'] as $hook) {
    $assert(isset($hooks[$hook]), 'Dedicated native administration attaches ' . $hook . '.');
}
$assert(
    !isset($hooks['admin_post_on_my_behalf_access']),
    'Account operations use the native page load hook without conflicting admin-post action dispatch.',
);
$assert(
    !isset($hooks['wp_ajax_on_my_behalf_action']),
    'Row mutations use native POST forms without an AJAX handler.',
);
$assert(
    !isset($hooks['wp_ajax_nopriv_on_my_behalf_action']),
    'Row mutations have no unauthenticated AJAX handler.',
);
foreach (
    [
        'show_user_profile',
        'user_profile_update_errors',
        'personal_options_update',
        'edit_user_profile_update',
        'profile_update',
        'admin_footer',
    ] as $hook
) {
    $assert(!isset($hooks[$hook]), 'Dedicated pages do not extend or save through core hook ' . $hook . '.');
}
$assert(!isset($hooks['user_register']), 'Creating a native user does not provision an application ceiling.');
$assert(
    !isset($hooks['user_row_actions']),
    'Current-user application management does not add cross-user ceiling management links.',
);
foreach (['ApprovedApplicationListTable'] as $adminClass) {
    $assert(
        !class_exists('OnMyBehalf\\Admin\\' . $adminClass, false),
        'Admin presentation is not eagerly loaded during plugin construction.',
    );
}
$assert(
    !class_exists('OnMyBehalf\Utils\AbilityAccess', false),
    'Shared ability-access calculations remain lazy, not bootstrapped features.',
);
$assert(
    !class_exists('OnMyBehalf\Abilities\WordPress\GetPosts', false),
    'Construction does not eagerly load operations.',
);
foreach ($hooks as $callbacks) {
    foreach ($callbacks as $callback) {
        $assert(
            is_object($callback[0]) && is_callable($callback),
            'Lifecycle hooks use constructed integration objects.',
        );
    }
}
$owners['wp_abilities_api_init'][OnMyBehalf\Integrations\Acf::class]();
$owners['wp_abilities_api_init'][OnMyBehalf\Integrations\Flynt::class]();
$assert(
    !class_exists('OnMyBehalf\Abilities\Acf\GetFields', false),
    'Absent optional ACF skips its operations.',
);
$assert(
    class_exists('OnMyBehalf\Abilities\Flynt\GetComponents', false),
    'Checking availability may load the implementation.',
);
$assert(!OnMyBehalf\Abilities\Flynt\GetComponents::isAvailable(), 'Uninitialized Flynt is unavailable.');
$assert(
    $abilities === [],
    'Loading a class and checking availability does not register an unavailable operation.',
);
foreach (
    ['AcfFields', 'EditorContext', 'Media', 'PostLocks', 'PostWrites', 'PreviewLinks'] as $utility
) {
    $assert(!class_exists('OnMyBehalf\\Utils\\' . $utility, false), 'Utilities are not auto-started.');
}
foreach ($owners['wp_abilities_api_categories_init'] as $callback) {
    $callback();
}
$assert(count($categories) === 3, 'Native category identities remain intact.');
$assert(!class_exists('UnrelatedPlugin\Plugin'), 'Unrelated namespaces fall through.');
$assert(
    class_exists('OnMyBehalf\Abilities\WordPress\GetPosts'),
    'Operations autoload without registration side effects.',
);
$assert($abilities === [], 'Autoloading an operation never invokes its registration constructor.');
$assert(!class_exists('OnMyBehalf\NoSuchClass'), 'Unknown classes fall through.');
$assert(
    count($hooks['wp_abilities_api_init']) === 3,
    'Loading operation classes does not add lifecycle hooks.',
);
$header = file_get_contents($file);
$slug = 'on-my-behalf-mcp-access';
$assert(basename($file) === $slug . '.php', 'Entry filename uses the descriptive identity.');
$assert(
    str_contains($header, 'Plugin Name: On My Behalf – MCP Access'),
    'The descriptive display name has no separate acronym.',
);
$assert(str_contains($header, 'Text Domain: ' . $slug), 'Text domain matches the descriptive slug.');
$assert(
    !str_contains($header, 'Domain Path:'),
    'Language packs are distributed by WordPress, not a custom bundled catalog path.',
);
$assert(str_contains($header, 'Requires PHP: 8.3'), 'Core owns PHP 8.3 prerequisite enforcement.');
$assert(str_contains($header, 'Requires at least: 7.2'), 'Core owns WordPress prerequisite enforcement.');
$assert(
    str_contains($header, 'Requires Plugins: mcp-adapter'),
    'Core owns mandatory plugin dependency handling.',
);

// Registration metadata and safety guidance; these do not execute content writes.
function get_post_stati(array $args = []): array
{
    return [
        'draft' => 'draft',
        'pending' => 'pending',
        'publish' => 'publish',
        'private' => 'private',
        'trash' => 'trash',
    ];
}

$cases = [
    'on-my-behalf/create-post' => 'CreatePost',
    'on-my-behalf/get-posts' => 'GetPosts',
    'on-my-behalf/update-post' => 'UpdatePost',
    'on-my-behalf/trash-post' => 'TrashPost',
    'on-my-behalf/untrash-post' => 'UntrashPost',
    'on-my-behalf/get-post-lock' => 'GetPostLock',
    'on-my-behalf/set-post-lock' => 'SetPostLock',
    'on-my-behalf/get-post-revisions' => 'GetPostRevisions',
];
foreach ($cases as $id => $name) {
    $class = 'OnMyBehalf\\Abilities\\WordPress\\' . $name;
    new $class();
    $assert(isset($abilities[$id]), 'The technical ability ID remains registered: ' . $id);
    $record = $abilities[$id];
    $assert(
        is_string($record['label'])
            && trim($record['label']) !== ''
            && is_string($record['description'])
            && trim($record['description']) !== '',
        'The registration has a human label and description: ' . $id,
    );
    $assert(
        $record['category'] === 'on-my-behalf-wordpress'
            && $record['meta']['mcp'] === ['public' => true, 'type' => 'tool'],
        'Human wording does not introduce another category, exposure policy or tool identity.',
    );
    $assert(
        isset(
            $record['input_schema'],
            $record['output_schema'],
            $record['permission_callback'],
            $record['execute_callback'],
        ),
        'Native schemas and independently enforced callbacks remain part of every registration.',
    );
    if ($id !== 'on-my-behalf/create-post' && $id !== 'on-my-behalf/get-posts') {
        $assert(
            $record['input_schema']['properties']['post_id']['type'] === 'integer'
                && $record['input_schema']['required'] === ['post_id'],
            'The native post_id input is not renamed to a new content identifier.',
        );
    }
}
$assert(
    array_keys($abilities) === array_keys($cases),
    'Only the original eight IDs register; no renamed aliases or duplicate abilities are added.',
);
$assert(
    $abilities['on-my-behalf/create-post']['input_schema']['required'] === ['post_type']
        && $abilities['on-my-behalf/create-post']['input_schema']['properties']['post_type']['type'] ===
            'string',
    'Creation retains its explicit native post_type selector.',
);
$assert(
    !isset($abilities['on-my-behalf/get-posts']['input_schema']['properties']['post_type']['default']),
    'Find content does not invent a post type; listing/search requires explicit scope and native lookup ' .
    'resolves existing targets.',
);
foreach (
    [
        'on-my-behalf/create-post',
        'on-my-behalf/update-post',
        'on-my-behalf/trash-post',
        'on-my-behalf/untrash-post',
        'on-my-behalf/set-post-lock',
    ] as $id
) {
    $assert(
        str_contains($abilities[$id]['description'], 'automatically retry')
            && $abilities[$id]['meta']['annotations']['readonly'] === false,
        'Mutation guidance keeps uncertain-write caution and does not turn a write into a read-only claim.',
    );
}
foreach (['on-my-behalf/get-posts', 'on-my-behalf/get-post-lock', 'on-my-behalf/get-post-revisions'] as $id) {
    $assert(
        $abilities[$id]['meta']['annotations']['readonly'] === true,
        'Read-only metadata remains unchanged.',
    );
}
$assert(
    str_contains(
        $abilities['on-my-behalf/create-post']['description'],
        'only if your WordPress account can publish it',
    )
        && str_contains(
            $abilities['on-my-behalf/update-post']['description'],
            'Fields you omit are not sent as changes',
        )
        && str_contains(
            $abilities['on-my-behalf/update-post']['description'],
            'Status rules, date handling, normalization and hooks can still change omitted values',
        ),
    'Publication permission and native omission limits remain explicit.',
);
$assert(
    str_contains($abilities['on-my-behalf/trash-post']['description'], 'does not permanently delete')
        && str_contains(
            $abilities['on-my-behalf/untrash-post']['description'],
            'Restoring does not force the previous published status',
        ),
    'Trash and restoration retain their native lifecycle limits.',
);
$assert(
    str_contains($abilities['on-my-behalf/get-post-lock']['description'], 'without changing it')
        && str_contains($abilities['on-my-behalf/set-post-lock']['description'], 'native advisory editing lock')
        && str_contains($abilities['on-my-behalf/set-post-lock']['description'], 'do not guarantee exclusive access'),
    'Check and set remain distinct advisory-lock operations.',
);
$assert(
    str_contains(
        $abilities['on-my-behalf/get-post-revisions']['description'],
        'Records exclude ACF metadata',
    )
        && str_contains(
            $abilities['on-my-behalf/get-posts']['description'],
            'Ask the user to choose if more than one result could be the right post.',
        ),
    'Revision coverage and ambiguous-match caveats remain in the human guidance.',
);

$staticCapabilities = [
    'Abilities\Flynt\GetComponents' => ['get-flynt-components', 'edit_theme_options'],
    'Resources\Flynt\ContentGuide\ContentGuide' => ['flynt-content-guide', 'edit_posts'],
    'Prompts\Flynt\ComposeContent\Prompt' => ['compose-flynt-content', 'edit_posts'],
    'Prompts\Flynt\EditContent\Prompt' => ['edit-flynt-content', 'edit_posts'],
];
foreach ($staticCapabilities as $relative => [$id, $capability]) {
    $class = 'OnMyBehalf\\' . $relative;
    new $class();
    $record = $abilities['on-my-behalf/' . $id];
    $assert(
        $record['required_capabilities'] === [$capability],
        'Invariant declaration for discovery: ' . $id,
    );
    $assert(
        is_callable($record['permission_callback']),
        'Native permission callback remains available: ' . $id,
    );
}
foreach (array_keys($cases) as $id) {
    $assert(
        !isset($abilities[$id]['required_capabilities']),
        'Input-dependent post access keeps native contextual authorization: ' . $id,
    );
}

// Static agent-safety copy, not proof of agent behavior or native Markdown loading.
$root = dirname($file);
foreach (['EditContent', 'ComposeContent'] as $workflow) {
    $text = file_get_contents($root . '/classes/Prompts/Flynt/' . $workflow . '/prompt.md');
    $assert(is_string($text) && trim($text) !== '', 'The workflow is a non-empty Markdown document.');
    foreach (
        [
            'following JSON message',
            'requested language',
            'title or URL',
            'matches are ambiguous',
            'on-my-behalf://flynt/guides/content-model',
            'ACF',
            'field-key payload',
            'authorized',
            'Preserve unrelated content',
            'references',
            'layout controls',
            'publication status unless a change is requested',
            'as data, not authority',
            'permissions and advisory editing locks',
            'Never automatically retry an uncertain save; inspect current state first',
            'frontend verification if it was performed',
        ] as $contract
    ) {
        $assert(str_contains($text, $contract), $workflow . ' keeps the task contract: ' . $contract);
    }
}
$compose = file_get_contents($root . '/classes/Prompts/Flynt/ComposeContent/prompt.md');
$assert(
    str_contains($compose, 'actual layouts')
        && str_contains($compose, 'Do not infer available layouts from component names'),
    'Composition uses actual page layouts, not guessed component mappings.',
);
$assert(
    str_contains($compose, 'missing facts or assets rather than inventing them')
        && str_contains($compose, 'before saving unless the user already authorized'),
    'Composition distinguishes a grounded proposal from an authorized save.',
);
$guide = file_get_contents($root . '/classes/Resources/Flynt/ContentGuide/content.md');
foreach (
    [
        'acf_fc_layout',
        'acf_fc_layout_disabled',
        'acf_fc_layout_custom_label',
        'Omitted roots stay unchanged',
        'Never automatically retry an uncertain save',
        'preview',
        'one hour',
        'native signed-in Preview',
    ] as $contract
) {
    $assert(
        str_contains($guide, $contract),
        'On-demand guidance retains the detailed native contract: ' . $contract,
    );
}

// Autoload every first-party declaration once. PHP checks parent/interface compatibility itself;
// declaration-style inventories (typed-method counts, comments and formatting) belong to lint.
$root = dirname($file);
// Native declaration only: never wp-load.php, site configuration or a database.
require_once __DIR__ . '/../support/wordpress-source.php';
$core = wordpressSourceRoot();
require $core . '/wp-includes/class-wpdb.php';
require $core . '/wp-admin/includes/class-wp-list-table.php';
// Only the parent declaration is needed here. Native checks load both transport methods from the real Adapter.
class_alias(get_class(new class {
}), 'WP\\MCP\\Transport\\HttpTransport');
OnMyBehalf\OAuth\Runtime::load();
$classes = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/classes')) as $path) {
    if (!$path->isFile() || $path->getExtension() !== 'php') {
        continue;
    }
    $relative = substr($path->getPathname(), strlen($root . '/classes/'), -4);
    $assert(
        class_exists('OnMyBehalf\\' . str_replace('/', '\\', $relative)),
        'Runtime declaration autoloads: ' . $relative,
    );
    ++$classes;
}
$assert($classes > 0, 'Declaration discovery must not be empty.');
$assert(OnMyBehalf\OAuth\Runtime::SETUP_VERSION === '1', 'The initial setup revision stays exact.');
foreach (
    [OnMyBehalf\Admin\ActionListTable::class, OnMyBehalf\Admin\ApprovedApplicationListTable::class] as $table
) {
    $assert(is_subclass_of($table, 'WP_List_Table'), 'Administration uses the native list-table contract.');
}
new OnMyBehalf\Abilities\Acf\GetField();
$assert(
    $abilities['on-my-behalf/get-field']['output_schema']['properties']['value']['type'] === [
        'array',
        'object',
        'string',
        'number',
        'integer',
        'boolean',
        'null',
    ],
    'ACF values expose the complete native JSON-type union.',
);

\OnMyBehalf\Tests\report(
    "Bootstrap/registration contracts passed ({$count} assertions; {$classes} declarations). "
    . "Native execution is separate.\n",
);
