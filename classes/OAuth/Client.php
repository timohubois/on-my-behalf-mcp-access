<?php

/** Adapts a registered OAuth client to League's native entity contract. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\ClientEntityInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\Traits;

defined('ABSPATH') || exit;

final class Client implements ClientEntityInterface
{
    use Traits\EntityTrait;
    use Traits\ClientTrait;

    private array $grantTypes;

    public function __construct(array $record)
    {
        $this->identifier = $record['id'];
        $this->name = $record['name'];
        $this->redirectUri = $record['redirects'];
        $this->isConfidential = $record['confidential'];
        $this->grantTypes = $record['grant_types'] ?? ['authorization_code', 'refresh_token'];
    }
    public function supportsGrantType(string $grantType): bool
    {
        return in_array($grantType, $this->grantTypes, true);
    }
}
