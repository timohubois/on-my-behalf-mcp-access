<?php

/** Source for standalone tests that use real core declarations or functions. */

declare(strict_types=1);

function wordpressSourceRoot(): string
{
    $configuredRoot = getenv('WORDPRESS_ROOT');
    if ($configuredRoot === false || $configuredRoot === '') {
        throw new RuntimeException(
            'Set WORDPRESS_ROOT to a WordPress source directory downloaded with wp core download.',
        );
    }

    $root = realpath($configuredRoot);
    if ($root === false || !is_readable($root . '/wp-includes/version.php')) {
        throw new RuntimeException('WORDPRESS_ROOT must point to a readable WordPress source directory.');
    }

    return $root;
}
