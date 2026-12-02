<?php

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use DomainException;
use RuntimeException;

defined('ABSPATH') || exit;

final class UserRevocations
{
    public static function canInspect(int $target): bool
    {
        return !is_multisite() && !is_network_admin() && $target > 0 && $target !== get_current_user_id()
            && get_userdata($target) && current_user_can('edit_user', $target);
    }

    private static function requireAuthority(int $target): void
    {
        if (!self::canInspect($target)) {
            throw new DomainException('Target unavailable.', 403);
        }
    }

    private static function grants(Store $store, int $target): array
    {
        $selected = [];
        $seen = [];
        foreach ($store->keyedGrants() as $row) {
            $grant = $row['data'];
            $physicalId = $row['id'];
            if (isset($seen[$physicalId])) {
                throw new RuntimeException('Duplicate approval identity.');
            }
            $seen[$physicalId] = true;
            if (($grant['policy'] ?? null) !== 'self-service') {
                continue;
            }
            if (!Grant::isValid($grant) || $physicalId !== $grant['id']) {
                throw new RuntimeException('Inconsistent application approval storage.');
            }
            if ($grant['user_id'] === $target && !$grant['revoked']) {
                $selected[$physicalId] = $grant;
            }
        }
        return $selected;
    }

    public static function inspect(int $target): array
    {
        self::requireAuthority($target);
        $store = new Store();
        $metadata = [];
        foreach (self::grants($store, $target) as $grant) {
            $label = $grant['label'] ?? null;
            if (!is_string($label) || $label === '') {
                try {
                    $client = $store->get('client', $grant['client_id']);
                    $label = $client['name'] ?? null;
                } catch (\JsonException | \UnexpectedValueException) {
                    // A malformed cosmetic client record cannot withhold revocation of a valid grant.
                    $label = null;
                }
            }
            if (!is_string($label) || $label === '') {
                $label = $grant['client_id'];
            }
            $metadata[] = [
                'id' => $grant['id'], 'label' => $label, 'client_id' => $grant['client_id'],
                'resource' => $grant['resource'], 'abilities' => $grant['abilities'],
            ];
        }
        return $metadata;
    }

    public static function snapshot(array $grants): string
    {
        $ids = array_column($grants, 'id');
        sort($ids, SORT_STRING);
        return hash('sha256', wp_json_encode($ids, JSON_THROW_ON_ERROR));
    }

    public static function revoke(int $target, string $mode, string $selection): void
    {
        self::requireAuthority($target);
        $store = new Store();
        $store->transaction(static function () use ($store, $target, $mode, $selection): void {
            self::requireAuthority($target);
            $grants = self::grants($store, $target);
            if ($mode === 'one' && isset($grants[$selection])) {
                $grants = [$grants[$selection]];
            } elseif ($mode !== 'all' || !$grants || !hash_equals(self::snapshot($grants), $selection)) {
                throw new DomainException('Selection changed.', 409);
            }
            foreach ($grants as $grant) {
                $grant['revoked'] = true;
                $store->put('grant', $grant['id'], $grant, $grant['expires']);
                if ($store->get('grant', $grant['id']) !== $grant) {
                    throw new RuntimeException('Revocation could not be confirmed.');
                }
            }
        });
    }
}
