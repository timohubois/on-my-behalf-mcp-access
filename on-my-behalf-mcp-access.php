<?php

/**
 * Plugin Name: On My Behalf – MCP Access
 * Plugin URI: https://github.com/timohubois/on-my-behalf-mcp-access/
 * Description: Connect MCP apps to WordPress and choose what each app can do on your behalf.
 * Version: 1.0.0
 * Requires at least: 7.2
 * Requires PHP: 8.3
 * Requires Plugins: mcp-adapter
 * Author: Timo Hubois
 * Author URI: https://pixelsaft.wtf
 * License: GPL-3.0-or-later
 * Text Domain: on-my-behalf-mcp-access
 */

declare(strict_types=1);

namespace OnMyBehalf;

defined('ABSPATH') || exit;

// First-party loading is self-contained; optional packaged dependencies load through OAuth Runtime.
spl_autoload_register(static function (string $className): void {
    $prefix = __NAMESPACE__ . '\\';
    if (!str_starts_with($className, $prefix)) {
        return;
    }

    $relativeClass = substr($className, strlen($prefix));
    $file = __DIR__ . '/classes/' . str_replace('\\', '/', $relativeClass) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, [Features\OAuth::class, 'activate']);
register_deactivation_hook(__FILE__, [Features\OAuth::class, 'deactivate']);

new Plugin();
