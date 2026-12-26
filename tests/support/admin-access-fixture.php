<?php

/** Standalone admin doubles: no WordPress installation, real database, keys or services. */

declare(strict_types=1);

use OnMyBehalf\Tests\StandaloneUser;

use function OnMyBehalf\Tests\standaloneAbility;

// phpcs:disable PSR1.Classes.ClassDeclaration -- Keep the related class doubles together, including WordPress globals.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Capture callback HTML unchanged so the tests can inspect its escaping.

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Standalone CLI only.');
}
define('ABSPATH', '/on-my-behalf-standalone-no-wordpress/');
define('AUTH_KEY', bin2hex(random_bytes(32)));
define('AUTH_SALT', bin2hex(random_bytes(32)));
define('DB_NAME', 'mock-only');
define('DB_USER', 'mock-only');
define('DB_PASSWORD', 'mock-only');
define('DB_HOST', 'mock-only');
require_once __DIR__ . '/standalone-database.php';
$GLOBALS['actor'] = 7;
$GLOBALS['admin_state'] = [
    'ready' => true,
    'ssl' => true,
    'network' => false,
    'legacy_enabled' => true,
    'read' => true,
    'manage_options' => false,
    'edit_users' => false,
    'hooks' => [],
    'meta' => [],
    'catalog' => [],
    'assets' => [],
];
$state = &$GLOBALS['admin_state'];
require_once __DIR__ . '/fixture-json.php';
require_once __DIR__ . '/standalone-user.php';
require_once __DIR__ . '/standalone-ability.php';
require_once wordpressSourceRoot() . '/wp-includes/class-wp-error.php';
require_once wordpressSourceRoot() . '/wp-includes/http.php';

