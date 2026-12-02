<?php

/** Core's database record for fixtures that intercept all SQL. */

declare(strict_types=1);

require_once __DIR__ . '/wordpress-source.php';
require_once wordpressSourceRoot() . '/wp-includes/class-wpdb.php';

// Setup mode lets Core record connection settings without opening a socket.
define('WP_SETUP_CONFIG', true);
define('WP_DEBUG', false);

function standaloneDatabase(string $prefix, string $options = ''): wpdb
{
    $db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $db->prefix = $prefix;
    $db->options = $options;
    return $db;
}
