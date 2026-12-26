<?php

/** Native URL helpers and scoped OAuth storage reads with isolated fixtures. */

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration -- Keep the related class doubles together, including WordPress globals.

use OnMyBehalf\Features\DraftPreviews;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\Utils\PreviewLinks;

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/fixture-json.php';

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Run in a fresh standalone PHP process.');
}
$root = dirname(__DIR__, 2);
require_once __DIR__ . '/../support/wordpress-source.php';
define('ABSPATH', wordpressSourceRoot() . '/');
define('DB_HOST', 'fixture');
define('DB_NAME', 'fixture');
define('DB_USER', 'fixture');
define('DB_PASSWORD', 'fixture');
define('AUTH_KEY', 'standalone-fixture-key-not-for-production');
define('AUTH_SALT', 'standalone-fixture-salt-not-for-production');
require_once __DIR__ . '/../support/standalone-database.php';
define('HOUR_IN_SECONDS', 3600);
require ABSPATH . 'wp-includes/class-wp-error.php';
require ABSPATH . 'wp-includes/class-wp-post.php';
require ABSPATH . 'wp-includes/class-wp.php';
require_once __DIR__ . '/../support/standalone-user.php';
require_once __DIR__ . '/../support/standalone-ability.php';
require_once __DIR__ . '/../support/standalone-exposure.php';

use OnMyBehalf\Tests\StandaloneUser;
require ABSPATH . 'wp-includes/link-template.php';
require_once wordpressSourceRoot() . '/wp-includes/http.php';
foreach (
    [
        'OAuth/Grant',
        'OAuth/Registration',
        'OAuth/Runtime',
        'OAuth/Store',
        'Utils/UserAccess',
        'Utils/EditorialContent',
        'Utils/AbilityAccess',
        'Utils/PreviewLinks',
        'Features/DraftPreviews',
    ] as $file
) {
    require $root . '/classes/' . $file . '.php';
}

class PreviewResponse extends RuntimeException
{
    public function __construct(string $text, public array $arguments)
    {
        parent::__construct($text);
    }
}

final class PreviewDatabase extends wpdb
{
    private array $preparedArgs = [];

    public function hasLostConnection(): bool
    {
        return false;
    }
    public function close(): void
    {
        ++$GLOBALS['fixture_closed'];
    }
    public function prepare($sql, ...$args): string
    {
        $GLOBALS['fixture_sql'][] = $sql;
        $this->preparedArgs = $args;
        return $sql;
    }
    public function query($sql): int
    {
        if (!str_starts_with($sql, 'SELECT ') || $this->preparedArgs === []) {
            throw new RuntimeException('Unexpected query in the preview fixture.');
        }
        $args = $this->preparedArgs;
        $this->preparedArgs = [];
        $GLOBALS['fixture_reads'][] = $args;
        $this->last_result = [];
        if ($args === ['test_options', Runtime::SETUP_OPTION]) {
            $marker = $GLOBALS['fixture_setup_marker'];
            if ($marker !== null) {
                $this->last_result[] = (object) [
                    'option_name' => Runtime::SETUP_OPTION,
                    'option_value' => $marker,
                ];
            }
            return count($this->last_result);
        }
        [$table, $kind, $id] = $args;
        if ($table !== 'test_on_my_behalf_oauth') {
            throw new RuntimeException('Unexpected table in the preview fixture.');
        }
        $data = $GLOBALS['fixture_rows'][$kind][$id] ?? null;
        if ($data !== null) {
            $this->last_result[] = (object) [
                'kind' => $kind,
                'id' => $id,
                'expires' => 0,
                'data' => wp_json_encode($data),
            ];
        }
        return count($this->last_result);
    }
}
class_alias(PreviewDatabase::class, 'OnMyBehalf\\OAuth\\Database');

function wp_get_abilities(array $args = []): array
{
    return [OnMyBehalf\Tests\standaloneAbility(PreviewLinks::ABILITY, [
        'meta' => ['mcp' => ['public' => $GLOBALS['fixture_exposed']]],
    ])];
}

