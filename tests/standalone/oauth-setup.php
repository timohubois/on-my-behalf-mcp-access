<?php

/** Real lifecycle controller, crypto and Store against deterministic WordPress/database doubles. */

declare(strict_types=1);

use OnMyBehalf\Features\OAuth;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Setup;
use OnMyBehalf\OAuth\Store;

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/fixture-json.php';
require_once __DIR__ . '/../support/assertions.php';

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Standalone CLI only.');
}
define('ABSPATH', __DIR__ . '/unused-native-bootstrap/');
define('DB_NAME', 'mock-only');
define('DB_USER', 'mock-only');
define('DB_PASSWORD', 'mock-only');
define('DB_HOST', 'mock-only');
define('HOUR_IN_SECONDS', 3600);
$credentialCase = '';
require __DIR__ . '/../support/oauth-options-fixture.php';
require_once wordpressSourceRoot() . '/wp-includes/http.php';
require __DIR__ . '/../support/oauth-memory-database.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'OnMyBehalf\\';
    if (str_starts_with($class, $prefix)) {
        $path =
            dirname(__DIR__, 2) .
            '/classes/' .
            str_replace('\\', '/', substr($class, strlen($prefix))) .
            '.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});

function current_user_can($capability): bool
{
    return $capability === 'manage_options' && $GLOBALS['maintenance'];
}
function untrailingslashit($url): string
{
    return rtrim($url, '/');
}
function wp_unslash($value): mixed
{
    return $value;
}
function home_url($path): string
{
    return $GLOBALS['origin'] . $path;
}
function admin_url($path): string
{
    return $GLOBALS['origin'] . '/wp-admin/' . $path;
}
function rest_url($path): string
{
    return $GLOBALS['origin'] . '/wp-json/' . $path;
}
function wp_next_scheduled($hook): int|false
{
    return $GLOBALS['scheduled'][$hook] ?? false;
}
function wp_schedule_event($time, $interval, $hook): bool
{
    if ($GLOBALS['schedule_failure']) {
        throw new RuntimeException('Private cron failure.');
    }
    $GLOBALS['scheduled'][$hook] = $time;
    return true;
}
function wp_clear_scheduled_hook($hook): void
{
    unset($GLOBALS['scheduled'][$hook]);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        \OnMyBehalf\Tests\fail($message);
    }
    ++$GLOBALS['assertions'];
}
function fresh(bool $table = false): OAuthTestDB
{
    $db = new OAuthTestDB();
    $db->tablePresent = $table;
    $GLOBALS['oauth_test_db'] = $db;
    $GLOBALS['test_options'] = [];
    $GLOBALS['option_writes'] = [];
    $GLOBALS['cache_invalidations'] = [];
    $GLOBALS['maintenance'] = true;
    $GLOBALS['origin'] = 'https://site.test';
    $GLOBALS['scheduled'] = ['unrelated_hook' => 10];
    $GLOBALS['schedule_failure'] = false;
    return $db;
}
function reviewed(string $state): array
{
    $checked = Setup::check();
    check(is_array($checked) && $checked['state'] === $state, 'Deep check classifies ' . $state . '.');
    check(
        is_string($checked['binding']) && strlen($checked['binding']) === 64,
        'Deep check provides a bounded confirmation.',
    );
    return $checked;
}
function errorCode(mixed $result, string $code, string $phase = ''): void
{
    check(
        is_wp_error($result) && $result->get_error_code() === 'on_my_behalf_setup_' . $code,
        'Maintenance reports ' . $code . '.',
    );
    check($result->get_error_data()['phase'] === $phase, 'Maintenance bounds the last attempted phase.');
}

