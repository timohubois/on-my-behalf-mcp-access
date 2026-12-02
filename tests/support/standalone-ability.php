<?php

/** Core ability records for tests that replace the registry or inject failures. */

declare(strict_types=1);

namespace {
    // Core ability construction only merges array defaults; no site bootstrap is needed.
    function wp_parse_args(array $args, array $defaults = []): array
    {
        return array_merge($defaults, $args);
    }
}

namespace OnMyBehalf\Tests {
    use RuntimeException;
    use WP_Ability;

    require_once __DIR__ . '/wordpress-source.php';
    $core = wordpressSourceRoot() . '/wp-includes';
    require_once $core . '/compat.php';
    require_once $core . '/abilities-api/class-wp-ability.php';

    function standaloneAbility(string $name, array $fields = []): WP_Ability
    {
        return new WP_Ability($name, $fields + [
            'label' => $name,
            'description' => '<Complete native description> & details',
            'category' => 'native',
            'meta' => ['mcp' => ['public' => true]],
            'permission_callback' => static function (): never {
                throw new RuntimeException('Inventory must not call provider execution permissions.');
            },
            'execute_callback' => static function (): never {
                throw new RuntimeException('Inventory must not execute providers.');
            },
        ]);
    }
}
