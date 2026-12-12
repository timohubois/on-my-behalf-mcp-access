<?php

/** Bounded public-client registration; registration never authorizes a WordPress account. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use InvalidArgumentException;
use OverflowException;

defined('ABSPATH') || exit;

final class Registration
{
    public static function metadata(array $input): array
    {
        foreach (
            [
                'client_name',
                'redirect_uris',
                'grant_types',
                'response_types',
                'token_endpoint_auth_method',
                'scope',
            ] as $key
        ) {
            if (array_key_exists($key, $input) && $input[$key] === null) {
                throw new InvalidArgumentException('invalid_client_metadata');
            }
        }
        $name = $input['client_name'] ?? 'Unnamed application';
        if (
            !is_string($name)
            || trim($name) === ''
            || strlen($name) > 100
            || preg_match('//u', $name) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $name)
        ) {
            throw new InvalidArgumentException('invalid_client_metadata');
        }
        $redirects = $input['redirect_uris'] ?? null;
        if (
            !is_array($redirects)
            || !array_is_list($redirects)
            || count($redirects) < 1
            || count($redirects) > 10
        ) {
            throw new InvalidArgumentException('invalid_redirect_uri');
        }
        foreach ($redirects as $redirect) {
            if (!is_string($redirect)) {
                throw new InvalidArgumentException('invalid_redirect_uri');
            }
            self::validateRedirect($redirect);
        }
        if (count(array_unique($redirects)) !== count($redirects)) {
            throw new InvalidArgumentException('invalid_redirect_uri');
        }
        $grants = $input['grant_types'] ?? ['authorization_code'];
        if (
            !is_array($grants)
            || !array_is_list($grants)
            || !in_array('authorization_code', $grants, true)
            || count($grants) > 2
        ) {
            throw new InvalidArgumentException('invalid_client_metadata');
        }
        foreach ($grants as $grant) {
            if (!is_string($grant) || !in_array($grant, ['authorization_code', 'refresh_token'], true)) {
                throw new InvalidArgumentException('invalid_client_metadata');
            }
        }
        if (
            count(array_unique($grants)) !== count($grants)
            || ($input['response_types'] ?? ['code']) !== ['code']
            || ($input['token_endpoint_auth_method'] ?? 'none') !== 'none'
            || ($input['scope'] ?? 'mcp') !== 'mcp'
        ) {
            throw new InvalidArgumentException('invalid_client_metadata');
        }
        // RFC 7591: ignore unrecognized metadata. Never fetch or render supplied metadata URLs.
        return [
            'client_name' => $name,
            'redirect_uris' => $redirects,
            'grant_types' => $grants,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp',
        ];
    }

    public static function validateRedirect(string $uri): void
    {
        $parts = wp_parse_url($uri);
        if (
            !is_array($parts)
            || empty($parts['host'])
            || isset($parts['fragment'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] < 1)
            || strlen($uri) > 2048
            || preg_match('/[\s\x00-\x1f\x7f]/', $uri)
            || filter_var($uri, FILTER_VALIDATE_URL) === false
        ) {
            throw new InvalidArgumentException('invalid_redirect_uri');
        }
        if (($parts['scheme'] ?? '') === 'https') {
            return;
        }
        // Literal native HTTP loopback callbacks may vary only their port at authorization.
        if (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['127.0.0.1', '[::1]'], true)) {
            return;
        }
        throw new InvalidArgumentException('invalid_redirect_uri');
    }

    /** Shared read-only validation for persisted manual and dynamically registered clients. */
    public static function isLiveClient(array $client, string $id): bool
    {
        if (
            ($client['id'] ?? null) !== $id
            || $id === ''
            || strlen($id) > 128
            || ($client['revoked'] ?? null) !== false
            || !is_string($client['name'] ?? null)
            || !is_bool($client['confidential'] ?? null)
            || !is_string($client['secret_hash'] ?? null)
            || !is_array($client['redirects'] ?? null)
            || !array_is_list($client['redirects'])
            || $client['redirects'] === []
            || (array_key_exists('expires', $client)
                && (!is_int($client['expires']) || ($client['expires'] !== 0 && $client['expires'] <= time())))
        ) {
            return false;
        }
        foreach ($client['redirects'] as $redirect) {
            if (!is_string($redirect)) {
                return false;
            }
            try {
                self::validateRedirect($redirect);
            } catch (InvalidArgumentException) {
                return false;
            }
        }
        $grantTypes = ['authorization_code', 'refresh_token'];
        if (array_key_exists('grant_types', $client)) {
            $grantTypes = $client['grant_types'];
        }
        if (!is_array($grantTypes) || !array_is_list($grantTypes) || $grantTypes === []) {
            return false;
        }
        foreach ($grantTypes as $grantType) {
            if (
                !is_string($grantType)
                || !in_array($grantType, ['authorization_code', 'refresh_token'], true)
            ) {
                return false;
            }
        }
        return count(array_unique($grantTypes)) === count($grantTypes);
    }

    public static function create(
        Store $store,
        array $metadata,
        string $address,
        ?string $identity = null,
    ): array {
        $identity ??= Runtime::identity($store);
        $now = time();
        // Ignore forwarded headers: only the directly connected peer contributes to this local limit.
        $peer = false;
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            $peer = inet_pton($address);
        }
        if ($peer === false) {
            $peer = 'unknown';
        }
        $peerKey = 'peer-' . hash_hmac('sha256', $peer, wp_salt('nonce'));
        return $store->transaction(static function () use (
            $store,
            $metadata,
            $now,
            $peerKey,
            $identity,
        ): array {
            Runtime::assertIdentity($identity, $store);
            if (!Server::allowsRequest()) {
                throw new \RuntimeException('OAuth transport is unavailable.');
            }
            $global = $store->get('registration', 'global') ?? [
                'count' => 0,
                'expires' => $now + HOUR_IN_SECONDS,
            ];
            $peer = $store->get('registration', $peerKey) ?? [
                'count' => 0,
                'expires' => $now + HOUR_IN_SECONDS,
            ];
            if ($global['count'] >= 50 || $peer['count'] >= 10) {
                throw new OverflowException('Registration limit reached.');
            }
            $pending = 0;
            foreach ($store->rows('client') as $client) {
                if (!empty($client['dynamic']) && ($client['expires'] ?? 0) > 0) {
                    ++$pending;
                }
            }
            if ($pending >= 500) {
                throw new OverflowException('Registration limit reached.');
            }
            ++$global['count'];
            ++$peer['count'];
            $global['identity'] = $identity;
            $peer['identity'] = $identity;
            $store->put('registration', 'global', $global, $global['expires']);
            $store->put('registration', $peerKey, $peer, $peer['expires']);
            $id = bin2hex(random_bytes(24));
            $client = [
                'id' => $id,
                'name' => $metadata['client_name'],
                'redirects' => $metadata['redirect_uris'],
                'confidential' => false,
                'secret_hash' => '',
                'revoked' => false,
                'dynamic' => true,
                'identity' => $identity,
                'grant_types' => $metadata['grant_types'],
                'issued_at' => $now,
                'expires' => $now + DAY_IN_SECONDS,
            ];
            $store->put('client', $id, $client, $client['expires']);
            return array_merge($metadata, ['client_id' => $id, 'client_id_issued_at' => $now]);
        });
    }
}