$GLOBALS['assertions'] = 0;
$db = fresh();
check(
    !Runtime::isReady() && $db->schemaQueries === 0,
    'Ordinary reads leave setup unconfigured.',
);
$review = reviewed('fresh');
check(
    $GLOBALS['test_options'] === [] && $GLOBALS['scheduled'] === ['unrelated_hook' => 10],
    'Deep check leaves schedules and options untouched.',
);
$GLOBALS['maintenance'] = false;
errorCode(Setup::check(), 'forbidden');
errorCode(Setup::initialize($review['binding']), 'forbidden');
errorCode(Setup::reset($review['binding']), 'forbidden');
OAuth::activate();
check(
    $db->schemaQueries === 0 && $GLOBALS['option_writes'] === [],
    'Activation alone never grants maintenance authority.',
);
$GLOBALS['maintenance'] = true;
OAuth::activate(true);
check(!$db->tablePresent, 'Network activation leaves OAuth storage untouched.');
$GLOBALS['origin'] = 'http://external.invalid';
OAuth::activate();
check(
    !$db->tablePresent && $GLOBALS['test_options'] === [],
    'Unsupported activation leaves native activation free to complete and records no false prior identity.',
);
$invalid = reviewed('fresh');
check(
    $invalid['actions'] === [] && in_array('transport_unavailable', $invalid['findings'], true),
    'Unusable transport prevents provisioning.',
);
$GLOBALS['origin'] = 'https://site.test';
errorCode(Setup::initialize($invalid['binding']), 'stale');
$review = reviewed('fresh');
$db->beforeLock = static function (OAuthTestDB $db): void {
    $db->beforeLock = null;
    $GLOBALS['maintenance'] = false;
};
errorCode(Setup::initialize($review['binding']), 'forbidden');
check(!$db->tablePresent, 'The locked maintenance boundary rechecks authority.');
$GLOBALS['maintenance'] = true;
$checked = reviewed('fresh');
$GLOBALS['schedule_failure'] = true;
check(
    Setup::initialize($checked['binding']) === true && Runtime::isReady(),
    'Corrected prerequisites allow explicit retry, even if native scheduling fails.',
);
$established = $GLOBALS['test_options'];
$identity = Runtime::identity();
reviewed('ready');
$GLOBALS['schedule_failure'] = false;
OAuth::activate();
check(
    $GLOBALS['test_options'] === $established
        && $db->schemaQueries === 1
        && Runtime::identity() === $identity,
    'Healthy reactivation keeps the exact identity, options and table.',
);
OAuth::deactivate();
check(
    $GLOBALS['scheduled'] === ['unrelated_hook' => 10] && $GLOBALS['test_options'] === $established,
    'Deactivation only clears the owned cleanup schedule.',
);
check(
    array_filter($GLOBALS['cache_invalidations'], static fn(array $entry): bool => $entry[2] !== false) ===
        []
        && in_array(['alloptions', 'options', false], $GLOBALS['cache_invalidations'], true)
        && in_array(['notoptions', 'options', false], $GLOBALS['cache_invalidations'], true),
    'Attempted option writes evict individual, negative and autoload caches after transaction outcomes.',
);

foreach (['schema', 'pending', 'bundle', 'fingerprint', 'publish'] as $fault) {
    $db = fresh();
    $db->beforeQuery = static function (string $sql, array $args) use ($fault): bool {
        return match ($fault) {
            'schema' => !str_starts_with($sql, 'CREATE TABLE'),
            'pending' => !str_starts_with((string) ($args[2] ?? ''), 'pending:1:'),
            'bundle' => ($args[1] ?? null) !== Runtime::KEY_OPTION,
            'fingerprint' => ($args[1] ?? null) !== Runtime::FINGERPRINT_OPTION,
            'publish' => !str_starts_with($sql, 'UPDATE %i SET option_value'),
        };
    };
    errorCode(Setup::initialize(reviewed('fresh')['binding']), 'uncertain', 'initialize');
    check(!Runtime::isReady(), 'Failed ' . $fault . ' does not publish readiness.');
    $db->beforeQuery = null;
    if (in_array($fault, ['schema', 'pending'], true)) {
        check(
            Setup::initialize(reviewed('fresh')['binding']) === true,
            'A confirmed pre-identity failure safely retries.',
        );
        continue;
    }
    if ($fault === 'bundle') {
        errorCode(Setup::initialize(reviewed('blocked')['binding']), 'restore_required');
        check(
            !isset($GLOBALS['test_options'][Runtime::KEY_OPTION]),
            'Pending without its planned material cannot regenerate.',
        );
        continue;
    }
    $savedBundle = $GLOBALS['test_options'][Runtime::KEY_OPTION];
    $resume = reviewed('resumable');
    OAuth::activate();
    check(!Runtime::isReady(), 'A proven partial waits for explicit resume, even on activation.');
    check(
        Setup::initialize($resume['binding']) === true
            && $GLOBALS['test_options'][Runtime::KEY_OPTION] === $savedBundle,
        'Resume publishes the exact original envelope after ' . $fault . '.',
    );
}

