<?php

/** Defines which native records the plugin's editorial abilities can target. */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use WP_Post;

defined('ABSPATH') || exit;

final class EditorialContent
{
    public static function supportsType(string|false $type): bool
    {
        return $type === 'post' || $type === 'page';
    }

    public static function supportsAttachment(?WP_Post $post): bool
    {
        return $post?->post_type === 'attachment'
            && self::supportsMediaParent((int) $post->post_parent);
    }

    public static function supportsMediaParent(int $id): bool
    {
        return $id === 0 || self::supportsType(get_post_type($id));
    }
}
