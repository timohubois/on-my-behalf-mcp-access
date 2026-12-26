<?php

/** Shared validation for complete native approval records; no migration or storage writes. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

defined('ABSPATH') || exit;

final class Grant
{
    public static function isValidId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-f0-9]{48}$/D', $id) === 1;
    }

    public static function isValid(array $grant): bool
    {
        if (
            !self::isValidId($grant['id'] ?? null)
            || !is_string($grant['client_id'] ?? null)
            || $grant['client_id'] === '' || strlen($grant['client_id']) > 128
            || !is_string($grant['resource'] ?? null) || $grant['resource'] === ''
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
