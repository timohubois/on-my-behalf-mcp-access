<?php

/** Models a failed native wpdb constructor after its query filter is installed. No SQL server. */

declare(strict_types=1);

use OnMyBehalf\OAuth\Database;
use OnMyBehalf\OAuth\Runtime;

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/assertions.php';

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Run in a fresh standalone PHP process.');
}
$root = dirname(__DIR__, 2);
require_once __DIR__ . '/../support/wordpress-source.php';
define('ABSPATH', wordpressSourceRoot() . '/');
define('DB_NAME', 'standalone');
define('DB_USER', 'standalone');
define('DB_PASSWORD', 'standalone');
define('DB_HOST', 'standalone');
require ABSPATH . 'wp-includes/plugin.php';

// phpcs:ignore PSR1.Classes.ClassDeclaration.MissingNamespace, Squiz.Classes.ValidClassName.NotCamelCaps -- This double uses the original API class name and namespace.
class wpdb
{
    public string $prefix = 'standalone_';
    public bool $closed = false;
    public static bool $throwOnClose = false;
    public static int $closeCalls = 0;
    public static ?RuntimeException $initializationFailure = null;
    public static ?WeakReference $lastAttempt = null;

    public function __construct(
        public string $dbuser,
        string $password,
        public string $dbname,
        public string $dbhost,
    ) {
        // Native charset preparation registers this instance before later initialization may fail.
        add_filter('query', [$this, 'remove_placeholder_escape'], 0);
        if (self::$initializationFailure !== null) {
            self::$lastAttempt = WeakReference::create($this);
            throw self::$initializationFailure;
        }
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function remove_placeholder_escape(string $query): string
    {
        return $query;
    }

    public function close(): bool
    {
        $this->closed = true;
        ++self::$closeCalls;
        if (self::$throwOnClose) {
            throw new RuntimeException('Native close failed.');
        }
        return true;
    }
}

function is_multisite(): bool
{
    return false;
}

require $root . '/classes/OAuth/Database.php';
require $root . '/classes/OAuth/Store.php';
require $root . '/classes/OAuth/Runtime.php';

$wpdb = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$attempts = 0;
foreach ([false, true] as $throwOnClose) {
    $failure = new RuntimeException('Database initialization failed.');
    wpdb::$initializationFailure = $failure;
    wpdb::$throwOnClose = $throwOnClose;
    try {
        new Database(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        throw new LogicException('Failed initialization must throw.');
    } catch (RuntimeException $error) {
        if ($error !== $failure) {
            throw new LogicException('Disposal must preserve the original initialization exception.');
        }
    }
    if (
        wpdb::$lastAttempt?->get() !== null
        || count($GLOBALS['wp_filter']['query']->callbacks[0]) !== 1
        || wpdb::$closeCalls !== 2 * $attempts + 1
    ) {
        throw new LogicException(
            'Failed construction must close its transport and release its retaining callback.',
        );
    }
    if (Runtime::isReady()) {
        throw new LogicException('Failed initialization must deny readiness.');
    }
    if (
        wpdb::$lastAttempt?->get() !== null
        || count($GLOBALS['wp_filter']['query']->callbacks[0]) !== 1
        || wpdb::$closeCalls !== 2 * $attempts + 2
        || $wpdb->closed
        || has_filter('query', [$wpdb, 'remove_placeholder_escape']) !== 0
    ) {
        throw new LogicException(
            'Repeated failed readiness must leave only the open global connection and callback.',
        );
    }
    ++$attempts;
}

\OnMyBehalf\Tests\report(sprintf("OAuth connection initialization: %d failure paths passed.\n", $attempts));