final class PreviewRequest
{
    public static function isResourceRequest(): bool
    {
        return $GLOBALS['fixture_http'];
    }
    public static function resource(): string
    {
        return $GLOBALS['fixture_resource'];
    }
    public static function connection(): ?array
    {
        return $GLOBALS['fixture_connection'];
    }
}
class_alias(PreviewRequest::class, 'OnMyBehalf\\OAuth\\Server');

function __(string $text, string $domain): string
{
    return $text;
}
function is_ssl(): bool
{
    return false;
}
function is_multisite(): bool
{
    return $GLOBALS['fixture_multisite'];
}
function is_admin(): bool
{
    return false;
}
function is_user_logged_in(): bool
{
    return get_current_user_id() > 0;
}
function nocache_headers(): void
{
}
function add_action(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void
{
}
function add_filter(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void
{
}
function do_action(string $hook, mixed ...$args): void
{
    // WP_Error emits this notification; this fixture does not register listeners for it.
    if ($hook !== 'wp_error_added') {
        throw new RuntimeException('Unexpected action in the preview fixture.');
    }
}
function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false);
}
function esc_html__(string $text, string $domain): string
{
    return esc_html($text);
}
function esc_url(string $url): string
{
    return $url;
}
function wp_die(string $text, string $title, array $args): never
{
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Capture the original WordPress stub arguments for assertions.
    throw new PreviewResponse($text, $args);
}
function wp_validate_redirect(string $url, string $fallback): string
{
    return str_starts_with($url, $GLOBALS['fixture_home'] . '/') ? $url : $fallback;
}
function wp_login_url(string $return): string
{
    return $GLOBALS['fixture_home'] . '/wp-login.php?redirect_to=' . urlencode($return);
}
function get_current_user_id(): int
{
    return $GLOBALS['fixture_viewer'];
}
function get_userdata(int $id): WP_User|false
{
    return isset($GLOBALS['fixture_users'][$id]) ? new StandaloneUser($id) : false;
}
function current_user_can(string $cap, int $id): bool
{
    return user_can(get_userdata(get_current_user_id()), $cap, $id);
}
function user_can(WP_User|false $user, string $cap, int ...$args): bool
{
    if (!$user) {
        return false;
    }
    return match ($cap) {
        'read' => $GLOBALS['fixture_users'][$user->ID]['read'],
        'edit_post' => in_array($args[0], $GLOBALS['fixture_users'][$user->ID]['edit'], true),
        default => false,
    };
}
function get_current_blog_id(): int
{
    return $GLOBALS['fixture_blog'];
}
function get_post_types(array $args): array
{
    return [];
}
// This isolated draft has no parent, custom page template or taxonomy terms.
function get_post_ancestors(WP_Post $post): array
{
    return [];
}
function get_post_meta(int $id, string $key, bool $single): string
{
    return '';
}
function is_object_in_taxonomy(string $type, string $name): bool
{
    return false;
}
function get_post_type_object(string $name): object
{
    return (object) ['name' => $name];
}
function is_post_type_viewable(object $type): bool
{
    return $type->name !== 'hidden';
}
function get_post(mixed $id): ?WP_Post
{
    if ($id instanceof WP_Post) {
        return $id;
    }
    ++$GLOBALS['fixture_post_reads'];
    return $id === 42 ? clone $GLOBALS['fixture_post'] : null;
}
function get_option(string $name): mixed
{
    return $name === 'home' ? $GLOBALS['fixture_home'] : false;
}
function apply_filters(string $tag, mixed $value, mixed ...$args): mixed
{
    $filter = $GLOBALS['fixture_filters'][$tag] ?? null;
    return $filter === null ? $value : $filter($value, ...$args);
}
function add_query_arg(array $query, string $url): string
{
    return $url . '&' . http_build_query($query);
}

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);

