<?php

/** Deliberately competing public dependencies must not affect the packaged private runtime. */

declare(strict_types=1);

namespace Psr\Http\Message {
    interface ServerRequestInterface
    {
        public function conflictingOldSignature();
    }
}
namespace League\OAuth2\Server {
    // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- Keep related class doubles together in this isolated script.
    final class AuthorizationServer
    {
        public const COMPETING = true;
    }
}
namespace {
    require_once __DIR__ . '/../support/fail-on-diagnostics.php';
    define('ABSPATH', __DIR__ . '/');
    define('WPINC', 'no-native-api');
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    spl_autoload_register(function ($class) {
        if (str_starts_with($class, 'OnMyBehalf\\')) {
            $file =
                dirname(__DIR__, 2) .
                '/classes/' .
                str_replace('\\', '/', substr($class, strlen('OnMyBehalf\\'))) .
                '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
    OnMyBehalf\OAuth\Runtime::load();
    $private = new OnMyBehalf\OAuth\Vendor\Nyholm\Psr7\ServerRequest('GET', 'https://example.test');
    if (
        !($private instanceof OnMyBehalf\OAuth\Vendor\Psr\Http\Message\ServerRequestInterface)
        || $private instanceof Psr\Http\Message\ServerRequestInterface
        || !League\OAuth2\Server\AuthorizationServer::COMPETING
        || !class_exists(OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\AuthorizationServer::class)
    ) {
        throw new RuntimeException('Private runtime collision.');
    }
    if (function_exists('wp_get_secret') || class_exists('WP_Secret', false)) {
        throw new RuntimeException(
            'Loading OAuth libraries must not automatically declare the shared Secrets API.',
        );
    }
    $runtime = realpath(dirname(__DIR__, 2) . '/vendor-prefixed') . '/';
    $loaded = (new ReflectionClass($private))->getFileName();
    if (!is_string($loaded) || !str_starts_with(realpath($loaded), $runtime)) {
        throw new RuntimeException(
            'Private classes must load from the generated runtime, not Composer source.',
        );
    }
    if (is_dir($runtime . 'wordpress') || is_dir($runtime . 'humbug')) {
        throw new RuntimeException(
            'Production vendor must not include WordPress source or development tools.',
        );
    }
    echo "OAuth dependency collision checks passed; no Secrets API is loaded.\n";
}
