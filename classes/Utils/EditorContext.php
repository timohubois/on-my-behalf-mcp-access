<?php

/**
 * Scopes editor screen globals and clears ACF value caches around a callback.
 * Callback results pass through unchanged; no admin screen lifecycle is dispatched.
 */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use WP_Screen;

defined('ABSPATH') || exit;

final class EditorContext
{
    public static function run(string $post_type, callable $callback): mixed
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        require_once ABSPATH . 'wp-admin/includes/screen.php';

        $before = [];
        foreach (['current_screen', 'typenow', 'taxnow'] as $name) {
            $before[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
        }
        try {
            $screen = WP_Screen::get($post_type);
            // Adapt the public context only; do not dispatch the admin screen lifecycle.
            $GLOBALS['current_screen'] = $screen;
            $GLOBALS['typenow'] = $screen->post_type;
            $GLOBALS['taxnow'] = $screen->taxonomy;
            // Nested fields can also carry frontend-filtered cached values.
            if (function_exists('acf_get_store')) {
                acf_get_store('values')->reset();
            }
            return $callback();
        } finally {
            if (function_exists('acf_get_store')) {
                acf_get_store('values')->reset();
            }
            foreach ($before as $name => [$existed, $value]) {
                if ($existed) {
                    $GLOBALS[$name] = $value;
                } else {
                    unset($GLOBALS[$name]);
                }
            }
        }
    }
}