$wpdb = standaloneDatabase('test_', 'test_options');
$fixture_setup_marker = Runtime::SETUP_VERSION;
$fixture_post = new WP_Post((object) [
    'ID' => 42,
    'post_status' => 'draft',
    'post_type' => 'post',
    'post_content' => 'Saved draft',
]);
$fixture_post_reads = 0;
$fixture_reads = $fixture_sql = [];
$fixture_closed = 0;
$fixture_exposed = true;
$fixture_http = false;
$fixture_multisite = false;
$fixture_viewer = 7;
$fixture_blog = 1;
$fixture_home = 'https://127.0.0.1:9443/fixture';
$fixture_resource = 'https://127.0.0.1:9443/fixture/wp-json/on-my-behalf/v1/mcp';
$fixture_users = [
    7 => ['read' => true, 'edit' => [42]],
    8 => ['read' => true, 'edit' => [42]],
    9 => ['read' => true, 'edit' => []],
];
$grant = [
    'id' => str_repeat('a', 48),
    'client_id' => 'client-fixture',
    'user_id' => 7,
    'resource' => $fixture_resource,
    'abilities' => [PreviewLinks::ABILITY],
    'revoked' => false,
    'expires' => 0,
    'policy' => 'self-service',
];
$client = [
    'id' => $grant['client_id'],
    'name' => 'Fixture client',
    'revoked' => false,
    'confidential' => false,
    'secret_hash' => '',
    'redirects' => ['https://client.test/return'],
];
$fixture_rows = ['grant' => [$grant['id'] => $grant], 'client' => [$client['id'] => $client]];
$fixture_connection = $grant;
$input = ['post_id' => 42];
$issue = static fn() => PreviewLinks::create($input);
$assert($issue() instanceof WP_Error, 'A direct or STDIO native editor does not issue public links.');
$fixture_http = true;
$fixture_connection = null;
$assert(
    $issue() instanceof WP_Error,
    'The HTTP route without a verified connection does not issue public links.',
);
$fixture_connection = array_replace($grant, ['abilities' => []]);
$assert($issue() instanceof WP_Error, 'Issuance requires this action in the approval.');
$fixture_connection = $grant;
$fixture_viewer = 8;
$assert($issue() instanceof WP_Error, 'A different native editor cannot issue under the approval.');
$fixture_viewer = 7;
$fixture_users[7]['edit'] = [];
$assert($issue() instanceof WP_Error, 'Issuance requires native permission to edit this object.');
$fixture_users[7]['edit'] = [42];
$fixture_post->post_status = 'private';
$assert($issue() instanceof WP_Error, 'Issuance requires a draft, not another non-public status.');
$fixture_post->post_status = 'draft';
$assert(
    str_starts_with(get_preview_post_link(42), 'http://'),
    'The native default preview scheme follows the current non-HTTPS request.',
);
$before_issue = $fixture_rows;
$earliest = time() + HOUR_IN_SECONDS;
$preview = $issue();
$assert(
    is_array($preview) && str_starts_with($preview['preview_url'], $fixture_home . '/?p=42&'),
    'Issuance keeps the native HTTPS permalink even without an HTTPS request.',
);
parse_str(wp_parse_url($preview['preview_url'], PHP_URL_QUERY), $query);
$token = $query['on_my_behalf_preview_token'];
[, $expiry, $approval, $signature] = explode('.', $token);
$assert(
    $query['preview'] === 'true'
        && $query['on_my_behalf_preview_id'] === '42'
        && hex2bin($approval) === $grant['id'],
    'The native preview arguments and exact approval ID are retained.',
);
$assert(
    (int) $expiry >= $earliest && (int) $expiry <= time() + HOUR_IN_SECONDS,
    'The signed expiry is fixed at one hour.',
);
$assert($preview['post'] === get_post(42)->to_array(), 'Issuance returns the complete native draft.');
$assert(
    $before_issue === $fixture_rows && $fixture_sql === [],
    'Issuance uses the verified connection and adds no stored state.',
);

