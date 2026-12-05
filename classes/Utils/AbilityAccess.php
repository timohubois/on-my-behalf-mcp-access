<?php

/** Resolves native provider exposure and exact application approval without replacing native permissions. */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use WP_Ability;
use WP_User;
use WP\MCP\Abilities\McpAbilityExposure;

defined('ABSPATH') || exit;

final class AbilityAccess
{
    /** @return array<string, WP_Ability> Original native objects keyed by their exact names. */
    public static function catalog(): array
    {
        return self::publicCatalog([]);
    }

    /** @return array<string, WP_Ability> */
    private static function publicCatalog(array $query): array
    {
        // Unsupported Adapter versions must not fatal while administration reads the catalog.
        if (!is_callable([McpAbilityExposure::class, 'is_public'])) {
            return [];
        }
        $catalog = [];
        foreach (wp_get_abilities($query) as $ability) {
            if (!$ability instanceof WP_Ability) {
                continue;
            }
            $name = $ability->get_name();
            $meta = $ability->get_meta();
            $mcp = $meta['mcp'] ?? null;
            // Adapter helpers have separate rules; the Flynt registry is not a managed editing tool.
            if (
                !McpAbilityExposure::is_public($ability)
                || str_starts_with($name, 'mcp-adapter/')
                || $name === 'on-my-behalf/get-flynt-components'
            ) {
                continue;
            }
            $type = $mcp['type'] ?? 'tool';
            if (!in_array($type, ['tool', 'resource', 'prompt'], true)) {
                continue;
            }
            $catalog[$name] = $ability;
        }
        return $catalog;
    }

    /** Approval candidates for the current account, not a prediction of input-specific permissions. */
    public static function allowedAbilities(int $userId, ?array $connectionAbilities = null): array
    {
        // The native declared-capability filter uses the current user, not an arbitrary user ID.
        if ($userId <= 0 || $userId !== get_current_user_id()) {
            return [];
        }
        $user = get_userdata($userId);
        if (!$user instanceof WP_User || !UserAccess::isAvailable($user)) {
            return [];
        }
        if ($connectionAbilities !== null) {
            if (!array_is_list($connectionAbilities)) {
                return [];
            }
            foreach ($connectionAbilities as $name) {
                if (!is_string($name) || $name === '') {
                    return [];
                }
            }
            if (count(array_unique($connectionAbilities)) !== count($connectionAbilities)) {
                return [];
            }
        }
        $allowed = array_intersect_key(self::catalog(), self::publicCatalog(['has_required_capabilities' => true]));
        if ($connectionAbilities !== null) {
            $allowed = array_intersect_key($allowed, array_fill_keys($connectionAbilities, true));
        }
        return array_keys($allowed);
    }

    public static function allows(int $userId, string $abilityName, ?array $connectionAbilities = null): bool
    {
        return in_array($abilityName, self::allowedAbilities($userId, $connectionAbilities), true);
    }
}
