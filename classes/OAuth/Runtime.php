<?php

/** Owns OAuth readiness, isolated libraries and encrypted, site-local credentials. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class Runtime
{
    public const string SETUP_VERSION = '1';

    public const string SETUP_OPTION = 'on_my_behalf_oauth_setup_version';
    public const string KEY_OPTION = 'on_my_behalf_oauth_keys';
    public const string FINGERPRINT_OPTION = 'on_my_behalf_oauth_key_fingerprint';
    private const KEY_CONTEXT = 'on-my-behalf/oauth-keys/v1';

    /** Verified, read-only readiness for managed access. */
    public static function isReady(): bool
    {
        try {
            self::identity();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function isPublished(?string $marker): bool
    {
        return $marker === self::SETUP_VERSION
            || ($marker !== null && preg_match('/^ready:1:[a-f0-9]{64}$/D', $marker) === 1);
    }

    public static function identity(?Store $store = null): string
    {
        return self::verified($store)['identity'];
    }

    /** Recheck the exact already verified identity without reloading or adopting a newer epoch. */
    public static function assertIdentity(string $expected, ?Store $store = null): void
    {
        $ownsStore = $store === null;
        $store ??= new Store();
        try {
            $options = self::publishedOptions($store);
            if (!hash_equals($expected, self::identityDigest($options))) {
                throw new RuntimeException('OAuth identity changed. Restart the connection.');
            }
        } finally {
            if ($ownsStore) {
                $store->close();
            }
        }
    }

    public static function keys(?Store $store = null): array
    {
        return self::verified($store)['keys'];
    }

    /** Keys and the epoch must come from the same raw snapshot. */
    public static function verified(?Store $store = null): array
    {
        if (is_multisite()) {
            throw new RuntimeException('OAuth is only available on a single site.');
        }
        self::load();
        $ownsStore = $store === null;
        $store ??= new Store();
        try {
            $options = self::publishedOptions($store);
            $store->assertTable();
            $keys = self::decode($options[self::KEY_OPTION]);
            if (!hash_equals($options[self::FINGERPRINT_OPTION], self::fingerprint($keys))) {
                throw new RuntimeException('OAuth credentials do not match the original identity.');
            }
            $identity = self::identityDigest($options);
            self::assertIdentity($identity, $store);
            return ['keys' => $keys, 'identity' => $identity];
        } finally {
            if ($ownsStore) {
                $store->close();
            }
        }
    }

    private static function publishedOptions(Store $store): array
    {
        $options = $store->readKeyOptions([self::SETUP_OPTION, self::KEY_OPTION, self::FINGERPRINT_OPTION]);
        if (
            !self::isPublished($options[self::SETUP_OPTION])
            || $options[self::KEY_OPTION] === null
            || $options[self::FINGERPRINT_OPTION] === null
        ) {
            throw new RuntimeException('OAuth setup is unavailable.');
        }
        return $options;
    }

    private static function identityDigest(array $options): string
    {
        return hash('sha256', serialize($options));
    }

    public static function load(): void
    {
        foreach (['openssl', 'sodium', 'mbstring', 'json'] as $extension) {
            if (!extension_loaded($extension)) {
                throw new RuntimeException('OAuth requires OpenSSL, sodium, mbstring and JSON.');
            }
        }
        $loader = dirname(__DIR__, 2) . '/vendor-prefixed/autoload.php';
        if (!is_file($loader)) {
            throw new RuntimeException('Packaged OAuth runtime missing; rebuild the release.');
        }
        require_once $loader;
        if (!class_exists(Vendor\League\OAuth2\Server\AuthorizationServer::class)) {
            throw new RuntimeException('Packaged OAuth runtime is incomplete.');
        }
    }

    public static function decode(#[\SensitiveParameter] string $encoded): array
    {
        if (strlen($encoded) > 65536) {
            throw new RuntimeException('The encrypted OAuth credential record is too large.');
        }
        $stored = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR);
        if (
            !is_array($stored)
            || ($stored['version'] ?? null) !== 1
            || !is_string($stored['ciphertext'] ?? null)
            || strlen($stored['ciphertext']) > 65536
        ) {
            throw new RuntimeException('The encrypted OAuth credential record is invalid or unsupported.');
        }
        $packed = base64_decode($stored['ciphertext'], true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (
            $packed === false
            || strlen($packed) <= $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES
        ) {
            throw new RuntimeException('The encrypted OAuth credential record is malformed.');
        }
        $value = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($packed, $nonceLength),
            self::KEY_CONTEXT,
            substr($packed, 0, $nonceLength),
            self::wrappingKey(),
        );
        if (!is_string($value) || strlen($value) > 32768) {
            throw new RuntimeException(
                'OAuth credentials cannot be decrypted. Restore the original database and matching WordPress ' .
                'authentication keys and salts.',
            );
        }
        $record = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($record) || ($record['version'] ?? null) !== 1 || !is_array($record['keys'] ?? null)) {
            throw new RuntimeException('The OAuth credential record is invalid or unsupported.');
        }
        return self::validate($record['keys']);
    }

    public static function assertCredentialPrerequisites(): void
    {
        self::load();
        self::wrappingKey();
    }

    /** Configured constants avoid wp_salt() generating database-held fallback material on a read. */
    private static function wrappingKey(): string
    {
        foreach (['AUTH_KEY', 'AUTH_SALT'] as $name) {
            if (!defined($name) || !is_string(constant($name)) || strlen(constant($name)) < 32) {
                throw new RuntimeException(
                    'OAuth credential encryption requires configured, independently generated WordPress ' .
                    'AUTH_KEY and AUTH_SALT values of at least 32 bytes each.',
                );
            }
        }
        return hash_hkdf(
            'sha256',
            AUTH_KEY,
            SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
            self::KEY_CONTEXT,
            AUTH_SALT,
        );
    }

    private static function validate(#[\SensitiveParameter] array $keys): array
    {
        foreach (['private', 'public', 'encryption'] as $name) {
            if (
                !isset($keys[$name])
                || !is_string($keys[$name])
                || $keys[$name] === ''
                || strlen($keys[$name]) > 16384
            ) {
                throw new RuntimeException('OAuth key material is invalid.');
            }
        }
        $private = openssl_pkey_get_private($keys['private']);
        if ($private === false) {
            throw new RuntimeException('OAuth signing keys are invalid or do not match.');
        }
        $details = openssl_pkey_get_details($private);
        if (
            !$details
            || $details['type'] !== OPENSSL_KEYTYPE_RSA
            || $details['bits'] < 3072
            || !hash_equals($details['key'], $keys['public'])
        ) {
            throw new RuntimeException('OAuth signing keys are invalid or do not match.');
        }
        Vendor\Defuse\Crypto\Key::loadFromAsciiSafeString($keys['encryption']);
        return [
            'private' => $keys['private'],
            'public' => $keys['public'],
            'encryption' => $keys['encryption'],
        ];
    }

    public static function fingerprint(#[\SensitiveParameter] array $keys): string
    {
        return hash('sha256', wp_json_encode($keys));
    }

    /** Prepare the original envelope format in memory. Setup owns all persistence. */
    public static function generate(): array
    {
        self::load();
        $wrappingKey = self::wrappingKey();
        $key = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (!$key || !openssl_pkey_export($key, $private)) {
            throw new RuntimeException('OAuth signing key generation failed.');
        }
        $details = openssl_pkey_get_details($key);
        if (!$details || !isset($details['key'])) {
            throw new RuntimeException('OAuth signing key generation failed.');
        }
        $keys = self::validate([
            'private' => $private,
            'public' => $details['key'],
            'encryption' => Vendor\Defuse\Crypto\Key::createNewRandomKey()->saveToAsciiSafeString(),
        ]);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            wp_json_encode(['version' => 1, 'keys' => $keys]),
            self::KEY_CONTEXT,
            $nonce,
            $wrappingKey,
        );
        return [
            'bundle' => wp_json_encode(['version' => 1, 'ciphertext' => base64_encode($nonce . $ciphertext)]),
            'fingerprint' => self::fingerprint($keys),
        ];
    }
}
