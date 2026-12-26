<?php

/** Standalone real-League protocol tests with simulated WordPress storage; no site is loaded or changed. */

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration -- Keep the related class doubles together, including WordPress globals.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close process pipes opened by the CLI test.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep original assertion diagnostics and captured values in the CLI test.

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/fixture-json.php';
require_once __DIR__ . '/../support/assertions.php';
use OnMyBehalf\OAuth\{AccessTokenKey, Server, Store, Runtime, Repository, User, Validator, Registration, Setup};
use OnMyBehalf\Tests\StandaloneUser;
use OnMyBehalf\Tests\RequestBodyProbe;
use OnMyBehalf\OAuth\Vendor\Nyholm\Psr7\{ServerRequest, Response};
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Exception\{
    OAuthServerException,
    UniqueTokenIdentifierConstraintViolationException,
};
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\{AccessTokenEntityInterface, ClientEntityInterface};
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Grant\RefreshTokenGrant;

use function OnMyBehalf\Tests\standaloneAbility;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Standalone CLI only.');
}
$credentialCase = $argv[1] ?? '';
if (
    !in_array(
        $credentialCase,
        [
            '',
            'missing-auth-key',
            'missing-auth-salt',
            'short-auth-key',
            'invalid-auth-salt',
            'changed-auth-key',
            'changed-auth-salt',
        ],
        true,
    )
) {
    throw new RuntimeException('Unknown standalone credential case.');
}
$directory = sys_get_temp_dir() . '/on-my-behalf-oauth-test-' . bin2hex(random_bytes(6));
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the private CLI fixture directories.
mkdir($directory, 0700);
mkdir($directory . '/web', 0700);
// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
define('ABSPATH', $directory . '/web/');
require __DIR__ . '/../support/oauth-options-fixture.php';
require_once __DIR__ . '/../support/standalone-user.php';
require_once __DIR__ . '/../support/standalone-ability.php';
require_once wordpressSourceRoot() . '/wp-includes/http.php';
$coreRest = wordpressSourceRoot() . '/wp-includes/rest-api';
require_once dirname($coreRest) . '/class-wp-http-response.php';
require_once $coreRest . '/class-wp-rest-response.php';
require_once __DIR__ . '/../support/request-body-probe.php';
define('DB_NAME', 'mock-only');
define('DB_USER', 'mock-only');
define('DB_PASSWORD', 'mock-only');
define('DB_HOST', 'mock-only');
// Retired site constants must not trigger file access, imports or provisioning branches.
define('ON_MY_BEHALF_OAUTH_KEY_DIR', $directory . '/nonexistent-retired-key-directory');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
const OAUTH_READ = 'on-my-behalf/get-posts';
const OAUTH_WRITE = 'on-my-behalf/update-post';
const OAUTH_OFFPAGE = 'on-my-behalf/get-media';
const OAUTH_RESTRICTED = 'on-my-behalf/get-layout';
function wp_salt($scheme)
{
    return 'standalone-test-salt-not-a-site-credential';
}
function dbDelta($sql)
{
    $GLOBALS['oauth_test_db']->query($sql);
}
function wp_unslash($value)
{
    return $value;
}
function wp_slash($value)
{
    return $value;
}
function sanitize_text_field($value)
{
    return trim(wp_strip_all_tags($value));
}
function wp_make_link_relative($url)
{
    return preg_replace('|^https?://[^/]+|', '', $url);
}
require __DIR__ . '/../support/standalone-admin-ui.php';
$_GET = [];
$_REQUEST = [];
$_SERVER['HTTP_HOST'] ??= 'example.test';
$_SERVER['REQUEST_URI'] ??= '/wp-admin/profile.php';
setFixtureScreen('profile_page_on-my-behalf-access', 'profile.php');
function wp_delete_file($path)
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Manage local files in the disposable CLI test directory.
    unlink($path);
}
function rest_url($path)
{
    $GLOBALS['resource_url_calls'] = ($GLOBALS['resource_url_calls'] ?? 0) + 1;
    return $GLOBALS['server_url_overrides'][$path] ??
        ($GLOBALS['server_base'] ?? 'https://example.test') . '/wp-json/' . $path;
}
function home_url($path)
{
    return $GLOBALS['server_url_overrides']['issuer'] ??
        ($GLOBALS['server_base'] ?? 'https://example.test') . $path;
}
function untrailingslashit($value)
{
    return rtrim($value, '/');
}
function get_current_blog_id()
{
    return 1;
}
function get_option($name, $default = null)
{
    if ($name === 'on_my_behalf_access_enabled') {
        return $GLOBALS['enabled'];
    }
    if (array_key_exists($name, $GLOBALS['cached_option_overrides'] ?? [])) {
        return $GLOBALS['cached_option_overrides'][$name];
    }
    return $GLOBALS['test_options'][$name] ?? $default;
}
function get_userdata($id)
{
    return in_array($id, [7, 8], true) ? new StandaloneUser($id, '<Account name>', 'synthetic-reader') : false;
}
function current_user_can($capability, ...$args)
{
    return $GLOBALS['admin_caps'][$capability] ?? false;
}
function user_can($id, $capability)
{
    if ($id instanceof WP_User) {
        $id = $id->ID;
    }
    if (isset($GLOBALS['user_can_observer'])) {
        $GLOBALS['user_can_observer']($id, $capability);
    }
    return (bool) get_userdata($id) && ($GLOBALS['admin_caps'][$capability] ?? false);
}
function wp_next_scheduled($hook)
{
    return $GLOBALS['oauth_cleanup_scheduled'] ?? false;
}
function wp_schedule_event($timestamp, $recurrence, $hook)
{
    $GLOBALS['oauth_cleanup_scheduled'] = $timestamp;
    return true;
}
function is_ssl()
{
    return $GLOBALS['ssl'] ?? true;
}
function is_network_admin(): bool
{
    return false;
}
function admin_url($path)
{
    return $GLOBALS['server_url_overrides']['authorization'] ??
        ($GLOBALS['server_base'] ?? 'https://example.test') . '/wp-admin/' . $path;
}
function get_edit_user_link($id)
{
    return admin_url('user-edit.php?user_id=' . $id);
}
function add_query_arg($args, $value, $url = null)
{
    if (is_array($args)) {
        $url = $value;
    } else {
        $args = [$args => $value];
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
}
function esc_html($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function esc_attr($value)
{
    return esc_html($value);
}
function esc_attr__($value, $domain)
{
    return esc_attr($value);
}
function esc_url($value)
{
    return esc_attr($value);
}
function wp_kses_post($html)
{
    return $html;
}
function esc_html__($value, $domain)
{
    return esc_html($value);
}
function esc_html_e($value, $domain)
{
    echo esc_html($value);
}
function _n($single, $plural, $count, $domain = 'default')
{
    return $count === 1 ? $single : $plural;
}
function number_format_i18n($value)
{
    return (string) $value;
}
function wp_date($format, $time)
{
    return gmdate('Y-m-d', $time);
}
function wp_unique_id($prefix)
{
    static $id = 0;
    return $prefix . ++$id;
}
function wp_get_ability_category($slug)
{
    return null;
}
function oauthTestAbility(string $name, array $capabilities = []): WP_Ability
{
    return standaloneAbility($name, [
        'label' => 'Action ' . $name,
        'description' => 'Complete native description.',
        'category' => 'content',
        'required_capabilities' => $capabilities,
    ]);
}
function wp_get_abilities(array $args = [])
{
    $GLOBALS['ability_catalog_reads'] = ($GLOBALS['ability_catalog_reads'] ?? 0) + 1;
    if ($GLOBALS['ability_catalog_failure'] ?? false) {
        throw new RuntimeException('Standalone provider catalog failure.');
    }
    $abilities = [];
    foreach ($GLOBALS['abilities'] ?? [] as $ability) {
        if (
            !empty($args['has_required_capabilities'])
            && array_filter($ability->get_required_capabilities(), static fn($cap) => !current_user_can($cap))
        ) {
            continue;
        }
        $abilities[$ability->get_name()] = $ability;
    }
    return $abilities;
}
class OAuthTestExposure
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public static function is_public(WP_Ability $ability): bool
    {
        return true;
    }
}
class_alias(OAuthTestExposure::class, 'WP\\MCP\\Abilities\\McpAbilityExposure');
function checked($checked, $current = true, $echo = true)
{
    $html = $checked === $current ? 'checked="checked"' : '';
    if ($echo) {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Capture rendered fixture markup without changing it.
        echo $html;
    }
    return $html;
}
function wp_create_nonce($action)
{
    return 'valid-' . $action;
}
function wp_nonce_field($action, $name = '_wpnonce')
{
    echo '<input type="hidden" name="' .
        esc_attr($name) .
        '" value="' .
        esc_attr(wp_create_nonce($action)) .
        '">';
}
function submit_button($text, $type = 'primary', $name = 'submit', $wrap = true, $attrs = [])
{
    echo '<button type="submit" name="' . esc_attr($name) . '"';
    foreach ($attrs as $key => $value) {
        echo ' ' . esc_attr($key) . '="' . esc_attr($value) . '"';
    }
    echo '>' . esc_html($text) . '</button>';
}
function wp_verify_nonce($nonce, $action)
{
    return $nonce === wp_create_nonce($action);
}
function check_admin_referer($action, $name = '_wpnonce')
{
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The nonce double verifies the original test value without transforming it.
    if (!is_string($_POST[$name] ?? null) || !wp_verify_nonce($_POST[$name], $action)) {
        wp_die('Invalid nonce.', '', ['response' => 403]);
    }
}
class OAuthAdminFailure extends RuntimeException
{
    public function __construct(public int $status)
    {
        parent::__construct('Native connection update denied.');
    }
}
class OAuthAdminRedirect extends RuntimeException
{
    public function __construct(public string $url)
    {
        parent::__construct('Native profile redirect.');
    }
}
function wp_die($message, $title = '', $args = [])
{
    throw new OAuthAdminFailure($args['response'] ?? 500);
}
function wp_safe_redirect($url)
{
    throw new OAuthAdminRedirect($url);
}
function wp_is_json_media_type(string $type): bool
{
    // The fixture only sends the registration endpoint's exact MIME type.
    return $type === 'application/json';
}
function nocache_headers()
{
}
function language_attributes()
{
    echo 'lang="en"';
}
function wp_enqueue_style(...$args)
{
}
function wp_enqueue_script(...$args)
{
}
function wp_set_script_translations(...$args)
{
}
function plugins_url($path, $entry)
{
    return 'https://package.test/' . $path;
}
function wp_print_styles($styles)
{
}
function sanitize_html_class($class, $fallback = '')
{
    return $class;
}
function get_user_option($key)
{
    return $key === 'admin_color' ? 'modern' : false;
}
function get_bloginfo($key)
{
    return 'Synthetic example website';
}
function wp_get_current_user()
{
    return get_userdata(get_current_user_id());
}
function wp_admin_notice($message, $args = [])
{
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Capture rendered fixture markup without changing it.
    echo '<div class="notice">' . $message . '</div>';
}
function is_user_logged_in()
{
    return $GLOBALS['logged_in'] ?? true;
}
function wp_get_session_token()
{
    return 'standalone-native-session';
}
function wp_redirect($url, $status = 302, $by = '')
{
    if (str_contains($url, 'view=consent')) {
        throw new OAuthAdminRedirect($url);
    }
    $GLOBALS['consent_redirect'] = $url;
    // Intercept only after the transaction committed; authorize's bounded error handler prevents exit.
    throw new RuntimeException('Standalone redirect intercepted after committed consent.');
}
$GLOBALS['admin_caps'] = ['read' => true, 'manage_options' => true];
function get_user_meta($id, $key, $single)
{
    return ['enabled' => $GLOBALS['eligible'], 'abilities' => ['test/read']];
}
$GLOBALS['enabled'] = true;
$GLOBALS['eligible'] = true;
require __DIR__ . '/../support/oauth-memory-database.php';
if ($credentialCase === '' && getenv('ON_MY_BEHALF_OAUTH_TEST_SOCKET')) {
    require __DIR__ . '/../support/oauth-database.php';
    $GLOBALS['oauth_test_db'] = new OAuthNativeDB(getenv('ON_MY_BEHALF_OAUTH_TEST_SOCKET'));
} else {
    $GLOBALS['oauth_test_db'] = new OAuthTestDB();
}
spl_autoload_register(function ($name) {
    if (str_starts_with($name, 'OnMyBehalf\\')) {
        $path =
            dirname(__DIR__, 2) .
            '/classes/' .
            str_replace('\\', '/', substr($name, strlen('OnMyBehalf\\'))) .
            '.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});
function assertSetupRejected(string $message): void
{
    $checked = Setup::check();
    verify(is_wp_error($checked) || is_wp_error(Setup::initialize($checked['binding'])), $message);
}
$count = 0;
function verify($condition, $message)
{
    global $count;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$count;
}
function denied(callable $work, string $message, string $type = OAuthServerException::class): void
{
    rejectedAs($work, $type, $message);
}
function rejectedAs(callable $work, string $type, string $message): void
{
    try {
        $work();
    } catch (Throwable $error) {
        verify($error instanceof $type, $message . ' (got ' . $error::class . ')');
        return;
    }
    throw new RuntimeException($message);
}
try {
    verify(
        !class_exists('OnMyBehalf\\OAuth\\Vendor\\League\\OAuth2\\Server\\AuthorizationServer', false),
        'Server autoload is safe',
    );
    Runtime::load();
    verify(!interface_exists('Psr\\Http\\Message\\ServerRequestInterface', false), 'No global PSR alias');
    verify(!class_exists('League\\OAuth2\\Server\\AuthorizationServer', false), 'No global League alias');
    $store = new Store($GLOBALS['oauth_test_db']);
    verify(
        !function_exists('wp_get_secret')
            && !function_exists('wp_set_secret')
            && !class_exists('WP_Secret', false),
        'OAuth runs without declaring or loading any Secrets API.',
    );
    if ($credentialCase !== '') {
        $GLOBALS['test_options'] = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
        $before = $GLOBALS['test_options'];
        if ($before !== []) {
            denied(
                fn() => Runtime::keys(),
                'Credential reads also reject changed wrapping material',
                RuntimeException::class,
            );
        }
        $checked = Setup::check();
        verify(
            is_array($checked) && is_wp_error(Setup::initialize($checked['binding'])),
            'Unavailable or changed authentication material cannot provision replacement OAuth credentials',
        );
        verify(
            $GLOBALS['test_options'] === $before
                && $GLOBALS['oauth_test_db']->rows === []
                && $GLOBALS['option_writes'] === [],
            'Unavailable or changed wrapping material never rewrites keys, fingerprints or approvals.',
        );
        echo "Credential configuration refusal passed.\n";
        return;
    }
    $configurationCase = static function (string $case, array $options = []): void {
        $process = proc_open(
            [PHP_BINARY, __FILE__, $case],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot run the isolated credential-configuration case.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the pipe opened by the standalone CLI test process.
        fwrite($pipes[0], wp_json_encode($options));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        verify(
            proc_close($process) === 0
                && trim($output) === 'Credential configuration refusal passed.'
                && $error === '',
            'Credential-configuration boundary passes in a fresh process: ' . $case,
        );
    };
    foreach (['missing-auth-key', 'missing-auth-salt', 'short-auth-key', 'invalid-auth-salt'] as $case) {
        $configurationCase($case);
    }
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $native = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = new class (DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends wpdb {
        };
        try {
            denied(
                fn() => new Store(),
                'Unsupported global database routing is rejected before making a connection',
                RuntimeException::class,
            );
        } finally {
            $GLOBALS['wpdb'] = $native;
        }
        denied(
            fn() => $store->install(),
            'Unserialized schema creation is rejected',
            RuntimeException::class,
        );
        verify($GLOBALS['oauth_test_db']->schemaQueries === 0, 'Rejected schema paths send no DDL');
    } else {
        $store->serialized(fn() => $store->install());
    }
    verify($store->hasTable(), 'Read-only metadata recognizes existing connection storage');
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $GLOBALS['oauth_test_db']->tablePresent = false;
        verify(
            !$store->hasTable() && $GLOBALS['oauth_test_db']->rows === [],
            'Missing storage is distinguished without creating a table or records',
        );
        $GLOBALS['oauth_test_db']->metadataFailure = true;
        denied(
            fn() => $store->hasTable(),
            'Metadata read failure is not mistaken for missing storage',
            RuntimeException::class,
        );
        $GLOBALS['oauth_test_db']->metadataFailure = false;
        $GLOBALS['oauth_test_db']->tablePresent = true;
        $store->hasTable();
    }
    denied(fn() => Runtime::keys(), 'Reads never provision missing OAuth keys', RuntimeException::class);
    verify(
        $GLOBALS['test_options'] === [],
        'Dependency loading and missing-key reads never provision options or security material',
    );
    $checked = Setup::check();
    verify(
        is_array($checked) && Setup::initialize($checked['binding']) === true,
        'Deliberate setup publishes a verified identity.',
    );
    $keys = Runtime::keys($store);
    $savedOptions = $GLOBALS['test_options'];
    verify(
        Runtime::keys() === $keys
            && array_keys($keys) === ['signing', 'encryption']
            && preg_match('/^[a-f0-9]{64}$/D', $keys['signing']) === 1,
        'Encrypted credentials round-trip a 256-bit signing secret and a separate encryption key',
    );
    verify(
        array_values(
            array_filter(
                $GLOBALS['option_writes'],
                static fn(array $write): bool => $write[0] !== Runtime::SETUP_OPTION,
            ),
        ) === [[Runtime::KEY_OPTION, 'off'], [Runtime::FINGERPRINT_OPTION, 'off']],
        'Credential identity is written insert-only without option autoloading',
    );
    Setup::activate();
    verify(
        Runtime::keys($store) === $keys && $GLOBALS['test_options'] === $savedOptions,
        'Re-enable never rotates keys or rewrites the credential bundle',
    );
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        verify(
            array_column($GLOBALS['cache_invalidations'], 2) === [false, false, false, false, false],
            'Credential cache invalidation happens only after the provisioning transaction ends',
        );
    }
    if ($GLOBALS['oauth_test_db'] instanceof OAuthNativeDB) {
        $db = $GLOBALS['oauth_test_db'];
        $before = $db->writes;
        $store->hasTable();
        $store->keyedGrants();
        $store->transaction(static fn() => null);
        verify(
            $db->writes === $before,
            'The PDO-backed counter excludes actual metadata and read-only transactions.',
        );
        $expiredId = str_repeat('f', 80);
        $expires = time() - 60;
        $record = [
            'grant_id' => str_repeat('a', 48),
            'used' => true,
            'expires' => $expires,
            'identity' => Runtime::identity($store),
        ];
        $store->transaction(static fn() => $store->put('refresh', $expiredId, $record, $expires));
        verify(
            $store->hasRecord('refresh', $expiredId)
                && $store->get('refresh', $expiredId) === null
                && $db->writes === $before + 1,
            'The PDO-backed authority table distinguishes physical retention from credential expiry.',
        );
        $store->cleanup();
        verify(
            !$store->hasRecord('refresh', $expiredId) && $db->writes === $before + 2,
            'The PDO-backed counter sees the exact owned cleanup DELETE.',
        );
        rejectedAs(
            static function () use ($store): void {
                $store->transaction(static function () use ($store): void {
                    $store->put('unknown', 'rollback-probe', ['write' => true]);
                    throw new RuntimeException('Owned rollback probe.');
                });
            },
            RuntimeException::class,
            'The PDO-backed store rejects and rolls back a real SQL write.',
        );
        verify(
            !$store->hasRecord('unknown', 'rollback-probe') && $db->writes === $before + 3,
            'The PDO-backed counter records an attempted write even after rollback.',
        );
    }
    $configurationCase('changed-auth-key', $savedOptions);
    $configurationCase('changed-auth-salt', $savedOptions);
    verify(
        !str_contains(serialize($savedOptions), $keys['signing'])
            && !str_contains(serialize($savedOptions), hex2bin($keys['signing']))
            && !str_contains(serialize($savedOptions), $keys['encryption']),
        'Database options contain no plaintext OAuth secrets',
    );
    verify(
        glob($directory . '/web/*') === [] && count(glob($directory . '/*')) === 1,
        'OAuth provisioning creates no runtime files or key directories',
    );
    $corruptBundle = json_decode($savedOptions['on_my_behalf_oauth_keys'], true, 8, JSON_THROW_ON_ERROR);
    $corruptBundle['ciphertext'] = base64_encode(random_bytes(128));
    $GLOBALS['test_options']['on_my_behalf_oauth_keys'] = wp_json_encode($corruptBundle);
    $corrupt = $GLOBALS['test_options'];
    assertSetupRejected('Corrupt encrypted credentials are not replaced on enable');
    verify($GLOBALS['test_options'] === $corrupt, 'Failed decryption does not overwrite the credentials');
    $GLOBALS['test_options'] = $savedOptions;
    $unsupportedBundle = json_decode($savedOptions['on_my_behalf_oauth_keys'], true, 8, JSON_THROW_ON_ERROR);
    $unsupportedBundle['version'] = 2;
    $GLOBALS['test_options']['on_my_behalf_oauth_keys'] = wp_json_encode($unsupportedBundle);
    denied(
        fn() => Runtime::keys(),
        'Unsupported encrypted credential versions fail closed',
        RuntimeException::class,
    );
    $GLOBALS['test_options'] = $savedOptions;
    unset($GLOBALS['test_options']['on_my_behalf_oauth_keys']);
    assertSetupRejected('Missing previously provisioned credentials cannot be silently regenerated');
    verify(
        !isset($GLOBALS['test_options']['on_my_behalf_oauth_keys']),
        'Missing-key failure leaves storage unchanged',
    );
    $GLOBALS['test_options'] = $savedOptions;
    $wrappingKey = hash_hkdf(
        'sha256',
        AUTH_KEY,
        SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
        'on-my-behalf/oauth-keys/v1',
        AUTH_SALT,
    );
    $wrap = static function (string $plaintext) use ($wrappingKey): string {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            'on-my-behalf/oauth-keys/v1',
            $nonce,
            $wrappingKey,
        );
        return wp_json_encode(['version' => 1, 'ciphertext' => base64_encode($nonce . $ciphertext)]);
    };
    $malformedEnvelopes = [
        ['{', JsonException::class],
        [wp_json_encode(['version' => 1, 'ciphertext' => []]), RuntimeException::class],
        [wp_json_encode(['version' => 1, 'ciphertext' => '%%%']), RuntimeException::class],
        [
            wp_json_encode(['version' => 1, 'ciphertext' => base64_encode(str_repeat('x', 24))]),
            RuntimeException::class,
        ],
        [str_repeat('x', 65537), RuntimeException::class],
    ];
    $invalidSigningKeys = [];
    foreach ([3, str_repeat('a', 63), str_repeat('a', 65), str_repeat('x', 64), $keys['signing'] . "\n"] as $bad) {
        $invalidSigningKeys[] = [
            wp_json_encode(['version' => 1, 'keys' => array_replace($keys, ['signing' => $bad])]),
            RuntimeException::class,
        ];
    }
    foreach (
        [
            [wp_json_encode(['version' => 2, 'keys' => $keys]), RuntimeException::class],
            [wp_json_encode(['version' => 1, 'keys' => []]), RuntimeException::class],
            [wp_json_encode(['version' => 1, 'keys' => $keys + ['extra' => 'unexpected']]), RuntimeException::class],
            ...$invalidSigningKeys,
            [
                wp_json_encode([
                    'version' => 1,
                    'keys' => array_replace($keys, ['encryption' => str_repeat('x', 16385)]),
                ]),
                RuntimeException::class,
            ],
            ['{', JsonException::class],
            [str_repeat('x', 32769), RuntimeException::class],
        ] as [$plaintext, $exception]
    ) {
        $malformedEnvelopes[] = [$wrap($plaintext), $exception];
    }
    foreach ($malformedEnvelopes as [$encoded, $exception]) {
        $GLOBALS['test_options'] = $savedOptions;
        denied(fn() => Runtime::decode($encoded), 'Malformed bundle rejected before fingerprint checks', $exception);
        $GLOBALS['test_options']['on_my_behalf_oauth_keys'] = $encoded;
        $before = $GLOBALS['test_options'];
        $writes = $GLOBALS['option_writes'];
        denied(
            fn() => Runtime::keys(),
            'Malformed encrypted or decrypted credential records fail closed on a read',
            $exception,
        );
        assertSetupRejected('Explicit provisioning cannot replace malformed credential records');
        verify(
            $GLOBALS['test_options'] === $before && $GLOBALS['option_writes'] === $writes,
            'Rejected credential record shapes and sizes leave original persisted data untouched',
        );
    }
    foreach (
        [
            'signing' => bin2hex(random_bytes(32)),
            'encryption' => OnMyBehalf\OAuth\Vendor\Defuse\Crypto\Key::createNewRandomKey()->saveToAsciiSafeString(),
        ] as $name => $replacement
    ) {
        $changedKeys = array_replace($keys, [$name => $replacement]);
        $bundle = $wrap(wp_json_encode(['version' => 1, 'keys' => $changedKeys]));
        verify(Runtime::decode($bundle) === $changedKeys, "The replacement $name key is valid.");
        $GLOBALS['test_options'] = array_replace($savedOptions, [Runtime::KEY_OPTION => $bundle]);
        $changedOptions = $GLOBALS['test_options'];
        denied(
            fn() => Runtime::keys(),
            "Changing only the $name key fails fingerprint validation",
            RuntimeException::class,
        );
        assertSetupRejected("Provisioning cannot adopt a changed $name key");
        verify(
            $GLOBALS['test_options'] === $changedOptions,
            'Changed keys and original fingerprint remain untouched on rejection',
        );
    }
    $GLOBALS['test_options'] = $savedOptions;
    $GLOBALS['cached_option_overrides'] = [
        'on_my_behalf_oauth_keys' => null,
        'on_my_behalf_oauth_key_fingerprint' => null,
    ];
    verify(
        get_option('on_my_behalf_oauth_keys') === null
            && get_option('on_my_behalf_oauth_key_fingerprint') === null,
        'The stale option-cache control really hides both original identity records',
    );
    $writes = $GLOBALS['option_writes'];
    verify(
        Runtime::keys($store) === $keys
            && $GLOBALS['test_options'] === $savedOptions
            && $GLOBALS['option_writes'] === $writes,
        'Uncached credential reads preserve the original identity despite stale option-cache misses',
    );
    unset($GLOBALS['cached_option_overrides']);
    denied(
        fn() => $store->insertKeyOption('on_my_behalf_oauth_keys', 'replacement'),
        'Credential inserts require the setup advisory lock',
        RuntimeException::class,
    );
    $duplicate = $store->transaction(
        fn() => $store->insertKeyOption('on_my_behalf_oauth_keys', 'replacement'),
    );
    verify(
        $duplicate === false && $GLOBALS['test_options'] === $savedOptions,
        'Insert-only credential SQL cannot overwrite an existing original bundle',
    );
    $GLOBALS['key_read_failure'] = true;
    assertSetupRejected('A credential database read error is never mistaken for absent keys');
    verify(
        $GLOBALS['test_options'] === $savedOptions,
        'Credential read failure does not alter original identity',
    );
    unset($GLOBALS['key_read_failure']);
    $emptyName = 'on_my_behalf_oauth_key_fingerprint';
    $GLOBALS['test_options'] = [$emptyName => ''];
    $emptyEvidence = $GLOBALS['test_options'];
    verify($store->readKeyOption($emptyName) === '', 'An empty option is distinguished from a missing row.');
    assertSetupRejected('Empty retained identity evidence cannot authorize fresh provisioning');
    verify(
        $GLOBALS['test_options'] === $emptyEvidence,
        'Empty retained evidence is preserved without inserting a replacement key bundle',
    );
    $GLOBALS['test_options'] = $savedOptions;
    denied(fn() => $store->put('client', 'bad', []), 'Writes require serialization', RuntimeException::class);
    $metadata = Registration::metadata([
        'client_name' => 'Unverified app',
        'redirect_uris' => ['https://client.test/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
    ]);
    verify(
        $metadata['token_endpoint_auth_method'] === 'none',
        'Automatic registration defaults to a public client',
    );
    foreach (['http://127.0.0.1:1234/cb', 'http://[::1]:1234/cb', 'https://client.test/callback'] as $uri) {
        verify(
            Registration::metadata(['redirect_uris' => [$uri]])['redirect_uris'] === [$uri],
            'Exact HTTPS or literal loopback redirect accepted',
        );
    }
    foreach (
        [
            'http://client.test/cb',
            'http://localhost/cb',
            'https://client.test/cb#x',
            'https://user:pass@client.test/cb',
            'javascript:alert(1)',
            "https://client.test/\ncb",
        ] as $uri
    ) {
        denied(
            fn() => Registration::metadata(['redirect_uris' => [$uri]]),
            'Unsafe registration redirect rejected',
            InvalidArgumentException::class,
        );
    }
    foreach (
        [
            ['client_name' => null],
            ['client_name' => []],
            ['client_name' => "bad\nname"],
            ['redirect_uris' => []],
            ['redirect_uris' => ['key' => 'https://client.test/cb']],
            ['redirect_uris' => [123]],
            ['redirect_uris' => array_fill(0, 11, 'https://client.test/cb')],
            ['redirect_uris' => ['https://client.test/cb', 'https://client.test/cb']],
            ['token_endpoint_auth_method' => 'client_secret_basic'],
            ['scope' => 'admin'],
            ['response_types' => ['token']],
            ['grant_types' => ['password']],
            ['grant_types' => ['refresh_token']],
            ['grant_types' => [['authorization_code']]],
            ['grant_types' => ['authorization_code', 'authorization_code']],
        ] as $bad
    ) {
        denied(
            fn() => Registration::metadata(
                array_replace(['redirect_uris' => ['https://client.test/cb']], $bad),
            ),
            'Malformed or unsupported registration rejected',
            InvalidArgumentException::class,
        );
    }
    verify(
        OnMyBehalf\Admin\Consent::consentPolicy(
            'https://client.test:8443/callback?next=https://other.test/',
        ) === "frame-ancestors 'none'; base-uri 'none'; form-action 'self' https://client.test:8443",
        'Consent CSP allows only the parsed callback origin, not query data',
    );
    verify(
        OnMyBehalf\Admin\Consent::consentPolicy('http://[::1]:1234/callback') ===
            "frame-ancestors 'none'; base-uri 'none'; form-action 'self' http://[::1]:1234",
        'Consent CSP preserves literal IPv6 and its port',
    );
    verify(
        OnMyBehalf\Admin\Consent::consentPolicy('https://client.test/callback') ===
            "frame-ancestors 'none'; base-uri 'none'; form-action 'self' https://client.test",
        'Consent CSP retains frame/base restrictions without a broad wildcard',
    );
    foreach (["https://client.test/\r\nform-action *", 'https://user:pass@client.test/callback'] as $uri) {
        denied(
            fn() => OnMyBehalf\Admin\Consent::consentPolicy($uri),
            'Invalid redirect cannot inject a CSP header',
            InvalidArgumentException::class,
        );
    }
    verify(
        !isset(
            Registration::metadata([
                'redirect_uris' => ['https://client.test/cb'],
                'jwks_uri' => 'http://169.254.169.254/',
            ])['jwks_uri'],
        ),
        'Unrecognized remote metadata is ignored, not fetched',
    );
    $registered = Registration::create($store, $metadata, '192.0.2.1');
    $registeredRow = $store->get('client', $registered['client_id']);
    verify(
        $registeredRow['dynamic']
            && !$registeredRow['confidential']
            && $registeredRow['secret_hash'] === ''
            && $registeredRow['expires'] > time(),
        'Automatic registration expires and contains no credential or user grant',
    );
    verify(
        count($store->rows('grant')) === 0 && !isset($registered['client_secret']),
        'Registration alone creates no account approval or client secret',
    );
    $codeOnly = Registration::create(
        $store,
        Registration::metadata(['redirect_uris' => ['https://client.test/cb']]),
        '192.0.2.1',
    );
    $registrationRepo = new Repository($store);
    verify(
        !$registrationRepo->validateClient($codeOnly['client_id'], null, 'refresh_token'),
        'Registered grant restrictions enforced by repository',
    );
    verify(
        !$registrationRepo->getClientEntity($codeOnly['client_id'])->supportsGrantType('refresh_token'),
        'Registered grant restrictions enforced by League entity',
    );
    $store->transaction(fn() => $store->put('client', 'expired-registration', $registeredRow, time() - 1));
    verify(
        $registrationRepo->getClientEntity('expired-registration') === null,
        'Expired unused registration cannot authorize',
    );
    $expired = time() - 60;
    $temporary = str_repeat('6', 48);
    $prior = str_repeat('7', 48);
    $adopted = str_repeat('8', 48);
    $rate = 'peer-' . str_repeat('9', 64);
    $wrongRate = 'peer-' . str_repeat('a', 64);
    $store->transaction(static function () use (
        $store,
        $registeredRow,
        $expired,
        $temporary,
        $prior,
        $adopted,
        $rate,
        $wrongRate,
    ): void {
        $base = array_replace($registeredRow, ['expires' => $expired]);
        $store->put('client', $temporary, array_replace($base, ['id' => $temporary]), $expired);
        $store->put('client', $prior, array_replace($base, [
            'id' => $prior,
            'identity' => str_repeat('b', 64),
        ]), $expired);
        $store->put('client', $adopted, array_replace($base, ['id' => $adopted, 'expires' => 0]));
        $row = ['count' => 1, 'expires' => $expired, 'identity' => $registeredRow['identity']];
        $store->put('registration', $rate, $row, $expired);
        $store->put('registration', $wrongRate, array_replace($row, ['expires' => 0]), $expired);
    });
    $store->cleanup();
    verify(
        !$store->hasRecord('client', $temporary) && !$store->hasRecord('registration', $rate),
        'Cleanup deletes provably expired current-identity registration and rate records.',
    );
    verify(
        $store->hasRecord('client', $prior) && $store->hasRecord('client', 'expired-registration')
            && $store->get('client', $adopted)['expires'] === 0
            && $store->get('client', $registered['client_id']) === $registeredRow
            && $store->hasRecord('registration', $wrongRate),
        'Cleanup preserves prior-identity, ambiguous, retained and live registrations and inconsistent rate rows.',
    );
    $lastClient = sprintf('%048x', 1501);
    $lastRate = 'peer-' . sprintf('%064x', 1501);
    $store->transaction(static function () use ($store, $registeredRow, $expired): void {
        $rateRow = ['count' => 1, 'expires' => $expired, 'identity' => $registeredRow['identity']];
        for ($i = 1; $i <= 1501; ++$i) {
            $id = sprintf('%048x', $i);
            $clientRow = array_replace($registeredRow, ['id' => $id, 'expires' => $expired]);
            $store->put('client', $id, $clientRow, $expired);
            $store->put('registration', 'peer-' . sprintf('%064x', $i), $rateRow, $expired);
        }
    });
    $beforeCleanupWrites = $GLOBALS['oauth_test_db']->writes;
    $store->cleanup();
    verify(
        $GLOBALS['oauth_test_db']->writes === $beforeCleanupWrites + 3000
            && $store->hasRecord('client', $lastClient) && $store->hasRecord('registration', $lastRate),
        'A cleanup run deletes at most 1500 rows per registration kind, oldest first.',
    );
    $store->cleanup();
    verify(
        $GLOBALS['oauth_test_db']->writes === $beforeCleanupWrites + 3002
            && !$store->hasRecord('client', $lastClient) && !$store->hasRecord('registration', $lastRate),
        'A later run drains the remaining recognized expired records.',
    );
    $store->cleanup();
    verify(
        $GLOBALS['oauth_test_db']->writes === $beforeCleanupWrites + 3002,
        'Once the backlog is clear, another cleanup run writes nothing.',
    );
    for ($i = 0; $i < 8; ++$i) {
        Registration::create($store, $metadata, '192.0.2.1');
    }
    denied(
        fn() => Registration::create($store, $metadata, '192.0.2.1'),
        'Peer registration limit enforced',
        OverflowException::class,
    );
    for ($i = 0; $i < 40; ++$i) {
        Registration::create($store, $metadata, '192.0.2.' . ($i + 2));
    }
    denied(
        fn() => Registration::create($store, $metadata, '198.51.100.1'),
        'Site-wide registration limit enforced across peers',
        OverflowException::class,
    );
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $savedRows = $GLOBALS['oauth_test_db']->rows;
        $GLOBALS['oauth_test_db']->rows = [];
        $store->transaction(function () use ($store) {
            for ($i = 0; $i < 500; ++$i) {
                $store->put(
                    'client',
                    'pending-' . $i,
                    ['dynamic' => true, 'expires' => time() + 60],
                    time() + 60,
                );
            }
        });
        denied(
            fn() => Registration::create($store, $metadata, '198.51.100.1'),
            'Outstanding unused registrations are bounded',
            OverflowException::class,
        );
        $GLOBALS['oauth_test_db']->rows = $savedRows;
    }
    $client = [
        'id' => 'test-client',
        'name' => 'Test',
        'redirects' => ['https://client.test/callback'],
        'confidential' => false,
        'secret_hash' => '',
        'revoked' => false,
    ];
    $store->transaction(fn() => $store->put('client', $client['id'], $client));
    $verifier = str_repeat('a', 43);
    $params = [
        'response_type' => 'code',
        'client_id' => 'test-client',
        'redirect_uri' => $client['redirects'][0],
        'state' => 'csrf',
        'scope' => 'mcp',
        'resource' => Server::resource(),
        'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
    ];
    Server::validateAuthorizationParameters($params);
    verify(true, 'Valid S256 accepted');
    foreach (
        [
            'code_challenge_method' => 'plain',
            'resource' => 'https://elsewhere.test',
            'scope' => 'admin',
            'code_challenge' => 'short',
        ] as $key => $value
    ) {
        $bad = array_replace($params, [$key => $value]);
        denied(
            fn() => Server::validateAuthorizationParameters($bad),
            'Invalid authorization rejected: ' . $key,
            InvalidArgumentException::class,
        );
    }
    $repo = new Repository($store);
    $server = Server::authorizationServer($repo);
    $request = (new ServerRequest('GET', 'https://example.test/authorize'))->withQueryParams($params);
    $bad = $request->withQueryParams(
        array_replace($params, ['redirect_uri' => 'https://client.test/callback/attack']),
    );
    denied(fn() => $server->validateAuthorizationRequest($bad), 'Redirect exact matching');
    $grant = [
        'id' => bin2hex(random_bytes(24)),
        'user_id' => 7,
        'client_id' => 'test-client',
        'resource' => Server::resource(),
        'abilities' => ['test/read'],
        'revoked' => false,
        'expires' => 0,
        'policy' => 'self-service',
    ];
    $response = $store->transaction(function () use ($store, $repo, $server, $request, $grant) {
        $store->put('grant', $grant['id'], $grant, $grant['expires']);
        $repo->grant = $grant;
        $auth = $server->validateAuthorizationRequest($request);
        $auth->setUser(new User(7));
        $auth->setAuthorizationApproved(true);
        return $server->completeAuthorizationRequest($auth, new Response());
    });
    // A collision regenerates only an identifier through League's bounded loop, never an exchange.
    $collisionClient = $repo->getClientEntity($client['id']);
    $collisionToken = $repo->getNewToken($collisionClient, [new OnMyBehalf\OAuth\Scope()], '7');
    foreach (
        [
            'code' => $repo->getNewAuthCode(),
            'token' => $collisionToken,
            'refresh' => $repo->getNewRefreshToken(),
        ] as $kind => $entity
    ) {
        $entity->setIdentifier('collision-' . $kind);
        $entity->setExpiryDateTime(new DateTimeImmutable('+5 minutes'));
        $collisionRow = [
            'grant_id' => $grant['id'],
            'used' => false,
            'expires' => $entity->getExpiryDateTime()->getTimestamp(),
        ];
        $store->transaction(
            fn() => $store->put($kind, $entity->getIdentifier(), $collisionRow, $collisionRow['expires']),
        );
        $method = [
            'code' => 'persistNewAuthCode',
            'token' => 'persistNewAccessToken',
            'refresh' => 'persistNewRefreshToken',
        ][$kind];
        $beforeCollision = $GLOBALS['oauth_test_db']->writes;
        denied(
            fn() => $store->transaction(fn() => $repo->$method($entity)),
            'Collisions use the League native exception: ' . $kind,
            UniqueTokenIdentifierConstraintViolationException::class,
        );
        verify(
            $GLOBALS['oauth_test_db']->writes === $beforeCollision
                && $store->get($kind, $entity->getIdentifier()) === $collisionRow,
            'A collision never overwrites a credential',
        );
    }
    $identifierGrant = new class ($repo) extends RefreshTokenGrant {
        public array $identifiers = ['collision-token', 'collision-free-token'];
        public int $attempts = 0;
        protected function generateUniqueIdentifier(int $length = 40): string
        {
            return $this->identifiers[$this->attempts++] ?? 'collision-token';
        }
        public function issue(ClientEntityInterface $client): AccessTokenEntityInterface
        {
            return $this->issueAccessToken(new DateInterval('PT5M'), $client, '7', [
                new OnMyBehalf\OAuth\Scope(),
            ]);
        }
    };
    $identifierGrant->setAccessTokenRepository($repo);
    $identifierGrant->setPrivateKey(new AccessTokenKey($keys['signing']));
    $beforeGenerationWrites = $GLOBALS['oauth_test_db']->writes;
    $generated = $store->transaction(fn() => $identifierGrant->issue($collisionClient));
    verify(
        $identifierGrant->attempts === 2
            && $generated->getIdentifier() === 'collision-free-token'
            && $GLOBALS['oauth_test_db']->writes === $beforeGenerationWrites + 1,
        'Real League regenerates a colliding identifier without replaying an operation',
    );
    $identifierGrant->identifiers = [];
    $identifierGrant->attempts = 0;
    denied(
        fn() => $store->transaction(fn() => $identifierGrant->issue($collisionClient)),
        'League stops after bounded identifier collisions',
        UniqueTokenIdentifierConstraintViolationException::class,
    );
    verify(
        $identifierGrant->attempts === 10
            && $GLOBALS['oauth_test_db']->writes === $beforeGenerationWrites + 1,
        'Exhausted identifier generation makes no credential writes',
    );
    parse_str(wp_parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $result);
    verify(isset($result['code']) && $result['state'] === 'csrf', 'League issues code and preserves state');
    $body = [
        'grant_type' => 'authorization_code',
        'client_id' => 'test-client',
        'code' => $result['code'],
        'redirect_uri' => $client['redirects'][0],
        'code_verifier' => $verifier,
        'resource' => Server::resource(),
    ];
    $exchange = function (array $body) {
        $store = new Store($GLOBALS['oauth_test_db']);
        $repo = new Repository($store);
        $repo->resource = $body['resource'];
        $server = Server::authorizationServer($repo);
        $request = (new ServerRequest('POST', Server::tokenUrl()))->withParsedBody($body);
        $response = $store->transaction(
            fn() => $server->respondToAccessTokenRequest($request, new Response()),
        );
        return json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
    };
    // Exercise our subclass through the real League server, for both public and confidential clients.
    $callbackIds = [];
    foreach ([false, true] as $confidential) {
        foreach (
            [
                ['http://127.0.0.1:1234/cb/%2f?x=A%2B&keep=', 'http://127.0.0.1:49152/cb/%2f?x=A%2B&keep='],
                ['http://[::1]/callback?x=1', 'http://[::1]:49153/callback?x=1'],
                ['http://127.0.0.1:1234', 'http://127.0.0.1'],
                ['https://client.test:8443/callback', 'https://client.test:8443/callback'],
            ] as $index => [$registeredUri, $chosenUri]
        ) {
            $id = 'callback-' . (int) $confidential . '-' . $index;
            $callbackClient = array_replace($client, [
                'id' => $id,
                'redirects' => [$registeredUri],
                'confidential' => $confidential,
                'secret_hash' => $confidential ? password_hash('correct-secret', PASSWORD_DEFAULT) : '',
            ]);
            $callbackGrant = array_replace($grant, [
                'id' => bin2hex(random_bytes(24)),
                'client_id' => $id,
                'expires' => 0,
                'policy' => 'self-service',
            ]);
            $callbackIds[$id] = $callbackGrant['id'];
            $callbackParams = array_replace($params, ['client_id' => $id, 'redirect_uri' => $chosenUri]);
            $callbackRepo = new Repository($store);
            $callbackServer = Server::authorizationServer($callbackRepo);
            $callbackResponse = $store->transaction(function () use (
                $store,
                $callbackRepo,
                $callbackServer,
                $callbackClient,
                $callbackGrant,
                $callbackParams,
            ) {
                $store->put('client', $callbackClient['id'], $callbackClient);
                $store->put('grant', $callbackGrant['id'], $callbackGrant);
                $callbackRepo->grant = $callbackGrant;
                $auth = $callbackServer->validateAuthorizationRequest(
                    (new ServerRequest('GET', 'https://example.test/authorize'))->withQueryParams(
                        $callbackParams,
                    ),
                );
                verify(
                    $auth->getRedirectUri() === $callbackParams['redirect_uri'],
                    'Authorization retains every byte of the chosen callback',
                );
                $auth->setUser(new User(7));
                $auth->setAuthorizationApproved(true);
                return $callbackServer->completeAuthorizationRequest($auth, new Response());
            });
            parse_str(
                wp_parse_url($callbackResponse->getHeaderLine('Location'), PHP_URL_QUERY),
                $callbackResult,
            );
            $codePayload = json_decode(
                OnMyBehalf\OAuth\Vendor\Defuse\Crypto\Crypto::decrypt(
                    $callbackResult['code'],
                    OnMyBehalf\OAuth\Vendor\Defuse\Crypto\Key::loadFromAsciiSafeString($keys['encryption']),
                ),
                true,
                32,
                JSON_THROW_ON_ERROR,
            );
            verify(
                $codePayload['redirect_uri'] === $chosenUri,
                'Encrypted authorization code binds the actual chosen callback, including its port',
            );
            $callbackBody = array_replace($body, [
                'client_id' => $id,
                'redirect_uri' => $chosenUri,
                'code' => $callbackResult['code'],
            ]);
            if ($confidential) {
                denied(
                    fn() => $exchange($callbackBody),
                    'Confidential callback still requires client authentication',
                );
                denied(
                    fn() => $exchange(array_replace($callbackBody, ['client_secret' => 'wrong'])),
                    'Wrong confidential secret is rejected',
                );
                $callbackBody['client_secret'] = 'correct-secret';
            }
            if ($registeredUri !== $chosenUri) {
                denied(
                    fn() => $exchange(array_replace($callbackBody, ['redirect_uri' => $registeredUri])),
                    'Token exchange cannot substitute the registered port for the chosen port',
                );
            }
            denied(
                fn() => $exchange(array_diff_key($callbackBody, ['redirect_uri' => true])),
                'Token exchange requires the chosen callback',
            );
            denied(
                fn() => $exchange(array_replace($callbackBody, ['code_verifier' => str_repeat('b', 43)])),
                'Variable-port exception never bypasses S256',
            );
            if ($confidential && $index === 0) {
                $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bAsIc  ' . base64_encode($id . ':correct-secret');
                try {
                    $tokenRequest = new WP_REST_Request('POST');
                    $tokenRequest->set_body_params(array_diff_key($callbackBody, [
                        'client_id' => true,
                        'client_secret' => true,
                    ]));
                    $response = (new Server())->token($tokenRequest);
                    verify(
                        $response->get_status() === 200 && isset($response->get_data()['access_token']),
                        'A confidential client can redeem its exact callback using the Apache Basic fallback.',
                    );
                } finally {
                    unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
                }
            } else {
                verify(
                    isset($exchange($callbackBody)['access_token']),
                    'Exact chosen callback redeems through real League',
                );
            }
        }
        $negativeId = 'negative-callback-' . (int) $confidential;
        foreach (
            [
                ['http://127.0.0.1:1234/cb?x=%2f&y=2', 'http://127.0.0.1:4567/cb?x=%2F&y=2'],
                ['http://127.0.0.1:1234/cb?x=1&y=2', 'http://127.0.0.1:4567/cb?y=2&x=1'],
                ['http://127.0.0.1:1234/cb', 'http://127.0.0.1:4567/cb/'],
                ['http://127.0.0.1:1234/cb', 'http://127.0.0.1:4567/CB'],
                ['http://127.0.0.1:1234/cb', 'http://[::1]:4567/cb'],
                ['http://127.0.0.1:1234/cb', 'http://localhost:4567/cb'],
                ['http://127.0.0.1:1234/cb', 'http://127.0.0.2:4567/cb'],
                ['http://127.0.0.1:1234/cb', 'http://[::ffff:127.0.0.1]:4567/cb'],
                ['http://127.0.0.1:1234/cb', 'HTTP://127.0.0.1:4567/cb'],
                ['http://127.0.0.1:1234/cb', 'http://user@127.0.0.1:4567/cb'],
                ['http://127.0.0.1:1234/cb', 'http://127.0.0.1:0/cb'],
                ['http://127.0.0.1:1234/cb', 'http://127.0.0.1:4567/cb#fragment'],
                ['https://127.0.0.1:1234/cb', 'https://127.0.0.1:4567/cb'],
                ['https://client.test:1234/cb', 'https://client.test:4567/cb'],
                ['https://client.test:443/cb', 'https://client.test/cb'],
                ['https://client.test/cb', 'https://CLIENT.test/cb'],
                ['http://client.test/cb', 'http://client.test/cb'],
            ] as [$registeredUri, $chosenUri]
        ) {
            $negativeClient = array_replace($client, [
                'id' => $negativeId,
                'redirects' => [$registeredUri],
                'confidential' => $confidential,
            ]);
            $store->transaction(fn() => $store->put('client', $negativeId, $negativeClient));
            $negativeServer = Server::authorizationServer(new Repository($store));
            $negativeParams = array_replace($params, [
                'client_id' => $negativeId,
                'redirect_uri' => $chosenUri,
            ]);
            denied(
                fn() => $negativeServer->validateAuthorizationRequest(
                    (new ServerRequest('GET', 'https://example.test/authorize'))->withQueryParams(
                        $negativeParams,
                    ),
                ),
                'Only literal HTTP loopback port bytes may vary, for either client type',
            );
        }
    }
    $codeOnlyRepo = new Repository($store);
    $codeOnlyServer = Server::authorizationServer($codeOnlyRepo);
    $codeOnlyParams = array_replace($params, [
        'client_id' => $codeOnly['client_id'],
        'redirect_uri' => $codeOnly['redirect_uris'][0],
    ]);
    $codeOnlyGrant = array_replace($grant, [
        'id' => bin2hex(random_bytes(24)),
        'client_id' => $codeOnly['client_id'],
    ]);
    $codeOnlyResponse = $store->transaction(function () use (
        $store,
        $codeOnlyRepo,
        $codeOnlyServer,
        $codeOnlyParams,
        $codeOnlyGrant,
    ) {
        $store->put('grant', $codeOnlyGrant['id'], $codeOnlyGrant, $codeOnlyGrant['expires']);
        $codeOnlyRepo->grant = $codeOnlyGrant;
        $auth = $codeOnlyServer->validateAuthorizationRequest(
            (new ServerRequest('GET', 'https://example.test/authorize'))->withQueryParams($codeOnlyParams),
        );
        $auth->setUser(new User(7));
        $auth->setAuthorizationApproved(true);
        return $codeOnlyServer->completeAuthorizationRequest($auth, new Response());
    });
    parse_str(wp_parse_url($codeOnlyResponse->getHeaderLine('Location'), PHP_URL_QUERY), $codeOnlyResult);
    $codeOnlyTokens = $exchange(
        array_replace($body, [
            'client_id' => $codeOnly['client_id'],
            'code' => $codeOnlyResult['code'],
            'redirect_uri' => $codeOnly['redirect_uris'][0],
        ]),
    );
    verify(
        isset($codeOnlyTokens['access_token']) && !isset($codeOnlyTokens['refresh_token']),
        'Real League exchange does not issue refresh tokens outside registered grants',
    );
    denied(
        fn() => $exchange(array_replace($body, ['code_verifier' => str_repeat('b', 43)])),
        'Wrong PKCE denied',
    );
    denied(
        fn() => $exchange(array_replace($body, ['resource' => 'https://wrong.test'])),
        'Code resource binding',
    );
    denied(
        fn() => $exchange(
            array_replace($body, [
                'resource' => 'https://example.test/wp-json/mcp/mcp-adapter-default-server',
            ]),
        ),
        'Old default resource cannot redeem a code',
    );
    if ($GLOBALS['oauth_test_db'] instanceof OAuthNativeDB) {
        $children = [];
        for ($worker = 0; $worker < 2; $worker++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $GLOBALS['oauth_test_db']->reconnect();
                try {
                    $result = $exchange($body);
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Manage local files in the disposable CLI test directory.
                    file_put_contents($directory . '/winner.json', wp_json_encode($result));
                    exit(10);
                } catch (OAuthServerException $error) {
                    if (
                        $error->getErrorType() !== 'invalid_grant'
                        || $error->getHint() !== 'Authorization code has been revoked'
                    ) {
                        throw $error;
                    }
                    exit(11);
                }
            }
            $children[] = $pid;
        }
        $outcomes = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $outcomes[] = pcntl_wexitstatus($status);
        }
        $GLOBALS['oauth_test_db']->reconnect();
        sort($outcomes);
        verify($outcomes === [10, 11], 'Concurrent actual League code exchanges have exactly one winner');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read an owned fixture file without the WordPress filesystem transport.
        $tokens = json_decode(file_get_contents($directory . '/winner.json'), true, 32, JSON_THROW_ON_ERROR);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Manage local files in the disposable CLI test directory.
        unlink($directory . '/winner.json');
    } else {
        $tokens = $exchange($body);
    }
    verify(isset($tokens['access_token'], $tokens['refresh_token']), 'Code exchange issues both tokens');
    denied(fn() => $exchange($body), 'Code replay denied');
    $validate = function (string $token, string $separator = ' ') use ($store) {
        $repo = new Repository($store);
        $validator = new Validator($repo, new AccessTokenKey(Runtime::keys()['signing']));
        return $validator->validateAuthorization(
            (new ServerRequest('POST', Server::resource()))->withHeader(
                'Authorization',
                'Bearer' . $separator . $token,
            ),
        );
    };
    verify(
        $validate($tokens['access_token'])->getAttribute('on_my_behalf_connection')['id'] === $grant['id'],
        'JWT verifies connection identity',
    );
    foreach (['  ', '     '] as $separator) {
        verify(
            $validate($tokens['access_token'], $separator)->getAttribute('on_my_behalf_connection')['id'] ===
                $grant['id'],
            'Bearer accepts one-or-more SP separators only',
        );
    }
    $headerValidator = new Validator(new Repository($store), new AccessTokenKey($keys['signing']));
    foreach (["Bearer\t", "Bearer \t", 'Bearer', 'Basic '] as $prefix) {
        $malformedRequest = (new ServerRequest('POST', Server::resource()))->withHeader(
            'Authorization',
            $prefix . $tokens['access_token'],
        );
        denied(
            fn() => $headerValidator->validateAuthorization($malformedRequest),
            'Malformed Bearer separators and other schemes are not repaired',
        );
    }
    foreach (
        [
            'Bearer ',
            'Bearer ' . $tokens['access_token'] . ', extra',
            ['Bearer ' . $tokens['access_token'], 'Bearer ' . $tokens['access_token']],
        ] as $header
    ) {
        $malformedRequest = (new ServerRequest('POST', Server::resource()))->withHeader(
            'Authorization',
            $header,
        );
        denied(
            fn() => $headerValidator->validateAuthorization($malformedRequest),
            'Empty, combined and duplicate Bearer credentials remain denied',
        );
    }
    $parts = explode('.', $tokens['access_token']);
    $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
    $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    $secret = hex2bin($keys['signing']);
    $mac = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
    verify(
        $header['alg'] === 'HS256' && hash_equals($mac, base64_decode(strtr($parts[2], '-_', '+/'))),
        'League issues HS256 using the raw 32-byte signing secret',
    );
    $otherKeys = Runtime::decode(Runtime::generate()['bundle']);
    $otherSite = new Validator(new Repository($store), new AccessTokenKey($otherKeys['signing']));
    $bearerRequest = (new ServerRequest('POST', Server::resource()))->withHeader(
        'Authorization',
        'Bearer ' . $tokens['access_token'],
    );
    denied(
        fn() => $otherSite->validateAuthorization($bearerRequest),
        'An independently initialized identity rejects the same bearer even with the same live records',
        RequiredConstraintsViolated::class,
    );
    // Keep a valid HS256 MAC so that the rejection depends on the declared algorithm.
    $header['alg'] = 'HS512';
    $input = rtrim(strtr(base64_encode(wp_json_encode($header)), '+/', '-_'), '=') . '.' . $parts[1];
    $mac = hash_hmac('sha256', $input, $secret, true);
    $wrongAlgorithm = $input . '.' . rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    denied(
        fn() => $validate($wrongAlgorithm),
        'The JWT header must declare the configured algorithm',
        RequiredConstraintsViolated::class,
    );
    verify(
        $claims['aud'] === Server::resource()
            && $claims['client_id'] === 'test-client'
            && $claims['iss'] === Server::issuer(),
        'Resource audience separate from client',
    );
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $signature[0] = chr(ord($signature[0]) ^ 1);
    $modifiedToken =
        $parts[0] . '.' . $parts[1] . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    denied(
        fn() => $validate($modifiedToken),
        'Modified JWT signature denied',
        RequiredConstraintsViolated::class,
    );
    $sign = function (array $override) use ($claims, $secret) {
        $values = array_replace($claims, $override);
        $config = OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Configuration::forSymmetricSigner(
            new OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Hmac\Sha256(),
            OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Key\InMemory::plainText($secret),
        );
        $builder = $config
            ->builder()
            ->issuedBy($values['iss'])
            ->permittedFor($values['aud'])
            ->identifiedBy($values['jti'])
            ->relatedTo($values['sub'])
            ->issuedAt(new DateTimeImmutable('@' . $values['iat']))
            ->canOnlyBeUsedAfter(new DateTimeImmutable('@' . $values['nbf']))
            ->expiresAt(new DateTimeImmutable('@' . $values['exp']))
            ->withClaim('client_id', $values['client_id'])
            ->withClaim('grant_id', $values['grant_id'])
            ->withClaim('scopes', $values['scopes']);
        return $builder->getToken($config->signer(), $config->signingKey())->toString();
    };
    foreach (
        [
            'iss' => 'https://wrong.test',
            'aud' => 'test-client',
            'client_id' => 'wrong-client',
            'sub' => '999',
            'grant_id' => $callbackIds['callback-0-0'],
            'scopes' => ['admin'],
            'exp' => time() - 1,
            'nbf' => time() + 600,
            'jti' => 'unknown-token',
        ] as $key => $value
    ) {
        $invalidToken = $sign([$key => $value]);
        $rejection = OAuthServerException::class;
        if (in_array($key, ['iss', 'aud', 'exp', 'nbf'], true)) {
            $rejection = RequiredConstraintsViolated::class;
        }
        denied(fn() => $validate($invalidToken), 'Signed invalid claim rejected: ' . $key, $rejection);
    }

    $GLOBALS['enabled'] = false;
    $GLOBALS['eligible'] = false;
    verify(
        $validate($tokens['access_token'])->getAttribute('on_my_behalf_connection') === $grant,
        'Current tokens ignore retired global/account flags and preserve complete approval data',
    );
    $GLOBALS['enabled'] = true;
    $GLOBALS['eligible'] = true;
    $GLOBALS['admin_caps']['read'] = false;
    denied(fn() => $validate($tokens['access_token']), 'Native capability removal denies issued tokens');
    $GLOBALS['admin_caps']['read'] = true;
    $refresh = [
        'grant_type' => 'refresh_token',
        'client_id' => 'test-client',
        'refresh_token' => $tokens['refresh_token'],
        'resource' => Server::resource(),
    ];
    denied(
        fn() => $exchange(array_replace($refresh, ['resource' => 'https://wrong.test'])),
        'Refresh resource binding',
    );
    denied(
        fn() => $exchange(
            array_replace($refresh, [
                'resource' => 'https://example.test/wp-json/mcp/mcp-adapter-default-server',
            ]),
        ),
        'Old default resource cannot refresh a token',
    );
    $oldAudienceToken = $sign(['aud' => 'https://example.test/wp-json/mcp/mcp-adapter-default-server']);
    denied(
        fn() => $validate($oldAudienceToken),
        'Signed old-resource audience cannot authenticate On My Behalf – MCP Access',
        RequiredConstraintsViolated::class,
    );
    $next = $exchange($refresh);
    verify($next['refresh_token'] !== $tokens['refresh_token'], 'Refresh rotation');
    denied(fn() => $validate($tokens['access_token']), 'Rotated access token revoked');
    verify(
        $validate($next['access_token'])->getAttribute('on_my_behalf_connection')['id'] === $grant['id'],
        'Rotated token retains grant',
    );
    $GLOBALS['admin_caps']['read'] = false;
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $next['refresh_token']])),
        'Native reader denial still prevents unused refresh issuance',
    );
    denied(
        fn() => $exchange(array_replace($refresh, ['client_id' => $registered['client_id']])),
        'Another live client cannot use replay evidence',
    );
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $refresh['refresh_token'] . 'x'])),
        'Unauthentic refresh cannot manufacture replay evidence',
    );
    denied(
        fn() => $exchange(array_replace($refresh, ['resource' => 'https://wrong.test'])),
        'Replay containment retains exact requested resource binding',
    );
    verify(
        $store->get('grant', $grant['id'])['revoked'] === false,
        'Ineligible issuance and unbound replay attempts never revoke a family',
    );
    denied(
        fn() => $exchange($refresh),
        'Authentic used refresh replay is denied even while native read is removed',
    );
    verify(
        $store->get('grant', $grant['id'])['revoked'] === true,
        'Ineligible replay still persists family revocation after rollback',
    );
    $GLOBALS['admin_caps']['read'] = true;
    denied(
        fn() => $validate($next['access_token']),
        'Restoring native read cannot revive the replayed access family',
    );
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $next['refresh_token']])),
        'Restoring native read cannot revive successor refresh issuance',
    );
    verify(
        $store->get('grant', $grant['id'])['revoked'] === true,
        'Replay revocation persists after rollback',
    );
    verify(
        OnMyBehalf\OAuth\Approvals::selectedAbilities([], ['test/read']) === [],
        'Empty grant reduction accepted',
    );
    foreach (
        [['test/write'], ['test/read', 'test/read'], ['key' => 'test/read'], [123], [['test/read']]] as $bad
    ) {
        denied(
            fn() => OnMyBehalf\OAuth\Approvals::selectedAbilities($bad, ['test/read']),
            'Strict consent/reduction validation',
            InvalidArgumentException::class,
        );
    }
    foreach (
        [
            'http://client.test/callback',
            'https://client.test/callback#fragment',
            'https://user:pass@client.test/callback',
            "https://client.test/\ncallback",
        ] as $bad
    ) {
        denied(
            fn() => Registration::validateRedirect($bad),
            'Strict HTTPS registration validation',
            InvalidArgumentException::class,
        );
    }
    $http = new Server();
    // Exercise credential validation and scoped user changes in isolation. Native tests own REST dispatch.
    $requestForBearer = static function (string $route = '/on-my-behalf/v1/mcp') use ($http): WP_REST_Request {
        $request = new WP_REST_Request('POST', $route);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Copy the exact fixture credential as Core does.
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($header !== null) {
            $request->set_header('Authorization', $header);
        }
        $http->observeRequest([], $request);
        return $request;
    };
    $withBearer = static function (?callable $operation = null) use ($requestForBearer): mixed {
        $request = $requestForBearer();
        $access = Server::authenticate($request);
        if (is_wp_error($access)) {
            return $access;
        }
        return $access->asSubject($request, $operation ?? static fn() => Server::connection());
    };
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer synthetic-unrelated-provider';
    $nativeError = new WP_Error('another_provider_error');
    foreach ([true, false] as $enabled) {
        $GLOBALS['test_options'][Runtime::SETUP_OPTION] = $enabled ? '1' : null;
        foreach (
            [
                '/wp/v2/users/me',
                '/on-my-behalf/v1/oauth/register',
                '/mcp/mcp-adapter-default-server',
                '/MCP/MCP-ADAPTER-DEFAULT-SERVER',
            ] as $route
        ) {
            $otherRequest = $requestForBearer($route);
            verify(
                $http->authenticationErrors(null) === null && $http->authenticationErrors($nativeError) === $nativeError
                    && is_wp_error(Server::authenticate($otherRequest)) && get_current_user_id() === 7,
                'Unrelated REST routes preserve native identity and authentication results.',
            );
        }
    }
    verify(
        is_wp_error($withBearer()) && Server::connection() === null && get_current_user_id() === 7,
        'Disabled MCP OAuth cannot fall back to another identity.',
    );
    $GLOBALS['test_options'][Runtime::SETUP_OPTION] = '1';
    foreach ([null, 'Basic synthetic-application-password'] as $header) {
        unset($_SERVER['HTTP_AUTHORIZATION']);
        if ($header !== null) {
            $_SERVER['HTTP_AUTHORIZATION'] = $header;
        }
        $requestForBearer();
        verify(
            $http->authenticationErrors(null)->get_error_code() === 'on_my_behalf_invalid_bearer'
                && get_current_user_id() === 7 && Server::connection() === null,
            'Managed HTTP rejects cookie/Application Password identities without modifying the native account.',
        );
    }
    unset($_SERVER['HTTP_AUTHORIZATION']);
    // Native account grants remain usable without administrator ceiling privileges.
    $admin = new OnMyBehalf\Admin\Applications();
    verify(OnMyBehalf\OAuth\Approvals::canManage(7), 'Ordinary owner can manage own grants');
    verify(!OnMyBehalf\OAuth\Approvals::canManage(8), 'Ordinary owner cannot manage another account');
    $GLOBALS['admin_caps'] = ['read' => true, 'manage_options' => true, 'edit_user' => true];
    verify(
        !OnMyBehalf\OAuth\Approvals::canManage(8),
        'Even administrators cannot manage another account approval',
    );
    $GLOBALS['admin_caps'] = ['read' => true, 'manage_options' => true];
    $profileId = bin2hex(random_bytes(24));
    $profileGrant = array_replace($grant, [
        'id' => $profileId,
        'abilities' => ['test/read'],
        'revoked' => false,
    ]);
    $otherGrant = array_replace($profileGrant, ['id' => bin2hex(random_bytes(24)), 'user_id' => 8]);
    $unsupportedListGrant = array_replace($profileGrant, [
        'id' => bin2hex(random_bytes(24)),
        'expires' => time() + 3600,
    ]);
    unset($unsupportedListGrant['policy']);
    $approvedClient = [
        'id' => 'test-client',
        'name' => '<Unverified app>',
        'revoked' => false,
        'confidential' => false,
        'secret_hash' => '',
        'redirects' => ['https://client.test/callback'],
    ];
    $store->transaction(function () use (
        $store,
        $profileGrant,
        $otherGrant,
        $unsupportedListGrant,
        $approvedClient,
    ) {
        $store->put(
            'grant',
            $unsupportedListGrant['id'],
            $unsupportedListGrant,
            $unsupportedListGrant['expires'],
        );
        $store->put('client', $approvedClient['id'], $approvedClient);
        $store->put('grant', $profileGrant['id'], $profileGrant, $profileGrant['expires']);
        $store->put('grant', $otherGrant['id'], $otherGrant, $otherGrant['expires']);
    });
    $beforeRead = serialize([$GLOBALS['test_options'], $store->rows('grant')]);
    $owner = get_userdata(7);
    ob_start();
    $admin->connectionSection($owner);
    verify(ob_get_clean() === '', 'Rendering without preparation does not fall back to loading approvals.');
    $admin->prepareConnections($owner, []);
    ob_start();
    $admin->connectionSection($owner);
    $section = ob_get_clean();
    verify(
        str_contains($section, 'widefat') && str_contains($section, '<table'),
        'Grants use a native table',
    );
    verify(
        !str_contains($section, $unsupportedListGrant['id']),
        'Unsupported approvals are ignored read-only rather than offered normal UI controls',
    );
    verify(
        str_contains($section, 'view=actions')
            && str_contains($section, 'on_my_behalf_connection=' . $callbackIds['callback-0-0']),
        'Self-service Edit access links target the parent application-bound actions page',
    );
    verify(
        str_contains($section, '&lt;Unverified app&gt;'),
        'Native grants escape untrusted client identity',
    );
    verify(
        str_contains($section, 'id="on-my-behalf-approvals-search"')
            && str_contains($section, 'method="post"'),
        'Approvals use a native POST selection form; search and filters redirect read-only to GET',
    );
    verify(!str_contains($section, $otherGrant['id']), 'Owner cannot see another account grant controls');
    verify(
        str_contains($section, 'on_my_behalf_connection=' . $profileId)
            && str_contains($section, 'view=actions')
            && str_contains($section, 'on_my_behalf_view=revoke'),
        'Read-only links provide a per-app Actions page and a native revoke panel without JavaScript',
    );
    $document = new DOMDocument();
    $document->loadHTML($section, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    verify(
        $xpath->query('//form//form | //form[@id="on-my-behalf-revoke-confirmation"]')->length === 0,
        'The approval list has no nested forms or inline final revocation form',
    );
    $row = $xpath->query('//tr[@id="on-my-behalf-approval-' . $profileId . '"]')->item(0);
    verify($row !== null, 'The exact own approval has an identifiable row');
    verify(
        $xpath->query('.//a[text()="Manage access" and contains(@href,"view=actions")]', $row)->length === 1,
        'The approval editor opens as a separate task',
    );
    verify(
        $xpath->query('.//a[text()="Revoke" and contains(@href,"on_my_behalf_view=revoke")]', $row)
            ->length === 1,
        'Revocation starts at a read-only review',
    );
    verify(
        $beforeRead === serialize([$GLOBALS['test_options'], $store->rows('grant')]),
        'Rendering native grants never provisions keys or mutates approvals',
    );
    foreach (['edit', 'revoke', 'other', ['edit']] as $view) {
        $query = ['on_my_behalf_connection' => $profileId, 'on_my_behalf_view' => $view];
        $panelAdmin = new OnMyBehalf\Admin\Applications();
        $panelAdmin->prepareConnections($owner, $query);
        ob_start();
        $panelAdmin->connectionSection($owner);
        $panelHtml = ob_get_clean();
        $panelDocument = new DOMDocument();
        $panelDocument->loadHTML($panelHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
        $panelQuery = new DOMXPath($panelDocument);
        $review = $panelQuery
            ->query('//form[@id="on-my-behalf-revoke-confirmation" and @method="post"]')
            ->item(0);
        verify(
            ($review !== null) === ($view === 'revoke'),
            'Only the exact read-only revoke query opens the confirmation form',
        );
        if ($review !== null) {
            verify(
                $panelQuery->query('//table | //form//form')->length === 0,
                'Review replaces the list without nesting forms',
            );
            verify(
                $panelQuery->query('./input[@name="action" and @value="on_my_behalf_connections"]', $review)
                    ->length === 1,
                'Confirmation submits only to the native revoke handler',
            );
            verify(
                $panelQuery->query(
                    './input[@name="on_my_behalf_connections_nonce" and ' .
                    '@value="valid-on_my_behalf_connections_7_' . $profileId . '"]',
                    $review,
                )->length === 1,
                'Confirmation binds the nonce to the exact own approval',
            );
            verify(
                $panelQuery->query(
                    './input[@name="on_my_behalf_connections[' . $profileId . '][revoke]" and @value="1"]',
                    $review,
                )->length === 1,
                'Confirmation posts an explicit revoke for the selected approval',
            );
        }
        verify(
            $beforeRead === serialize([$GLOBALS['test_options'], $store->rows('grant')]),
            'Panel GET never mutates an approval',
        );
    }
    $foreignAdmin = new OnMyBehalf\Admin\Applications();
    rejectedAs(
        fn() => $foreignAdmin->prepareConnections($owner, [
            'on_my_behalf_connection' => $otherGrant['id'],
            'on_my_behalf_view' => 'revoke',
        ]),
        InvalidArgumentException::class,
        'Preparation rejects an approval owned by another user.',
    );
    ob_start();
    $foreignAdmin->connectionSection($owner);
    $foreignPanel = ob_get_clean();
    verify(
        !str_contains($foreignPanel, $otherGrant['id']),
        'A foreign grant query cannot disclose its native panel',
    );
    ob_start();
    $admin->connectionSection(get_userdata(8));
    verify(ob_get_clean() === '', 'Another ordinary account cannot render private grant controls');
    $post = [
        'user_id' => '7',
        'on_my_behalf_connections_nonce' => 'valid-on_my_behalf_connections_7_' . $profileId,
        'on_my_behalf_connections_form' => '1',
        'on_my_behalf_connections' => [$profileId => ['present' => '1', 'abilities' => []]],
    ];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    foreach (
        [
            ['user_id' => '8'],
            ['on_my_behalf_connections_nonce' => 'invalid'],
            ['on_my_behalf_connections' => [$otherGrant['id'] => ['present' => '1', 'revoke' => '1']]],
            [
                'on_my_behalf_connections' => [
                    $profileId => ['present' => '1', 'abilities' => ['test/read']],
                ],
            ],
            ['on_my_behalf_connections' => [$profileId => ['present' => '1', 'abilities' => []]]],
            ['on_my_behalf_connections' => [$profileId => ['present' => '1']]],
            [
                'on_my_behalf_connections' => [
                    $profileId => ['present' => '1', 'revoke' => '1', 'abilities' => []],
                ],
            ],
            [
                'on_my_behalf_connections' => [
                    $profileId => ['present' => '1', 'revoke' => '1'],
                    $otherGrant['id'] => ['present' => '1', 'revoke' => '1'],
                ],
            ],
            ['on_my_behalf_connections' => [$unsupportedListGrant['id'] => ['present' => '1', 'revoke' => '1']]],
        ] as $invalid
    ) {
        $beforeInvalid = $store->rows('grant');
        $writesBeforeInvalid = $GLOBALS['oauth_test_db']->writes ?? null;
        $_POST = array_replace($post, $invalid);
        try {
            $admin->saveConnections();
            throw new RuntimeException('Expected connection update refusal.');
        } catch (OAuthAdminFailure $failure) {
            verify(in_array($failure->status, [400, 403], true), 'Forged/widening grant form is rejected');
        }
        verify(
            $beforeInvalid === $store->rows('grant'),
            'Rejected grant form leaves every approval unchanged',
        );
        verify(
            ($GLOBALS['oauth_test_db']->writes ?? null) === $writesBeforeInvalid,
            'Invalid revoke, reduction or unsupported forms make no writes',
        );
    }
    $_POST = array_replace($post, [
        'on_my_behalf_connections' => [$profileId => ['present' => '1', 'revoke' => '1']],
    ]);
    try {
        $admin->saveConnections();
    } catch (OAuthAdminRedirect $redirect) {
        verify(
            str_contains($redirect->url, 'profile.php?page=on-my-behalf-access&user_id=7')
                && str_contains($redirect->url, 'on_my_behalf_access_updated=1'),
            'Explicit revoke returns to the dedicated personal MCP Access page',
        );
    }
    verify(
        $store->get('grant', $profileId)['revoked'] === true
            && empty($store->get('grant', $otherGrant['id'])['revoked']),
        'Owner revokes only the selected approval',
    );

    $oldResource = 'https://example.test/wp-json/mcp/mcp-adapter-default-server';
    $oldGrant = array_replace($profileGrant, ['id' => bin2hex(random_bytes(24)), 'resource' => $oldResource]);
    $store->transaction(function () use ($store, $oldGrant) {
        $store->put('grant', $oldGrant['id'], $oldGrant, $oldGrant['expires']);
        foreach (['code', 'token', 'refresh'] as $kind) {
            $store->put(
                $kind,
                'old-resource-' . $kind,
                ['grant_id' => $oldGrant['id'], 'used' => false, 'expires' => time() + 300],
                time() + 300,
            );
        }
    });
    $oldSnapshot = serialize($store->rows('grant'));
    foreach ([Server::resource(), $oldResource] as $requestedResource) {
        $oldRepository = new Repository($store);
        $oldRepository->resource = $requestedResource;
        verify(
            !$oldRepository->validGrant($oldGrant),
            'Stored old-resource grant is invalid even when explicitly requested',
        );
        verify(
            $oldRepository->isAuthCodeRevoked('old-resource-code'),
            'Old-resource authorization code cannot bind to On My Behalf – MCP Access',
        );
        verify(
            $oldRepository->isAccessTokenRevoked('old-resource-token'),
            'Old-resource token cannot bind to On My Behalf – MCP Access',
        );
        verify(
            $oldRepository->isRefreshTokenRevoked('old-resource-refresh'),
            'Old-resource refresh cannot bind to On My Behalf – MCP Access',
        );
        $oldRepository->grant = $oldGrant;
        denied(
            fn() => $oldRepository->requireGrant(),
            'An existing old-resource approval never authorizes new issuance',
        );
    }
    verify(
        $oldSnapshot === serialize($store->rows('grant')),
        'Rejecting old-resource protocol artifacts never rewrites or migrates stored grants',
    );
    $oldAdmin = new OnMyBehalf\Admin\Applications();
    $oldAdmin->prepareConnections($owner, []);
    ob_start();
    $oldAdmin->connectionSection($owner);
    $oldSection = ob_get_clean();
    verify(
        str_contains($oldSection, 'MCP address changed. Reconnect from your application.'),
        'Old-resource profile approval explicitly requires reconnecting',
    );
    $oldDocument = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $oldDocument->loadHTML($oldSection);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $oldQuery = new DOMXPath($oldDocument);
    $oldRow = '//tr[@id="on-my-behalf-approval-' . $oldGrant['id'] . '"]';
    verify(
        $oldQuery->query($oldRow)->length === 1
            && $oldQuery->query(
                $oldRow . '/td[contains(@class,"column-actions")]/p',
            )->length === 0,
        'An old-resource connection problem is not duplicated as a misleading unavailable-ability count',
    );

    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $db = $GLOBALS['oauth_test_db'];
        $revokeGrant = array_replace($profileGrant, ['id' => bin2hex(random_bytes(24))]);
        $store->transaction(fn() => $store->put('grant', $revokeGrant['id'], $revokeGrant));
        $_POST = array_replace($post, [
            'on_my_behalf_connections_nonce' => wp_create_nonce(
                'on_my_behalf_connections_7_' . $revokeGrant['id'],
            ),
            'on_my_behalf_connections' => [$revokeGrant['id'] => ['present' => '1', 'revoke' => '1']],
        ]);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        rejectedAs(
            fn() => $admin->saveConnections(),
            OAuthAdminFailure::class,
            'Revoke requires POST even with a valid owner and nonce',
        );
        verify(
            $store->get('grant', $revokeGrant['id']) === $revokeGrant,
            'Read-only revoke requests make no grant mutation',
        );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $db->writeFilter = static function (array $row): array {
            if ($row['kind'] === 'grant') {
                $data = json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR);
                $data['unexpected'] = true;
                $row['data'] = wp_json_encode($data);
            }
            return $row;
        };
        $revokeWrites = $db->writes;
        rejectedAs(
            fn() => $admin->saveConnections(),
            OAuthAdminFailure::class,
            'Revoke readback mismatch is reported as uncertainty, never success',
        );
        $db->writeFilter = null;
        verify(
            $db->writes === $revokeWrites + 1 && $store->get('grant', $revokeGrant['id']) === $revokeGrant,
            'Revoke mismatch is not retried and rolls back before commit',
        );
        $db->commitFailure = true;
        $beforeRevokeCommit = [$db->starts, $db->commits, $db->writes];
        rejectedAs(
            fn() => $admin->saveConnections(),
            OAuthAdminFailure::class,
            'Lost revoke commit acknowledgement never redirects as known success',
        );
        $db->commitFailure = false;
        verify(
            [$db->starts, $db->commits, $db->writes] ===
                array_map(static fn(int $value): int => $value + 1, $beforeRevokeCommit),
            'Uncertain revoke makes exactly one transaction, commit and write',
        );
        verify(
            $store->get('grant', $revokeGrant['id'])['revoked'] === true,
            'Uncertain revoke does not falsely claim rollback of an applied write',
        );
    }

    // Application-bound self-service action API: no keys, provisioning, account writes or full-list replacement.
    $GLOBALS['abilities'] = [
        oauthTestAbility(OAUTH_READ),
        oauthTestAbility(OAUTH_WRITE),
        oauthTestAbility(OAUTH_OFFPAGE),
        oauthTestAbility('provider/registered-external', ['edit_theme_options']),
    ];
    $selfService = array_replace($grant, [
        'id' => bin2hex(random_bytes(24)),
        'expires' => 0,
        'policy' => 'self-service',
        'abilities' => [OAUTH_READ, 'provider/unavailable'],
        'integration' => ['preserve' => ['all', 'native', 'fields']],
    ]);
    $store->transaction(fn() => $store->put('grant', $selfService['id'], $selfService));
    $optionsBeforeEditor = $GLOBALS['test_options'];
    unset($GLOBALS['test_options']['on_my_behalf_oauth_keys']);
    $beforeEditorReads = $store->rows('grant');
    verify(
        OnMyBehalf\OAuth\Approvals::loadConnection(7, $selfService['id']) === [
            'grant' => $selfService,
            'client' => $approvedClient,
        ],
        'Own live approval read returns the complete exact grant and its validated client without keys',
    );
    verify(
        OnMyBehalf\OAuth\Approvals::readOwnGrant($store, 7, $selfService['id']) === $selfService,
        'Shared approval reads return the exact authorized native record',
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::readOwnGrant($store, 8, $otherGrant['id']),
        InvalidArgumentException::class,
        'The shared read boundary independently rejects another account scope',
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::readOwnGrant($store, 7, $otherGrant['id']),
        InvalidArgumentException::class,
        'The shared read boundary independently rejects a foreign approval ID',
    );
    verify(
        $store->rows('grant') === $beforeEditorReads,
        'Application editor reads never provision or migrate',
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $oldGrant['id']),
        InvalidArgumentException::class,
        'Wrong-resource approval is not presented as a live current-server connection',
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(8, $otherGrant['id']),
        InvalidArgumentException::class,
        'Own-account read API never has an administrator override',
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $otherGrant['id']),
        InvalidArgumentException::class,
        'A forged approval ID cannot disclose another account record',
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, ''),
        InvalidArgumentException::class,
        'Empty approval ID is rejected before storage',
    );
    $wrongClient = array_replace($approvedClient, ['id' => 'different-client']);
    $store->transaction(fn() => $store->put('client', $approvedClient['id'], $wrongClient));
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $selfService['id']),
        InvalidArgumentException::class,
        'A client payload with the wrong identity is never returned with an authorized approval',
    );
    $store->transaction(fn() => $store->put('client', $approvedClient['id'], $approvedClient));

    // The own-account revocation service independently authorizes the target and the exact set.
    $missingClientGrant = array_replace($selfService, [
        'id' => str_repeat('e', 48),
        'client_id' => 'missing-client',
    ]);
    $store->transaction(fn() => $store->put('grant', $missingClientGrant['id'], $missingClientGrant));
    $beforeRevoke = $store->rows('grant');
    $beforeRevokeWrites = $GLOBALS['oauth_test_db']->writes ?? null;
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::revokeConnections(8, [$otherGrant['id']]),
        InvalidArgumentException::class,
        'Direct revocation has no administrator override',
    );
    $GLOBALS['admin_caps']['read'] = false;
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::revokeConnections(7, [$missingClientGrant['id']]),
        InvalidArgumentException::class,
        'Direct revocation requires native read authority',
    );
    $GLOBALS['admin_caps']['read'] = true;
    $validId = $missingClientGrant['id'];
    foreach (
        [
            [],
            ['target' => $validId],
            array_fill(0, 129, $validId),
            [$validId, $validId],
            [$validId, 7],
            [$validId, ''],
            [$validId, str_repeat('x', 129)],
            [$validId, bin2hex(random_bytes(24))],
            [$validId, strtoupper($validId)],
            [$validId, $otherGrant['id']],
            [$validId, $profileGrant['id']],
            [$validId, $unsupportedListGrant['id']],
        ] as $invalidIds
    ) {
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::revokeConnections(7, $invalidIds),
            InvalidArgumentException::class,
            'Direct revocation rejects malformed, inexact or unavailable selections before saving',
        );
        verify(
            ($GLOBALS['oauth_test_db']->writes ?? null) === $beforeRevokeWrites
                && $store->rows('grant') === $beforeRevoke,
            'An invalid member prevents even the first selected grant from being written',
        );
    }
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $db = $GLOBALS['oauth_test_db'];
        $fresh = array_replace($missingClientGrant, ['user_id' => 8]);
        $db->beforeTransaction = static function (OAuthTestDB $db) use ($validId, $fresh): void {
            $db->beforeTransaction = null;
            $db->rows['grant:' . $validId]['data'] = wp_json_encode($fresh);
        };
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::revokeConnections(7, [$oldGrant['id'], $validId]),
            InvalidArgumentException::class,
            'Revocation rechecks ownership using records read inside the transaction',
        );
        verify(
            $db->writes === $beforeRevokeWrites
                && $store->get('grant', $oldGrant['id']) === $oldGrant
                && $store->get('grant', $validId) === $fresh,
            'An ownership change at transaction start rejects the whole set without undoing that change',
        );
        $store->transaction(fn() => $store->put('grant', $validId, $missingClientGrant));
    }
    $optionsBeforeRevoke = $GLOBALS['test_options'];
    OnMyBehalf\OAuth\Approvals::revokeConnections(7, [$oldGrant['id'], $validId]);
    verify(
        $store->get('grant', $oldGrant['id']) === array_replace($oldGrant, ['revoked' => true])
            && $store->get('grant', $validId) === array_replace($missingClientGrant, ['revoked' => true])
            && $store->get('grant', $selfService['id']) === $selfService
            && $GLOBALS['test_options'] === $optionsBeforeRevoke,
        'Without working keys, own revocation removes exactly the selected old-address and missing-client ' .
        'approvals, preserving every other field',
    );
    $legacyEditor = array_replace($grant, [
        'id' => bin2hex(random_bytes(24)),
        'revoked' => false,
        'expires' => time() + 3600,
    ]);
    unset($legacyEditor['policy']);
    $store->transaction(
        fn() => $store->put('grant', $legacyEditor['id'], $legacyEditor, $legacyEditor['expires']),
    );
    $beforeUnsupported = $store->rows('grant');
    $unsupportedWrites = $GLOBALS['oauth_test_db']->writes ?? null;
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $legacyEditor['id']),
        InvalidArgumentException::class,
        'Unmarked approvals cannot be loaded through normal application UI',
    );
    foreach (['allow', 'disallow'] as $operation) {
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $legacyEditor['id'],
                [OAUTH_WRITE],
                $operation,
            ),
            InvalidArgumentException::class,
            'New action API never expands or transitions unmarked legacy approvals',
        );
    }
    verify(
        $store->rows('grant') === $beforeUnsupported,
        'Unsupported approval load/edits neither convert nor delete old data',
    );
    verify(
        ($GLOBALS['oauth_test_db']->writes ?? null) === $unsupportedWrites,
        'Normal UI never writes unsupported approval records',
    );
    $oldPolicyEditor = array_replace($legacyEditor, ['policy' => 'pre-mvp']);
    $store->transaction(
        fn() => $store->put('grant', $legacyEditor['id'], $oldPolicyEditor, $oldPolicyEditor['expires']),
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $legacyEditor['id']),
        InvalidArgumentException::class,
        'Marked old formats are also unavailable in normal approval UI',
    );
    foreach (['allow', 'disallow'] as $operation) {
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $legacyEditor['id'],
                [OAUTH_READ],
                $operation,
            ),
            InvalidArgumentException::class,
            'Marked old formats cannot be edited or converted',
        );
    }
    $_POST = array_replace($post, [
        'on_my_behalf_connections_nonce' => wp_create_nonce(
            'on_my_behalf_connections_7_' . $legacyEditor['id'],
        ),
        'on_my_behalf_connections' => [$legacyEditor['id'] => ['present' => '1', 'revoke' => '1']],
    ]);
    $oldPolicyWrites = $GLOBALS['oauth_test_db']->writes ?? null;
    rejectedAs(
        fn() => $admin->saveConnections(),
        OAuthAdminFailure::class,
        'Marked old formats cannot be revoked through normal approval forms',
    );
    verify(
        $store->get('grant', $legacyEditor['id']) === $oldPolicyEditor
            && ($GLOBALS['oauth_test_db']->writes ?? null) === $oldPolicyWrites,
        'Rejected old-format revocation leaves the exact native record untouched with no write',
    );
    $store->transaction(
        fn() => $store->put('grant', $legacyEditor['id'], $legacyEditor, $legacyEditor['expires']),
    );
    foreach (
        [
            [OAUTH_READ, OAUTH_READ],
            ['provider/registered-external'],
            ['missing/id'],
            ['key' => OAUTH_READ],
            [1],
            [false],
            [[OAUTH_READ]],
            [''],
        ] as $invalid
    ) {
        $snapshot = $store->rows('grant');
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], $invalid, 'allow'),
            InvalidArgumentException::class,
            'Action API strictly rejects malformed, duplicate or non-exposed IDs',
        );
        verify($store->rows('grant') === $snapshot, 'Invalid requests never change grants');
    }
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_READ], 'replace'),
        InvalidArgumentException::class,
        'Only explicit allow/disallow operations exist',
    );
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_WRITE], 'allow'),
        InvalidArgumentException::class,
        'Unverified original key material cannot expand an approval.',
    );
    $GLOBALS['test_options'] = $optionsBeforeEditor;
    $allowed = OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_WRITE], 'allow');
    verify(
        $allowed ===
            array_replace($selfService, ['abilities' => [OAUTH_READ, 'provider/unavailable', OAUTH_WRITE]]),
        'Allow merges selected IDs and preserves unavailable approved IDs plus all native metadata',
    );
    verify(
        $allowed === $store->get('grant', $selfService['id']),
        'Action API returns the exact verified saved grant',
    );
    verify(
        OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_WRITE], 'allow') ===
            $allowed,
        'Repeated allow does not duplicate stored IDs',
    );
    $disallowed = OnMyBehalf\OAuth\Approvals::updateAbilities(
        7,
        $selfService['id'],
        [OAUTH_READ],
        'disallow',
    );
    verify(
        $disallowed['abilities'] === ['provider/unavailable', OAUTH_WRITE],
        'Disallow touches only selected exposed IDs, not unavailable/off-page approvals',
    );
    $GLOBALS['eligible'] = false;
    $GLOBALS['enabled'] = false;
    verify(
        OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_READ], 'allow')[
            'abilities'
        ] === ['provider/unavailable', OAUTH_WRITE, OAUTH_READ],
        'Old disabled account/global metadata cannot restrict new-policy consent changes',
    );
    $GLOBALS['eligible'] = true;
    $GLOBALS['enabled'] = true;
    $reductionGrant = array_replace($selfService, [
        'abilities' => [OAUTH_READ, 'provider/unavailable', OAUTH_WRITE],
    ]);
    foreach ([null, '2', 1, 2, true, 'incomplete'] as $notReady) {
        // Every case must remove an existing approval, not pass through an already-absent no-op.
        $store->transaction(fn() => $store->put('grant', $selfService['id'], $reductionGrant));
        $GLOBALS['test_options'][Runtime::SETUP_OPTION] = $notReady;
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $selfService['id'],
                [OAUTH_OFFPAGE],
                'allow',
            ),
            InvalidArgumentException::class,
            'Allow requires exact explicit setup readiness',
        );
        verify(
            OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_READ], 'disallow') ===
                array_replace($reductionGrant, ['abilities' => ['provider/unavailable', OAUTH_WRITE]]),
            'Every unavailable setup state permits an actual reduction and preserves the complete remaining record',
        );
    }
    $GLOBALS['test_options'][Runtime::SETUP_OPTION] = '1';
    $GLOBALS['ssl'] = false;
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_READ], 'allow'),
        InvalidArgumentException::class,
        'Insecure HTTP cannot expand an approval',
    );
    verify(
        OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_WRITE], 'disallow')[
            'abilities'
        ] === ['provider/unavailable'],
        'HTTP does not prevent safely removing selected actions',
    );
    $GLOBALS['ssl'] = true;
    foreach (
        [
            ['abilities' => [OAUTH_READ, OAUTH_READ]],
            ['abilities' => ['key' => OAUTH_READ]],
            ['abilities' => [1]],
            ['expires' => time() + 60],
            ['user_id' => '7'],
            ['revoked' => '0'],
            ['id' => str_repeat('a', 47)],
            ['id' => str_repeat('A', 48)],
            ['id' => $otherGrant['id']],
        ] as $invalid
    ) {
        $malformed = array_replace($selfService, $invalid);
        $store->transaction(fn() => $store->put('grant', $selfService['id'], $malformed));
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $selfService['id']),
            RuntimeException::class,
            'Malformed persisted approval is a bounded storage failure, not a valid editor record',
        );
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $selfService['id'],
                [OAUTH_READ],
                'allow',
            ),
            RuntimeException::class,
            'Malformed persisted approval cannot be rewritten as a valid one',
        );
    }
    $store->transaction(fn() => $store->put('grant', $selfService['id'], $selfService));
    $invalidListing = array_replace($selfService, ['abilities' => ['invalid' => OAUTH_READ]]);
    $store->transaction(fn() => $store->put('grant', $selfService['id'], $invalidListing));
    $listingWrites = $GLOBALS['oauth_test_db']->writes ?? null;
    $invalidListAdmin = new OnMyBehalf\Admin\Applications();
    rejectedAs(
        fn() => $invalidListAdmin->prepareConnections($owner, []),
        UnexpectedValueException::class,
        'Corrupt current-format approvals fail listing rather than being ignored as unsupported old data',
    );
    ob_start();
    $invalidListAdmin->connectionSection($owner);
    $invalidListHtml = ob_get_clean();
    verify(
        str_contains($invalidListHtml, 'Saved application connection data is invalid')
            && !str_contains($invalidListHtml, 'No applications have been approved'),
        'Corrupt current data never produces empty-success approval UI',
    );
    verify(
        ($GLOBALS['oauth_test_db']->writes ?? null) === $listingWrites
            && $store->get('grant', $selfService['id']) === $invalidListing,
        'Listing failure does not repair, delete or rewrite corrupt current records',
    );
    $expiredCurrentListing = array_replace($selfService, ['expires' => time() - 60]);
    $store->transaction(
        fn() => $store->put(
            'grant',
            $selfService['id'],
            $expiredCurrentListing,
            $expiredCurrentListing['expires'],
        ),
    );
    $expiredListingAdmin = new OnMyBehalf\Admin\Applications();
    rejectedAs(
        fn() => $expiredListingAdmin->prepareConnections($owner, []),
        UnexpectedValueException::class,
        'Invalid current records cannot disappear from listing validation behind an expired storage deadline',
    );
    $store->transaction(fn() => $store->put('grant', $selfService['id'], $selfService));
    foreach (
        [
            ['client_id' => 'missing-client'],
            ['resource' => 'https://wrong.test/resource'],
            ['revoked' => true],
        ] as $unavailable
    ) {
        $saved = array_replace($selfService, $unavailable);
        $store->transaction(fn() => $store->put('grant', $selfService['id'], $saved));
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $selfService['id']),
            InvalidArgumentException::class,
            'Unavailable connections are not fake live editor records',
        );
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $selfService['id'],
                [OAUTH_WRITE],
                'allow',
            ),
            InvalidArgumentException::class,
            'Unavailable connections cannot gain actions',
        );
        verify(
            OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_READ], 'disallow')[
                'abilities'
            ] === ['provider/unavailable'],
            'Readable own records can still be restricted when client/resource/setup is unavailable',
        );
    }
    $store->transaction(fn() => $store->put('grant', $selfService['id'], $selfService));
    $GLOBALS['admin_caps']['read'] = false;
    rejectedAs(
        fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $selfService['id']),
        InvalidArgumentException::class,
        'Current-user read capability is always required',
    );
    $GLOBALS['admin_caps']['read'] = true;
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $db = $GLOBALS['oauth_test_db'];
        $db->beforeTransaction = static function (OAuthTestDB $db) use ($selfService): void {
            $db->beforeTransaction = null;
            $fresh = $selfService;
            $fresh['abilities'][] = OAUTH_OFFPAGE;
            $db->rows['grant:' . $selfService['id']]['data'] = wp_json_encode($fresh);
        };
        $merged = OnMyBehalf\OAuth\Approvals::updateAbilities(7, $selfService['id'], [OAUTH_WRITE], 'allow');
        verify(
            $merged['abilities'] === [OAUTH_READ, 'provider/unavailable', OAUTH_OFFPAGE, OAUTH_WRITE],
            'Serialized action merge uses the latest record, preserving a concurrent off-page selection',
        );
        $db->readFailure = true;
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::loadConnection(7, $selfService['id']),
            RuntimeException::class,
            'Storage read failures stay bounded and are never reported as empty grants',
        );
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $selfService['id'],
                [OAUTH_READ],
                'disallow',
            ),
            RuntimeException::class,
            'Prewrite storage read failure is not misreported as known invalid input',
        );
        $db->readFailure = false;
        $db->replaceFailure = true;
        $writesBefore = $db->writes;
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $selfService['id'],
                [OAUTH_READ],
                'disallow',
            ),
            RuntimeException::class,
            'Write failure is uncertainty, not a known invalid request',
        );
        verify($db->writes === $writesBefore + 1, 'A failed action write is not retried');
        $db->replaceFailure = false;
        $db->writeFilter = static function (array $row): array {
            if ($row['kind'] === 'grant') {
                $data = json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR);
                $data['unexpected'] = true;
                $row['data'] = wp_json_encode($data);
            }
            return $row;
        };
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $selfService['id'],
                [OAUTH_READ],
                'disallow',
            ),
            RuntimeException::class,
            'Whole-record read-back mismatch is reported as uncertainty',
        );
        $db->writeFilter = null;
        verify(
            $store->get('grant', $selfService['id']) === $merged,
            'Simulated pre-commit mismatch rolls back without reporting success',
        );
        $db->commitFailure = true;
        $beforeCommit = [$db->starts, $db->commits, $db->writes];
        rejectedAs(
            fn() => OnMyBehalf\OAuth\Approvals::updateAbilities(
                7,
                $selfService['id'],
                [OAUTH_READ],
                'disallow',
            ),
            RuntimeException::class,
            'Lost commit acknowledgement is reported honestly as uncertainty',
        );
        $db->commitFailure = false;
        verify(
            [$db->starts, $db->commits, $db->writes] ===
                array_map(static fn(int $value): int => $value + 1, $beforeCommit),
            'Uncertain commit makes exactly one transaction, commit and write, with no retry',
        );
        verify(
            !in_array(OAUTH_READ, $store->get('grant', $selfService['id'])['abilities'], true),
            'Commit uncertainty must not claim rollback: the saved restriction may already be effective',
        );
    }
    verify(
        $GLOBALS['test_options'] === $optionsBeforeEditor,
        'Editor operations never alter or provision OAuth keys.',
    );
    $GLOBALS['test_options'] = $optionsBeforeEditor;

    $decryptCredential = static function (string $value) use ($keys): array {
        return json_decode(
            OnMyBehalf\OAuth\Vendor\Defuse\Crypto\Crypto::decrypt(
                $value,
                OnMyBehalf\OAuth\Vendor\Defuse\Crypto\Key::loadFromAsciiSafeString($keys['encryption']),
            ),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );
    };
    $rewriteCredential = static function (
        string $value,
        array $changes,
    ) use (
        $decryptCredential,
        $keys,
    ): string {
        return OnMyBehalf\OAuth\Vendor\Defuse\Crypto\Crypto::encrypt(
            wp_json_encode(array_replace($decryptCredential($value), $changes)),
            OnMyBehalf\OAuth\Vendor\Defuse\Crypto\Key::loadFromAsciiSafeString($keys['encryption']),
        );
    };
    $issueForGrant = static function (array $record) use ($store, $params, $exchange, $body): array {
        $repo = new Repository($store);
        $server = Server::authorizationServer($repo);
        $response = $store->transaction(static function () use ($store, $repo, $server, $record, $params) {
            $store->put('grant', $record['id'], $record, $record['expires']);
            $repo->grant = $record;
            $auth = $server->validateAuthorizationRequest(
                (new ServerRequest('GET', 'https://example.test/authorize'))->withQueryParams($params),
            );
            $auth->setUser(new User(7));
            $auth->setAuthorizationApproved(true);
            return $server->completeAuthorizationRequest($auth, new Response());
        });
        parse_str(wp_parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $code);
        return $exchange(array_replace($body, ['code' => $code['code']]));
    };
    $firstId = bin2hex(random_bytes(24));
    $secondId = bin2hex(random_bytes(24));
    $firstApproval = $issueForGrant(array_replace($selfService, ['id' => $firstId]));
    $secondApproval = $issueForGrant(array_replace($selfService, ['id' => $secondId]));
    OnMyBehalf\OAuth\Approvals::revokeConnections(7, [$firstId]);
    denied(fn() => $validate($firstApproval['access_token']), 'The revoked approval cannot authorize access.');
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $firstApproval['refresh_token']])),
        'The revoked approval cannot renew its access.',
    );
    $renewedApproval = $exchange(array_replace($refresh, ['refresh_token' => $secondApproval['refresh_token']]));
    verify(
        $validate($renewedApproval['access_token'])->getAttribute('on_my_behalf_connection')['id'] ===
            $secondId,
        'Revocation leaves another approval for the same account and client able to renew and authorize.',
    );

    // The fixture's original consent is 31 days ago: the former absolute family deadline is already past.
    $rollingGrant = array_replace($selfService, [
        'id' => bin2hex(random_bytes(24)),
        'authorized_at' => time() - 31 * DAY_IN_SECONDS,
    ]);
    $formerFamilyDeadline = $rollingGrant['authorized_at'] + 30 * DAY_IN_SECONDS;
    $rolling = $issueForGrant($rollingGrant);
    $initialPayload = $decryptCredential($rolling['refresh_token']);
    verify(
        $initialPayload['expire_time'] >= time() + 30 * DAY_IN_SECONDS - 2
            && $initialPayload['expire_time'] <= time() + 30 * DAY_IN_SECONDS,
        'Refresh inactivity lifetime is exactly 30 days',
    );
    $rollingClaims = json_decode(
        base64_decode(strtr(explode('.', $rolling['access_token'])[1], '-_', '+/')),
        true,
    );
    verify(
        $rollingClaims['exp'] - $rollingClaims['iat'] > 299
            && $rollingClaims['exp'] - $rollingClaims['iat'] <= 300,
        'Access token TTL is five minutes (serialization may be slightly later than issuance)',
    );
    $GLOBALS['enabled'] = false;
    $GLOBALS['eligible'] = false;
    verify(
        $validate($rolling['access_token'])->getAttribute('on_my_behalf_connection')['policy'] ===
            'self-service',
        'Real self-service tokens ignore retired global/account disablement',
    );
    $GLOBALS['enabled'] = true;
    $GLOBALS['eligible'] = true;
    $GLOBALS['test_options'][Runtime::SETUP_OPTION] = null;
    denied(
        fn() => $validate($rolling['access_token']),
        'Missing native activation readiness denies even self-service tokens',
        RuntimeException::class,
    );
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $rolling['refresh_token']])),
        'Missing readiness cannot renew a self-service family',
        RuntimeException::class,
    );
    $GLOBALS['test_options'][Runtime::SETUP_OPTION] = '1';
    // Simulate 29 days of inactivity without waiting or changing the process/global clock.
    $remainingExpiry = time() + 600;
    $nearExpiry = $rewriteCredential($rolling['refresh_token'], ['expire_time' => $remainingExpiry]);
    $store->transaction(function () use ($store, $initialPayload, $remainingExpiry): void {
        $row = $store->get('refresh', $initialPayload['refresh_token_id']);
        $row['expires'] = $remainingExpiry;
        $store->put('refresh', $initialPayload['refresh_token_id'], $row, $remainingExpiry);
    });
    $rollingRequest = array_replace($refresh, ['refresh_token' => $nearExpiry]);
    $renewed = $exchange($rollingRequest);
    $renewedPayload = $decryptCredential($renewed['refresh_token']);
    verify(
        time() > $formerFamilyDeadline
            && $renewedPayload['expire_time'] > $remainingExpiry
            && $renewedPayload['expire_time'] > $formerFamilyDeadline,
        'A valid self-service refresh renews beyond the former 30-day absolute-family boundary',
    );
    verify(
        $store->get('grant', $rollingGrant['id']) === $rollingGrant,
        'Renewal never changes immutable user/client/resource or approval policy/expiry',
    );
    $consumed = $store->get('refresh', $initialPayload['refresh_token_id']);
    verify(
        $consumed['used'] === true && $consumed['expires'] === $remainingExpiry,
        'Consumed refresh retains its original encoded expiration, not a new family deadline',
    );
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        verify(
            $GLOBALS['oauth_test_db']->rows['refresh:' . $initialPayload['refresh_token_id']]['expires'] ===
                $remainingExpiry,
            'Consumed refresh tombstone has bounded storage expiry, never expires=0',
        );
    }
    denied(
        fn() => $exchange($rollingRequest),
        'Live consumed refresh replay is rejected beyond the former family boundary',
    );
    denied(
        fn() => $validate($renewed['access_token']),
        'Live consumed refresh replay revokes its successor family beyond the former boundary',
    );
    verify(
        $store->get('grant', $rollingGrant['id'])['revoked'] === true,
        'Post-boundary replay revocation survives transaction rollback',
    );

    $expiredGrant = array_replace($rollingGrant, ['id' => bin2hex(random_bytes(24))]);
    $first = $issueForGrant($expiredGrant);
    $firstPayload = $decryptCredential($first['refresh_token']);
    $successor = $exchange(array_replace($refresh, ['refresh_token' => $first['refresh_token']]));
    $expiredConsumed = $rewriteCredential($first['refresh_token'], ['expire_time' => time() - 1]);
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $expiredConsumed])),
        'Expired encrypted consumed credential can never mint a token',
    );
    verify(
        $validate($successor['access_token'])->getAttribute('on_my_behalf_connection')['id'] ===
            $expiredGrant['id'],
        'Expired encrypted replay is not treated as live-used replay: successor stays usable',
    );
    $successorPayload = $decryptCredential($successor['refresh_token']);
    $expiredUnused = $rewriteCredential($successor['refresh_token'], ['expire_time' => time() - 1]);
    $beforeExpiryAttempt = $store->rows('refresh');
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $expiredUnused])),
        'Expired encrypted unused credential cannot renew even with retained live storage',
    );
    verify(
        $store->rows('refresh') === $beforeExpiryAttempt
            && !$store->get('grant', $expiredGrant['id'])['revoked'],
        'Expired-vs-used rejection neither mints, extends nor unnecessarily revokes',
    );
    // A retained expired row cannot renew or revoke successors merely because cleanup has not run.
    $store->transaction(function () use ($store, $firstPayload): void {
        $row = $store->get('refresh', $firstPayload['refresh_token_id']);
        $row['expires'] = time() - 1;
        $store->put('refresh', $firstPayload['refresh_token_id'], $row, time() + 60);
    });
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $first['refresh_token']])),
        'Retained used row with expired encoded lifetime is rejected without extending it',
    );
    verify(
        !$store->get('grant', $expiredGrant['id'])['revoked'],
        'Expired retained tombstone does not trigger live replay-family revocation',
    );

    $savedSuccessorRow = $store->get('refresh', $successorPayload['refresh_token_id']);
    foreach (
        [
            ['used' => '0'],
            ['used' => 1],
            ['grant_id' => []],
            ['grant_id' => ''],
            ['grant_id' => str_repeat('a', 47)],
            ['grant_id' => str_repeat('A', 48)],
            ['expires' => 0],
            ['expires' => 'later'],
            ['used' => true, 'expires' => null],
        ] as $malformed
    ) {
        $bad = array_replace($savedSuccessorRow, $malformed);
        $store->transaction(
            fn() => $store->put('refresh', $successorPayload['refresh_token_id'], $bad, time() + 60),
        );
        denied(
            fn() => $exchange(array_replace($refresh, ['refresh_token' => $successor['refresh_token']])),
            'Malformed credential records fail closed before rotation',
        );
        verify(
            !$store->get('grant', $expiredGrant['id'])['revoked'],
            'Malformed stored use markers cannot manufacture replay-family revocations',
        );
    }
    $missingExpiry = $savedSuccessorRow;
    unset($missingExpiry['expires']);
    $store->transaction(
        fn() => $store->put('refresh', $successorPayload['refresh_token_id'], $missingExpiry, time() + 60),
    );
    denied(
        fn() => $exchange(array_replace($refresh, ['refresh_token' => $successor['refresh_token']])),
        'New-policy credential rows must carry their bounded original expiry',
    );
    $store->transaction(
        fn() => $store->put(
            'refresh',
            $successorPayload['refresh_token_id'],
            $savedSuccessorRow,
            $savedSuccessorRow['expires'],
        ),
    );
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $db = $GLOBALS['oauth_test_db'];
        $key = 'refresh:' . $successorPayload['refresh_token_id'];
        $savedRow = $db->rows[$key];
        foreach (['null', 'true', '"scalar"', '{broken'] as $malformedJson) {
            $db->rows[$key]['data'] = $malformedJson;
            $rejection = UnexpectedValueException::class;
            if ($malformedJson === '{broken') {
                $rejection = JsonException::class;
            }
            denied(
                fn() => $exchange(array_replace($refresh, ['refresh_token' => $successor['refresh_token']])),
                'Invalid stored credential JSON never becomes a missing/usable credential',
                $rejection,
            );
        }
        $db->rows[$key] = $savedRow;
    }
    $afterMalformed = $exchange(array_replace($refresh, ['refresh_token' => $successor['refresh_token']]));
    verify(
        isset($afterMalformed['access_token']) && !$store->get('grant', $expiredGrant['id'])['revoked'],
        'Malformed-record failures leave the legitimate successor usable after data repair',
    );

    // Simulate credentials that existed before an approval became unsupported. None may mint or rotate.
    foreach (
        [
            ['policy' => null, 'expires' => time() + 3600],
            ['policy' => null, 'expires' => 0],
            ['policy' => 'pre-mvp', 'expires' => time() + 3600],
            ['policy' => 'pre-mvp', 'expires' => 0],
            ['policy' => 'self-service', 'expires' => time() + 3600],
        ] as $index => $unsupported
    ) {
        $seed = array_replace($grant, ['id' => bin2hex(random_bytes(24))]);
        $issued = $issueForGrant($seed);
        $payload = $decryptCredential($issued['refresh_token']);
        $old = array_replace($seed, $unsupported);
        if ($unsupported['policy'] === null) {
            unset($old['policy']);
        }
        $credentialId = 'unsupported-code-' . $index;
        $credential = ['grant_id' => $old['id'], 'used' => false, 'expires' => time() + 300];
        $store->transaction(function () use ($store, $old, $credential, $credentialId): void {
            $store->put('grant', $old['id'], $old, $old['expires']);
            $store->put('code', $credentialId, $credential, $credential['expires']);
        });
        $beforeRejection = [
            $store->rows('grant'),
            $store->rows('token'),
            $store->rows('code'),
            $store->rows('refresh'),
        ];
        $writesBeforeRejection = $GLOBALS['oauth_test_db']->writes ?? null;
        $unsupportedRepo = new Repository($store);
        verify(
            !$unsupportedRepo->validGrant($old),
            'Unmarked, old-policy and invalid-current approvals never grant protocol authority',
        );
        verify(
            $unsupportedRepo->isAuthCodeRevoked($credentialId),
            'A retained unsupported code cannot bind for token issuance',
        );
        $unsupportedRepo->grant = $old;
        denied(
            fn() => $unsupportedRepo->getNewToken(
                new OnMyBehalf\OAuth\Client($client),
                [new OnMyBehalf\OAuth\Scope()],
                '7',
            ),
            'Unsupported approvals cannot mint access tokens even with old opt-in enabled',
        );
        $unsupportedServer = Server::authorizationServer($unsupportedRepo);
        denied(function () use ($unsupportedServer, $request, $store): void {
            $store->transaction(function () use ($unsupportedServer, $request): void {
                $auth = $unsupportedServer->validateAuthorizationRequest($request);
                $auth->setUser(new User(7));
                $auth->setAuthorizationApproved(true);
                $unsupportedServer->completeAuthorizationRequest($auth, new Response());
            });
        }, 'Unsupported approvals cannot complete authorization or issue a code');
        denied(
            fn() => $validate($issued['access_token']),
            'Previously issued unsupported access tokens never authenticate',
        );
        denied(
            fn() => $exchange(array_replace($refresh, ['refresh_token' => $issued['refresh_token']])),
            'Previously issued unsupported refresh tokens never rotate or mint successors',
        );
        verify(
            [$store->rows('grant'), $store->rows('token'), $store->rows('code'), $store->rows('refresh')] ===
                $beforeRejection,
            'Protocol rejection leaves old approvals and credentials unchanged',
        );
        verify(
            ($GLOBALS['oauth_test_db']->writes ?? null) === $writesBeforeRejection,
            'Unsupported protocol operations perform no storage writes',
        );

        $row = $store->get('refresh', $payload['refresh_token_id']);
        $row['used'] = true;
        $store->transaction(
            fn() => $store->put('refresh', $payload['refresh_token_id'], $row, $row['expires']),
        );
        $writesBeforeReplay = $GLOBALS['oauth_test_db']->writes ?? null;
        denied(
            fn() => $exchange(array_replace($refresh, ['refresh_token' => $issued['refresh_token']])),
            'Unsupported used refresh credentials cannot authorize replay-family mutation',
        );
        verify(
            $store->get('grant', $old['id']) === $old
                && ($GLOBALS['oauth_test_db']->writes ?? null) === $writesBeforeReplay,
            'Unsupported used replay neither revokes nor converts old approvals',
        );
    }
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $uncertainGrant = array_replace($selfService, ['id' => bin2hex(random_bytes(24))]);
        $uncertainTokens = $issueForGrant($uncertainGrant);
        $uncertainRequest = array_replace($refresh, ['refresh_token' => $uncertainTokens['refresh_token']]);
        $db = $GLOBALS['oauth_test_db'];
        $db->commitFailure = true;
        $beforeCommit = [$db->starts, $db->commits];
        rejectedAs(
            fn() => $exchange($uncertainRequest),
            RuntimeException::class,
            'Uncertain rotation commit returns no credential response',
        );
        $db->commitFailure = false;
        verify(
            [$db->starts, $db->commits] === [$beforeCommit[0] + 1, $beforeCommit[1] + 1],
            'Protocol rotation never retries an uncertain commit',
        );
        denied(
            fn() => $validate($uncertainTokens['access_token']),
            'An uncertain but applied rotation keeps the old token fail-closed',
        );
        denied(
            fn() => $exchange($uncertainRequest),
            'Explicit replay after uncertain rotation is rejected, not retried automatically',
        );
        verify(
            $store->get('grant', $uncertainGrant['id'])['revoked'] === true,
            'Uncertain committed rotation retains replay evidence that revokes successors',
        );
    }
    // Invoke the production consent POST with native-session doubles, intercepting only its final redirect.
    $consentTx = str_repeat('d', 64);
    $boundState = ' abc+123 & value ';
    $consentRecord = [
        'identity' => Runtime::identity($store),
        'params' => array_replace($params, ['state' => $boundState]),
        'user_id' => 7,
        'session' => hash('sha256', wp_get_session_token()),
        'used' => false,
    ];
    $store->transaction(fn() => $store->put('consent', $consentTx, $consentRecord, time() + 600));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $consentPost = [
        'transaction' => $consentTx,
        '_wpnonce' => 'valid-on_my_behalf_consent_' . $consentTx,
        'state' => 'ignored-form-state',
    ];
    $beforeDecision = [$store->rows('grant'), $store->rows('code'), $GLOBALS['oauth_test_db']->writes ?? null];
    $invalidPosts = [
        'missing decision' => ['abilities' => [OAUTH_WRITE]],
        'unknown decision' => ['decision' => 'unknown'],
        'array decision' => ['decision' => ['approve']],
    ];
    $invalidSelections = [
        '[',
        'null',
        wp_json_encode((object) ['0' => OAUTH_WRITE]),
        wp_json_encode([OAUTH_WRITE, OAUTH_WRITE]),
        wp_json_encode(['provider/registered-external']),
        wp_json_encode(['test/unavailable']),
        [],
    ];
    foreach ($invalidSelections as $index => $compact) {
        $invalidPosts['invalid packed choice ' . $index] = ['decision' => 'approve', 'selected_abilities' => $compact];
    }
    $invalidPosts['both encodings'] = [
        'decision' => 'approve',
        'selected_abilities' => wp_json_encode([OAUTH_WRITE]),
        'abilities' => [OAUTH_READ],
    ];
    foreach ($invalidPosts as $case => $invalidPost) {
        $_POST = $consentPost + $invalidPost;
        unset($GLOBALS['consent_redirect']);
        $status = null;
        try {
            (new OnMyBehalf\Admin\Consent())->authorize();
        } catch (OAuthAdminFailure $error) {
            $status = $error->status;
        }
        verify(
            $status === 400 && !isset($GLOBALS['consent_redirect'])
                && $store->get('consent', $consentTx)['used'] === false,
            'Invalid consent responds locally without redirecting or consuming the transaction: ' . $case,
        );
        $afterDecision = [$store->rows('grant'), $store->rows('code'), $GLOBALS['oauth_test_db']->writes ?? null];
        verify($beforeDecision === $afterDecision, 'Invalid consent creates no grant or code and makes no writes');
    }

    $GLOBALS['admin_caps']['edit_theme_options'] = true;
    $selected = [OAUTH_WRITE, 'provider/registered-external'];
    $_POST = $consentPost + ['decision' => 'approve', 'selected_abilities' => wp_json_encode($selected)];
    $GLOBALS['eligible'] = false;
    $GLOBALS['enabled'] = false;
    try {
        (new OnMyBehalf\Admin\Consent())->authorize();
    } catch (OAuthAdminFailure) {
    }
    verify(
        isset($GLOBALS['consent_redirect']),
        'A native logged-in reader can consent despite old account/global saved-off state',
    );
    parse_str(wp_parse_url($GLOBALS['consent_redirect'], PHP_URL_QUERY), $consentResult);
    verify(
        ($consentResult['state'] ?? null) === $boundState,
        'Approval echoes the exact server-bound state, including whitespace, and ignores a submitted form value',
    );
    $consentPayload = $decryptCredential($consentResult['code']);
    $consentCode = $store->get('code', $consentPayload['auth_code_id']);
    $consented = $store->get('grant', $consentCode['grant_id']);
    verify(
        preg_match('/^[a-f0-9]{48}$/D', $consented['id']) === 1
            && $consented['policy'] === 'self-service'
            && $consented['expires'] === 0
            && $consented['abilities'] === $selected,
        'Packed approval stores exact built-in and third-party IDs only when the user has the provider capability',
    );
    verify(
        $consented['user_id'] === 7
            && $consented['client_id'] === $params['client_id']
            && $consented['resource'] === Server::resource(),
        'Fresh consent binds exactly the native user/client/canonical resource',
    );
    verify($store->get('consent', $consentTx)['used'] === true, 'Consent remains one-use and session-bound');
    verify(
        $store->get('grant', $legacyEditor['id']) === $legacyEditor,
        'Explicit fresh authorization does not silently rewrite a different legacy approval',
    );

    unset($GLOBALS['admin_caps']['edit_theme_options']);
    $blockedTx = hash('sha256', 'capability-changed-during-consent');
    $store->transaction(fn() => $store->put('consent', $blockedTx, $consentRecord, time() + 600));
    $GLOBALS['abilities'][] = oauthTestAbility(OAUTH_RESTRICTED, ['edit_theme_options']);
    $GLOBALS['admin_caps']['edit_theme_options'] = true;
    verify(
        OnMyBehalf\Utils\AbilityAccess::allows(7, OAUTH_RESTRICTED),
        'The declared capability permits the choice before a change of access',
    );
    unset($GLOBALS['admin_caps']['edit_theme_options'], $GLOBALS['consent_redirect']);
    $beforeDenied = [$store->rows('grant'), $store->rows('code'), $GLOBALS['oauth_test_db']->writes ?? null];
    $_POST = [
        'transaction' => $blockedTx,
        '_wpnonce' => 'valid-on_my_behalf_consent_' . $blockedTx,
        'decision' => 'approve',
        'abilities' => [OAUTH_READ, OAUTH_RESTRICTED],
    ];
    rejectedAs(
        fn() => (new OnMyBehalf\Admin\Consent())->authorize(),
        OAuthAdminFailure::class,
        'Consent cannot approve a selection after a declared capability is withdrawn',
    );
    verify(
        !isset($GLOBALS['consent_redirect']) && $store->get('consent', $blockedTx)['used'] === false,
        'An unavailable choice neither redirects to the app nor consumes consent',
    );
    verify(
        $beforeDenied === [
            $store->rows('grant'),
            $store->rows('code'),
            $GLOBALS['oauth_test_db']->writes ?? null,
        ],
        'The entire mixed selection is rejected without any writes',
    );
    array_pop($GLOBALS['abilities']);

    $registeredClient = $store->get('client', $params['client_id']);
    foreach (
        [
            '' => '',
            '   ' => '',
            $registeredClient['name'] => '',
            '<b>Laptop</b>' => 'Laptop',
            'Éditorial laptop' => 'Éditorial laptop',
            str_repeat('a', 100) => str_repeat('a', 100),
        ] as $inputName => $expectedName
    ) {
        $nameTx = hash('sha256', 'approval-label-' . $inputName);
        $store->transaction(fn() => $store->put('consent', $nameTx, $consentRecord, time() + 600));
        $beforeLabels = $store->rows('grant');
        $_POST = [
            'transaction' => $nameTx,
            '_wpnonce' => 'valid-on_my_behalf_consent_' . $nameTx,
            'decision' => 'approve',
            'approval_name' => $inputName,
            'abilities' => [OAUTH_READ],
        ];
        unset($GLOBALS['consent_redirect']);
        try {
            (new OnMyBehalf\Admin\Consent())->authorize();
        } catch (OAuthAdminFailure) {
        }
        verify(isset($GLOBALS['consent_redirect']), 'Valid optional approval names complete normal consent');
        parse_str(wp_parse_url($GLOBALS['consent_redirect'], PHP_URL_QUERY), $namedResult);
        $namedPayload = $decryptCredential($namedResult['code']);
        $namedCode = $store->get('code', $namedPayload['auth_code_id']);
        $namedGrant = $store->get('grant', $namedCode['grant_id']);
        verify(
            ($namedGrant['label'] ?? '') === $expectedName
                && ($expectedName !== '' || !array_key_exists('label', $namedGrant)),
            'Only an explicit different nonempty name adds sanitized personal display metadata',
        );
        verify(
            $namedGrant['user_id'] === 7
                && $namedGrant['abilities'] === [OAUTH_READ]
                && $namedGrant['client_id'] === $params['client_id'],
            'Personal names do not alter the selected identities or user/client binding',
        );
        verify(
            $store->get('client', $params['client_id']) === $registeredClient,
            'Personal names never rename or otherwise modify the registered client',
        );
        foreach ($beforeLabels as $unchangedGrant) {
            verify(
                $store->get('grant', $unchangedGrant['id']) === $unchangedGrant,
                'Naming a fresh approval leaves every earlier account approval unchanged',
            );
        }
    }
    foreach ([null, [], false, 5, str_repeat('x', 101), "\xff"] as $index => $invalidName) {
        $nameTx = hash('sha256', 'invalid-approval-label-' . $index);
        $store->transaction(fn() => $store->put('consent', $nameTx, $consentRecord, time() + 600));
        $beforeLabels = [$store->rows('grant'), $store->rows('code')];
        $beforeWrites = $GLOBALS['oauth_test_db']->writes;
        $_POST = [
            'transaction' => $nameTx,
            '_wpnonce' => 'valid-on_my_behalf_consent_' . $nameTx,
            'decision' => 'approve',
            'approval_name' => $invalidName,
            'abilities' => [],
        ];
        unset($GLOBALS['consent_redirect']);
        try {
            (new OnMyBehalf\Admin\Consent())->authorize();
        } catch (OAuthAdminFailure) {
        }
        verify(
            !isset($GLOBALS['consent_redirect']) && !$store->get('consent', $nameTx)['used'],
            'Malformed, oversize and invalid UTF-8 names fail before consuming consent',
        );
        verify(
            [$store->rows('grant'), $store->rows('code')] === $beforeLabels
                && $GLOBALS['oauth_test_db']->writes === $beforeWrites,
            'Rejected labels create no approval/code or storage writes',
        );
    }
    $denyTx = str_repeat('e', 64);
    $store->transaction(fn() => $store->put('consent', $denyTx, $consentRecord, time() + 600));
    $_POST = [
        'transaction' => $denyTx,
        '_wpnonce' => 'valid-on_my_behalf_consent_' . $denyTx,
        'decision' => 'deny',
        'abilities' => [],
        'approval_name' => [],
    ];
    unset($GLOBALS['consent_redirect']);
    $beforeDenial = $store->rows('grant');
    try {
        (new OnMyBehalf\Admin\Consent())->authorize();
    } catch (OAuthAdminFailure) {
    }
    parse_str(wp_parse_url($GLOBALS['consent_redirect'], PHP_URL_QUERY), $deniedConsent);
    verify(
        ($deniedConsent['error'] ?? null) === 'access_denied'
            && !isset($deniedConsent['code'])
            && ($deniedConsent['state'] ?? null) === $boundState,
        'Native consent denial returns the real League denial with exact whitespace in state and no code',
    );
    verify(
        $store->rows('grant') === $beforeDenial && $store->get('consent', $denyTx)['used'],
        'Deny consumes consent without creating an approval',
    );
    foreach (
        ['stale-selection' => ['provider/removed'], 'throwing-catalog' => [OAUTH_WRITE]] as $case => $selection
    ) {
        $cancelTx = hash('sha256', 'cancel-' . $case);
        $store->transaction(fn() => $store->put('consent', $cancelTx, $consentRecord, time() + 600));
        $beforeCodes = $store->rows('code');
        $_POST = [
            'transaction' => $cancelTx,
            '_wpnonce' => 'valid-on_my_behalf_consent_' . $cancelTx,
            'decision' => 'approve',
            'abilities' => $selection,
        ];
        $GLOBALS['ability_catalog_failure'] = $case === 'throwing-catalog';
        unset($GLOBALS['consent_redirect']);
        try {
            (new OnMyBehalf\Admin\Consent())->authorize();
        } catch (OAuthAdminFailure) {
        }
        verify(
            !isset($GLOBALS['consent_redirect']) && $store->get('consent', $cancelTx)['used'] === false,
            'Approval still requires current allowed selections and an available catalog: ' . $case,
        );
        verify(
            $store->rows('grant') === $beforeDenial && $store->rows('code') === $beforeCodes,
            'Rejected approval creates neither grant nor code: ' . $case,
        );
        $_POST['decision'] = 'deny';
        $_POST['approval_name'] = [];
        $_POST['selected_abilities'] = [];
        $catalogReads = $GLOBALS['ability_catalog_reads'];
        try {
            (new OnMyBehalf\Admin\Consent())->authorize();
        } catch (OAuthAdminFailure) {
        }
        unset($GLOBALS['ability_catalog_failure']);
        verify(
            isset($GLOBALS['consent_redirect']),
            'Cancel completes despite unused selections or catalog failure: ' . $case,
        );
        parse_str(wp_parse_url($GLOBALS['consent_redirect'], PHP_URL_QUERY), $cancelled);
        verify(
            ($cancelled['error'] ?? null) === 'access_denied'
                && ($cancelled['state'] ?? null) === $boundState
                && !array_key_exists('code', $cancelled),
            'Cancel returns the exact League denial and bound state without an authorization code: ' . $case,
        );
        verify(
            $store->rows('grant') === $beforeDenial && $store->rows('code') === $beforeCodes,
            'Cancel creates neither an approval nor a stored authorization code: ' . $case,
        );
        verify(
            $store->get('consent', $cancelTx)['used'] === true
                && $GLOBALS['ability_catalog_reads'] === $catalogReads,
            'Cancel consumes its transaction without consulting providers: ' . $case,
        );
    }
    $blockedTx = str_repeat('f', 64);
    $store->transaction(fn() => $store->put('consent', $blockedTx, $consentRecord, time() + 600));
    $_POST = [
        'transaction' => $blockedTx,
        '_wpnonce' => 'valid-on_my_behalf_consent_' . $blockedTx,
        'decision' => 'approve',
        'abilities' => [OAUTH_WRITE],
    ];
    foreach (['read', 'setup', 'https'] as $blockedReason) {
        $GLOBALS['admin_caps']['read'] = $blockedReason !== 'read';
        $GLOBALS['test_options'][Runtime::SETUP_OPTION] = $blockedReason === 'setup' ? null : '1';
        $GLOBALS['ssl'] = $blockedReason !== 'https';
        unset($GLOBALS['consent_redirect']);
        try {
            (new OnMyBehalf\Admin\Consent())->authorize();
        } catch (OAuthAdminFailure) {
        }
        verify(
            !isset($GLOBALS['consent_redirect']) && $store->get('consent', $blockedTx)['used'] === false,
            'Read capability, exact setup readiness and HTTPS each gate new consent without consuming it',
        );
        verify(
            $store->rows('grant') === $beforeDenial,
            'Blocked consent never provisions or rewrites an approval',
        );
    }
    $GLOBALS['admin_caps']['read'] = true;
    $GLOBALS['test_options'][Runtime::SETUP_OPTION] = '1';
    $GLOBALS['ssl'] = true;
    $GLOBALS['eligible'] = true;
    $GLOBALS['enabled'] = true;

    // Runtime must reject deployment regressions even on an HTTPS request after successful setup.
    verify(
        Server::hasAllowedUrls(),
        'All canonical/advertised URLs are valid HTTPS under the baseline configuration',
    );
    verify(
        (new Server())->metadata('authorization-server')->get_status() === 200,
        'Secure complete setup publishes metadata through the production controller',
    );
    foreach (
        [
            'on-my-behalf/v1/mcp',
            'issuer',
            'authorization',
            'on-my-behalf/v1/oauth/token',
            'on-my-behalf/v1/oauth/register',
            'on-my-behalf/v1/oauth/protected-resource',
            'on-my-behalf/v1/oauth/authorization-server',
        ] as $key
    ) {
        $GLOBALS['server_url_overrides'] = [$key => 'http://example.test/insecure'];
        $GLOBALS['rest_body_reads'] = 0;
        verify(
            !Server::hasAllowedUrls(),
            'Each canonical/advertised server URL must independently remain HTTPS',
        );
        verify(
            (new Server())->metadata('authorization-server')->get_status() === 503
                && (new Server())->metadata('protected-resource')->get_status() === 503,
            'Insecure configured URL is never advertised as working OAuth metadata',
        );
        verify(
            (new Server())->token(new RequestBodyProbe())->get_status() === 503
                && (new Server())->register(new RequestBodyProbe())->get_status() === 503
                && $GLOBALS['rest_body_reads'] === 0,
            'Unsafe URL configuration gates token and registration before credential/body parsing',
        );
        denied(
            fn() => Server::validateAuthorizationParameters($params),
            'Fresh consent cannot accept an insecure server configuration',
            InvalidArgumentException::class,
        );
        verify(
            !$repo->validGrant($consented),
            'Existing credentials cannot bypass insecure current URL configuration',
        );
    }
    foreach (
        [
            'https:///missing-host',
            'https://user:placeholder@example.test/token',
            'https://example.test/token#fragment',
        ] as $badUrl
    ) {
        $GLOBALS['server_url_overrides'] = ['on-my-behalf/v1/oauth/token' => $badUrl];
        verify(
            !Server::hasAllowedUrls(),
            'Malformed, credential-bearing and fragment server URLs fail closed without rewriting',
        );
    }
    $GLOBALS['server_url_overrides'] = [];
    // Exercise real GET rendering for all registration methods; native helpers are isolated doubles.
    $viewParams = $params;
    $viewParams['client_id'] = 'consent-view-client';
    $viewParams['redirect_uri'] = 'https://view-client.test/callback';
    $viewParams['state'] = '<opaque>%2B+&=[]';
    foreach (['dynamic', 'manual', 'historical'] as $registrationKind) {
        $viewClient = [
            'id' => 'consent-view-client',
            'name' => 'Trusted <Brand>',
            'redirects' => [$viewParams['redirect_uri']],
            'confidential' => false,
            'secret_hash' => '',
            'revoked' => false,
        ];
        if ($registrationKind === 'dynamic') {
            $viewClient += ['dynamic' => true, 'expires' => time() + 3600];
        }
        if ($registrationKind === 'manual') {
            $viewClient += ['dynamic' => false, 'owner_id' => 7, 'expires' => 0];
        }
        $store->transaction(fn() => $store->put('client', $viewClient['id'], $viewClient));
        $_GET = $viewParams + [
            'action' => 'on_my_behalf_oauth_authorize',
            'unrecognized' => ['private' => 'not a protocol field'],
        ];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $beforeView = $store->rows('grant');
        $screenUrl = '';
        try {
            (new OnMyBehalf\Admin\Consent())->authorize();
        } catch (OAuthAdminRedirect $redirect) {
            $screenUrl = $redirect->url;
        }
        parse_str(wp_parse_url($screenUrl, PHP_URL_QUERY) ?? '', $screenQuery);
        verify(
            wp_parse_url($screenUrl, PHP_URL_PATH) === '/wp-admin/profile.php'
                && array_diff_key(
                    $screenQuery,
                    array_fill_keys(['page', 'user_id', 'view', 'transaction'], true),
                ) === []
                && ($screenQuery['page'] ?? '') === 'on-my-behalf-access'
                && ($screenQuery['view'] ?? '') === 'consent',
            'Authorization directs only its session-bound transaction to the native own-user screen',
        );
        $viewTx = $screenQuery['transaction'];
        $viewRecord = $store->get('consent', $viewTx);
        verify(
            $viewRecord['params'] === $viewParams
                && $viewRecord['user_id'] === 7
                && $viewRecord['used'] === false
                && $viewRecord['session'] === hash('sha256', wp_get_session_token()),
            'Pending consent keeps the exact protocol fields and does not retain extra query parameters',
        );
        ob_start();
        OnMyBehalf\Admin\Consent::renderForm(...OnMyBehalf\Admin\Consent::loadScreen($viewTx));
        $view = ob_get_clean();
        verify(
            str_contains($view, 'The application supplies this name')
                && str_contains($view, 'Trusted &lt;Brand&gt;'),
            'DCR, user-owned manual and historical consent each explain that the software name is self-asserted',
        );
        verify(
            str_contains($view, 'Approve selected abilities')
                && !str_contains($view, 'checked="checked"')
                && $store->rows('grant') === $beforeView,
            'Rendering unchecked consent never grants account access',
        );
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $view, LIBXML_NOERROR | LIBXML_NOWARNING);
        $page = new DOMXPath($document);
        verify(
            $page->query(
                '//div[h1="Authorize Application"]/div[h2[contains(., "Trusted <Brand>")]]/dl[dt="Website" and ' .
                'dt="Signed in as" and dt="Return to"]/dd[code="https://view-client.test"]',
            )->length === 1,
            'Consent leads with application, website, account and callback origin',
        );
        verify(
            $page->query(
                '//div[@class="card auth-app-card"]/details[summary="Connection details" and ' .
                './/code="https://view-client.test/callback" and not(@open)]',
            )->length === 1,
            'The exact callback address is available in native disclosure',
        );
        verify(
            $page->query(
                '//div[@class="card auth-app-card"]/p[contains(., "Only approve a connection you ' .
                'started")]/following-sibling::form//h2[.="Choose what to allow"]',
            )->length === 1,
            'The inline trust guidance precedes every choice',
        );
        verify(
            $page->query(
                '//form/div[@data-on-my-behalf-choose and ' .
                './/div[@data-on-my-behalf-actions]]/following-sibling::div'
                . '[@data-on-my-behalf-decision]/div[label="Name ' .
                'in your Applications list (optional)" and p[contains(., "Leave blank to use the application’s ' .
                'name.")]]/input[@name="approval_name" and @value="Trusted <Brand>" and not(@required)]',
            )->length === 1,
            'The optional name and fallback explanation follow the picker',
        );
        verify(
            $page->query('//form[@method="post"]')->item(0)->getAttribute('action') ===
                Server::authorizationUrl(),
            'The native screen submits only to the original OAuth handler',
        );
        verify(
            $page->query('//form//button[@name="decision" and @value="approve" and not(@disabled)]')
                ->length === 1
                && $page->query('//form//noscript/p[contains(., "the application will have no abilities")]')
                    ->length === 1,
            'Zero-ability approval is explained and remains available without scripts',
        );
    }
    $store->transaction(
        fn() => $store->put(
            'consent',
            $viewTx,
            array_replace($viewRecord, ['session' => hash('sha256', 'other-session')]),
            $viewRecord['expires'],
        ),
    );
    rejectedAs(
        fn() => OnMyBehalf\Admin\Consent::loadScreen($viewTx),
        OAuthAdminFailure::class,
        'A different native session cannot render a pending approval',
    );
    rejectedAs(
        fn() => OnMyBehalf\Admin\Consent::loadScreen(str_repeat('0', 64)),
        OAuthAdminFailure::class,
        'A nonexistent transaction cannot render a pending approval',
    );
    $store->transaction(fn() => $store->put('consent', $viewTx, $viewRecord, $viewRecord['expires']));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    rejectedAs(
        fn() => OnMyBehalf\Admin\Consent::loadScreen($viewTx),
        OAuthAdminFailure::class,
        'The native screen does not process a POST',
    );
    $_GET = [];

    // Real packaged League issuance, rotation and bearer validation on local HTTP, never live HTTP.
    $beforeLocalServer = $_SERVER;
    $beforeLocalWp = $GLOBALS['wp'] ?? null;
    $GLOBALS['server_base'] = 'http://flynt-components.localhost:8084';
    $GLOBALS['ssl'] = false;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_HOST'] = 'flynt-components.localhost:8084';
    $_SERVER['SERVER_PORT'] = '8084';
    $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/wp-json/on-my-behalf/v1/mcp';
    unset($_SERVER['HTTP_ORIGIN']);
    $localParams = array_replace($params, ['resource' => Server::resource()]);
    $localGrant = array_replace($grant, ['id' => bin2hex(random_bytes(24)), 'resource' => Server::resource()]);
    $localRepo = new Repository($store);
    $localServer = Server::authorizationServer($localRepo);
    Server::validateAuthorizationParameters($localParams);
    $localResponse = $store->transaction(function () use (
        $store,
        $localRepo,
        $localServer,
        $localParams,
        $localGrant,
    ): Response {
        $store->put('grant', $localGrant['id'], $localGrant);
        $localRepo->grant = $localGrant;
        $auth = $localServer->validateAuthorizationRequest(
            (new ServerRequest('GET', Server::authorizationUrl()))->withQueryParams($localParams),
        );
        $auth->setUser(new User(7));
        $auth->setAuthorizationApproved(true);
        return $localServer->completeAuthorizationRequest($auth, new Response());
    });
    parse_str(wp_parse_url($localResponse->getHeaderLine('Location'), PHP_URL_QUERY), $localCode);
    $localTokens = $exchange(
        array_replace($body, ['resource' => Server::resource(), 'code' => $localCode['code']]),
    );
    verify(
        $validate($localTokens['access_token'])->getAttribute('on_my_behalf_connection') === $localGrant,
        'Local HTTP uses the same signed exact-resource/current-grant validation.',
    );
    verify(
        (new Server())->metadata('authorization-server')->get_data()['issuer'] ===
            'http://flynt-components.localhost:8084',
        'Local metadata advertises the real HTTP issuer, never invented HTTPS.',
    );
    $localRefresh = array_replace($refresh, [
        'resource' => Server::resource(),
        'refresh_token' => $localTokens['refresh_token'],
    ]);
    $localRotated = $exchange($localRefresh);
    verify(
        isset($localRotated['refresh_token'])
            && $localRotated['access_token'] !== $localTokens['access_token'],
        'Local HTTP retains rotating refresh credentials.',
    );
    denied(
        fn() => $validate($localTokens['access_token']),
        'Rotation still denies the replaced local access credential.',
    );
    wp_set_current_user(8);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $localRotated['access_token'];
    $beforeAuthenticationWrites = $GLOBALS['oauth_test_db']->writes;
    $interrupted = $requestForBearer();
    $http->finishRequest(new WP_REST_Response(null, 403), new stdClass(), $interrupted);
    verify(
        is_wp_error(Server::authenticate($interrupted)) && Server::connection() === null,
        'An early REST response retires an unused request without installing an identity.',
    );
    $request = $requestForBearer('/On-My-BeHaLf/V1/mCp');
    verify(
        $http->authenticationErrors(true) === true && !Server::isResourceRequest() && get_current_user_id() === 8,
        'Preliminary routing never installs a bearer subject.',
    );
    verify(is_wp_error(Server::authenticate(clone $request)), 'A separate request cannot use the HTTP credential.');
    $access = Server::authenticate($request);
    verify(
        $access instanceof Server && is_wp_error(Server::authenticate($request))
            && Server::connection() === null && get_current_user_id() === 8,
        'Only the original request can consume validation, which alone never installs a subject.',
    );
    $subject = static fn() => [get_current_user_id(), Server::connection()];
    verify(
        is_wp_error($access->asSubject(clone $request, $subject))
            && $access->asSubject($request, $subject) === [7, $localGrant]
            && $subject() === [8, null],
        'Only a matching operation sees the exact live grant and the prior account returns afterwards.',
    );
    rejectedAs(
        fn() => $access->asSubject($request, static function () use ($access, $request, $subject): void {
            verify(get_current_user_id() === 7, 'The operation starts as the verified subject.');
            verify(is_wp_error($access->asSubject($request, $subject)), 'Nested authorization cannot replace it.');
            throw new LogicException('Owned callback failure.');
        }),
        LogicException::class,
        'The original callback exception remains visible.',
    );
    verify($subject() === [8, null], 'Callback exceptions also restore the native account and clear approval.');
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bEaReR  ' . $localRotated['access_token'];
    verify(
        $withBearer() === $localGrant && $subject() === [8, null],
        'Fallback preserves the exact bearer header for authentication and subsequent grant resolution.',
    );
    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = "Bearer\t" . $localRotated['access_token'];
    verify(
        is_wp_error($withBearer()) && $subject() === [8, null],
        'A malformed fallback cannot retain the previous grant or use the cookie principal.',
    );
    unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $localRotated['access_token'];
    $readChecks = 0;
    $GLOBALS['user_can_observer'] = static function ($id, $capability) use (&$readChecks): void {
        if ($capability !== 'read') {
            return;
        }
        if (++$readChecks > 4) {
            throw new RuntimeException('Unexpected recursive reader check.');
        }
        verify($id === 7, 'The native reader check uses the explicit grant subject.');
        verify(Server::connection() === null, 'Reader filters cannot obtain partially validated authority.');
    };
    try {
        verify(
            $withBearer() === $localGrant && $readChecks > 0 && $subject() === [8, null],
            'Current-user and connection lookups during native capability validation remain bounded.',
        );
    } finally {
        unset($GLOBALS['user_can_observer']);
    }
    $GLOBALS['user_can_observer'] = static function (): void {
        throw new RuntimeException('Owned capability-filter exception.');
    };
    try {
        verify(
            is_wp_error($withBearer()) && $subject() === [8, null],
            'Capability-filter exceptions fail closed and preserve the native account.',
        );
    } finally {
        unset($GLOBALS['user_can_observer']);
    }
    $GLOBALS['admin_caps']['read'] = false;
    verify(is_wp_error($withBearer()) && $subject() === [8, null], 'Native reader denial remains authoritative.');
    $GLOBALS['admin_caps']['read'] = true;
    $GLOBALS['test_options'][Runtime::SETUP_OPTION] = null;
    verify(is_wp_error($withBearer()) && $subject() === [8, null], 'Non-ready authentication fails closed.');
    $GLOBALS['test_options'][Runtime::SETUP_OPTION] = '1';
    $_SERVER['HTTP_HOST'] = 'evil.test:8084';
    verify(is_wp_error($withBearer()) && $subject() === [8, null], 'Unsafe transport authentication fails closed.');
    $_SERVER['HTTP_HOST'] = 'flynt-components.localhost:8084';
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid-owned-token';
    verify(is_wp_error($withBearer()) && $subject() === [8, null], 'Invalid bearer cannot retain a connection.');
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $localRotated['access_token'];
    verify(
        $withBearer() === $localGrant && $subject() === [8, null],
        'Credential-validation failure does not cache a token verdict.',
    );
    verify(
        $GLOBALS['oauth_test_db']->writes === $beforeAuthenticationWrites,
        'Repeated, nested and rejected authentication never writes credentials or approvals.',
    );
    wp_set_current_user(7);

    foreach (
        [
            'REMOTE_ADDR' => '192.0.2.1',
            'HTTP_HOST' => 'evil.test:8084',
            'HTTP_ORIGIN' => 'https://evil.test',
        ] as $header => $value
    ) {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Save the exact fixture header for restoration after the test.
        $prior = $_SERVER[$header] ?? null;
        $_SERVER[$header] = $value;
        verify(
            is_wp_error($access->asSubject($request, $subject)),
            'A verified local bearer cannot bypass changed peer/Host/Origin validation.',
        );
        denied(
            fn() => $validate($localRotated['access_token']),
            'Repository validation repeats the local request boundary.',
        );
        if ($prior === null) {
            unset($_SERVER[$header]);
        } else {
            $_SERVER[$header] = $prior;
        }
    }
    $GLOBALS['server_base'] = 'https://example.test';
    $GLOBALS['ssl'] = true;
    verify(
        is_wp_error($access->asSubject($request, $subject)),
        'Even a verified identity cannot cross a canonical resource change.',
    );
    denied(
        fn() => $validate($localRotated['access_token']),
        'Moving HTTP to HTTPS never migrates the resource/audience.',
        RequiredConstraintsViolated::class,
    );
    verify(
        $store->get('grant', $localGrant['id']) === $localGrant,
        'Transport changes never rewrite saved consent or keys.',
    );
    $GLOBALS['server_base'] = 'http://flynt-components.localhost:8084';
    $GLOBALS['ssl'] = false;
    denied(fn() => $exchange($localRefresh), 'A still-valid consumed local refresh triggers replay denial.');
    verify(
        $store->get('grant', $localGrant['id'])['revoked'],
        'Local replay persists the same family revocation as HTTPS.',
    );
    denied(
        fn() => $validate($localRotated['access_token']),
        'Local replay revokes successor access credentials.',
    );
    $_SERVER = $beforeLocalServer;
    $GLOBALS['ssl'] = true;
    unset($GLOBALS['server_base']);
    if ($beforeLocalWp === null) {
        unset($GLOBALS['wp']);
    } else {
        $GLOBALS['wp'] = $beforeLocalWp;
    }

    if ($GLOBALS['oauth_test_db'] instanceof OAuthNativeDB) {
        $store->transaction(fn() => $store->put('code', 'race', ['used' => false], time() + 60));
        $children = [];
        for ($worker = 0; $worker < 2; $worker++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $GLOBALS['oauth_test_db']->reconnect();
                $outcome = $store->transaction(function () use ($store) {
                    $row = $store->get('code', 'race');
                    if ($row['used']) {
                        return 11;
                    }
                    usleep(100000);
                    $row['used'] = true;
                    $store->put('code', 'race', $row, time() + 60);
                    return 10;
                });
                exit((int) $outcome);
            }
            $children[] = $pid;
        }
        $outcomes = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $outcomes[] = pcntl_wexitstatus($status);
        }
        $GLOBALS['oauth_test_db']->reconnect();
        sort($outcomes);
        verify($outcomes === [10, 11], 'Actual independent DB connections serialize redemption');
        $store->cleanup();
    }
    if ($GLOBALS['oauth_test_db'] instanceof OAuthTestDB) {
        $db = $GLOBALS['oauth_test_db'];
        $expiredOldApproval = array_replace($legacyEditor, [
            'id' => bin2hex(random_bytes(24)),
            'expires' => time() - 60,
        ]);
        $expiredCredential = [
            'grant_id' => $expiredOldApproval['id'],
            'used' => true,
            'expires' => time() - 60,
        ];
        $store->transaction(function () use ($store, $expiredOldApproval, $expiredCredential): void {
            $store->put(
                'grant',
                $expiredOldApproval['id'],
                $expiredOldApproval,
                $expiredOldApproval['expires'],
            );
            $store->put(
                'refresh',
                'expired-cleanup-credential',
                $expiredCredential,
                $expiredCredential['expires'],
            );
        });
        $beforeApprovalCleanup = array_filter(
            $db->rows,
            static fn(array $row): bool => $row['kind'] === 'grant',
        );
        // Bootstrap covers hook registration; isolate maintenance against these storage doubles.
        $lifecycle = (new ReflectionClass(OnMyBehalf\Features\OAuth::class))->newInstanceWithoutConstructor();
        $lifecycle->cleanup();
        verify(
            array_filter($db->rows, static fn(array $row): bool => $row['kind'] === 'grant') ===
                $beforeApprovalCleanup,
            'Automatic bounded credential maintenance never deletes or rewrites any approval, including expired ' .
            'unsupported formats',
        );
        verify(
            isset($db->rows['refresh:expired-cleanup-credential']),
            'Ambiguous expired legacy credentials are preserved.',
        );
        $unsupportedBeforeDeletion = array_filter($beforeApprovalCleanup, static function (array $row): bool {
            return !OnMyBehalf\OAuth\Grant::isValid(json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR));
        });
        $lifecycle->deleteUser(7);
        foreach ($unsupportedBeforeDeletion as $key => $row) {
            verify(
                $db->rows[$key] === $row,
                'Native-user deletion never converts, revokes or removes unsupported approval formats',
            );
        }
        verify(
            $store->get('grant', $consented['id'])['revoked'] === true,
            'Native-user deletion still revokes supported current approvals',
        );
        $allRows = $db->rows;
        $allOptions = $GLOBALS['test_options'];
        $db->rows = ['grant:' . $expiredOldApproval['id'] => $allRows['grant:' . $expiredOldApproval['id']]];
        unset(
            $GLOBALS['test_options']['on_my_behalf_oauth_keys'],
            $GLOBALS['test_options']['on_my_behalf_oauth_key_fingerprint'],
        );
        $missingOriginalKeys = $GLOBALS['test_options'];
        $retainedWrites = $db->writes;
        assertSetupRejected(
            'Expired retained approvals still provide original-key evidence: missing fingerprint and keys ' .
            'cannot trigger regeneration',
        );
        verify(
            $GLOBALS['test_options'] === $missingOriginalKeys && $db->writes === $retainedWrites,
            'Missing original-key evidence never writes replacement material or approval records',
        );
        $db->rows = $allRows;
        $GLOBALS['test_options'] = $allOptions;
        require __DIR__ . '/../support/oauth-reset-regression.php';
    }
    \OnMyBehalf\Tests\report(
        "OAuth protocol/storage tests: $count assertions passed. "
        . "Native WordPress/browser acceptance is a separate gate.\n",
    );
} finally {
    if ($GLOBALS['oauth_test_db'] instanceof OAuthNativeDB) {
        $GLOBALS['oauth_test_db']->dispose();
    }
    if (is_file($directory . '/winner.json')) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Manage local files in the disposable CLI test directory.
        unlink($directory . '/winner.json');
    }
    // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the private CLI fixture directories.
    rmdir($directory . '/web');
    rmdir($directory);
    // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
