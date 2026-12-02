<?php

/** Issues resource-bound access tokens through League's supported entity extension. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities\Traits;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\CryptKeyInterface;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Configuration;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Rsa\Sha256;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Key\InMemory;
use DateTimeImmutable;

/** Supported League access-token entity extension: resource audience and separate client identity. */
defined('ABSPATH') || exit;

final class Token implements AccessTokenEntityInterface
{
    use Traits\EntityTrait;
    use Traits\TokenEntityTrait;

    private CryptKeyInterface $key;

    public function __construct(public readonly string $grantId)
    {
    }
    public function setPrivateKey(CryptKeyInterface $privateKey): void
    {
        $this->key = $privateKey;
    }
    public function toString(): string
    {
        $config = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText($this->key->getKeyContents()),
            InMemory::plainText('unused'),
        );
        $now = new DateTimeImmutable();
        return $config
            ->builder()
            ->issuedBy(Server::issuer())
            ->permittedFor(Server::resource())
            ->identifiedBy($this->identifier)
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($this->expiryDateTime)
            ->relatedTo((string) $this->userIdentifier)
            ->withClaim('client_id', $this->client->getIdentifier())
            ->withClaim('grant_id', $this->grantId)
            ->withClaim('scopes', ['mcp'])
            ->getToken($config->signer(), $config->signingKey())
            ->toString();
    }
}
