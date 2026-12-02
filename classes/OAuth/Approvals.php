<?php

/** Authorized current-account approval reads, ability updates and revocations. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Utils\UserAccess;
use Throwable;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class Approvals
{
    public static function selectedAbilities(mixed $selected, array $allowed): array
    {
        if (!is_array($selected) || !array_is_list($selected)) {
            throw new InvalidArgumentException('Invalid ability selection.');
        }
        foreach ($selected as $ability) {
            if (!is_string($ability) || !in_array($ability, $allowed, true)) {
                throw new InvalidArgumentException('Ability selection exceeds the current grant.');
            }
        }
        if (count(array_unique($selected)) !== count($selected)) {
            throw new InvalidArgumentException('Invalid ability selection.');
        }
        return $selected;
    }

    public static function canManage(int $userId): bool
    {
        return !is_network_admin()
            && $userId > 0
            && get_current_user_id() === $userId
            && current_user_can('read')
            && (bool) get_userdata($userId);
    }

    /** Lightweight display hint; the Allow write verifies the authoritative identity under lock. */
    public static function hasSetupMarker(): bool
    {
        $marker = get_option(Runtime::SETUP_OPTION, null);
        return is_string($marker) && Runtime::isPublished($marker);
    }

    public static function canAllow(int $userId): bool
    {
        $user = get_userdata($userId);
        return $user
            && UserAccess::isAvailable($user)
            && self::hasSetupMarker()
            && Server::allowsWebsiteRequest();
    }

    /**
     * Read-only current-approval lookup. Never loads keys or provisions storage.
     *
     * @return array{grant: array, client: array} The authorized grant and its validated client.
     */
    public static function loadConnection(int $userId, string $grantId): array
    {
        self::validateConnectionTarget($userId, $grantId);
        try {
            $store = new Store();
            $grant = self::readOwnGrant($store, $userId, $grantId);
            return ['grant' => $grant, 'client' => self::requireLiveConnection($store, $grant)];
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(
                'Application approval is unavailable for this account and server.',
            );
        } catch (Throwable) {
            throw new \RuntimeException('The application approval could not be read.');
        }
    }

    /** Caller verifies POST intent and on_my_behalf_application_<uid>_<grantId> nonce before calling. */
    public static function updateAbilities(
        int $userId,
        string $grantId,
        array $selected,
        string $operation,
    ): array {
        self::validateConnectionTarget($userId, $grantId);
        if (!in_array($operation, ['allow', 'disallow'], true)) {
            throw new InvalidArgumentException('Invalid application action operation.');
        }
        if ($operation === 'allow' && !self::canAllow($userId)) {
            throw new InvalidArgumentException('Application authorization is unavailable.');
        }
        // A saved public ability may still be removed after losing its declared capabilities.
        $selected = self::selectedAbilities(
            $selected,
            $operation === 'allow'
                ? AbilityAccess::allowedAbilities($userId)
                : array_keys(AbilityAccess::catalog()),
        );
        $writing = false;
        try {
            $store = new Store();
            return $store->transaction(static function () use (
                $store,
                $userId,
                $grantId,
                $selected,
                $operation,
                &$writing,
            ): array {
                $grant = self::readOwnGrant($store, $userId, $grantId);
                if ($operation === 'allow') {
                    if (!self::canAllow($userId)) {
                        throw new InvalidArgumentException('Application authorization is unavailable.');
                    }
                    try {
                        Runtime::identity($store);
                    } catch (Throwable) {
                        throw new InvalidArgumentException('Application authorization is unavailable.');
                    }
                    self::requireLiveConnection($store, $grant);
                }
                foreach ($selected as $name) {
                    if ($operation === 'allow') {
                        if (!in_array($name, $grant['abilities'], true)) {
                            $grant['abilities'][] = $name;
                        }
                    } else {
                        $grant['abilities'] = array_values(array_diff($grant['abilities'], [$name]));
                    }
                }
                // Merge only this selection into the fresh record; off-page/unavailable IDs remain intact.
                $writing = true;
                $store->put('grant', $grantId, $grant, $grant['expires']);
                if ($store->get('grant', $grantId) !== $grant) {
                    throw new \RuntimeException('The application action update could not be confirmed.');
                }
                return $grant;
            });
        } catch (InvalidArgumentException) {
            if (!$writing) {
                throw new InvalidArgumentException('The application action update was rejected.');
            }
            throw new \RuntimeException(
                'The application action update could not be confirmed. Reload before trying again.',
            );
        } catch (Throwable) {
            throw new \RuntimeException(
                'The application action update could not be confirmed. Reload before trying again.',
            );
        }
    }

    /**
     * Revoke exactly the selected approvals. The caller verifies POST intent and the target-bound nonce.
     *
     * @param list<string> $grantIds The exact approval IDs, not client IDs or form data.
     * @throws InvalidArgumentException Rejected before writing any grant.
     * @throws \RuntimeException A write was attempted and the outcome could not be confirmed.
     */
    public static function revokeConnections(int $userId, array $grantIds): void
    {
        $writeStarted = false;
        try {
            if (
                !self::canManage($userId)
                || !array_is_list($grantIds)
                || $grantIds === []
                || count($grantIds) > 128
            ) {
                throw new InvalidArgumentException('Invalid application revocation selection.');
            }
            $store = new Store();
            $store->transaction(static function () use ($store, $userId, $grantIds, &$writeStarted): void {
                $grants = [];
                // Validate the whole set against fresh records under the lock before the first write.
                foreach ($grantIds as $id) {
                    if (!is_string($id) || isset($grants[$id])) {
                        throw new InvalidArgumentException('Invalid application revocation selection.');
                    }
                    $grant = self::readOwnGrant($store, $userId, $id);
                    if ($grant['revoked']) {
                        throw new InvalidArgumentException('Application approval already revoked.');
                    }
                    $grants[$id] = $grant;
                }
                foreach ($grants as $grant) {
                    $grant['revoked'] = true;
                    $writeStarted = true;
                    $store->put('grant', $grant['id'], $grant, $grant['expires']);
                    if ($store->get('grant', $grant['id']) !== $grant) {
                        throw new \RuntimeException('The application revocation could not be confirmed.');
                    }
                }
            });
        } catch (Throwable) {
            if (!$writeStarted) {
                throw new InvalidArgumentException('Application revocation was rejected before saving.');
            }
            throw new \RuntimeException(
                'Application revocation could not be confirmed. Reload before trying again.',
            );
        }
    }

    private static function validateConnectionTarget(int $userId, string $grantId): void
    {
        if (!self::canManage($userId) || $grantId === '' || strlen($grantId) > 128) {
            throw new InvalidArgumentException('Invalid application approval.');
        }
    }

    /** Read an owned supported grant, including non-live records that remain revocable. */
    public static function readOwnGrant(Store $store, int $userId, string $grantId): array
    {
        // This read is shared with revocation forms; authorize its now-public boundary.
        self::validateConnectionTarget($userId, $grantId);
        try {
            $grant = $store->get('grant', $grantId);
        } catch (Throwable) {
            throw new \RuntimeException('The application approval could not be read.');
        }
        if (!$grant || ($grant['policy'] ?? null) !== 'self-service') {
            throw new InvalidArgumentException('Application approval is unavailable.');
        }
        if (!Grant::isValid($grant) || $grant['id'] !== $grantId) {
            throw new \RuntimeException('Saved application approval is invalid.');
        }
        if ($grant['user_id'] !== $userId) {
            throw new InvalidArgumentException('Invalid application approval.');
        }
        return $grant;
    }

    private static function requireLiveConnection(Store $store, array $grant): array
    {
        if (!Grant::isLive($grant) || $grant['resource'] !== Server::resource()) {
            throw new InvalidArgumentException('Application approval is unavailable for this server.');
        }
        try {
            $client = $store->get('client', $grant['client_id']);
        } catch (Throwable) {
            throw new \RuntimeException('The approved application could not be read.');
        }
        if (!$client || !Registration::isLiveClient($client, $grant['client_id'])) {
            throw new InvalidArgumentException('The approved application is unavailable.');
        }
        return $client;
    }

    /** Complete supported, non-revoked native grants for the current account; read-only and shared by both catalogs. */
    public static function readOwnGrants(Store $store, int $userId): array
    {
        if (!self::canManage($userId)) {
            throw new InvalidArgumentException(
                'Only the current account can read its application approvals.',
            );
        }
        $grants = [];
        foreach ($store->rows('grant') as $grant) {
            if (($grant['policy'] ?? null) !== 'self-service') {
                continue;
            }
            if (!Grant::isValid($grant)) {
                throw new \UnexpectedValueException('Saved application approval is invalid.');
            }
            if ($grant['user_id'] === $userId && !$grant['revoked']) {
                $grants[] = $grant;
            }
        }
        return $grants;
    }
}
