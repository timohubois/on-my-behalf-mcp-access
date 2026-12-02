<?php

/** Fail standalone checks on unsuppressed PHP diagnostics, including diagnostics caught by a test. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Standalone CLI checks only.');
}

// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Capture unexpected PHP diagnostics in the test runner.
error_reporting(E_ALL);
$diagnostics = [];
// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture unexpected PHP diagnostics in the test runner.
set_error_handler(static function (
    int $severity,
    string $message,
    string $file,
    int $line
) use (
    &$diagnostics,
): false {
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Capture unexpected PHP diagnostics in the test runner.
    if (!(error_reporting() & $severity)) {
        return false;
    }
    $diagnostics[] = sprintf('%s in %s:%d', $message, $file, $line);
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep the original diagnostic for the CLI failure report.
    throw new ErrorException($message, 0, $severity, $file, $line);
});
register_shutdown_function(static function () use (&$diagnostics): void {
    if ($diagnostics === []) {
        return;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report unexpected diagnostics directly to CLI stderr.
    fwrite(STDERR, "Unexpected PHP diagnostics:\n" . implode("\n", $diagnostics) . "\n");
    exit(1);
});
