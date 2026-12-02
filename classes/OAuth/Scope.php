<?php

/** Defines the single supported MCP transport scope. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\ScopeEntityInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\Traits;

defined('ABSPATH') || exit;

final class Scope implements ScopeEntityInterface
{
    use Traits\EntityTrait;

    public function __construct()
    {
        $this->identifier = 'mcp';
    }
    public function jsonSerialize(): string
    {
        return $this->identifier;
    }
}
