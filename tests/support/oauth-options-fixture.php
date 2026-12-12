<?php

/** In-memory WordPress option/hook stand-ins; no Secrets API, site configuration or bootstrap. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) {
    throw new RuntimeException('Standalone test bootstrap required.');
}
if ($credentialCase !== 'missing-auth-key') {
    define(
        'AUTH_KEY',
        $credentialCase === 'short-auth-key'
            ? 'put your unique phrase here'
            : str_repeat($credentialCase === 'changed-auth-key' ? 'changed-key-' : 'synthetic-key-', 6),
    );
}
if ($credentialCase !== 'missing-auth-salt') {
    define(
        'AUTH_SALT',
        $credentialCase === 'invalid-auth-salt'
            ? []
            : str_repeat($credentialCase === 'changed-auth-salt' ? 'changed-salt-' : 'synthetic-salt-', 6),
    );
}
$GLOBALS['test_options'] = [];
$GLOBALS['option_writes'] = [];
$GLOBALS['cache_invalidations'] = [];
require_once __DIR__ . '/wordpress-source.php';
require_once wordpressSourceRoot() . '/wp-includes/class-wp-error.php';
function is_wp_error($value)
{
    return $value instanceof WP_Error;
}
function __($message)
{
    return $message;
}
function is_multisite()
{
    return false;
}
function get_current_user_id()
{
    return $GLOBALS['oauth_current_user'] ?? 7;
}
function wp_set_current_user(int $id): void
{
    $GLOBALS['oauth_current_user'] = $id;
}
function add_option($name, $value, $deprecated = '', $autoload = null)
{
    if (array_key_exists($name, $GLOBALS['test_options'])) {
        return false;
    }
    $GLOBALS['test_options'][$name] = $value;
    $GLOBALS['option_writes'][] = [$name, $autoload];
    return true;
}
function update_option($name, $value, $autoload = null)
{
    if (($GLOBALS['test_options'][$name] ?? null) === $value) {
        return false;
    }
    $GLOBALS['test_options'][$name] = $value;
    $GLOBALS['option_writes'][] = [$name, $autoload];
    return true;
}
function maybe_serialize($value)
{
    return is_array($value) || is_object($value) ? serialize($value) : $value;
}
function maybe_unserialize($value)
{
    return is_string($value) && str_starts_with($value, 'a:')
        ? unserialize($value, ['allowed_classes' => false])
        : $value;
}
function wp_cache_delete($key, $group = '')
{
    $open =
        $GLOBALS['oauth_test_db'] instanceof OAuthTestDB
            ? $GLOBALS['oauth_test_db']->transactionOpen()
            : null;
    $GLOBALS['cache_invalidations'][] = [$key, $group, $open];
    return true;
}
function do_action($name, ...$arguments)
{
}

function oauthTestOptionRows(array $names): array
{
    $rows = [];
    foreach ($GLOBALS['test_options'] as $name => $value) {
        if (in_array(strtolower($name), array_map('strtolower', $names), true)) {
            $rows[] = ['option_name' => $name, 'option_value' => $value];
        }
    }
    return $rows;
}
function add_filter(string $name, callable $callback, int $priority = 10): void
{
    $GLOBALS['oauth_test_filters'][$name][] = $callback;
}
function apply_filters($name, $value, ...$args)
{
    if ($name === 'OnMyBehalf/isMcpAccessAvailableForUser' && isset($GLOBALS['availability_filter'])) {
        return $GLOBALS['availability_filter']($value, ...$args);
    }
    foreach ($GLOBALS['oauth_test_filters'][$name] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }
    return $value;
}
