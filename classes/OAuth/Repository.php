<?php

/** Persists League entities and binds them to current site-local connection grants. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\Utils\UserAccess;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Entities as E;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Repositories as R;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Exception\OAuthServerException;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;

defined('ABSPATH') || exit;

final class Repository implements
    R\ClientRepositoryInterface,
    R\ScopeRepositoryInterface,
    R\AccessTokenRepositoryInterface,
    R\AuthCodeRepositoryInterface,
    R\RefreshTokenRepositoryInterface
{
    public ?array $grant = null;
    public string $resource;
    public readonly string $identity;
    private ?string $accessTokenId = null;

    public function __construct(
        public readonly Store $store,
        private readonly bool $websiteRequest = false,
        ?string $identity = null,
    ) {
        $this->resource = Server::resource();
        $this->identity = $identity ?? Runtime::identity($store);
    }

    public function assertIdentity(): void
    {
        Runtime::assertIdentity($this->identity, $this->store);
    }

    /** Reload the verified token's grant for the next authorization boundary. */
    public function currentAccessGrant(): ?array
    {
        $id = $this->accessTokenId;
        if ($id === null || $this->isAccessTokenRevoked($id)) {
            return null;
        }
        return $this->grant;
    }
    public function getClientEntity(string $clientIdentifier): ?E\ClientEntityInterface
    {
        $row = $this->store->get('client', $clientIdentifier);
        if (!$row || !Registration::isLiveClient($row, $clientIdentifier)) {
            return null;
        }
        return new Client($row);
    }
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        $client = $this->getClientEntity($clientIdentifier);
        $row = $this->store->get('client', $clientIdentifier);
        if (
            !$client
            || !$row
            || !in_array($grantType, $row['grant_types'] ?? ['authorization_code', 'refresh_token'], true)
        ) {
            return false;
        }
        if (!$row['confidential']) {
            return $clientSecret === null || $clientSecret === '';
        }
        return $clientSecret !== null && password_verify($clientSecret, $row['secret_hash']);
    }
    public function getScopeEntityByIdentifier(string $identifier): ?E\ScopeEntityInterface
    {
        if ($identifier !== 'mcp') {
            return null;
        }
        return new Scope();
    }
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        E\ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        if (count($scopes) !== 1 || $scopes[0]->getIdentifier() !== 'mcp') {
            throw OAuthServerException::invalidScope('mcp');
        }
        return $scopes;
    }
    public function getNewAuthCode(): E\AuthCodeEntityInterface
    {
        return new Code();
    }
    public function persistNewAuthCode(E\AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->persist('code', $authCodeEntity);
    }
    public function revokeAuthCode(string $codeId): void
    {
        $this->revoke('code', $codeId);
    }
    public function isAuthCodeRevoked(string $codeId): bool
    {
        return !$this->bind('code', $codeId);
    }
    public function getNewToken(
        E\ClientEntityInterface $clientEntity,
        array $scopes,
        ?string $userIdentifier = null,
    ): E\AccessTokenEntityInterface {
        $grant = $this->requireGrant();
        if (
            $clientEntity->getIdentifier() !== $grant['client_id']
            || $userIdentifier !== (string) $grant['user_id']
        ) {
            throw OAuthServerException::invalidGrant();
        }
        $token = new Token($grant['id']);
        $token->setClient($clientEntity);
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        return $token;
    }
    public function persistNewAccessToken(E\AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->persist('token', $accessTokenEntity);
    }
    public function revokeAccessToken(string $tokenId): void
    {
        $this->revoke('token', $tokenId);
    }
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        if (!$this->bind('token', $tokenId)) {
            return true;
        }
        $this->accessTokenId = $tokenId;
        return false;
    }
    public function getNewRefreshToken(): ?E\RefreshTokenEntityInterface
    {
        return new Refresh();
    }
    public function persistNewRefreshToken(E\RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->persist('refresh', $refreshTokenEntity);
    }
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->revoke('refresh', $tokenId);
    }
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $this->grant = null;
        $row = $this->store->get('refresh', $tokenId);
        if (!$row || !$this->validCredential($row)) {
            return true;
        }
        if ($row['used']) {
            // League has already authenticated the encrypted refresh token, its client and expiry.
            // Temporary native read denial must not suppress containment of an authentic replay.
            $grant = $this->store->get('grant', $row['grant_id']);
            if (
                $grant
                && $this->liveGrantUser($grant) !== null
                && $grant['id'] === $row['grant_id']
                && $this->resource === $grant['resource']
            ) {
                $this->store->replayedFamily = $row['grant_id'];
            }
            return true;
        }
        return !$this->bind('refresh', $tokenId);
    }
    public function requireGrant(): array
    {
        if (
            !$this->grant
            || !$this->validGrant($this->grant)
            || $this->resource !== $this->grant['resource']
        ) {
            throw OAuthServerException::invalidGrant();
        }
        return $this->grant;
    }
    public function validGrant(array $grant): bool
    {
        $user = $this->liveGrantUser($grant);
        if ($user === null || !UserAccess::isAvailable($user)) {
            return false;
        }
        $this->assertIdentity();
        return true;
    }
    private function liveGrantUser(array $grant): ?\WP_User
    {
        $transport = Server::allowsRequest();
        if ($this->websiteRequest) {
            $transport = Server::allowsWebsiteRequest();
        }
        if (!Grant::isLive($grant) || !$transport || $grant['resource'] !== Server::resource()) {
            return null;
        }
        $this->assertIdentity();
        $user = get_userdata($grant['user_id']);
        if (!($user instanceof \WP_User) || $this->getClientEntity($grant['client_id']) === null) {
            return null;
        }
        return $user;
    }
    private function bind(string $kind, string $id): bool
    {
        $this->grant = null;
        $row = $this->store->get($kind, $id);
        if (!$row || !$this->validCredential($row) || $row['used']) {
            return false;
        }
        $grant = $this->store->get('grant', $row['grant_id']);
        if (
            !$grant
            || !$this->validGrant($grant)
            || $grant['id'] !== $row['grant_id']
            || $this->resource !== $grant['resource']
        ) {
            return false;
        }
        $this->grant = $grant;
        return true;
    }
    private function validCredential(array $row): bool
    {
        if (
            !is_string($row['grant_id'] ?? null)
            || $row['grant_id'] === ''
            || strlen($row['grant_id']) > 128
            || (array_key_exists('identity', $row) && $row['identity'] !== $this->identity)
            || !is_bool($row['used'] ?? null)
            || !is_int($row['expires'] ?? null)
            || $row['expires'] <= time()
        ) {
            return false;
        }
        return true;
    }
    private function persist(string $kind, object $entity): void
    {
        $grant = $this->requireGrant();
        if ($this->store->hasRecord($kind, $entity->getIdentifier())) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $expires = $entity->getExpiryDateTime()->getTimestamp();
        $this->store->put(
            $kind,
            $entity->getIdentifier(),
            [
                'grant_id' => $grant['id'],
                'used' => false,
                'expires' => $expires,
                'identity' => $this->identity,
            ],
            $expires,
        );
    }
    private function revoke(string $kind, string $id): void
    {
        $row = $this->store->get($kind, $id);
        if (!$row) {
            return;
        }
        $grant = $this->requireGrant();
        if (!$this->validCredential($row) || $row['grant_id'] !== $grant['id']) {
            throw new \RuntimeException('OAuth credential relationship is invalid.');
        }
        $expires = $row['expires'];
        $row['used'] = true;
        // Keep replay evidence for the credential's still-replayable lifetime, never indefinitely.
        $this->store->put($kind, $id, $row, $expires);
    }
}
