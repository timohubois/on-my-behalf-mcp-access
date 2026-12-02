<?php

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use WP_User;

defined('ABSPATH') || exit;

final class UserAccess
{
    public static function isAvailable(WP_User $user): bool
    {
        if (!$user->exists() || !user_can($user, 'read')) {
            return false;
        }

        /**
         * Filters whether an otherwise eligible WordPress user can use managed MCP access.
         *
         * @param bool    $available Whether access is available. Defaults to true.
         * @param WP_User $user      The WordPress account being checked.
         */
        return true === apply_filters('OnMyBehalf/isMcpAccessAvailableForUser', true, $user);
    }
}
