<?php

/** Core list tables and screen records, with standalone admin services supplied by the fixture. */

declare(strict_types=1);

require_once __DIR__ . '/wordpress-source.php';
$coreAdmin = wordpressSourceRoot() . '/wp-admin/includes';
require_once $coreAdmin . '/class-wp-screen.php';
require_once $coreAdmin . '/class-wp-list-table.php';

function setFixtureScreen(string $name, string $parent): void
{
    $screen = clone WP_Screen::get($name);
    $screen->set_parentage($parent);
    $screen->set_current_screen();
}
function get_current_screen(): ?WP_Screen
{
    return $GLOBALS['current_screen'] ?? null;
}
function add_screen_option(string $option, array $args): void
{
    get_current_screen()?->add_option($option, $args);
}
function convert_to_screen(WP_Screen|string|null $screen): WP_Screen
{
    if ($screen instanceof WP_Screen) {
        return $screen;
    }
    return $screen === null ? get_current_screen() : WP_Screen::get($screen);
}
function get_column_headers(WP_Screen $screen): array
{
    // Tests simulate several requests in one process. Do not retain native per-request header caches.
    return apply_filters("manage_{$screen->id}_columns", []);
}
function sanitize_key(string $value): string
{
    return preg_replace('/[^a-z0-9_-]/', '', strtolower($value));
}
if (!function_exists('sanitize_html_class')) {
    function sanitize_html_class(string $value): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]/', '', $value);
    }
}
function post_type_exists(string $type): bool
{
    return false;
}
function taxonomy_exists(string $name): bool
{
    return false;
}
function get_user_setting(string $name, string $default): string
{
    return $default;
}
function remove_query_arg(array|string $keys, string $url): string
{
    return add_query_arg(array_fill_keys((array) $keys, false), $url);
}
function wp_removable_query_args(): array
{
    return [];
}
function set_url_scheme(string $url): string
{
    return is_ssl() ? preg_replace('#^http://#', 'https://', $url) : $url;
}
function _x(string $message, string $context, string $domain = 'default'): string
{
    return $message;
}
function _e(string $message, string $domain = 'default'): void
{
    echo esc_html($message);
}
function _admin_search_query(): void
{
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Echo only the fixture's read-only search value, as Core does.
    echo esc_attr(sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')));
}
function wp_strip_all_tags(string $text): string
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- This seam strips tags from Core's test column headings.
    return strip_tags($text);
}

// These fixtures render regular admin requests, never admin-ajax.
function wp_doing_ajax(): bool
{
    return false;
}
if (!function_exists('absint')) {
    function absint(mixed $value): int
    {
        return abs((int) $value);
    }
}
if (!function_exists('get_hidden_columns')) {
    /** Core reads one native user option; an existing empty array is not a missing preference. */
    function get_hidden_columns(object $screen): array
    {
        $hidden = get_user_option('manage' . $screen->id . 'columnshidden');
        $useDefaults = !is_array($hidden);
        if ($useDefaults) {
            $hidden = apply_filters('default_hidden_columns', [], $screen);
        }
        return apply_filters('hidden_columns', $hidden, $screen, $useDefaults);
    }
}
