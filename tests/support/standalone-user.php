<?php

/** A Core user record without loading site data or initializing roles. */

declare(strict_types=1);

namespace OnMyBehalf\Tests;

use WP_User;

require_once __DIR__ . '/wordpress-source.php';
require_once wordpressSourceRoot() . '/wp-includes/class-wp-user.php';

final class StandaloneUser extends WP_User
{
    public function __construct(int $id, string $displayName = '<Account>', string $login = 'editor')
    {
        $this->ID = $id;
        $this->data = (object) ['ID' => $id, 'display_name' => $displayName, 'user_login' => $login];
    }
}
