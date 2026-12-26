<?php

/** Adapts the site's in-memory access-token secret to League and Lcobucci. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\CryptKeyInterface;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Configuration;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Hmac\Sha256;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Key\InMemory;

defined('ABSPATH') || exit;

final readonly class AccessTokenKey implements CryptKeyInterface
{
    private string $secret;

    public function __construct(#[\SensitiveParameter] string $signing)
    {
        $this->secret = sodium_hex2bin($signing);
    }

    public function getKeyContents(): string
    {
        return $this->secret;
    }

    public function getKeyPath(): string
    {
        return '';
    }

    public function getPassPhrase(): ?string
    {
        return null;
    }

    public function configuration(): Configuration
    {
        return Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($this->secret));
    }
}
