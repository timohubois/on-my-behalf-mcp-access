<?php

/** Binds an OAuth authorization to an existing WordPress user. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\UserEntityInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\Traits;

defined('ABSPATH') || exit;

final class User implements UserEntityInterface
{
    use Traits\EntityTrait;

    public function __construct(int $id)
    {
        $this->identifier = (string) $id;
    }
}
