<?php

/** Shared validation for complete native approval records; no migration or storage writes. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

defined('ABSPATH') || exit;

final class Grant
{
    public static function isValid(array $grant): bool
    {
        foreach (['id', 'client_id', 'resource'] as $key) {
            if (!is_string($grant[$key] ?? null) || $grant[$key] === '') {
                return false;
            }
        }
        if (
            strlen($grant['id']) > 128 || strlen($grant['client_id']) > 128
            || !is_int($grant['user_id'] ?? null) || $grant['user_id'] <= 0
            || !is_bool($grant['revoked'] ?? null) || ($grant['expires'] ?? null) !== 0
            || ($grant['policy'] ?? null) !== 'self-service'
            || !is_array($grant['abilities'] ?? null) || !array_is_list($grant['abilities'])
        ) {
            return false;
        }
        foreach ($grant['abilities'] as $name) {
            if (!is_string($name) || $name === '') {
                return false;
            }
        }
        return count(array_unique($grant['abilities'])) === count($grant['abilities']);
    }

    public static function isLive(array $grant): bool
    {
        return self::isValid($grant) && !$grant['revoked'];
    }
}
