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
            if (array_key_exists($name, $GLOBALS)) {
                $before[$name] = $GLOBALS[$name];
            }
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
            if (array_key_exists('current_screen', $before)) {
                $GLOBALS['current_screen'] = $before['current_screen'];
            } else {
                unset($GLOBALS['current_screen']);
            }
            if (array_key_exists('typenow', $before)) {
                $GLOBALS['typenow'] = $before['typenow'];
            } else {
                unset($GLOBALS['typenow']);
            }
            if (array_key_exists('taxnow', $before)) {
                $GLOBALS['taxnow'] = $before['taxnow'];
            } else {
                unset($GLOBALS['taxnow']);
            }
        }
    }
}