$db = fresh();
$db->beforeQuery = static function (string $sql, array $args): bool {
    if (str_starts_with($sql, 'INSERT IGNORE') && $args[1] === Runtime::KEY_OPTION) {
        // Simulate an independent writer that won the exact-byte insert race.
        $GLOBALS['test_options'][Runtime::KEY_OPTION] = $args[2];
    }
    return true;
};
errorCode(Setup::initialize(reviewed('fresh')['binding']), 'uncertain', 'initialize');
check(
    !Runtime::isReady() && !isset($GLOBALS['test_options'][Runtime::FINGERPRINT_OPTION]),
    'The losing insert attempt never adopts a racing original row.',
);
$db->beforeQuery = null;
check(
    Setup::initialize(reviewed('resumable')['binding']) === true,
    'A separate confirmation can prove the exact persisted original material.',
);

foreach (
    [
        [Runtime::SETUP_OPTION => ''],
        [Runtime::SETUP_OPTION => '2'],
        [Runtime::SETUP_OPTION => 'incomplete'],
        [Runtime::KEY_OPTION => $established[Runtime::KEY_OPTION]],
        [Runtime::FINGERPRINT_OPTION => ''],
    ] as $evidence
) {
    $db = fresh();
    $GLOBALS['test_options'] = $evidence;
    errorCode(Setup::initialize(reviewed('blocked')['binding']), 'restore_required');
    check(
        $GLOBALS['test_options'] === $evidence && $db->schemaQueries === 0,
        'Blank, unsupported, or unpaired evidence is retained.',
    );
}
$db = fresh(true);
$GLOBALS['test_options'] = array_replace($established, [Runtime::SETUP_OPTION => 'incomplete']);
check(
    Setup::initialize(reviewed('resumable')['binding']) === true && $GLOBALS['test_options'] === $established,
    'Legacy incomplete marker resumes only a matching original pair and intact table.',
);
$db->tablePresent = false;
errorCode(Setup::initialize(reviewed('blocked')['binding']), 'restore_required');
check(
    $GLOBALS['test_options'] === $established && $db->schemaQueries === 0,
    'A missing established table is never re-created by Initialize.',
);
$db->tablePresent = true;
$db->engine = 'MyISAM';
errorCode(Setup::check(), 'unavailable');
check(!Runtime::isReady(), 'Nontransactional OAuth authority storage fails closed.');
$db->engine = 'InnoDB';
$db->metadataFailure = true;
errorCode(Setup::check(), 'unavailable');
$db->metadataFailure = false;
check(
    Runtime::identity() === $identity,
    'Restoring original storage and configuration restores the same identity.',
);

