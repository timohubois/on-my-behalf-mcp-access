<?php

/** Uses League's native refresh-token entity behavior. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\Traits;

defined('ABSPATH') || exit;

final class Refresh implements RefreshTokenEntityInterface
{
    use Traits\EntityTrait;
    use Traits\RefreshTokenTrait;
}
