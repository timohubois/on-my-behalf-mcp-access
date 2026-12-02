<?php

/** Check a plugin distribution without WordPress or development vendors. */

declare(strict_types=1);

use function OnMyBehalf\Tests\{fail, report};

require_once __DIR__ . '/support/assertions.php';
$slug = 'on-my-behalf-mcp-access';
$root = isset($argv[1]) ? realpath($argv[1]) : false;
if ($root === false || basename($root) !== $slug) {
    fail("Pass the staged or unpacked $slug directory.");
}

$requireFile = static function (string $path) use ($root): string {
    $file = "$root/$path";
    if (!is_file($file) || !is_readable($file) || filesize($file) === 0) {
        fail("Missing package file: $path");
    }
    return $file;
};

$readFile = static function (string $path) use ($requireFile): string {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the staged package without loading WordPress.
    $data = file_get_contents($requireFile($path));
    if ($data === false) {
        fail("Could not read package file: $path");
    }
    return $data;
};
$entry = $readFile("$slug.php");
$readme = $readFile('readme.txt');
$header = static function (string $text, string $key): string {
    $pattern = '/^\h*(?:\*\h*)?' . preg_quote($key, '/') . ':\h*(\S[^\r\n]*)$/m';
    if (!preg_match($pattern, $text, $match)) {
        fail("Missing header: $key");
    }
    return trim($match[1]);
};

$version = $header($entry, 'Version');
if (
    !preg_match('/^\d+\.\d+\.\d+$/D', $version)
    || $header($readme, 'Stable tag') !== $version
    || $header($entry, 'Text Domain') !== $slug
    || !str_starts_with($readme, '=== ' . $header($entry, 'Plugin Name') . " ===\n")
    || !preg_match('/^\d+\.\d+$/D', $header($readme, 'Tested up to'))
) {
    throw new RuntimeException('Invalid package name, slug or version metadata.');
}
foreach (['Requires at least', 'Requires PHP', 'Requires Plugins', 'License'] as $field) {
    if ($header($entry, $field) !== $header($readme, $field)) {
        fail("Entry and readme disagree on $field.");
    }
}

$requiredPaths = [
    'LICENSE',
    'composer.json',
    'scoper.inc.php',
    'assets/admin.css',
    'assets/admin.js',
    'classes/Prompts/Flynt/ComposeContent/prompt.md',
    'classes/Prompts/Flynt/EditContent/prompt.md',
    'classes/Resources/Flynt/ContentGuide/content.md',
    'vendor-prefixed/composer/LICENSE',
];
foreach ($requiredPaths as $path) {
    $requireFile($path);
}

$excludedPaths = [
    'README.md',
    'vendor',
    'tests',
    'docs',
    '.oauth-build',
    '.github',
    '.git',
    '.pi',
    'classes/Abilities/WordPress/GetTemplates.php',
    'classes/Abilities/WordPress/GetGlobalStyles.php',
    'classes/Abilities/WordPress/CreateTemplate.php',
    'classes/Abilities/WordPress/UpdateTemplate.php',
    'classes/Abilities/WordPress/UpdateGlobalStyles.php',
    'classes/Utils/SiteEditor.php',
    'vendor-prefixed/bin',
    'vendor-prefixed/defuse/php-encryption/dist',
    'vendor-prefixed/paragonie/random_compat/dist',
];
foreach ($excludedPaths as $path) {
    if (file_exists("$root/$path")) {
        fail("Unexpected package path: $path");
    }
}

$lock = json_decode($readFile('composer.lock'), true, flags: JSON_THROW_ON_ERROR);
$installed = json_decode($readFile('vendor-prefixed/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
$lockedVersions = array_column($lock['packages'], 'version', 'name');
$installedVersions = array_column($installed['packages'], 'version', 'name');
ksort($lockedVersions);
ksort($installedVersions);
if ($lockedVersions !== $installedVersions) {
    throw new RuntimeException('The shipped production dependencies must match the lock.');
}
foreach (array_keys($lockedVersions) as $package) {
    $requireFile("vendor-prefixed/$package/LICENSE");
}
foreach (require $requireFile('vendor-prefixed/composer/autoload_classmap.php') as $path) {
    $file = realpath($path);
    if ($file === false || !str_starts_with($file, "$root/vendor-prefixed/") || !is_file($file)) {
        fail("Invalid package autoload target: $path");
    }
}

define('ABSPATH', "$root/");
require $requireFile('classes/OAuth/Runtime.php');
OnMyBehalf\OAuth\Runtime::load();
if (class_exists(League\OAuth2\Server\AuthorizationServer::class)) {
    throw new RuntimeException('The package must not load the unscoped OAuth library.');
}
report("Package $version: metadata, runtime files, locked dependencies and isolated autoload verified.\n");
