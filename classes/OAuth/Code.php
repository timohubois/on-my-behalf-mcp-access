<?php

/** Uses League's native authorization-code entity behavior. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\Traits;

defined('ABSPATH') || exit;

final class Code implements AuthCodeEntityInterface
{
    use Traits\EntityTrait;
    use Traits\TokenEntityTrait;
    use Traits\AuthCodeTrait;
}