$fixture_http = false;
$fixture_connection = null;
$fixture_viewer = 0;
$open = static fn(): ?WP_Post => PreviewLinks::resolve(42, $token)['post'] ?? null;
$assert(
    $open()?->post_content === 'Saved draft' && get_current_user_id() === 0,
    'The signed link renders the saved draft without bearer credentials or identity changes.',
);
$assert(
    $fixture_reads === [
        ['test_options', Runtime::SETUP_OPTION],
        ['test_on_my_behalf_oauth', 'grant', $grant['id']],
        ['test_on_my_behalf_oauth', 'client', $client['id']],
    ],
    'Opening only reads the setup marker, referenced approval and application.',
);
$assert(
    $fixture_sql === [
        'SELECT option_name, option_value FROM %i WHERE option_name IN (%s)',
        'SELECT kind, id, data, expires FROM %i WHERE kind=%s AND id=%s',
        'SELECT kind, id, data, expires FROM %i WHERE kind=%s AND id=%s',
    ]
        && $fixture_closed === 1
        && $before_issue === $fixture_rows,
    'Opening executes only scoped reads and closes its transport, with no writes.',
);
$fixture_exposed = false;
$assert($open() === null, 'Hiding the preview ability also closes an existing signed link.');
$fixture_exposed = true;
$fixture_viewer = 8;
$fixture_post->post_content = 'Newly saved draft';
$assert(
    $open()?->post_content === 'Newly saved draft' && get_current_user_id() === 8,
    'The exact same link reads current saved content and leaves a signed-in viewer alone.',
);

$seal = static function (
    int $expiry,
    string $approval,
    string $salt = AUTH_SALT
) use (
    $fixture_home,
    $fixture_resource,
): string {
    $key = hash_hkdf('sha256', AUTH_KEY, 32, 'on-my-behalf-preview/v1', $salt);
    $payload = serialize([1, $fixture_home, $fixture_resource, 42, $approval, $expiry]);
    return 'v1.' . $expiry . '.' . $approval . '.' . hash_hmac('sha256', $payload, $key);
};
$assert(
    $seal((int) $expiry, $approval) === $token,
    'Issuance binds the configured site and exact resource, draft, approval and expiry.',
);
$before_open = [$fixture_post_reads, count($fixture_reads)];
$expired = $seal(time() - 1, $approval);
foreach (
    [
        $seal(time() + 2 * HOUR_IN_SECONDS, $approval),
        'v1.0' . $expiry . '.' . $approval . '.' . $signature,
        'v1.' . $expiry . '.00.' . $signature,
        'v1.' . $expiry . '.' . $approval . '.0' . substr($signature, 1) . '0',
        $token . "\n",
        strtoupper($token),
        $seal((int) $expiry, $approval, 'rotated-auth-salt'),
        hash_hmac('sha256', 'on-my-behalf-preview|1|42', AUTH_KEY . AUTH_SALT),
        '',
    ] as $invalid
) {
    $assert(
        PreviewLinks::resolve(42, $invalid) === null,
        'Out-of-window future, malformed, tampered, permanent and absent signatures are rejected.',
    );
}
$assert(
    PreviewLinks::resolve(0, $token) === null && PreviewLinks::resolve(43, $token) === null,
    'A link cannot authorize a different object or the global post.',
);
foreach (
    [
        'fixture_blog' => 2,
        'fixture_home' => 'https://another.site.test/',
        'fixture_resource' => 'https://another.site.test/mcp',
        'fixture_multisite' => true,
    ] as $setting => $invalid
) {
    $before = $GLOBALS[$setting];
    $GLOBALS[$setting] = $invalid;
    $assert($open() === null, 'The signature cannot cross site, OAuth resource or salt contexts.');
    $GLOBALS[$setting] = $before;
}
$assert(
    $before_open === [$fixture_post_reads, count($fixture_reads)],
    'Invalid claims never reach storage or a frontend post read.',
);

