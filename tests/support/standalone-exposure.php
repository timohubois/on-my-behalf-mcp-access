<?php

declare(strict_types=1);

namespace OnMyBehalf\Tests;

use WP_Ability;

/** Deliberate Adapter exposure double, not native exposure implementation. */
final class AdapterExposure
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the MCP Adapter API exercised by this double.
    public static function is_public(WP_Ability $ability): bool
    {
        $meta = $ability->get_meta();
        $mcp = $meta['mcp'] ?? [];
        if (!is_array($mcp)) {
            return false;
        }
        if (isset($mcp['public'])) {
            return (bool) $mcp['public'];
        }
        return ($meta['public'] ?? false) === true;
    }
}
class_alias(AdapterExposure::class, 'WP\\MCP\\Abilities\\McpAbilityExposure');
