<?php

/** Validates signed access tokens against the current resource, client, user and grant. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\AuthorizationValidators\AuthorizationValidatorInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\CryptKeyInterface;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Exception\OAuthServerException;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Configuration;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Key\InMemory;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Signer\Rsa\Sha256;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\UnencryptedToken;
use OnMyBehalf\OAuth\Vendor\Lcobucci\JWT\Validation\Constraint;
use OnMyBehalf\OAuth\Vendor\Psr\Http\Message\ServerRequestInterface;
use OnMyBehalf\OAuth\Vendor\Psr\Clock\ClockInterface;
use DateTimeImmutable;

/** Matches Token's resource audience; deliberately does not use League's audience-as-client validator. */
defined('ABSPATH') || exit;

final class Validator implements AuthorizationValidatorInterface
{
    private CryptKeyInterface $publicKey;
    public function __construct(private Repository $repository)
    {
    }
    public function setPublicKey(CryptKeyInterface $key): void
    {
        $this->publicKey = $key;
    }
    public function validateAuthorization(ServerRequestInterface $request): ServerRequestInterface
    {
        $headers = $request->getHeader('authorization');
        if (count($headers) !== 1 || !preg_match('/^Bearer +([A-Za-z0-9._-]+)$/iD', $headers[0], $match)) {
            throw OAuthServerException::accessDenied();
        }
        $config = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText('unused'),
            InMemory::plainText($this->publicKey->getKeyContents()),
        );
        $token = $config->parser()->parse($match[1]);
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable();
            }
        };
        $config
            ->validator()
            ->assert(
                $token,
                new Constraint\SignedWith($config->signer(), $config->verificationKey()),
                new Constraint\StrictValidAt($clock),
                new Constraint\IssuedBy(Server::issuer()),
                new Constraint\PermittedFor(Server::resource()),
            );
        if (!($token instanceof UnencryptedToken)) {
            throw OAuthServerException::accessDenied();
        }
        $claims = $token->claims();
        $id = $claims->get('jti');
        if (
            !is_string($id)
            || $claims->get('aud') !== [Server::resource()]
            || $claims->get('scopes') !== ['mcp']
            || $this->repository->isAccessTokenRevoked($id)
        ) {
            throw OAuthServerException::accessDenied();
        }
        $grant = $this->repository->requireGrant();
        if (
            $claims->get('sub') !== (string) $grant['user_id']
            || $claims->get('client_id') !== $grant['client_id']
            || $claims->get('grant_id') !== $grant['id']
        ) {
            throw OAuthServerException::accessDenied();
        }
        return $request->withAttribute('on_my_behalf_connection', $grant);
    }
}