$replacement = str_repeat('b', 48);
foreach (
    [
        ['revoked' => true],
        ['abilities' => []],
        ['resource' => 'https://foreign.test/'],
        ['id' => $replacement],
        ['expires' => 1],
        ['user_id' => 99],
    ] as $changed
) {
    $fixture_rows['grant'][$grant['id']] = array_replace($grant, $changed);
    $assert(
        $open() === null,
        'Open requires the exact still-live approval, preview action and native account.',
    );
}
unset($fixture_rows['grant'][$grant['id']]);
$fixture_rows['grant'][$replacement] = array_replace($grant, ['id' => $replacement]);
$assert($open() === null, 'Another approval for the same application does not replace the original.');
$fixture_rows['grant'][$grant['id']] = $grant;
$assert($open() instanceof WP_Post, 'Reallowing on the same live approval can restore an unexpired link.');
$fixture_rows['client'][$client['id']]['revoked'] = true;
$assert($open() === null, 'A revoked application registration is denied.');
$fixture_rows['client'][$client['id']] = $client;
$fixture_users[7]['read'] = false;
$assert($open() === null, 'A no-longer-eligible approving account is denied, even for an eligible viewer.');
$fixture_users[7]['read'] = true;
$fixture_users[7]['edit'] = [];
$assert($open() === null, 'Losing this object permission blocks the very next open.');
$fixture_users[7]['edit'] = [42];
$fixture_filters['OnMyBehalf/isMcpAccessAvailableForUser'] = static fn(
    bool $available,
    WP_User $user,
): bool => $available && $user->ID !== 7;
$assert(
    $open() === null,
    'The native account availability policy checks the approving account, not the viewer.',
);
unset($fixture_filters['OnMyBehalf/isMcpAccessAvailableForUser']);
foreach (['publish', 'pending', 'private', 'trash'] as $status) {
    $fixture_post->post_status = $status;
    $assert($open() === null, 'Open requires this content to still be a saved draft.');
}
$fixture_post->post_status = 'draft';
foreach (['custom', 'hidden', 'attachment', 'revision'] as $type) {
    $fixture_post->post_type = $type;
    $assert($open() === null, 'An existing signature cannot open a draft of an unsupported type: ' . $type);
}
$fixture_post->post_type = 'post';

$assert(
    PreviewLinks::resolve(42, $seal(time(), $approval))['expired'] === true,
    'The signed deadline counts as expired, not as bearer access.',
);
$request = static function (
    string $token,
    array $query = [],
    array $params = [],
    string $method = 'GET',
): WP|PreviewResponse {
    $_SERVER['REQUEST_METHOD'] = $method;
    $params += ['preview' => 'true', 'on_my_behalf_preview_id' => '42', 'on_my_behalf_preview_token' => $token];
    $_GET = $params;
    $wp = new WP();
    $wp->query_vars = $query + ['preview' => $params['preview']];
    try {
        (new DraftPreviews())->authorize($wp);
        return $wp;
    } catch (PreviewResponse $response) {
        return $response;
    }
};
$fixture_viewer = 0;
$fixture_setup_marker = 'resetting:1:' . str_repeat('a', 64);
$rows_before_reset_checks = $fixture_rows;
$post_reads_before_reset_checks = $fixture_post_reads;
$reads_before_reset_checks = count($fixture_reads);
$denial = $request($token);
$assert(
    $denial instanceof PreviewResponse && $denial->arguments === ['response' => 404],
    'An interrupted reset blocks an unexpired link even while the approval remains live.',
);
$fixture_viewer = 8;
$denial = $request($expired);
$assert(
    $denial instanceof PreviewResponse && $denial->arguments === ['response' => 404],
    'An interrupted reset also blocks the signed-in expiry handoff.',
);
$assert(
    $rows_before_reset_checks === $fixture_rows
        && $post_reads_before_reset_checks === $fixture_post_reads
        && array_slice($fixture_reads, $reads_before_reset_checks) === array_fill(
            0,
            2,
            ['test_options', Runtime::SETUP_OPTION],
        ),
    'The reset gate needs just the uncached marker per open and does not change approvals or read the draft.',
);
$fixture_setup_marker = 'ready:1:' . str_repeat('b', 64);
$fixture_viewer = 0;
$expired_response = $request($expired, [], ['redirect_to' => 'https://other.test/']);
$assert(
    $expired_response instanceof PreviewResponse
        && $expired_response->arguments['response'] === 410
        && $expired_response->arguments['link_text'] === 'Sign in to WordPress',
    'A genuine expired URL shows native login instead of a draft to an anonymous visitor.',
);
parse_str(wp_parse_url($expired_response->arguments['link_url'], PHP_URL_QUERY), $login);
$assert(
    $login['redirect_to'] === PreviewLinks::url(get_post(42), $expired)
        && !str_contains($login['redirect_to'], 'other.test'),
    'Login returns to the same verified preview and does not carry an untrusted redirect.',
);
$fixture_viewer = 9;
$assert(
    $request($token) instanceof WP,
    'Being signed in without edit permission does not limit an unexpired bearer link.',
);
$expired_response = $request($expired);
$assert(
    $expired_response instanceof PreviewResponse && $expired_response->arguments === ['response' => 410],
    'A signed-in non-editor still needs a fresh link.',
);
$fixture_viewer = 8;
$valid_preview = $request($token);
$editor_preview = $request($expired);
$assert(
    $valid_preview instanceof WP
        && $editor_preview instanceof WP
        && $valid_preview->query_vars === $editor_preview->query_vars
        && get_current_user_id() === 8,
    'An editor uses the same singular saved-draft render path and their own session after expiry.',
);
$fixture_users[7]['edit'] = [];
$assert(
    $request($expired) instanceof WP,
    'After expiry the viewer’s native edit permission does not depend on the approving account’s object access.',
);
$fixture_users[7]['edit'] = [42];
foreach (
    [$request($expired . '0'), $request($expired, ['p' => 43]), $request($expired, [], [], 'POST')] as $denial
) {
    $assert(
        $denial instanceof PreviewResponse && $denial->arguments === ['response' => 404],
        'Native editor access does not bypass authentic token, exact target or request restrictions.',
    );
}
foreach ([['revoked' => true], ['abilities' => []]] as $changed) {
    $fixture_rows['grant'][$grant['id']] = array_replace($grant, $changed);
    $denial = $request($expired);
    $assert(
        $denial instanceof PreviewResponse && $denial->arguments === ['response' => 404],
        'Revoked and disallowed links do not get an expiry handoff.',
    );
}
$fixture_rows['grant'][$grant['id']] = $grant;
$_GET = [];
unset($_SERVER['REQUEST_METHOD']);

