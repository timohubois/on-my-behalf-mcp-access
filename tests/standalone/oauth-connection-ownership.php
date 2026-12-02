<?php

/** Real wpdb close and query hooks with unconnected mysqli handles. No site or SQL server. */

declare(strict_types=1);

// phpcs:disable WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- Supply native mysqli handles to the database ownership test double.

use OnMyBehalf\OAuth\Database;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Store;

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/assertions.php';

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Run in a fresh standalone PHP process.');
}
$root = dirname(__DIR__, 2);
require_once __DIR__ . '/../support/wordpress-source.php';
define('ABSPATH', wordpressSourceRoot() . '/');
define('WP_SETUP_CONFIG', true); // Native wpdb constructor skips socket connection in setup mode.
define('WP_DEBUG', false);
define('DB_NAME', 'standalone');
define('DB_USER', 'standalone');
define('DB_PASSWORD', 'standalone');
define('DB_HOST', 'standalone');
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wpdb.php';
require $root . '/classes/OAuth/Database.php';
require $root . '/classes/OAuth/Store.php';
require $root . '/classes/OAuth/Runtime.php';

function is_multisite(): bool
{
    return false;
}
function wp_load_translations_early(): void
{
}
function __(string $message): string
{
    return $message;
}
function _doing_it_wrong(string $function, string $message, string $version): void
{
    // Native string escaping deliberately falls back when no socket is connected.
    if ($function !== Database::class || $version !== '3.6.0') {
        \OnMyBehalf\Tests\fail($message);
    }
}

$assertions = 0;
$assert = \OnMyBehalf\Tests\assertions($assertions);

$wpdb = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$wpdb->set_prefix('standalone_');
$globalQuery = $wpdb->prepare('SELECT 5 %% %d', 2);
$globalHandle = mysqli_init();
$wpdb->dbh = $globalHandle;
$shared = new Store($wpdb);
unset($shared);
$assert($wpdb->dbh === $globalHandle, 'The global handle stays open.');
$assert(
    has_filter('query', [$wpdb, 'remove_placeholder_escape']) === 0,
    'The global placeholder filter remains.',
);

$databaseProperty = new ReflectionProperty(Store::class, 'database');
$store = new Store();
$owned = $databaseProperty->getValue($store);
$owned->prepare('SELECT %d', 1);
$handle = mysqli_init();
$owned->dbh = $handle;
$assert(
    has_filter('query', [$owned, 'remove_placeholder_escape']) === 0,
    'Native prepare registers a retaining filter.',
);
unset($store);
$assert($owned->dbh === null, 'Disposing the Store closes the owned mysqli handle.');
$assert(
    has_filter('query', [$owned, 'remove_placeholder_escape']) === false,
    'Owned close removes its native query filter.',
);
$reference = WeakReference::create($owned);
unset($owned);
$assert($reference->get() === null, 'The hook no longer keeps the dedicated wpdb alive.');

for ($request = 0; $request < 2; ++$request) {
    $assert(!Runtime::isReady(), 'Missing OAuth storage fails readiness closed.');
    $assert(
        count($GLOBALS['wp_filter']['query']->callbacks[0]) === 1,
        'Failed readiness leaves only the global filter.',
    );
}

try {
    Runtime::assertIdentity('standalone');
    throw new LogicException('An absent identity must be rejected.');
} catch (RuntimeException $error) {
    $assert(
        $error->getMessage() === 'OAuth setup is unavailable.',
        'Identity checks still reject absent setup.',
    );
    $assert(
        count($GLOBALS['wp_filter']['query']->callbacks[0]) === 1,
        'Identity checks release their own Store on failure.',
    );
}
$store = new Store();
$owned = $databaseProperty->getValue($store);
try {
    Runtime::verified($store);
    throw new LogicException('An absent identity must be rejected.');
} catch (RuntimeException $error) {
    $assert(
        $error->getMessage() === 'OAuth setup is unavailable.',
        'A supplied Store does not change readiness checks.',
    );
    $assert(
        has_filter('query', [$owned, 'remove_placeholder_escape']) === 0,
        'Runtime leaves a supplied Store open.',
    );
} finally {
    $store->close();
    unset($store);
}

foreach ([true, false] as $ownsConnection) {
    $injected = $ownsConnection ? null : new Database(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $store = new Store($injected);
    $database = $databaseProperty->getValue($store);
    $database->ready = true;
    $handle = mysqli_init();
    $queries = [];
    $loseConnection = static function (string $query) use ($database, $handle, &$queries): string {
        $queries[] = $query;
        $database->dbh = $handle;
        $database->check_connection();
    };
    add_filter('query', $loseConnection);
    try {
        $store->serialized(static function (): never {
            throw new LogicException('Work must not run after failed lock acquisition.');
        });
        throw new LogicException('Connection loss must throw.');
    } catch (RuntimeException $error) {
        $assert(
            str_contains($error->getMessage(), 'was not retried'),
            'Cleanup preserves the original connection-loss error.',
        );
    } finally {
        remove_filter('query', $loseConnection);
    }
    $assert(
        count($queries) === 1 && str_starts_with($queries[0], 'SELECT GET_LOCK('),
        'Connection loss sends no retry or cleanup SQL.',
    );
    if ($ownsConnection) {
        $assert($database->dbh === null, 'Abandonment closes the owned handle.');
        $assert(
            has_filter('query', [$database, 'remove_placeholder_escape']) === false,
            'Abandonment removes the owned filter.',
        );
        unset($store);
    } else {
        unset($store);
        $assert($database->dbh === $handle, 'An injected dedicated Database remains open after abandonment.');
        $assert(
            has_filter('query', [$database, 'remove_placeholder_escape']) === 0,
            'The injected filter remains owned by the caller.',
        );
        $database->close();
    }
}

$store = new Store();
$owned = $databaseProperty->getValue($store);
$owned->prepare('SELECT %d', 1);
$handle = mysqli_init();
$owned->dbh = $handle;
// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_close -- Close the fixture handle to exercise the already-closed case.
mysqli_close($handle); // Native wpdb::close() will throw on this already-closed handle.
$original = new RuntimeException('Original work failure.');
try {
    try {
        throw $original;
    } finally {
        unset($store);
    }
} catch (Throwable $error) {
    $assert($error === $original, 'A native close exception does not replace the original error.');
}
$assert(
    has_filter('query', [$owned, 'remove_placeholder_escape']) === false,
    'A close exception still removes the retaining hook.',
);
$assert(
    $wpdb->dbh === $globalHandle && has_filter('query', [$wpdb, 'remove_placeholder_escape']) === 0,
    'Owned cleanup leaves the global handle and hook intact.',
);
$assert(
    apply_filters('query', $globalQuery) === 'SELECT 5 % 2',
    'The shared native hook still unescapes percent placeholders.',
);

\OnMyBehalf\Tests\report(sprintf("OAuth connection ownership: %d assertions passed.\n", $assertions));
