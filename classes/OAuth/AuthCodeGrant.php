<?php

/** League extension: only the port may vary on a literal native HTTP loopback callback. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\ClientEntityInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Exception\OAuthServerException;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\RequestEvent;
use OnMyBehalf\OAuth\Vendor\Psr\Http\Message\ServerRequestInterface;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class AuthCodeGrant extends Vendor\League\OAuth2\Server\Grant\AuthCodeGrant
{
    protected function validateRedirectUri(
        string $redirectUri,
        ClientEntityInterface $client,
        ServerRequestInterface $request,
    ): void {
        try {
            Registration::validateRedirect($redirectUri);
            foreach ((array) $client->getRedirectUri() as $registered) {
                if ($redirectUri === $registered) {
                    return;
                }
                if (!is_string($registered)) {
                    continue;
                }
                Registration::validateRedirect($registered);
                $actual = $this->loopbackWithoutPort($redirectUri);
                if ($actual !== null && $actual === $this->loopbackWithoutPort($registered)) {
                    return;
                }
            }
        } catch (InvalidArgumentException) {
            // Invalid stored/requested URIs cannot participate in the exception.
        }
        $this->getEmitter()->emit(new RequestEvent(RequestEvent::CLIENT_AUTHENTICATION_FAILED, $request));
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- League's typed exception factory requires the original PSR request, not an output string.
        throw OAuthServerException::invalidClient($request);
    }

    private function loopbackWithoutPort(string $uri): ?string
    {
        // Keep every non-port byte intact; URI normalization could widen host/path/query matching.
        if (preg_match('~^http://(?:127\\.0\\.0\\.1|\\[::1\\])(?::[0-9]+)?(?=[/?]|$)~D', $uri) !== 1) {
            return null;
        }
        return preg_replace('~^(http://(?:127\\.0\\.0\\.1|\\[::1\\]))(?::[0-9]+)?~', '$1', $uri);
    }
}