$fixture_http = true;
$fixture_connection = $grant;
$fixture_viewer = 7;
$fixture_home = 'http://127.0.0.1:8080';
$seen = '';
$fixture_filters['preview_post_link'] = static function (string $url) use (&$seen): string {
    $seen = $url;
    return $url . '&fixture_filter=1';
};
$preview = $issue();
$assert(
    is_array($preview)
        && str_starts_with($seen, $fixture_home . '/?p=42&')
        && $preview['preview_url'] === $seen . '&fixture_filter=1',
    'A new link uses the native permalink and still runs the native preview filter.',
);
parse_str(wp_parse_url($preview['preview_url'], PHP_URL_QUERY), $query);
$assert(
    PreviewLinks::resolve(42, $query['on_my_behalf_preview_token'])['expired'] === false
        && PreviewLinks::resolve(42, $expired) === null,
    'Renewal issues an independently valid link without extending an old link.',
);
foreach ([null, false, '', 42, []] as $filtered_url) {
    $fixture_filters['preview_post_link'] = static fn() => $filtered_url;
    $missing = $issue();
    $assert(
        $missing instanceof WP_Error && $missing->get_error_code() === 'on_my_behalf_preview_error',
        'Invalid filtered URLs cannot become a successful response.',
    );
}
$fixture_filters['preview_post_link'] = static fn(string $url): string => str_replace('&preview=true', '', $url);
$missing = $issue();
$assert(
    $missing instanceof WP_Error && $missing->get_error_code() === 'on_my_behalf_preview_error',
    'A URL filter that removes the native preview parameter cannot issue an unusable share link.',
);
$fixture_filters['post_link'] = static fn(): string => '';
$missing = $issue();
$assert(
    $missing instanceof WP_Error && $missing->get_error_code() === 'on_my_behalf_preview_error',
    'A missing native permalink does not generate a relative preview URL.',
);

\OnMyBehalf\Tests\report("Draft preview authority and native URL checks passed ({$count} assertions).\n");