$db = fresh(true);
$store = new Store();
$grant = [
    'id' => str_repeat('a', 48),
    'client_id' => 'retained-client',
    'user_id' => 7,
    'resource' => 'https://site.test/mcp',
    'policy' => 'self-service',
    'revoked' => false,
    'expires' => 0,
    'abilities' => ['test/read'],
];
$retained = array_replace($grant, ['id' => str_repeat('b', 48)]);
$store->transaction(static function () use ($store, $grant, $retained): void {
    $store->put('grant', $retained['id'], $retained);
    $store->put('client', 'retained-client', ['metadata' => 'public registration']);
    $store->put('legacy', 'opaque', ['history' => 'arbitrary'], time() - 60);
    $store->put('grant', $grant['id'], $grant);
});
errorCode(Setup::initialize(reviewed('blocked')['binding']), 'restore_required');
$GLOBALS['test_options'] = $established + ['unrelated' => 'native preference'];
$rowsBefore = $db->rows;
$ready = reviewed('ready');
$GLOBALS['test_options'][Runtime::FINGERPRINT_OPTION] = str_repeat('0', 64);
errorCode(Setup::reset($ready['binding']), 'stale');
check($db->rows === $rowsBefore, 'Stale reset leaves all authority rows unchanged.');
$GLOBALS['test_options'][Runtime::FINGERPRINT_OPTION] = $established[Runtime::FINGERPRINT_OPTION];
$ready = reviewed('ready');
$db->commitFailure = true;
errorCode(Setup::reset($ready['binding']), 'uncertain', 'reset_gate');
check(
    end($db->queries) === 'COMMIT',
    'An uncertain gate acknowledgement is the final SQL statement on that attempt.',
);
$db->commitFailure = false;
check(
    $db->rows === $rowsBefore && !Runtime::isReady(),
    'A durable but uncertain gate stops the reset before grants and credential options change.',
);
$reset = reviewed('reset_in_progress');
$db->replaceFailure = true;
errorCode(Setup::reset($reset['binding']), 'uncertain', 'reset_authority');
$db->replaceFailure = false;
check(
    $db->rows === $rowsBefore && !Runtime::isReady(),
    'A grant write failure leaves the read-back-verified non-ready gate and all original rows.',
);
$reset = reviewed('reset_in_progress');
$db->beforeQuery = static function (string $sql, array $args): bool {
    return !str_starts_with($sql, 'DELETE FROM %i WHERE option_name')
        || $args[1] !== Runtime::FINGERPRINT_OPTION;
};
errorCode(Setup::reset($reset['binding']), 'uncertain', 'reset_credentials');
$db->beforeQuery = null;
check(
    !isset($GLOBALS['test_options'][Runtime::KEY_OPTION])
        && isset($GLOBALS['test_options'][Runtime::FINGERPRINT_OPTION])
        && $store->get('grant', $grant['id'])['revoked'] === true
        && !Runtime::isReady(),
    'Partial credential removal remains fenced, with already revoked authority retained.',
);
check(
    Setup::reset(reviewed('reset_in_progress')['binding']) === true,
    'Fresh confirmation finishes the inspected interrupted reset.',
);
check(
    !Runtime::isReady() && reviewed('reset_complete')['state'] === 'reset_complete',
    'Reset finishes unconfigured with no automatic initialization.',
);
check(
    !isset(
        $GLOBALS['test_options'][Runtime::KEY_OPTION],
        $GLOBALS['test_options'][Runtime::FINGERPRINT_OPTION],
    ) && $GLOBALS['test_options']['unrelated'] === 'native preference',
    'Reset only removes the current key identity and retains unrelated options.',
);
check(
    $store->get('grant', $grant['id']) === array_replace($grant, ['revoked' => true])
        && $store->get('grant', $retained['id']) === array_replace($retained, ['revoked' => true])
        && $db->rows['legacy:opaque'] === $rowsBefore['legacy:opaque']
        && $db->rows['client:retained-client'] === $rowsBefore['client:retained-client'],
    'Reset revokes matching supported grants and preserves actual registration and history bytes.',
);
$receipt = reviewed('reset_complete');
errorCode(Setup::reset($reset['binding']), 'stale');
$store->transaction(static fn() => $store->put('legacy', 'new-opaque', ['history' => true]));
errorCode(Setup::initialize($receipt['binding']), 'stale');
errorCode(Setup::initialize(reviewed('blocked')['binding']), 'restore_required');
unset($db->rows['legacy:new-opaque']);
$receipt = reviewed('reset_complete');
OAuth::activate();
check(!Runtime::isReady(), 'Reactivation never initializes a reset-complete site.');
check(
    Setup::initialize($receipt['binding']) === true && Runtime::identity() !== $identity,
    'A later explicit initialization creates a distinct verified identity.',
);

$releaseStore = new Store();
$db->releaseFailure = true;
check(
    $releaseStore->transaction(static function () use ($releaseStore): bool {
        $releaseStore->put('legacy', 'confirmed-before-release-failure', ['committed' => true]);
        return true;
    }),
    'Lock release failure cannot replace a confirmed commit outcome.',
);
$db->releaseFailure = false;
check(
    (new Store())->get('legacy', 'confirmed-before-release-failure') === ['committed' => true],
    'A fresh connection observes the committed operation after release fails.',
);
$beforeAmbiguity = $GLOBALS['test_options'];
$mismatchedId = str_repeat('c', 48);
$store->transaction(
    static fn() => $store->put('grant', $mismatchedId, array_replace($grant, ['revoked' => true])),
);
errorCode(Setup::reset(reviewed('ready')['binding']), 'restore_required');
check(
    $GLOBALS['test_options'] === $beforeAmbiguity && Runtime::isReady(),
    'An ambiguous supported physical grant ID is never a reset write target.',
);
unset($db->rows['grant:' . $mismatchedId]);
$GLOBALS['test_options'][strtoupper(Runtime::SETUP_OPTION)] = 'alias';
errorCode(Setup::check(), 'unavailable');
check(!Runtime::isReady(), 'A collation-equivalent option alias cannot supply a trusted setup marker.');
unset($GLOBALS['test_options'][strtoupper(Runtime::SETUP_OPTION)]);

