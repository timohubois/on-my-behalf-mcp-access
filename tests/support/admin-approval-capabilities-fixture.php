<?php

/** Declared-capability registry double scoped to the approval editor regression. */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

function wp_get_abilities(array $query = []): array
{
    $abilities = \wp_get_abilities();
    if ($query === []) {
        return $abilities;
    }
    if ($query !== ['has_required_capabilities' => true] || !\get_current_user_id()) {
        throw new \RuntimeException('Expected a native capability query for the current account.');
    }
    return array_filter($abilities, static function (\WP_Ability $ability): bool {
        foreach (
            $GLOBALS['admin_state']['required_capabilities'][$ability->get_name()] ?? [] as $capability
        ) {
            if (!\current_user_can($capability)) {
                return false;
            }
        }
        return true;
    });
}
