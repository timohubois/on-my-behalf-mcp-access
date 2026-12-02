<?php

/** Shared CLI assertions and reporting. */

declare(strict_types=1);

namespace OnMyBehalf\Tests;

use Closure;
use RuntimeException;

function fail(string $message): never
{
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Report the original assertion message to the CLI, not HTML.
    throw new RuntimeException($message);
}

function assertions(?int &$count = null): Closure
{
    return static function (bool $condition, string $message) use (&$count): void {
        if (!$condition) {
            fail($message);
        }
        if ($count !== null) {
            ++$count;
        }
    };
}

function report(string $message): void
{
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('CLI output only.');
    }
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Preserve CLI messages as text, not HTML.
    echo $message;
}