function do_action(string $hook, mixed ...$args): void
{
}
class SelfServiceExposure
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public static function is_public(WP_Ability $ability): bool
    {
        return ($ability->get_meta()['mcp']['public'] ?? false) === true;
    }
}
class_alias(SelfServiceExposure::class, 'WP\MCP\Abilities\McpAbilityExposure');
class SelfServiceAdminDB extends wpdb
{
    public static array $rows = [];
    public static int $writes = 0;
    public static int $reads = 0;
    public static array $optionReads = [];
    public static int $rowReads = 0;
    public static array $unexpectedWrites = [];
    public static int $constructions = 0;
    public static bool $failWrite = false;
    public static bool $failReadBack = false;
    public static bool $failLock = false;
    public static bool $table = true;
    public static int $readBackAfter = PHP_INT_MAX;
    private array $snapshot = [];
    public function __construct(mixed ...$unused)
    {
        ++self::$constructions;
    }
    public function prepare($sql, mixed ...$args): string
    {
        return wp_json_encode([$sql, $args]);
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_var($query = null, $column = 0, $row = 0): string
    {
        ++self::$reads;
        if (
            self::$failLock
            && str_starts_with(json_decode($query, true, 512, JSON_THROW_ON_ERROR)[0], 'SELECT GET_LOCK(')
        ) {
            return '0';
        }
        return '1';
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_row($query = null, $format = OBJECT, $row = 0): mixed
    {
        ++self::$reads;
        if (self::$failReadBack && self::$writes > self::$readBackAfter) {
            throw new RuntimeException('Private read-back failure.');
        }
        [$sql, $args] = json_decode($query, true, 512, JSON_THROW_ON_ERROR);
        if (str_starts_with($sql, 'SHOW TABLE STATUS')) {
            return self::$table ? (object) ['Name' => $args[0], 'Engine' => 'InnoDB'] : null;
        }
        ++self::$rowReads;
        return self::$rows[$args[1] . ':' . $args[2]] ?? null;
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_results($query = null, $format = OBJECT): array
    {
        ++self::$reads;
        [$sql, $args] = json_decode($query, true, 512, JSON_THROW_ON_ERROR);
        if (str_starts_with($sql, 'SELECT option_name, option_value')) {
            $rows = [];
            foreach (array_slice($args, 1) as $name) {
                self::$optionReads[] = $name;
                $value = get_option($name, null);
                if ($value !== null) {
                    $rows[] = ['option_name' => $name, 'option_value' => $value];
                }
            }
            return $rows;
        }
        if (str_starts_with($sql, 'SHOW COLUMNS')) {
            $columns = [];
            foreach (
                [
                    'kind' => 'varchar(16)',
                    'id' => 'varchar(128)',
                    'expires' => 'bigint unsigned',
                    'data' => 'longtext',
                ] as $field => $type
            ) {
                $columns[] = ['Null' => 'NO', 'Field' => $field, 'Type' => $type];
            }
            return $columns;
        }
        if (str_starts_with($sql, 'SHOW INDEX')) {
            return array_map(
                static fn(int $position, string $field): array => [
                    'Key_name' => 'PRIMARY',
                    'Non_unique' => 0,
                    'Sub_part' => null,
                    'Seq_in_index' => $position,
                    'Column_name' => $field,
                ],
                [1, 2],
                ['kind', 'id'],
            );
        }
        if (str_starts_with($sql, 'SELECT kind, id, data FROM')) {
            ++self::$rowReads;
            if (!self::$table) {
                throw new RuntimeException('Missing grant table.');
            }
            return array_values(
                array_filter(self::$rows, static fn(array $row): bool => $row['kind'] === $args[1]),
            );
        }
        if (str_starts_with($sql, 'SELECT kind, id, data, expires FROM %i ORDER BY')) {
            ++self::$rowReads;
            return array_values(self::$rows);
        }
        throw new RuntimeException('Unhandled fixture query.');
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_col($query = null, $column = 0): array
    {
        ++self::$reads;
        ++self::$rowReads;
        [$sql, $args] = json_decode($query, true, 512, JSON_THROW_ON_ERROR);
        return array_column(
            array_filter(
                self::$rows,
                static fn(array $row): bool => $row['kind'] === $args[1]
                    && (!$row['expires'] || $row['expires'] > time()),
            ),
            'data',
        );
    }
    public function query($sql): int
    {
        if (!in_array($sql, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) {
            self::$unexpectedWrites[] = $sql;
            throw new RuntimeException('Unexpected SQL write.');
        }
        if ($sql === 'START TRANSACTION') {
            $this->snapshot = self::$rows;
            if (isset($GLOBALS['admin_state']['on_transaction'])) {
                $GLOBALS['admin_state']['on_transaction']();
            }
        }
        if ($sql === 'ROLLBACK') {
            self::$rows = $this->snapshot;
        }
        return 1;
    }
    public function replace($table, $record, $format = null): int|false
    {
        if ($table !== 'standalone_on_my_behalf_oauth' || $record['kind'] !== 'grant') {
            self::$unexpectedWrites[] = $table;
            throw new RuntimeException('Unexpected write target.');
        }
        ++self::$writes;
        if (self::$failWrite) {
            return false;
        }
        self::$rows[$record['kind'] . ':' . $record['id']] = $record;
        return 1;
    }
    public function hasLostConnection(): bool
    {
        return false;
    }
}
class_alias(SelfServiceAdminDB::class, 'OnMyBehalf\OAuth\Database');
$GLOBALS['wpdb'] = standaloneDatabase('standalone_', 'standalone_options');

final class AdminMcpAdapter
{
    public const VERSION = '0.7.2';
    private bool $registered = false;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the Adapter API exercised by this double.
    public function create_server(string $id): self
    {
        $this->registered = $id === \OnMyBehalf\Features\McpServer::ID;
        return $this;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the Adapter API exercised by this double.
    public function get_server(string $id): ?object
    {
        // Model readiness for admin failure probes, not the Adapter’s registered components.
        if (
            !$this->registered
            || $id !== \OnMyBehalf\Features\McpServer::ID
            || !($GLOBALS['admin_state']['managed_server_available'] ?? true)
        ) {
            return null;
        }
        return $this;
    }
}

final class AdminMcpHttpTransport
{
}

spl_autoload_register(static function (string $class): void {
    if ($class === 'WP\\MCP\\Core\\McpAdapter' && ($GLOBALS['admin_state']['adapter_available'] ?? true)) {
        class_alias(AdminMcpAdapter::class, $class);
    } elseif ($class === 'WP\\MCP\\Transport\\HttpTransport') {
        class_alias(AdminMcpHttpTransport::class, $class);
    } elseif (str_starts_with($class, 'OnMyBehalf\\')) {
        $path =
            dirname(__DIR__, 2) .
            '/classes/' .
            str_replace('\\', '/', substr($class, strlen('OnMyBehalf\\'))) .
            '.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});
// Model the normal admin lifecycle: the managed registrar runs once REST is initialized.
function rest_get_server(): void
{
    static $initialized = false;
    if (!$initialized) {
        $initialized = true;
        (new OnMyBehalf\Features\McpServer())->register(new AdminMcpAdapter());
    }
}

function wp_has_ability(string $id): bool
{
    return isset($GLOBALS['admin_state']['catalog'][$id]);
}

function get_current_user_id(): int
{
    return $GLOBALS['actor'];
}
function wp_get_current_user(): WP_User
{
    return get_userdata(get_current_user_id()) ?: new StandaloneUser(0);
}
function get_userdata(int $id): WP_User|false
{
    return in_array($id, [7, 8], true) ? new StandaloneUser($id) : false;
}
function current_user_can(string $capability, mixed ...$args): bool
{
    if ($capability === 'edit_user') {
        return in_array($args[0] ?? null, $GLOBALS['admin_state']['editable_targets'] ?? [], true);
    }
    return $GLOBALS['actor'] > 0 && ($GLOBALS['admin_state'][$capability] ?? false);
}
function user_can(int|WP_User $user, string $capability): bool
{
    return (bool) get_userdata(is_int($user) ? $user : $user->ID)
        && ($GLOBALS['admin_state'][$capability] ?? false);
}
function get_current_blog_id(): int
{
    return 1;
}
function get_user_meta(int $id, string $key, bool $single = false): mixed
{
    return $GLOBALS['admin_state']['meta'][$id][$key] ?? '';
}
function update_user_meta(int $id, string $key, mixed $value): bool
{
    $GLOBALS['admin_state']['meta'][$id][$key] = $value;
    return true;
}
function get_user_option(string $option): mixed
{
    if (isset($GLOBALS['native_per_page'][$option])) {
        return $GLOBALS['native_per_page'][$option];
    }
    return $GLOBALS['admin_state']['meta'][get_current_user_id()][$option] ?? false;
}
function get_option(string $key, mixed $default = false): mixed
{
    if (isset($GLOBALS['admin_state']['option_overrides'][$key])) {
        return $GLOBALS['admin_state']['option_overrides'][$key];
    }
    if ($key === 'on_my_behalf_oauth_setup_version') {
        return $GLOBALS['admin_state']['ready'] ? '1' : $default;
    }
    if (
        in_array($key, ['on_my_behalf_oauth_keys', 'on_my_behalf_oauth_key_fingerprint'], true)
        && $GLOBALS['admin_state']['ready']
    ) {
        static $identity;
        $identity ??= OnMyBehalf\OAuth\Runtime::generate();
        return $key === 'on_my_behalf_oauth_keys' ? $identity['bundle'] : $identity['fingerprint'];
    }
    if ($key === 'on_my_behalf_access_enabled') {
        return $GLOBALS['admin_state']['legacy_enabled'];
    }
    if ($key === 'date_format') {
        return 'Y-m-d';
    }
    if ($key === 'time_format') {
        return 'H:i';
    }
    return $default;
}
/** Reproduce the unreadable encrypted envelope observed after changing AUTH_SALT. */
function adminBundleFromOtherSalt(): string
{
    $context = 'on-my-behalf/oauth-keys/v1';
    $key = hash_hkdf(
        'sha256',
        AUTH_KEY,
        SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
        $context,
        'another-test-auth-salt-for-the-original-bundle',
    );
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $keys = OnMyBehalf\OAuth\Runtime::decode(get_option(OnMyBehalf\OAuth\Runtime::KEY_OPTION));
    $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
        wp_json_encode(['version' => 1, 'keys' => $keys]),
        $context,
        $nonce,
        $key,
    );
    return wp_json_encode(['version' => 1, 'ciphertext' => base64_encode($nonce . $ciphertext)]);
}
function wp_get_abilities(array $query = []): array
{
    $GLOBALS['admin_state']['catalog_reads'] = ($GLOBALS['admin_state']['catalog_reads'] ?? 0) + 1;
    if ($GLOBALS['admin_state']['catalog_failure'] ?? false) {
        throw new RuntimeException('Private provider failure.');
    }
    $catalog = $GLOBALS['admin_state']['catalog'];
    if (empty($query['has_required_capabilities'])) {
        return $catalog;
    }
    if ($GLOBALS['admin_state']['catalog_eligibility_failure'] ?? false) {
        throw new RuntimeException('Private provider capability check failure.');
    }
    return array_filter($catalog, static function (WP_Ability $ability): bool {
        foreach ($GLOBALS['admin_state']['required_capabilities'][$ability->get_name()] ?? [] as $capability) {
            if (!current_user_can($capability)) {
                return false;
            }
        }
        return true;
    });
}
function wp_get_ability_category(string $key): object
{
    return new class {
        // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
        public function get_label(): string
        {
            return '<Native category>';
        }
    };
}
function is_multisite(): bool
{
    return $GLOBALS['admin_state']['multisite'] ?? false;
}
function is_network_admin(): bool
{
    return $GLOBALS['admin_state']['network'];
}
function is_ssl(): bool
{
    return $GLOBALS['admin_state']['ssl'];
}
function __($text, $domain = ''): string
{
    return $text;
}
function esc_html($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}
function esc_attr($text): string
{
    return esc_html($text);
}
function esc_textarea($text): string
{
    return esc_html($text);
}
function esc_url($text): string
{
    return esc_html($text);
}
function esc_html__($text, $domain = ''): string
{
    return esc_html($text);
}
function esc_attr__($text, $domain = ''): string
{
    return esc_attr($text);
}
function esc_html_e($text, $domain = ''): void
{
    echo esc_html($text);
}
function _n(string $one, string $many, int $number, string $domain = ''): string
{
    return $number === 1 ? $one : $many;
}
function number_format_i18n(int $number): string
{
    return (string) $number;
}
function sanitize_text_field(string $value): string
{
    return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($value)));
}
function wp_slash(mixed $value): mixed
{
    return $value;
}
function wp_unslash(mixed $value): mixed
{
    return $value;
}
function wp_kses_post(string $html): string
{
    return $html;
}
function wp_date(string $format, int $time): string
{
    return gmdate($format, $time);
}
function menu_page_url(string $slug, bool $display = true): string
{
    return '';
}
function admin_url(string $path = ''): string
{
    return $GLOBALS['admin_state']['url_overrides']['authorization'] ??
        ($GLOBALS['admin_state']['base_url'] ?? 'https://site.test') . '/wp-admin/' . $path;
}
function get_edit_user_link(int $target): string
{
    return add_query_arg('user_id', $target, admin_url('user-edit.php'));
}
function is_wp_error(mixed $value): bool
{
    return $value instanceof WP_Error;
}
function rest_url(string $path = ''): string
{
    return $GLOBALS['admin_state']['url_overrides'][$path] ??
        ($GLOBALS['admin_state']['base_url'] ?? 'https://site.test') . '/wp-json/' . $path;
}
function home_url(string $path = ''): string
{
    return $GLOBALS['admin_state']['url_overrides']['issuer'] ??
        ($GLOBALS['admin_state']['base_url'] ?? 'https://site.test') . $path;
}
function untrailingslashit(string $value): string
{
    return rtrim($value, '/');
}
function add_query_arg(mixed $args, mixed $value, ?string $url = null): string
{
    if (is_array($args)) {
        $url = $value;
    } else {
        $args = [$args => $value];
    }
    [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
    [$base, $search] = array_pad(explode('?', $base, 2), 2, '');
    parse_str($search, $query);
    // Core re-encodes existing values, but callers must encode any new values before passing them in.
    array_walk_recursive($query, static function (string &$item): void {
        $item = urlencode($item);
    });
    $query = array_filter(array_replace($query, $args), static fn(mixed $item): bool => $item !== false);
    $search = preg_replace('/=(&|$)/', '$1', urldecode(http_build_query($query)));
    return $base . ($search === '' ? '' : '?' . $search) . ($fragment === null ? '' : '#' . $fragment);
}
function wp_make_link_relative(string $url): string
{
    return preg_replace('~^https?://[^/]+~', '', $url);
}
function wp_create_nonce(string $action): string
{
    return 'nonce-' . $action;
}
function wp_verify_nonce(string $nonce, string $action): bool
{
    return hash_equals(wp_create_nonce($action), $nonce);
}
function wp_nonce_field(
    string $action,
    string $name = '_wpnonce',
    bool $referer = true,
    bool $display = true,
): string {
    $html =
        '<input type="hidden" name="' .
        esc_attr($name) .
        '" value="' .
        esc_attr(wp_create_nonce($action)) .
        '">';
    if ($display) {
        echo $html;
    }
    return $html;
}
function check_admin_referer(string $action, string $field = '_wpnonce'): void
{
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The nonce double verifies the original test value without transforming it.
    if (!is_string($_POST[$field] ?? null) || !wp_verify_nonce($_POST[$field], $action)) {
        wp_die('Invalid nonce.', '', ['response' => 403]);
    }
}
function wp_unique_id(string $prefix = ''): string
{
    static $n = 0;
    return $prefix . ++$n;
}
function selected(mixed $value, mixed $expected, bool $display = true): string
{
    $html = $value === $expected ? 'selected="selected"' : '';
    if ($display) {
        echo $html;
    }
    return $html;
}
function checked(mixed $value, mixed $expected = true, bool $display = true): string
{
    $html = $value === $expected ? 'checked="checked"' : '';
    if ($display) {
        echo $html;
    }
    return $html;
}
function disabled(mixed $value, mixed $expected = true, bool $display = true): string
{
    $html = $value === $expected ? 'disabled="disabled"' : '';
    if ($display) {
        echo $html;
    }
    return $html;
}
function submit_button(
    string $label,
    string $type = 'primary',
    string $name = 'submit',
    bool $wrap = true,
    array $attrs = [],
): void {
    if ($wrap) {
        echo '<p class="submit">';
    }
    echo '<input type="submit" name="' . esc_attr($name) . '" value="' . esc_attr($label) . '"';
    foreach ($attrs as $key => $value) {
        echo ' ' . esc_attr($key) . '="' . esc_attr($value) . '"';
    }
    echo '>';
    if ($wrap) {
        echo '</p>';
    }
}
function wp_admin_notice(string $message, array $args = []): void
{
    $GLOBALS['notices'][] = $message;
    echo '<div class="notice notice-' . esc_attr($args['type'] ?? 'info') . '"';
    if (!empty($args['id'])) {
        echo ' id="' . esc_attr($args['id']) . '"';
    }
    foreach ($args['attributes'] ?? [] as $key => $value) {
        echo ' ' . esc_attr($key) . '="' . esc_attr($value) . '"';
    }
    echo '><p>' . $message . '</p></div>';
}
function add_action(string $name, mixed $callback, int $priority = 10, int $args = 1): void
{
    $GLOBALS['admin_state']['hooks'][$name][] = $callback;
}
function add_filter(string $name, mixed $callback, int $priority = 10, int $args = 1): void
{
    add_action($name, $callback, $priority, $args);
}
function apply_filters(string $name, mixed $value, mixed ...$args): mixed
{
    foreach ($GLOBALS['admin_state']['hooks'][$name] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }
    return $value;
}
function add_users_page(string $title, string $menu, string $cap, string $slug, callable $callback): string
{
    $GLOBALS['menu'] = compact('title', 'menu', 'cap', 'slug');
    $hook = current_user_can('edit_users') ? 'users_page_' . $slug : 'profile_page_' . $slug;
    // Each standalone menu/load pair starts a request; core admin.php sets this screen before load-$hook.
    set_current_screen($hook);
    return $hook;
}
function nocache_headers(): void
{
}
function plugin_basename(string $file): string
{
    return basename($file);
}
function plugins_url(string $path, string $entry): string
{
    return 'https://site.test/plugins/on-my-behalf/' . $path;
}
function wp_enqueue_style(mixed ...$args): void
{
    $GLOBALS['admin_state']['assets'][] = $args;
}
function wp_enqueue_script(mixed ...$args): void
{
    $GLOBALS['admin_state']['assets'][] = $args;
}
function wp_set_script_translations(mixed ...$args): void
{
    $GLOBALS['admin_state']['script_translations'][] = $args;
}
function set_current_screen(string $name): void
{
    setFixtureScreen($name, str_starts_with($name, 'users_page_') ? 'users.php' : 'profile.php');
}
class AdminFailure extends RuntimeException
{
    public function __construct(public int $status, string $message)
    {
        parent::__construct($message);
    }
}
class AdminRedirect extends Exception
{
    public function __construct(public string $url)
    {
        parent::__construct($url);
    }
}
function wp_die(string $message, string $title = '', array $args = []): never
{
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Capture the original WordPress stub arguments for assertions.
    throw new AdminFailure($args['response'] ?? 500, $message);
}
function wp_safe_redirect(string $url): never
{
    if ($GLOBALS['redirect_exit'] ?? false) {
        echo wp_json_encode([
            'url' => $url,
            'writes' => SelfServiceAdminDB::$writes,
            'rows' => SelfServiceAdminDB::$rows,
        ]);
        exit;
    }
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Capture the original WordPress stub arguments for assertions.
    throw new AdminRedirect($url);
}
require __DIR__ . '/standalone-admin-ui.php';
set_current_screen('profile_page_on-my-behalf-access');
$_SERVER['HTTP_HOST'] ??= 'site.test';
$_SERVER['REQUEST_URI'] ??= '/wp-admin/profile.php';
function adminSeed(string $kind, array $row): void
{
    SelfServiceAdminDB::$rows[$kind . ':' . $row['id']] = [
        'kind' => $kind,
        'id' => $row['id'],
        'data' => wp_json_encode($row),
        'expires' => $row['expires'] ?? 0,
    ];
}
// Stable approval IDs for ordering, links and form submissions across fixture processes.
const GRANT_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const GRANT_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const GRANT_C = 'cccccccccccccccccccccccccccccccccccccccccccccccc';
const FOREIGN_GRANT = 'ffffffffffffffffffffffffffffffffffffffffffffffff';

function adminGrant(string $id = GRANT_A, int $uid = 7, array $abilities = ['on-my-behalf/get-posts']): array
{
    return [
        'id' => $id,
        'user_id' => $uid,
        'client_id' => 'client-a',
        'resource' => rest_url('on-my-behalf/v1/mcp'),
        'policy' => 'self-service',
        'expires' => 0,
        'revoked' => false,
        'abilities' => $abilities,
    ];
}
adminSeed('client', [
    'id' => 'client-a',
    'name' => 'Editorial <Studio>',
    'revoked' => false,
    'confidential' => false,
    'secret_hash' => '',
    'redirects' => ['https://app.test/callback'],
    'owner_id' => 7,
]);
adminSeed('grant', adminGrant());
adminSeed('grant', adminGrant(GRANT_B, 7, ['on-my-behalf/update-post']));
adminSeed('grant', adminGrant(FOREIGN_GRANT, 8));
$state['catalog'] = [
    standaloneAbility('on-my-behalf/get-posts', ['label' => 'Get <posts>']),
    standaloneAbility('on-my-behalf/update-post'),
    standaloneAbility('on-my-behalf/get-post-lock', ['meta' => ['mcp' => ['public' => false]]]),
    standaloneAbility('on-my-behalf/flynt-content-guide', [
        'meta' => ['mcp' => ['public' => true, 'type' => 'prompt']],
    ]),
    standaloneAbility('wp/get-site-info'),
    standaloneAbility('vendor/legacy-tool'),
    standaloneAbility('on-my-behalf/get-flynt-components'),
];
$state['meta'][7]['_on_my_behalf_access_1'] = ['enabled' => false, 'abilities' => []];
