<?php

/** Standalone MCP policy, official-Adapter registration and enforcement contracts; no native site. */

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration -- Keep the related class doubles together, including WordPress globals.

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/fixture-json.php';

use OnMyBehalf\Features\AccessManagement;
use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\Tests\StandaloneUser;
use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Utils\PreviewLinks;

use function OnMyBehalf\Tests\standaloneAbility;

/** Deliberate Adapter exposure double, not native exposure implementation. */
final class AdapterExposure
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public static function is_public(WP_Ability $ability): bool
    {
        $meta = $ability->get_meta();
        $mcp = $meta['mcp'] ?? [];
        if (!is_array($mcp)) {
            return false;
        }
        if (isset($mcp['public'])) {
            return (bool) $mcp['public'];
        }
        return ($meta['public'] ?? false) === true;
    }
}
class_alias(AdapterExposure::class, 'WP\\MCP\\Abilities\\McpAbilityExposure');

/** Inject a registration failure and control which server IDs the STDIO selector sees. */
class AdapterProbe
{
    public const VERSION = '0.7.2';
    public static array $registered = ['mcp-adapter-default-server' => true, 'on-my-behalf' => true];

    public function __construct(private ?WP_Error $failure = null)
    {
    }

    public static function instance(): self
    {
        return new self();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function get_servers(): array
    {
        return self::$registered;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function get_server(string $id): never
    {
        throw new LogicException('A failed or unsupported registration must not look up a server.');
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function create_server(mixed ...$arguments): WP_Error
    {
        return $this->failure ?? throw new LogicException('Unsupported Adapter must not register.');
    }
}

final class AdapterTransportProbe
{
}
class_alias(AdapterTransportProbe::class, 'WP\\MCP\\Transport\\HttpTransport');

if (($argv[1] ?? '') === 'legacy') {
    define('ABSPATH', __DIR__ . '/');
    final class LegacyAdapterProbe extends AdapterProbe
    {
        public const VERSION = '0.7.1';
    }
    class_alias(LegacyAdapterProbe::class, 'WP\\MCP\\Core\\McpAdapter');

    $GLOBALS['state'] = ['hooks' => []];
    require dirname(__DIR__, 2) . '/classes/Features/McpServer.php';
    $feature = new McpServer();
    $feature->register(new LegacyAdapterProbe());
    if (
        McpServer::registrationIssue() !== 'unsupported'
        || isset($GLOBALS['state']['hooks']['admin_notices'])
    ) {
        throw new RuntimeException(
            'Unsupported Adapter must be detectable without invoking its APIs or adding a global notice.',
        );
    }
    exit(0);
}

class_alias(AdapterProbe::class, 'WP\\MCP\\Core\\McpAdapter');

// Eligibility, native-reader scope, exact application IDs and immutable retired metadata.
define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../support/wordpress-source.php';
$core = wordpressSourceRoot() . '/wp-includes';
require $core . '/class-wp-error.php';
require $core . '/rest-api/class-wp-rest-request.php';
require_once __DIR__ . '/../support/standalone-ability.php';
require_once __DIR__ . '/../support/standalone-user.php';

function mcpTestAbility(
    string $name,
    array $meta = [],
    array $requiredCapabilities = [],
    array $outputSchema = [],
): WP_Ability {
    return standaloneAbility($name, [
        'meta' => $meta,
        'required_capabilities' => $requiredCapabilities,
        'output_schema' => $outputSchema,
    ]);
}

/** Standalone seam double. Real readiness and live-grant reads belong to OAuth tests. */
final class RuntimeProbe
{
    public static function isReady(): bool
    {
        ++$GLOBALS['state']['readiness_reads'];
        return $GLOBALS['state']['ready'];
    }
}
class_alias(RuntimeProbe::class, Runtime::class);

final class AdminResource
{
    public static ?array $connection = null;
    public static function requestPermission(): true|WP_Error
    {
        return true;
    }
    public static bool $current = true;
    public static function connection(): ?array
    {
        if (!self::$current || !Runtime::isReady()) {
            return null;
        }
        return self::$connection;
    }
    public static function resource(): string
    {
        return $GLOBALS['state']['resource'] ?? 'http://site.test/wp-json/on-my-behalf/v1/mcp';
    }
}
class_alias(AdminResource::class, 'OnMyBehalf\\OAuth\\Server');

$state = [
    'users' => [7 => new StandaloneUser(7)],
    'blog' => 1,
    'meta' => [],
    'enabled' => false,
    'catalog' => [],
    'caps' => ['read' => true],
    'hooks' => [],
    'writes' => 0,
    'available' => true,
    'ready' => true,
    'readiness_reads' => 0,
    'static_queries' => 0,
];
function get_userdata(int $id): WP_User|false
{
    return $GLOBALS['state']['users'][$id] ?? false;
}
function user_can(WP_User $user, string $capability): bool
{
    return $GLOBALS['state']['caps'][$capability] ?? false;
}
function get_current_user_id(): int
{
    return $GLOBALS['actor'] ?? 7;
}
function wp_get_current_user(): WP_User
{
    return get_userdata(get_current_user_id()) ?: new StandaloneUser(0);
}
function is_multisite(): bool
{
    return false;
}

function apply_filters(string $hook, mixed $value, WP_User $user): mixed
{
    if ($hook !== 'OnMyBehalf/isMcpAccessAvailableForUser' || $value !== true || !$user->exists()) {
        throw new RuntimeException('Unexpected availability filter arguments.');
    }
    return $GLOBALS['state']['available'];
}

/** Core registry double. Implements the opt-in static lookup and traps early or unexpected queries. */
function wp_get_abilities(array $args = []): array
{
    if ($args !== [] && ($args !== ['has_required_capabilities' => true] || !get_current_user_id())) {
        throw new RuntimeException('Unexpected or anonymous static capability query.');
    }
    if ($args !== []) {
        ++$GLOBALS['state']['static_queries'];
    }
    $result = [];
    foreach ($GLOBALS['state']['catalog'] as $ability) {
        if (
            $args !== []
            && array_diff($ability->get_required_capabilities(), array_keys(array_filter($GLOBALS['state']['caps'])))
        ) {
            continue;
        }
        $result[$ability->get_name()] = $ability;
    }
    return $result;
}
function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): void
{
    $GLOBALS['state']['hooks'][$hook][] = $callback;
}
function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): void
{
    add_action($hook, $callback, $priority, $accepted_args);
}
function do_action(string $hook, mixed ...$args): void
{
    // WP_Error emits this notification; this fixture does not register listeners for it.
    if ($hook !== 'wp_error_added') {
        throw new RuntimeException('Unexpected action in the MCP fixture.');
    }
}
function __(string $text, string $domain): string
{
    return $text;
}
function esc_html__(string $text, string $domain): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

require dirname(__DIR__, 2) . '/classes/Utils/AbilityAccess.php';
require dirname(__DIR__, 2) . '/classes/Utils/UserAccess.php';
require dirname(__DIR__, 2) . '/classes/Utils/PreviewLinks.php';
require dirname(__DIR__, 2) . '/classes/OAuth/Grant.php';
require dirname(__DIR__, 2) . '/classes/Admin/UserApprovals.php';
require dirname(__DIR__, 2) . '/classes/Admin/ScreenOptions.php';
require dirname(__DIR__, 2) . '/classes/Admin/McpAccess.php';

$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$reject = static function (callable $callback) use ($assert): void {
    try {
        $callback();
    } catch (InvalidArgumentException) {
        $assert(true, 'Rejected invalid input.');
        return;
    }
    throw new RuntimeException('Expected strict validation rejection.');
};
$ability = static fn(string $name, mixed $public = true, mixed $type = 'tool'): WP_Ability => mcpTestAbility(
    $name,
    ['mcp' => ['public' => $public, 'type' => $type], 'annotations' => ['readonly' => true]],
);
$initialResource = mcpTestAbility(
    'native/resource',
    ['mcp' => ['public' => true, 'type' => 'resource']],
    ['edit_posts'],
);
$initialPrompt = mcpTestAbility(
    'other/prompt',
    ['mcp' => ['public' => true, 'type' => 'prompt']],
    ['edit_posts'],
);
$state['caps']['edit_posts'] = true;
$state['catalog'] = [
    mcpTestAbility(
        'native/read',
        ['mcp' => ['public' => true]],
        ['edit_posts'],
        [
            'type' => 'object',
            'properties' => ['map' => ['type' => 'object'], 'list' => ['type' => 'array']],
        ],
    ),
    $initialResource,
    $initialPrompt,
    mcpTestAbility('native/default', ['mcp' => ['public' => true]]),
    mcpTestAbility('native/inherited', ['public' => true]),
    $ability('native/private', false),
    $ability('native/truthy', 1),
    $ability('native/invalid-type', true, 'command'),
    $ability('native/nested-type', true, []),
    mcpTestAbility('native/malformed', ['mcp' => 'invalid']),
    mcpTestAbility('native/missing'),
    $ability('mcp-adapter/discover-abilities'),
];
$expected = [
    'native/read',
    'native/resource',
    'other/prompt',
    'native/default',
    'native/inherited',
    'native/truthy',
];
$assert(
    array_keys(AbilityAccess::catalog()) === $expected,
    'Catalog delegates effective public exposure to the adapter and excludes infrastructure.',
);
$assert(
    AbilityAccess::catalog()['native/read'] === $state['catalog'][0],
    'Catalog preserves original native object identity.',
);
$writes = $state['writes'];
$state['ready'] = false;
$assert(
    AbilityAccess::allowedAbilities(7) === $expected && $state['readiness_reads'] === 0,
    'Personal ability selection is independent of setup and changes no OAuth state.',
);
$state['ready'] = true;
$assert(
    AbilityAccess::allowedAbilities(7) === $expected,
    'A native reader with the declared minima needs no account ceiling for new consent.',
);
$state['users'][8] = new StandaloneUser(8);
$staticQueries = $state['static_queries'];
$assert(
    AbilityAccess::allowedAbilities(8) === [] && $state['static_queries'] === $staticQueries,
    'A valid non-current ID cannot borrow the current account’s native capability query.',
);
unset($state['users'][8]);
$state['caps']['edit_posts'] = false;
$assert(
    AbilityAccess::allowedAbilities(7) === array_slice($expected, 3)
        && array_keys(AbilityAccess::catalog()) === $expected,
    'Consent reflects the declared native capability filter without narrowing the general catalog or invoking ' .
    'provider permissions.',
);
$state['caps']['edit_posts'] = true;
$assert(
    AbilityAccess::allowedAbilities(7, ['native/read']) === ['native/read'],
    'New grant selection restricts the catalog.',
);
$assert(!AbilityAccess::allows(7, 'native/private'), 'No old option can expose a non-public action.');
$state['enabled'] = true;
$state['meta'][7]['_on_my_behalf_access_1'] = [
    'enabled' => true,
    'abilities' => ['native/read', 'other/prompt'],
];
$before = $state['meta'];
$assert(AbilityAccess::allowedAbilities(7) === $expected, 'Old account opt-in is not an authority ceiling.');
$assert(
    !AbilityAccess::allows(7, 'native/resource', ['native/read']),
    'Old opt-in cannot widen a current app selection.',
);
$assert(
    AbilityAccess::allowedAbilities(7, ['other/prompt', 'native/resource']) === [
        'native/resource',
        'other/prompt',
    ],
    'New grants are not restricted by a leftover ceiling.',
);
$state['enabled'] = false;
$assert(
    !AbilityAccess::allows(7, 'native/private'),
    'The retired global option never grants provider authority.',
);
$assert(
    AbilityAccess::allows(7, 'native/resource'),
    'The retired global boolean does not restrict new approvals.',
);
$state['enabled'] = true;
$state['ready'] = false;
$assert(
    AbilityAccess::allows(7, 'native/read'),
    'Catalog calculation is independent of setup; entry points enforce readiness.',
);
$state['ready'] = true;
$assert(!AbilityAccess::allows(7, 'native/read', []), 'Empty selection denies every action.');
$assert(!AbilityAccess::allows(7, 'native/READ'), 'Names are exact native IDs.');
foreach (
    [[true, 0, ['native/read']], ['key' => 'native/read'], ['native/read', 'native/read'], ['']] as $invalid
) {
    $assert(
        AbilityAccess::allowedAbilities(7, $invalid) === [],
        'Malformed connection selection fails closed.',
    );
}
$state['catalog'][] = $ability('native/new');
$assert(
    AbilityAccess::allows(7, 'native/new'),
    'A newly exposed action is eligible for fresh self-service consent.',
);
$assert(
    !AbilityAccess::allows(7, 'native/new', ['native/read']),
    'A newly exposed action never appears in an existing approval by itself.',
);
$assert(
    !AbilityAccess::allows(7, 'native/new', []),
    'An empty approval does not gain newly registered actions.',
);
$savedCatalog = $state['catalog'];
unset($state['catalog'][0]);
$assert(!AbilityAccess::allows(7, 'native/read'), 'Removed provider action is denied immediately.');
$state['catalog'] = $savedCatalog;
$state['blog'] = 2;
$assert(
    !AbilityAccess::allows(7, 'native/read', []),
    'Changing site context does not create approval authority.',
);
$assert(
    AbilityAccess::allowedAbilities(7) === array_merge($expected, ['native/new']),
    'New consent does not inherit a site-scoped ceiling.',
);
$state['blog'] = 1;
$state['meta'][7]['_on_my_behalf_access_1']['enabled'] = false;
$assert(
    !AbilityAccess::allows(7, 'native/resource', ['native/read']),
    'Old account state cannot widen the supplied approval.',
);
$assert(
    AbilityAccess::allowedAbilities(7, ['native/read']) === ['native/read'],
    'New approvals ignore old account-disabled state.',
);
foreach (
    [
        ['enabled' => '1', 'abilities' => ['native/read']],
        ['enabled' => true, 'abilities' => [true]],
        ['enabled' => true, 'abilities' => 'native/read'],
        ['enabled' => true, 'abilities' => ['x' => 'native/read']],
    ] as $malformed
) {
    $state['meta'][7]['_on_my_behalf_access_1'] = $malformed;
    $assert(
        AbilityAccess::allowedAbilities(7, ['native/read']) === ['native/read'],
        'Malformed retired metadata is ignored rather than interpreted or repaired.',
    );
}
$state['meta'] = $before;
foreach ([0, -1, 999] as $id) {
    $assert(AbilityAccess::allowedAbilities($id) === [], 'Missing or invalid native identity is denied.');
}
unset($state['users'][7]);
$assert(AbilityAccess::allowedAbilities(7) === [], 'Deleted users are denied with stale metadata.');
$state['users'][7] = new StandaloneUser(7);
$state['caps']['read'] = false;
$assert(
    AbilityAccess::allowedAbilities(7) === [],
    'Native read capability is required for consent and calculations.',
);
$state['caps']['read'] = true;
$assert(
    $state['meta'] === $before && $state['writes'] === $writes,
    'Every policy path leaves old usermeta read-only.',
);

$policyState = $state;

function wp_get_ability(string $name): ?WP_Ability
{
    return wp_get_abilities()[$name] ?? null;
}
function wp_has_ability(string $name): bool
{
    return wp_get_ability($name) !== null;
}
function is_wp_error(mixed $value): bool
{
    return $value instanceof WP_Error;
}
function _doing_it_wrong(string $method, string $message, string $version): void
{
    $GLOBALS['registration_warning'] = [$method, $message, $version];
}

require dirname(__DIR__, 2) . '/classes/Features/McpServer.php';
$feature = new McpServer();

$probe = proc_open([PHP_BINARY, __FILE__, 'legacy'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($probe)) {
    throw new RuntimeException('Could not start the isolated legacy Adapter probe.');
}
$probeOutput = '';
foreach ($pipes as $pipe) {
    $probeOutput .= stream_get_contents($pipe);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the subprocess pipe.
    fclose($pipe);
}
$assert(
    proc_close($probe) === 0 && $probeOutput === '',
    'Adapter 0.7.1 fails cleanly before catalog or server API calls, even when the required classes exist.',
);
$feature->register(new stdClass());
$assert(
    !isset($state['hooks']['admin_notices']),
    'An older differently typed Adapter hook object is rejected without a type error or global notice.',
);

// The real Adapter owns successful registration coverage. Verify failure under anonymous registration here.
$catalogSnapshot = static fn(): array => array_map(
    static fn(WP_Ability $ability): array => [$ability, get_mangled_object_vars($ability)],
    $GLOBALS['state']['catalog'],
);
$before = $catalogSnapshot();
$actor = 0;
$feature->register(new AdapterProbe(new WP_Error()));
$assert(
    str_starts_with($GLOBALS['registration_warning'][1], 'On My Behalf – MCP Access'),
    'Official registration failure reports a bounded On My Behalf – MCP Access warning.',
);
$assert(
    $catalogSnapshot() === $before && $state['static_queries'] === $policyState['static_queries'],
    'An anonymous registration attempt preserves provider records without static principal checks.',
);
$state = $policyState;

// HTTP/STDIO context, exact grants, native denials and original protocol records.
class_alias(AdminResource::class, 'OAuthContext');

function mcpTestRequest(string $route, ?string $authorization = null): WP_REST_Request
{
    $request = new WP_REST_Request('POST', $route);
    if ($authorization !== null) {
        $request->set_header('Authorization', $authorization);
    }
    return $request;
}

// phpcs:ignore Squiz.Classes.ValidClassName.NotCamelCaps -- This double uses the original API class name and namespace.
final class WP_CLI
{
    public static array $arguments = ['eval'];
    public static array $assocArgs = [];
    public static array $config = [];
    public static array $runtimeConfig = [];

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public static function get_runner(): object
    {
        return (object) [
            'arguments' => self::$arguments,
            'assoc_args' => self::$assocArgs,
            'runtime_config' => self::$runtimeConfig,
            'config' => self::$config,
        ];
    }
}
define('WP_CLI', true);
final class CliUserProbe
{
    public function get(string $selector): WP_User|false
    {
        $GLOBALS['state']['cli_selectors'][] = $selector;
        return get_userdata((int) $selector);
    }
}
class_alias(CliUserProbe::class, 'WP_CLI\\Fetchers\\User');

require dirname(__DIR__, 2) . '/classes/Features/AccessManagement.php';

final class Component
{
    public function __construct(private ?string $ability, private array $meta = [])
    {
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function get_adapter_meta(): array
    {
        if ($this->ability === null) {
            return [];
        }
        return ['ability' => $this->ability] + $this->meta;
    }
}

final class ProtocolRecord
{
    public function __construct(private string $name)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getUri(): string
    {
        return $this->name;
    }
}

final class AdapterServer
{
    public function __construct(public array $components, private string $id = 'on-my-behalf')
    {
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function get_server_id(): string
    {
        return $this->id;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function get_mcp_tool(string $name): ?Component
    {
        return $this->components[$name] ?? null;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function get_mcp_resource(string $name): ?Component
    {
        return $this->components[$name] ?? null;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public function get_mcp_prompt(string $name): ?Component
    {
        return $this->components[$name] ?? null;
    }
}

$state['ready'] = true;
$state['enabled'] = true;
$actor = 7;
$state['meta'][7]['_on_my_behalf_access_1'] = [
    'enabled' => true,
    'abilities' => ['native/read', 'native/resource', 'other/prompt'],
];
$feature = new AccessManagement();
$native = $state['catalog'][0];
$sentinel = new stdClass();
$nativeError = new WP_Error();
$request = mcpTestRequest('/on-my-behalf/v1/mcp', 'Bearer test');
$connection = [
    'id' => 'grant-1',
    'user_id' => 7,
    'client_id' => 'client-1',
    'resource' => OAuthContext::resource(),
    'abilities' => ['native/read', 'native/resource', 'other/prompt'],
    'policy' => 'self-service',
    'expires' => 0,
    'revoked' => false,
];
$fullConnection = $connection;
OAuthContext::$connection = $connection;
$ordinary = mcpTestRequest('/wp/v2/posts');

$assert(
    $feature->permission(true, 'native/private', [], $native) === true,
    'Ordinary CLI work is not restricted.',
);
$assert(
    $feature->beforeAbility($sentinel, 'native/private', [], $native) === $sentinel,
    'Ordinary pre-execution remains unchanged.',
);
$feature->beginRequest(null, [], $ordinary);
$assert(
    $feature->permission(true, 'native/private', [], $native) === true,
    'Unrelated REST work is not restricted.',
);
$feature->endRequest(null, [], $ordinary);
foreach (['/on-my-behalf/v1/MCP', '/On-My-BeHaLf/V1/mCp'] as $mixedRoute) {
    $mixed = mcpTestRequest($mixedRoute, 'Bearer test');
    $assert(
        $feature->beginRequest(null, [], $mixed) === null,
        'Case-variant route enters the same managed context.',
    );
    $mixedRecords = [['name' => 'native/read'], ['name' => 'native/private']];
    $mixedResult = $feature->abilityResult(
        ['abilities' => $mixedRecords],
        'mcp-adapter/discover-abilities',
        [],
        $native,
    );
    $assert(
        $mixedResult['abilities'] === [$mixedRecords[0]],
        'Case-variant discovery cannot leak unapproved records.',
    );
    $assert(
        $feature->beforeAbility($sentinel, 'native/read', [], $native) === $sentinel,
        'Approved outer ability may enter on a case-variant route.',
    );
    $assert(
        $feature->beforeAbility($sentinel, 'native/private', [], $native) instanceof WP_Error,
        'A nested unapproved ability remains denied on the same case-variant route.',
    );
    $assert(
        $feature->permission(true, 'native/private', [], $native) instanceof WP_Error,
        'Case-variant route keeps native permission restrictions active.',
    );
    $feature->endRequest(null, [], $mixed);
    $assert(
        $feature->beforeAbility($sentinel, 'native/private', [], $native) === $sentinel,
        'Case-variant context is cleared on completion.',
    );
}
$assert($feature->beginRequest(null, [], $request) === null, 'Current OAuth-authenticated user enters MCP.');
$assert(
    $feature->beforeAbility($sentinel, 'native/read', [], $native) === $sentinel,
    'Native execution sentinel is preserved for allowed operations.',
);
$assert(
    $feature->beforeAbility($sentinel, 'native/private', [], $native) instanceof WP_Error,
    'Unapproved execution is denied before callbacks.',
);
$assert(
    $feature->permission(true, 'native/read', [], $native) === true,
    'Approved ability remains native authorized.',
);
$assert(
    $feature->permission(false, 'native/read', [], $native) === false,
    'An allowlist cannot override native false.',
);
$assert(
    $feature->permission($nativeError, 'native/read', [], $native) === $nativeError,
    'An allowlist preserves native WP_Error.',
);
$assert(
    $feature->permission(true, 'native/private', [], $native) instanceof WP_Error,
    'Unapproved ability is denied.',
);
$assert(
    $feature->permission(true, 'mcp-adapter/discover-abilities', [], $native) === true,
    'Infrastructure discovery is permitted for enabled users.',
);
foreach (['mcp-adapter/get-ability-info', 'mcp-adapter/execute-ability'] as $infrastructure) {
    $assert(
        $feature->permission(true, $infrastructure, ['ability_name' => 'native/read'], $native) === true,
        'Infrastructure allows an approved target.',
    );
    foreach (['native/private', 'mcp-adapter/execute-ability', null, [], 7] as $target) {
        $assert(
            $feature->permission(true, $infrastructure, ['ability_name' => $target], $native) instanceof
                WP_Error,
            'Infrastructure cannot bypass target authorization.',
        );
    }
}
$records = [
    ['name' => 'native/read', 'extra' => 'unchanged'],
    ['name' => 'native/private'],
    ['name' => 'other/prompt'],
];
$result = $feature->abilityResult(
    ['abilities' => $records, 'native' => 'preserved'],
    'mcp-adapter/discover-abilities',
    [],
    $native,
);
$assert(
    $result === ['abilities' => [$records[0], $records[2]], 'native' => 'preserved'],
    'Discovery filters whole records, retaining complete native data.',
);
$assert(
    $feature->abilityResult($nativeError, 'mcp-adapter/discover-abilities', [], $native) === $nativeError,
    'Discovery error is not reshaped.',
);

$connection = array_replace($fullConnection, ['abilities' => ['native/read']]);
OAuthContext::$connection = $connection;
$assert(
    $feature->permission(true, 'native/read', [], $native) === true,
    'Connection approves its selected ability.',
);
$assert(
    $feature->permission(true, 'other/prompt', [], $native) instanceof WP_Error,
    'Connection restricts access to explicit app actions.',
);
foreach (
    [
        ['user_id' => 8],
        ['resource' => 'https://other.invalid'],
        ['id' => ''],
        ['client_id' => ''],
        ['abilities' => ['bad' => 'native/read']],
        ['abilities' => [true]],
        ['policy' => null],
        ['policy' => 'old'],
        ['expires' => time() + 60],
        ['revoked' => true],
        ['abilities' => ['native/read', 'native/read']],
    ] as $invalid
) {
    OAuthContext::$connection = array_replace($connection, $invalid);
    $assert(
        $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
        'Invalid connection context fails closed.',
    );
    $assert(
        $feature->permission(true, 'mcp-adapter/discover-abilities', [], $native) instanceof WP_Error,
        'Invalid context cannot use infrastructure.',
    );
}
OAuthContext::$connection = $connection;
$assert(
    $feature->beginRequest(null, [], mcpTestRequest('/on-my-behalf/v1/mcp', 'Bearer test')) === null,
    'Verified bearer context is accepted.',
);
$feature->endRequest(null, [], $request);
OAuthContext::$connection = null;
$assert(
    $feature->beginRequest(null, [], mcpTestRequest('/on-my-behalf/v1/mcp', 'Bearer test')) instanceof
        WP_Error,
    'Bearer without a verified connection cannot fall back to cookies.',
);
$feature->endRequest(null, [], $request);
foreach ([null, 'Basic application-password', 'Bearer test'] as $header) {
    OAuthContext::$connection = null;
    $assert(
        $feature->beginRequest(null, [], mcpTestRequest('/on-my-behalf/v1/mcp', $header)) instanceof
            WP_Error,
        'Cookies, Application Passwords and an unverified bearer cannot use old account opt-in.',
    );
    $assert(
        $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
        'Denied HTTP authentication cannot fall through to account-wide authority.',
    );
    $feature->endRequest(null, [], $request);
}
OAuthContext::$connection = $fullConnection;

$names = ['allowed-tool', 'blocked-tool', 'native-direct', 'infra', 'allowed-resource', 'allowed-prompt'];
$server = new AdapterServer([
    'allowed-tool' => new Component('native/read'),
    'blocked-tool' => new Component('native/private'),
    'native-direct' => new Component(null),
    'infra' => new Component('mcp-adapter/execute-ability'),
    'allowed-resource' => new Component('native/resource'),
    'allowed-prompt' => new Component('other/prompt'),
]);
$list = array_map(static fn(string $name): ProtocolRecord => new ProtocolRecord($name), $names);
$toolList = array_slice($list, 0, 4);
$tools = $feature->tools($toolList, $server);
$assert(
    $tools === [$list[0], $list[3]],
    'Tools list hides ungranted/direct components and preserves native records.',
);
$assert(
    $feature->resources([$list[4], $list[1]], $server) === [$list[4]],
    'Resources use underlying ability identity.',
);
$assert(
    $feature->prompts([$list[5], $list[1]], $server) === [$list[5]],
    'Prompts use underlying ability identity.',
);
$assert(
    $feature->tools($list, new AdapterServer([], 'unmanaged')) === $list,
    'Another server is not silently reconfigured.',
);
$assert(
    $feature->beforeTool([], 'allowed-tool', $server->components['allowed-tool'], $server) === [],
    'Approved direct ability call proceeds.',
);
$assert(
    $feature->beforeTool([], 'native-direct', $server->components['native-direct'], $server) instanceof
        WP_Error,
    'Non-ability tools need explicit policy rather than implicit consent.',
);
$assert(
    $feature->beforeTool(
        ['ability_name' => 'native/private'],
        'infra',
        $server->components['infra'],
        $server,
    ) instanceof WP_Error,
    'Generic execution pre-hook independently rejects ungranted targets.',
);
$assert(
    $feature->beforeResource([], 'allowed-resource', $server->components['allowed-resource'], $server) === [],
    'Approved resource proceeds.',
);
$assert(
    $feature->beforePrompt([], 'allowed-prompt', $server->components['allowed-prompt'], $server) === [],
    'Approved prompt proceeds.',
);
// Static discovery reacts to capability changes on an already configured server.
$state['caps']['edit_posts'] = false;
$staticQueries = $state['static_queries'];
$assert(
    $feature->tools($toolList, $server) === [$list[3]],
    'A missing declared capability hides an approved tool while preserving official infrastructure.',
);
$assert(
    $state['static_queries'] === $staticQueries + 1,
    'One tools list performs one static registry query.',
);
$assert(
    $feature->resources([$list[4]], $server) === [] && $feature->prompts([$list[5]], $server) === [],
    'The same static rule applies to resources and prompts.',
);
$assert(
    $feature->abilityResult(
        ['abilities' => [$records[0], $records[2]]],
        'mcp-adapter/discover-abilities',
        [],
        $native,
    ) === ['abilities' => []],
    'Generic discovery omits records hidden by static capabilities.',
);
$assert(
    $feature->permission(
        true,
        'mcp-adapter/get-ability-info',
        ['ability_name' => 'native/read'],
        $native,
    ) instanceof WP_Error,
    'Generic details cannot reveal an approved but statically hidden target.',
);
$assert(
    $feature->permission(true, 'mcp-adapter/execute-ability', ['ability_name' => 'native/read'], $native) ===
        true,
    'Generic execute leaves a native final approval authoritative for a statically hidden target.',
);
$assert(
    $feature->permission(true, 'native/read', [], $native) === true,
    'An approved exact-name call keeps the native final permission result after demotion.',
);
$assert(
    $feature->beforeTool([], 'allowed-tool', $server->components['allowed-tool'], $server) === [],
    'Direct dispatch applies the grant and exposure without adding a second static veto.',
);
$assert(
    $feature->beforeResource([], 'allowed-resource', $server->components['allowed-resource'], $server) ===
        []
        && $feature->beforePrompt([], 'allowed-prompt', $server->components['allowed-prompt'], $server) === [],
    'Static discovery adds no execution veto for resources and prompts.',
);
$assert(
    $feature->permission($nativeError, 'native/read', [], $native) === $nativeError,
    'Native final denial remains authoritative for an approved exact-name call.',
);
$assert(
    AbilityAccess::catalog()['native/read'] === $native
        && AbilityAccess::allowedAbilities(7, $connection['abilities']) === []
        && $connection['abilities'] === ['native/read'],
    'Demotion removes the ability from new selections without changing the saved grant or provider object.',
);
$state['caps']['edit_posts'] = true;
$assert(
    $feature->tools($toolList, $server) === [$list[0], $list[3]]
        && $feature->permission(
            true,
            'mcp-adapter/get-ability-info',
            ['ability_name' => 'native/read'],
            $native,
        ) === true,
    'Capability restoration updates the warm server without a grant change.',
);
$state['catalog'][0] = $ability('native/read', false);
$assert(
    $feature->tools($toolList, $server) === [$list[3]]
        && $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'A live exposure withdrawal beats an exact grant and native approval.',
);
$state['catalog'][0] = $native;
OAuthContext::$current = false;
$staticQueries = $state['static_queries'];
$assert(
    $feature->tools($toolList, $server) === []
        && $feature->beforeAbility($sentinel, 'native/read', [], $native) instanceof WP_Error,
    'An invalidated live connection cannot reuse a request-local grant or use infrastructure.',
);
$assert(
    $state['static_queries'] === $staticQueries,
    'Discovery never probes capabilities without a verified grant.',
);
OAuthContext::$current = true;
$state['available'] = false;
$assert(
    $feature->tools($toolList, $server) === [] && AbilityAccess::allowedAbilities(7) === [],
    'Availability withdrawal affects HTTP and new personal approvals.',
);
$state['available'] = '1';
$assert(
    $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'Non-boolean availability does not grant access.',
);
$state['available'] = true;

OAuthContext::$connection = $connection;
$assert($feature->resources([$list[4]], $server) === [], 'Connection grant narrows resource discovery.');
$assert($feature->prompts([$list[5]], $server) === [], 'Connection grant narrows prompt discovery.');
$assert(
    $feature->beforeResource(
        [],
        'allowed-resource',
        $server->components['allowed-resource'],
        $server,
    ) instanceof WP_Error,
    'Hidden resource cannot be fetched directly.',
);
$assert(
    $feature->beforePrompt([], 'allowed-prompt', $server->components['allowed-prompt'], $server) instanceof
        WP_Error,
    'Hidden prompt cannot be fetched directly.',
);
$state['meta'][7]['_on_my_behalf_access_1'] = ['enabled' => false, 'abilities' => ['native/read']];
OAuthContext::$connection = $connection;
$assert(
    $feature->tools($toolList, $server) === [$list[0], $list[3]],
    'Old account-disabled metadata does not restrict a current app approval.',
);
$assert(
    $feature->permission(true, 'mcp-adapter/discover-abilities', [], $native) === true,
    'Current app approval may use discovery without account opt-in.',
);
$assert(
    $feature->permission(true, 'native/read', [], $native) === true,
    'Self-service bearer ignores old account disablement.',
);
$assert(
    $feature->permission(true, 'native/resource', [], $native) instanceof WP_Error,
    'Self-service still requires selected actions.',
);
$state['enabled'] = false;
$assert(
    $feature->permission(true, 'native/read', [], $native) === true,
    'Old saved-off global state is not the self-service switch.',
);
$unmarked = $connection;
unset($unmarked['policy']);
$unmarked['expires'] = time() + 3600;
OAuthContext::$connection = $unmarked;
$state['meta'][7]['_on_my_behalf_access_1']['enabled'] = true;
$assert(
    $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'Unmarked bearer is rejected even when old account opt-in exists.',
);
$state['enabled'] = true;
$state['meta'][7]['_on_my_behalf_access_1']['abilities'] = ['native/read'];
$assert(
    $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'Old global/account policy cannot restore an unsupported approval.',
);
OAuthContext::$connection = $connection;
$state['caps']['read'] = false;
$assert(
    $feature->beginRequest(null, [], $request) instanceof WP_Error,
    'Native read capability remains required.',
);
$feature->endRequest(null, [], $request);
$state['caps']['read'] = true;
$actor = 0;
$assert(
    $feature->beginRequest(null, [], $request) instanceof WP_Error,
    'Anonymous HTTP transport is denied.',
);
$feature->endRequest(null, [], $request);
$actor = 7;
$feature->endRequest(null, [], $request);
OAuthContext::$connection = null;
$assert(
    $feature->permission(true, 'native/private', [], $native) === true,
    'HTTP context ends without leaking into normal execution.',
);
$preview = mcpTestAbility(PreviewLinks::ABILITY, ['mcp' => ['public' => true]]);
$state['catalog'][] = $preview;
$previewTool = new Component(PreviewLinks::ABILITY);
$previewServer = new AdapterServer(['create-preview-link' => $previewTool]);
$previewList = [new ProtocolRecord('create-preview-link')];
OAuthContext::$connection = $connection;
$feature->beginRequest(null, [], $request);
$assert(
    $feature->tools($previewList, $previewServer) === []
        && $feature->beforeTool([], 'create-preview-link', $previewTool, $previewServer) instanceof WP_Error,
    'Managed HTTP does not offer draft preview without explicit app approval.',
);
OAuthContext::$connection['abilities'][] = PreviewLinks::ABILITY;
$assert(
    $feature->tools($previewList, $previewServer) === $previewList
        && $feature->beforeTool([], 'create-preview-link', $previewTool, $previewServer) === [],
    'Managed HTTP offers draft preview when approved; its provider still checks object access.',
);
$feature->endRequest(null, [], $request);
OAuthContext::$connection = null;
WP_CLI::$arguments = ['mcp-adapter', 'serve'];
WP_CLI::$assocArgs = ['server' => 'on-my-behalf'];
WP_CLI::$config = ['user' => '7'];
$assert(
    $feature->tools($toolList, $server) === [],
    'Ready STDIO without an explicit --user denies even with a populated current user and YAML user.',
);
$assert(
    $feature->beforeAbility($sentinel, 'native/read', [], $native) instanceof WP_Error,
    'Missing native command-line user cannot reach execution.',
);
WP_CLI::$runtimeConfig = ['user' => '8'];
$state['users'][8] = new StandaloneUser(8);
$assert(
    $feature->beforeAbility($sentinel, 'native/read', [], $native) instanceof WP_Error,
    'A different resolved current user cannot act as the --user subject.',
);
WP_CLI::$runtimeConfig = ['user' => '7'];
$state['caps']['read'] = false;
$assert(
    $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'STDIO serve requires native read capability.',
);
$state['caps']['read'] = true;
$assert(
    $feature->permission(true, 'native/read', [], $native) === true,
    'STDIO native reader needs no old user ceiling.',
);
$assert(
    $feature->tools($previewList, $previewServer) === []
        && $feature->beforeTool([], 'create-preview-link', $previewTool, $previewServer) instanceof WP_Error,
    'Native STDIO must not offer or issue a shareable draft preview without an application approval.',
);
$assert(
    $feature->beforeAbility($sentinel, PreviewLinks::ABILITY, [], $preview) instanceof WP_Error,
    'Native STDIO cannot issue the link via generic ability dispatch either.',
);
$assert(end($state['cli_selectors']) === '7', 'The raw --user selector is passed to the native fetcher.');
$state['available'] = false;
$assert(
    $feature->tools($toolList, $server) === []
        && $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'The native availability extension also withdraws local access.',
);
$state['available'] = true;
$assert(
    $feature->permission(true, 'native/private', [], $native) instanceof WP_Error,
    'STDIO cannot bypass provider exposure.',
);
// Match official first-server selection, including nested native ability calls.
foreach (
    [
        [['mcp-adapter-default-server' => true, 'on-my-behalf' => true], [], false],
        [['on-my-behalf' => true], [], true],
        [['on-my-behalf' => true], ['server' => ''], true],
        [['on-my-behalf' => true], ['server' => '0'], true],
        [['mcp-adapter-default-server' => true, 'on-my-behalf' => true], ['server' => 'on-my-behalf'], true],
        [
            ['on-my-behalf' => true, 'mcp-adapter-default-server' => true],
            ['server' => 'mcp-adapter-default-server'],
            false,
        ],
        [['on-my-behalf' => true], ['server' => 'other'], false],
    ] as [$registered, $selected, $managed]
) {
    AdapterProbe::$registered = $registered;
    WP_CLI::$assocArgs = $selected;
    $assert(
        $feature->beforeAbility($sentinel, 'native/read', [], $native) === $sentinel,
        'Selected server preserves approved outer native ability.',
    );
    $nested = $feature->beforeAbility($sentinel, 'native/private', [], $native);
    $assert(
        $managed ? $nested instanceof WP_Error : $nested === $sentinel,
        'Only selected On My Behalf – MCP Access restricts nested ability execution.',
    );
    $permission = $feature->permission(true, 'native/private', [], $native);
    $assert(
        $managed ? $permission instanceof WP_Error : $permission === true,
        'Explicit and omitted CLI selection match official server order.',
    );
    $assert(
        $feature->permission(false, 'native/read', [], $native) === false,
        'Native permission denial survives every selected server.',
    );
}
WP_CLI::$arguments = ['eval'];
$defaultRequest = mcpTestRequest('/mcp/mcp-adapter-default-server', 'Bearer synthetic');
$assert(
    $feature->beginRequest(null, [], $defaultRequest) === null,
    'Official default route never enters On My Behalf – MCP Access context.',
);
$assert(
    $feature->beforeAbility($sentinel, 'native/private', [], $native) === $sentinel,
    'Default HTTP route preserves native execution.',
);
$feature->endRequest(null, [], $defaultRequest);
$defaultServer = new AdapterServer($server->components, 'mcp-adapter-default-server');
$assert(
    $feature->tools($list, $defaultServer) === $list,
    'Official default tool records retain object identity.',
);
$assert(
    $feature->resources($list, $defaultServer) === $list,
    'Official default resource records retain object identity.',
);
$assert(
    $feature->prompts($list, $defaultServer) === $list,
    'Official default prompt records retain object identity.',
);
$assert(
    $feature->beforeTool([], 'native-direct', $server->components['native-direct'], $defaultServer) === [],
    'Official default direct tool remains native.',
);
$assert(
    $feature->beforeResource([], 'native-direct', $server->components['native-direct'], $defaultServer) ===
        [],
    'Official default direct resource remains native.',
);
$assert(
    $feature->beforePrompt([], 'native-direct', $server->components['native-direct'], $defaultServer) === [],
    'Official default direct prompt remains native.',
);
$state['ready'] = false;
$assert(
    $feature->beginRequest(null, [], $request) instanceof WP_Error,
    'Missing exact OAuth readiness never enables an HTTP fallback.',
);
$assert(
    $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'HTTP remains fail closed when setup is unavailable.',
);
$feature->endRequest(null, [], $request);
$assert(
    $feature->permission(true, 'native/private', [], $native) === true,
    'Feature disabled leaves existing native behavior intact.',
);
WP_CLI::$arguments = ['mcp-adapter', 'serve'];
WP_CLI::$assocArgs = ['server' => 'on-my-behalf'];
$assert(
    $feature->beforeAbility($sentinel, 'native/read', [], $native) instanceof WP_Error,
    'Unready managed STDIO cannot fall through to native execution.',
);
$assert(
    $feature->permission(true, 'native/read', [], $native) instanceof WP_Error,
    'Unready managed STDIO cannot fall through to native permission.',
);
$assert(
    $feature->tools($toolList, $server) === []
        && $feature->resources($list, $server) === []
        && $feature->prompts($list, $server) === [],
    'Every unready managed STDIO list returns an accepted empty array.',
);
$assert(
    $feature->beforeTool([], 'allowed-tool', $server->components['allowed-tool'], $server) instanceof
        WP_Error,
    'Unready managed STDIO denies direct tool calls.',
);
$assert(
    $feature->beforeResource(
        [],
        'allowed-resource',
        $server->components['allowed-resource'],
        $server,
    ) instanceof WP_Error,
    'Unready managed STDIO denies resource reads.',
);
$assert(
    $feature->beforePrompt([], 'allowed-prompt', $server->components['allowed-prompt'], $server) instanceof
        WP_Error,
    'Unready managed STDIO denies prompt retrieval.',
);
WP_CLI::$assocArgs = [];
AdapterProbe::$registered = ['on-my-behalf' => true];
$assert(
    $feature->beforeAbility($sentinel, 'native/read', [], $native) instanceof WP_Error,
    'The implicitly selected managed server also fails closed when unready.',
);
WP_CLI::$assocArgs = ['server' => 'mcp-adapter-default-server'];
$reads = $state['readiness_reads'];
$assert(
    $feature->permission(true, 'native/private', [], $native) === true
        && $feature->tools($list, $defaultServer) === $list,
    'The unrelated unready STDIO server retains native execution and records.',
);
$assert(
    $state['readiness_reads'] === $reads,
    'Unrelated server contexts do not check managed OAuth readiness.',
);

// Native core JSON helper with Adapter presentation-hook doubles. No transport is running.
require $core . '/rest-api.php';
require $core . '/json-schema.php';
$allowed = $server->components['allowed-tool'];
$readinessReads = $state['readiness_reads'];
$rootMap = $feature->toolResult([], [], 'allowed-tool', $allowed, $server);
$assert(
    $rootMap instanceof stdClass && wp_json_encode($rootMap) === '{}',
    'Managed root empty object is prepared after native validation.',
);
$assert(
    $state['readiness_reads'] === $readinessReads,
    'Presentation preserves an already executed outcome when readiness changes during the call.',
);
$input = ['map' => [], 'list' => [], 'open' => ['untouched' => []]];
$output = $feature->toolResult($input, [], 'allowed-tool', $allowed, $server);
$assert(
    wp_json_encode($output) === '{"map":{},"list":[],"open":{"untouched":[]}}' && $input['map'] === [],
    'The native helper handles declared nested values and leaves open data and raw results intact.',
);
$assert(
    $feature->toolResult($input, [], 'allowed-tool', $allowed, $defaultServer) === $input,
    'Unrelated server uses its original presentation.',
);
$assert(
    $feature->toolResult($nativeError, [], 'allowed-tool', $allowed, $server) === $nativeError,
    'Native execution errors retain object identity.',
);
$image = ['type' => 'image', 'map' => [], 'results' => 'synthetic', '_meta' => ['extension' => true]];
$assert(
    $feature->toolResult($image, [], 'allowed-tool', $allowed, $server) === $image,
    'MCP typed image responses retain their contents and extensions.',
);

$state['catalog'][] = mcpTestAbility(
    'native/wrapped',
    ['public' => true],
    [],
    [
        'type' => 'array',
        'items' => ['type' => 'object'],
    ],
);
$wrapped = new Component('native/wrapped', [
    'output_schema_transformed' => true,
    'output_schema_wrapper' => 'items',
]);
$output = $feature->toolResult(['items' => [[]], 'extension' => []], [], 'wrapped', $wrapped, $server);
$assert(
    wp_json_encode($output) === '{"items":[{}],"extension":[]}',
    'An Adapter-declared wrapper stays in place while its value uses the original array schema.',
);
$assert(
    $feature->toolResult(['items' => []], [], 'wrapped', $wrapped, $server) === ['items' => []],
    'A declared empty list survives inside its official wrapper.',
);
$infra = $server->components['infra'];
$args = ['ability_name' => 'native/read'];
$output = $feature->toolResult(['success' => true, 'data' => []], $args, 'infra', $infra, $server);
$assert(
    wp_json_encode($output) === '{"success":true,"data":{}}',
    'Generic execute prepares only successful data using the exact target schema.',
);
$error = ['success' => false, 'error' => 'Synthetic failure'];
$assert(
    $feature->toolResult($error, $args, 'infra', $infra, $server) === $error,
    'Generic error envelope stays intact.',
);

\OnMyBehalf\Tests\report(
    "MCP policy/registration/enforcement passed ({$count} assertions). "
    . "Adapter and policy APIs are doubles. JSON value preparation uses the pinned core helper.\n",
);
