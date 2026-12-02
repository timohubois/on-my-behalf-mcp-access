<?php

/** Explicit local fixture boundary for individual, mutating WordPress integration checks. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('DB_HOST')) {
    throw new RuntimeException(
        'Native checks require an already bootstrapped, explicitly owned WordPress CLI fixture.',
    );
}

$root = getenv('ON_MY_BEHALF_TEST_ROOT');
if (
    !is_string($root)
    || !str_starts_with($root, '/tmp/on-my-behalf-')
    || realpath($root) !== rtrim($root, '/')
) {
    throw new RuntimeException(
        'Set ON_MY_BEHALF_TEST_ROOT to the canonical, freshly authorized disposable fixture root.',
    );
}
$root = rtrim($root, '/');
$site = realpath(ABSPATH);
$content = defined('WP_CONTENT_DIR') ? realpath(WP_CONTENT_DIR) : false;
if (
    wp_get_environment_type() !== 'development'
    || !is_string($site)
    || !str_starts_with($site . '/', $root . '/sites/')
    || !is_string($content)
    || !str_starts_with($content . '/', $root . '/sites/')
) {
    throw new RuntimeException(
        'Development WordPress and its content directory must resolve inside the explicitly selected fixture ' .
        'sites directory.',
    );
}

// Match the configured native connection; routed/drop-in databases are not supported fixtures.
global $wpdb;
if (
    !isset($wpdb)
    || !is_object($wpdb)
    || get_class($wpdb) !== 'wpdb'
    || $wpdb->dbhost !== DB_HOST
    || !defined('DB_NAME')
    || !defined('DB_USER')
    || $wpdb->dbname !== DB_NAME
    || $wpdb->dbuser !== DB_USER
) {
    throw new RuntimeException(
        'Native checks require the standard WordPress connection matching the fixture database configuration.',
    );
}

// Physical files alone are insufficient: refuse a fixture configured to use another site's database.
$host = DB_HOST;
if (!is_string($host) || !str_starts_with($host, 'localhost:')) {
    throw new RuntimeException('Native checks require an explicitly owned, local Unix-socket database.');
}
$socket = realpath(substr($host, strlen('localhost:')));
if (!is_string($socket) || !str_starts_with($socket, $root . '/')) {
    throw new RuntimeException(
        'The configured database socket must resolve inside the selected fixture root.',
    );
}
if (filetype($socket) !== 'socket') {
    throw new RuntimeException('The selected fixture database socket is not available.');
}

// This opt-in/path guard does not provision fixtures, establish process ownership or authorize reuse.
return $root;