foreach ([false, true] as $transactionalOptions) {
    $optionDb = fresh();
    $optionDb->transactionalOptions = $transactionalOptions;
    $optionStore = new Store();
    try {
        $optionStore->serialized(
            static fn() => $optionStore->atomic(static function () use ($optionStore): void {
                if (!$optionStore->insertKeyOption(Runtime::SETUP_OPTION, 'test-non-ready')) {
                    throw new RuntimeException('Unexpected insert refusal.');
                }
                throw new RuntimeException('Interrupt an option write before commit.');
            }),
        );
    } catch (RuntimeException $error) {
        check(
            $error->getMessage() === 'Interrupt an option write before commit.',
            'A confirmed rollback preserves the original callback outcome.',
        );
    }
    check(
        isset($GLOBALS['test_options'][Runtime::SETUP_OPTION]) === !$transactionalOptions
            && !Runtime::isReady(),
        'The same local rollback may retain nontransactional option evidence without publishing readiness.',
    );
}

$db = fresh();
$GLOBALS['test_options'] = $established;
check(
    Setup::reset(reviewed('blocked')['binding']) === true && !$db->tablePresent,
    'A deliberate reset can acknowledge a proven absent established table.',
);
$db->beforeQuery = static fn(string $sql, array $args): bool => !str_starts_with(
    $sql,
    'UPDATE %i SET option_value',
);
errorCode(Setup::initialize(reviewed('reset_complete')['binding']), 'uncertain', 'initialize');
$db->beforeQuery = null;
check(
    $db->tablePresent && $db->rows === [] && !Runtime::isReady(),
    'The retained receipt can outlast freshly created empty schema.',
);
check(
    Setup::initialize(reviewed('reset_complete')['binding']) === true && Runtime::isReady(),
    'Retry uses the compatible empty schema after the interrupted post-reset initialization.',
);

$liveStore = new Store();
$liveStore->transaction(static fn() => $liveStore->put('grant', $grant['id'], $grant));
foreach (['rollback', 'connection loss', 'commit'] as $failure) {
    $transactionStore = new Store();
    $before = count($db->queries);
    $threw = false;
    try {
        $transactionStore->transaction(static function () use (
            $transactionStore,
            $db,
            $failure,
            $grant,
        ): void {
            $transactionStore->replayedFamily = $grant['id'];
            if ($failure === 'commit') {
                $db->commitFailure = true;
                $transactionStore->put('legacy', 'committed-on-unknown', ['possible' => true]);
                return;
            }
            if ($failure === 'rollback') {
                $db->rollbackFailure = true;
            } else {
                $db->connectionLost = true;
            }
            throw new RuntimeException('Injected transaction failure.');
        });
    } catch (RuntimeException) {
        $threw = true;
        $queries = array_slice($db->queries, $before);
        if ($failure === 'commit') {
            check(
                end($queries) === 'COMMIT' && isset($db->rows['legacy:committed-on-unknown']),
                'Unknown COMMIT may persist and never rolls back, retries, releases or contains replay.',
            );
        } elseif ($failure === 'rollback') {
            check(end($queries) === 'ROLLBACK', 'Failed rollback cannot trigger containment or release SQL.');
        } else {
            check(
                end($queries) === 'START TRANSACTION',
                'Observed connection loss stops rollback, replay and release statements.',
            );
        }
    } finally {
        $db->commitFailure = $db->rollbackFailure = $db->connectionLost = false;
    }
    check(
        $threw && (new Store())->get('grant', $grant['id']) === $grant,
        'An unconfirmed transaction outcome leaves replay containment untouched.',
    );
    $queries = $db->queries;
    try {
        $transactionStore->hasTable();
    } catch (RuntimeException) {
        // A poisoned Store rejects even reads without sending SQL.
    }
    check($db->queries === $queries, 'The failed connection cannot be reused by the Store.');
}

\OnMyBehalf\Tests\report(
    'OAuth lifecycle: ' .
    $GLOBALS['assertions'] .
    " assertions passed using deterministic storage doubles.\n",
);
