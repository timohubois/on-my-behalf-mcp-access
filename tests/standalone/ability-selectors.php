<?php

/** Native input preparation with synthetic callbacks; no WordPress site or stored records. */

declare(strict_types=1);

use OnMyBehalf\Features\AbilitySelectors;

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require_once __DIR__ . '/../support/wordpress-source.php';
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    throw new RuntimeException('Run in a fresh standalone PHP process.');
}
$core = wordpressSourceRoot() . '/';
define('ABSPATH', $core);
define('WPINC', 'wp-includes');
foreach (
    [
        'plugin', 'load', 'compat', 'functions', 'formatting', 'class-wp-error', 'rest-api', 'json-schema',
        'abilities-api/class-wp-ability',
    ] as $file
) {
    require $core . 'wp-includes/' . $file . '.php';
}
require dirname(__DIR__, 2) . '/classes/Features/AbilitySelectors.php';

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

new AbilitySelectors();
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);

$checked = [];
$executed = [];
$make = static function (string $ability, array $properties) use (&$checked, &$executed): WP_Ability {
    return new WP_Ability($ability, [
        'label' => 'Record input fixture',
        'description' => 'Synthetic callbacks observe prepared arguments; neither reads nor writes records.',
        'category' => 'fixture',
        'input_schema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false],
        'permission_callback' => static function (array $input) use (&$checked): bool {
            $checked[] = $input;
            return true;
        },
        'execute_callback' => static function (array $input) use (&$executed): array {
            $executed[] = $input;
            return $input;
        },
    ]);
};

$integer = ['type' => 'integer'];
$post = $make('on-my-behalf/update-post', ['post_id' => $integer + ['minimum' => 1]]);
foreach ([42, '42', ' +00042 ', PHP_INT_MAX, (string) PHP_INT_MAX] as $supplied) {
    $expected = ['post_id' => (int) $supplied];
    $assert($post->execute(['post_id' => $supplied]) === $expected, 'The same ID reaches execution.');
    $assert(end($checked) === $expected && end($executed) === $expected, 'Both callbacks see the same exact ID.');
}
$before = count($checked);
foreach ([42.0, '42.00', '4.2e1', str_repeat('9', strlen((string) PHP_INT_MAX))] as $ambiguous) {
    $result = $post->execute(['post_id' => $ambiguous]);
    $assert(
        is_wp_error($result) && $result->get_error_code() === 'on_my_behalf_invalid_record_id',
        'Reject IDs that cannot be safely preserved.',
    );
    $assert(count($checked) === $before && count($executed) === $before, 'Neither callback receives a rejected ID.');
}
$result = $post->prepare_input(['post_id' => 0]);
$assert(
    is_wp_error($result) && $result->get_error_code() === 'ability_invalid_input',
    'Core still owns the original positive-ID requirement.',
);

$restore = $make('on-my-behalf/restore-post-revision', ['post_id' => $integer, 'revision_id' => $integer]);
$result = $restore->prepare_input((object) ['post_id' => 42, 'revision_id' => '4.2e1']);
$assert(
    is_wp_error($result) && str_contains($result->get_error_message(), 'revision_id'),
    'Check the revision ID too.',
);

$media = $make('on-my-behalf/update-media', ['id' => $integer, 'post' => $integer]);
$assert($media->prepare_input(['id' => 42]) === ['id' => 42], 'An omitted attachment parent stays omitted.');
foreach ([' +0000 ' => 0, ' ' . PHP_INT_MIN . ' ' => PHP_INT_MIN] as $supplied => $expected) {
    $assert(
        $media->prepare_input(['id' => 42, 'post' => $supplied]) === ['id' => 42, 'post' => $expected],
        'Exact signed parent inputs retain their native integer value, including zero.',
    );
}

$acf = $make('on-my-behalf/save-acf-fields', [
    'post_id' => $integer,
    'fields' => ['type' => 'object', 'additionalProperties' => true],
]);
$input = ['post_id' => 42, 'fields' => ['id' => 42.0, 'post_id' => '4.2e1']];
$assert($acf->prepare_input($input) === $input, 'The guard does not change nested provider values.');

$list = $make('on-my-behalf/get-posts', ['paged' => $integer]);
$assert($list->prepare_input(['paged' => 2.0]) === ['paged' => 2], 'Pagination keeps native preparation.');
$other = $make('another-provider/update-post', ['post_id' => $integer]);
$assert($other->prepare_input(['post_id' => 42.0]) === ['post_id' => 42], 'Other providers retain native preparation.');
\OnMyBehalf\Tests\report(sprintf("Record selector preparation checks passed (%d assertions).\n", $count));
