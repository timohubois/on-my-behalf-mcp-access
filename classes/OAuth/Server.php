<?php

/** Connects OAuth protocol operations to native WordPress request authentication. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use OnMyBehalf\Features\McpServer;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\AuthorizationServer;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\ResourceServer;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\CryptKey;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Grant\RefreshTokenGrant;
use OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Exception\OAuthServerException;
use OnMyBehalf\OAuth\Vendor\Nyholm\Psr7\Factory\Psr17Factory;
use OnMyBehalf\OAuth\Vendor\Nyholm\Psr7Server\ServerRequestCreator;
use DateInterval;
use Throwable;
use WP_Error;
use WP_REST_Request;

/** Safe to autoload without loading any optional runtime dependencies. */
defined('ABSPATH') || exit;

final class Server
{
    private static ?WP_REST_Request $httpRequest = null;
    private static ?self $active = null;
    private WP_REST_Request $request;
    private ?WP_REST_Request $suspendedFor = null;
    private bool $checkingConnection = false;
    private Repository $repository;
    private array $grant;
    private int $blog;
    private string $authorizationDigest;
    private static bool $originResolved = false;
    private static mixed $origin = null;

    public static function resource(): string
    {
        return self::machineUrl(rest_url(ltrim(McpServer::REST_PATH, '/')));
    }
    public static function issuer(): string
    {
        return untrailingslashit(self::machineUrl(home_url('/')));
    }
    public static function authorizationUrl(): string
    {
        return admin_url('admin-post.php?action=on_my_behalf_oauth_authorize');
    }
    public static function registrationUrl(): string
    {
        return self::machineUrl(rest_url('on-my-behalf/v1/oauth/register'));
    }
    public static function tokenUrl(): string
    {
        return self::machineUrl(rest_url('on-my-behalf/v1/oauth/token'));
    }
    public static function resourceMetadataUrl(): string
    {
        return self::machineUrl(rest_url('on-my-behalf/v1/oauth/protected-resource'));
    }
    public static function metadataUrl(): string
    {
        return self::machineUrl(rest_url('on-my-behalf/v1/oauth/authorization-server'));
    }
    /** Native defaults, or an explicit validated origin for machine endpoints only. */
    public static function hasAllowedUrls(): bool
    {
        $machine = [
            self::resource(),
            self::issuer(),
            self::tokenUrl(),
            self::registrationUrl(),
            self::resourceMetadataUrl(),
            self::metadataUrl(),
        ];
        if (defined('ON_MY_BEHALF_ORIGIN')) {
            $configured = self::configuredOrigin();
            if (
                $configured === null
                || self::urlOrigin(self::authorizationUrl()) !== self::urlOrigin(home_url('/'))
            ) {
                return false;
            }
            $expected = self::urlOrigin($configured);
            foreach ($machine as $url) {
                if (self::urlOrigin($url) !== $expected) {
                    return false;
                }
            }
            return true;
        }
        $first = null;
        $secure = true;
        $local = true;
        foreach ([...$machine, self::authorizationUrl()] as $url) {
            $origin = self::urlOrigin($url);
            if ($origin === null) {
                return false;
            }
            $first ??= $origin;
            if ($origin['scheme'] !== 'https') {
                $secure = false;
            }
            if ($origin !== $first || $origin['scheme'] !== 'http' || !self::isLocalHost($origin['host'])) {
                $local = false;
            }
        }
        return $secure || $local;
    }

    /** Resolve explicit configuration once; filters never bypass the final transport policy. */
    private static function configuredOrigin(): ?string
    {
        if (!defined('ON_MY_BEHALF_ORIGIN')) {
            return null;
        }
        if (!self::$originResolved) {
            self::$originResolved = true;
            /**
             * Filters the configured machine origin before validation. Not called without the constant.
             *
             * Return a stable origin for this installation, never one selected from request input.
             *
             * @param mixed $origin Explicit ON_MY_BEHALF_ORIGIN value.
             */
            self::$origin = apply_filters('OnMyBehalf/mcpOrigin', constant('ON_MY_BEHALF_ORIGIN'));
        }
        if (!is_string(self::$origin)) {
            return null;
        }
        $origin = self::urlOrigin(self::$origin);
        $website = self::urlOrigin(home_url('/'));
        $parts = wp_parse_url(self::$origin);
        if (
            $origin === null
            || $website === null
            || !is_array($parts)
            || $origin['scheme'] !== $website['scheme']
            || isset($parts['query'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)
        ) {
            return null;
        }
        if (
            $origin['scheme'] === 'http'
            && (!self::isLocalHost($website['host'])
                || !in_array($origin['host'], ['localhost', '127.0.0.1', '[::1]'], true)
                || $origin['port'] !== $website['port'])
        ) {
            return null;
        }
        // Exact resource identity must survive clients' standard host/default-port URL normalization.
        $value = $origin['scheme'] . '://' . $origin['host'];
        $defaultPort = 80;
        if ($origin['scheme'] === 'https') {
            $defaultPort = 443;
        }
        if ($origin['port'] !== $defaultPort) {
            $value .= ':' . $origin['port'];
        }
        return $value;
    }

    /** Preserve native paths/query routes; unset means native, invalid means unavailable. */
    private static function machineUrl(string $url): string
    {
        if (!defined('ON_MY_BEHALF_ORIGIN')) {
            return $url;
        }
        $origin = self::configuredOrigin();
        if ($origin === null || self::urlOrigin($url) !== self::urlOrigin(home_url('/'))) {
            return '';
        }
        return $origin . wp_make_link_relative($url);
    }

    public static function usesLocalHttp(): bool
    {
        return wp_parse_url(self::resource(), PHP_URL_SCHEME) === 'http' && self::hasAllowedUrls();
    }

    /** Origin-less native clients are allowed; browser origins must themselves be loopback origins. */
    public static function hasAllowedOrigin(): bool
    {
        if (!self::usesLocalHttp() || !array_key_exists('HTTP_ORIGIN', $_SERVER)) {
            return true;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the original serialized Origin; sanitizing could turn malformed input into an allowed origin.
        $value = wp_unslash($_SERVER['HTTP_ORIGIN']);
        if (!is_string($value)) {
            return false;
        }
        $origin = self::urlOrigin($value);
        $parts = wp_parse_url($value);
        return $origin !== null
            && self::isLocalHost($origin['host'])
            && !isset($parts['path'])
            && !isset($parts['query']);
    }

    /** No environment-label or forwarded-header trust. A public proxy still requires deployment isolation. */
    public static function allowsRequest(): bool
    {
        return self::allowsUrl(self::resource());
    }

    /** Bind native consent navigation to the validated authorizer, not the home or incoming Host. */
    public static function matchesAuthorizationOrigin(string $url): bool
    {
        $origin = self::urlOrigin($url);
        return $origin !== null && $origin === self::urlOrigin(self::authorizationUrl());
    }

    /** Native browser/admin entry points choose this context explicitly, never from request input. */
    public static function allowsWebsiteRequest(): bool
    {
        return self::allowsUrl(self::authorizationUrl());
    }

    private static function allowsUrl(string $expectedUrl): bool
    {
        if (!self::hasAllowedUrls()) {
            return false;
        }
        $local = self::usesLocalHttp();
        if (!$local && !defined('ON_MY_BEHALF_ORIGIN')) {
            return is_ssl();
        }
        if (!$local && !is_ssl()) {
            return false;
        }
        if ($local && !in_array(wp_unslash($_SERVER['REMOTE_ADDR'] ?? null), ['127.0.0.1', '::1'], true)) {
            return false;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the exact Host without repairing malformed input.
        $host = wp_unslash($_SERVER['HTTP_HOST'] ?? null);
        $origin = self::hostOrigin($host, is_ssl() ? 'https' : 'http');
        return $origin !== null && $origin === self::urlOrigin($expectedUrl) && self::hasAllowedOrigin();
    }

    private static function hostOrigin(mixed $host, string $scheme): ?array
    {
        if (!is_string($host) || strpbrk($host, '/?#@') !== false || str_ends_with($host, ':')) {
            return null;
        }
        return self::urlOrigin($scheme . '://' . $host);
    }

    /** MCP/OAuth API callbacks retain the machine-origin guard. */
    public static function requestPermission(): true|WP_Error
    {
        return self::permissionFor(self::resource());
    }

    /** Consent and public website documentation retain the native website origin. */
    public static function websiteRequestPermission(): true|WP_Error
    {
        return self::permissionFor(self::authorizationUrl());
    }

    private static function permissionFor(string $expectedUrl): true|WP_Error
    {
        if (!self::hasAllowedOrigin()) {
            return new WP_Error(
                'on_my_behalf_invalid_origin',
                __('This browser origin is not allowed for local HTTP OAuth.', 'on-my-behalf-mcp-access'),
                ['status' => 403],
            );
        }
        if (!self::allowsUrl($expectedUrl)) {
            return new WP_Error(
                'on_my_behalf_transport_unavailable',
                __('OAuth requires HTTPS or a validated loopback HTTP connection.', 'on-my-behalf-mcp-access'),
                ['status' => 503],
            );
        }
        return true;
    }

    /** Parsed origin tuples validate transport and explicit configuration, never incoming resource parameters. */
    private static function urlOrigin(string $url): ?array
    {
        $parts = wp_parse_url($url);
        if (
            filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !is_array($parts)
            || !in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || ($parts['port'] ?? 1) === 0
        ) {
            return null;
        }
        $port = 80;
        if ($parts['scheme'] === 'https') {
            $port = 443;
        }
        return [
            'scheme' => $parts['scheme'],
            'host' => strtolower($parts['host']),
            'port' => $parts['port'] ?? $port,
        ];
    }

    private static function isLocalHost(string $host): bool
    {
        // The dot boundary is deliberate: .localhost is reserved, not a general DNS-resolution
        // or private-network exception.
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.localhost');
    }

    /** Only the Adapter's scoped permission check or HTTP callback can expose the live approval. */
    public static function isResourceRequest(): bool
    {
        return self::$active !== null && self::$active->suspendedFor === null;
    }

    public static function connection(): ?array
    {
        $active = self::$active;
        if (!self::isResourceRequest() || $active->grant['user_id'] !== get_current_user_id()) {
            return null;
        }
        return $active->liveGrant();
    }

    private function liveGrant(): ?array
    {
        if ($this->checkingConnection || $this->blog !== get_current_blog_id()) {
            return null;
        }
        $this->checkingConnection = true;
        try {
            $header = self::authorizationHeader();
            if (
                !hash_equals($this->authorizationDigest, hash('sha256', $header))
                || $this->request->get_header('authorization') !== $header
                || strcasecmp($this->request->get_route(), McpServer::REST_PATH) !== 0
                || $this->grant['resource'] !== self::resource()
                || !self::allowsRequest()
            ) {
                return null;
            }
            $grant = $this->repository->currentAccessGrant();
            if (
                $grant === null
                || $grant['id'] !== $this->grant['id']
                || $grant['user_id'] !== $this->grant['user_id']
                || $grant['client_id'] !== $this->grant['client_id']
            ) {
                return null;
            }
            return $grant;
        } catch (Throwable) {
            return null;
        } finally {
            $this->checkingConnection = false;
        }
    }

    private static function authorizationHeader(): string
    {
        $header = wp_unslash(
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keep the exact header for League and request-local bearer identity matching.
            $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''),
        );
        if (!is_string($header)) {
            return '';
        }
        return $header;
    }

    private static function isRoute(string $expected, string $url): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact routing comparison; changing route input could authorize a different endpoint.
        $route = $GLOBALS['wp']->query_vars['rest_route'] ?? wp_unslash($_GET['rest_route'] ?? null);
        if ($route !== null) {
            return is_string($route) && strcasecmp(rtrim($route, '/'), $expected) === 0;
        }
        if (wp_parse_url($url, PHP_URL_QUERY)) {
            return false;
        }
        $path = self::requestPath();
        return is_string($path)
            && strcasecmp(rtrim($path, '/'), rtrim((string) wp_parse_url($url, PHP_URL_PATH), '/')) === 0;
    }

    private static function requestPath(): string|false|null
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed local request path is compared exactly; never used as a URL or filesystem target.
        return wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    }

    public function applicationPasswordApiRequest(bool $isApi): bool
    {
        if (self::isRoute('/on-my-behalf/v1/oauth/token', self::tokenUrl())) {
            // Client credentials belong to League, not WordPress application passwords.
            return false;
        }
        return $isApi;
    }

    /**
     * Core exposes the actual HTTP request here, after method overrides and before authentication.
     * Internal rest_do_request() calls skip this hook. Remember only the object, without changing CORS or identity.
     */
    public function observeRequest(array $headers, WP_REST_Request $request): array
    {
        self::$httpRequest = strcasecmp($request->get_route(), McpServer::REST_PATH) === 0 ? $request : null;
        return $headers;
    }

    /** Reject unsuitable transport or missing credentials early. Only a matched endpoint validates a bearer. */
    public function authenticationErrors(mixed $result): mixed
    {
        $request = self::$httpRequest;
        self::$httpRequest = null;
        if ($request === null || is_wp_error($result)) {
            return $result;
        }
        $permission = self::requestPermission();
        if (is_wp_error($permission)) {
            return $permission;
        }
        if (
            $request->get_method() === 'OPTIONS'
            && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS'
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Overrides remove the preflight exemption.
            && !isset($_GET['_method'])
            && !isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])
        ) {
            return $result;
        }
        if (!preg_match('/^Bearer +\S/i', self::authorizationHeader())) {
            return self::invalidBearer();
        }
        self::$httpRequest = $request;
        return $result;
    }

    /** Consume the HTTP request once. Core also calls permission callbacks later to generate the Allow header. */
    public static function authenticate(WP_REST_Request $request): self|WP_Error
    {
        if (self::$httpRequest !== $request || self::$active !== null) {
            return self::invalidBearer();
        }
        self::$httpRequest = null;
        try {
            if (!self::allowsRequest()) {
                return self::invalidBearer();
            }
            $store = new Store();
            $verifiedIdentity = Runtime::verified($store);
            $repository = new Repository($store, identity: $verifiedIdentity['identity']);
            $validator = new Validator($repository);
            $key = new CryptKey($verifiedIdentity['keys']['public']);
            $validator->setPublicKey($key);
            $resourceServer = new ResourceServer($repository, $key, $validator);
            $psr = self::request();
            $header = $psr->getHeaderLine('Authorization');
            if ($request->get_header('authorization') !== $header || $header !== self::authorizationHeader()) {
                return self::invalidBearer();
            }
            $verified = $resourceServer->validateAuthenticatedRequest($psr);
            $repository->assertIdentity();
            $access = new self();
            $access->request = $request;
            $access->grant = $verified->getAttribute('on_my_behalf_connection');
            $access->repository = $repository;
            $access->authorizationDigest = hash('sha256', $header);
            $access->blog = get_current_blog_id();
            return $access;
        } catch (Throwable) {
            return self::invalidBearer();
        }
    }

    /** Keep the native user and exact application restrictions together, including on exceptions. */
    public function asSubject(WP_REST_Request $request, callable $operation): mixed
    {
        if (
            self::$active !== null || !isset($this->request) || $this->request !== $request
            || $this->suspendedFor !== null || $this->liveGrant() === null
        ) {
            return self::invalidBearer();
        }
        $previous = get_current_user_id();
        self::$active = $this;
        try {
            wp_set_current_user($this->grant['user_id']);
            if (get_current_user_id() !== $this->grant['user_id']) {
                return self::invalidBearer();
            }
            return $operation();
        } finally {
            self::$active = null;
            wp_set_current_user($previous);
        }
    }

    /** Internal REST requests have no delegated identity, including during validation and permission checks. */
    public function suspend(mixed $result, object $server, WP_REST_Request $request): mixed
    {
        if (self::isResourceRequest() && get_current_user_id() === self::$active->grant['user_id']) {
            self::$active->suspendedFor = $request;
            wp_set_current_user(0);
        }
        return $result;
    }

    /** Core skips after_callbacks on a pre-dispatch response (for example OPTIONS). */
    public function resume(mixed $result, array|object $context, WP_REST_Request $request): mixed
    {
        $active = self::$active;
        if ($active?->suspendedFor !== $request || (is_object($context) && empty($result))) {
            return $result;
        }
        // Unmatched or interrupted requests without a completion hook stay anonymous until asSubject unwinds.
        $active->suspendedFor = null;
        wp_set_current_user($active->grant['user_id']);
        return $result;
    }

    /** Retire an unconsumed HTTP request on early REST errors or a short-circuited dispatch. */
    public function finishRequest(mixed $response, object $server, WP_REST_Request $request): mixed
    {
        if (self::$httpRequest === $request) {
            self::$httpRequest = null;
        }
        if (
            strcasecmp($request->get_route(), McpServer::REST_PATH) !== 0
            || !($response instanceof \WP_HTTP_Response)
        ) {
            return $response;
        }
        // Core sends its default no-cache headers based on the user *after* dispatch, already restored here.
        $response->header('Cache-Control', 'no-store');
        if ($response->get_status() !== 401 || !Runtime::isReady()) {
            return $response;
        }
        $response->header(
            'WWW-Authenticate',
            'Bearer resource_metadata="' . self::resourceMetadataUrl() . '", scope="mcp"',
        );
        return $response;
    }

    public static function invalidBearer(): WP_Error
    {
        return new WP_Error(
            'on_my_behalf_invalid_bearer',
            __(
                'A valid OAuth access token is required. Connect through your MCP application.',
                'on-my-behalf-mcp-access',
            ),
            ['status' => 401],
        );
    }

    public static function request(
        array $query = [],
        ?array $post = null,
    ): Vendor\Psr\Http\Message\ServerRequestInterface {
        $factory = new Psr17Factory();
        $creator = new ServerRequestCreator($factory, $factory, $factory, $factory);
        $server = self::requestEnvironment();
        $primary = wp_unslash(
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PSR and League validate the exact credential.
            $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        );
        $headers = function_exists('getallheaders')
            ? (getallheaders() ?: [])
            : ($primary !== null ? ['Authorization' => $primary] : []);
        $authorization = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || strcasecmp($name, 'Authorization') !== 0) {
                continue;
            }
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Invalid Authorization header.');
            }
            // PSR validates header framing; League checks the credential. Do not rewrite it.
            $authorization[$name] = $value;
        }
        $request = $creator->fromArrays($server, $authorization, get: $query, post: $post);
        if (!$request->hasHeader('Authorization') && $primary === null) {
            $header = self::authorizationHeader();
            if (self::validRedirectAuthorization($header)) {
                $request = $request->withHeader('Authorization', $header);
            }
        }
        return $request;
    }

    /** Give Nyholm only the SAPI metadata needed to construct the method, URI and protocol. */
    private static function requestEnvironment(): array
    {
        $server = [];
        // Match Nyholm's precedence. An unused server name can be a virtual-host placeholder.
        $keys = [
            'REQUEST_METHOD', 'REQUEST_URI', 'SERVER_PORT', 'SERVER_PROTOCOL',
            isset($_SERVER['REQUEST_SCHEME']) ? 'REQUEST_SCHEME' : 'HTTPS',
            isset($_SERVER['HTTP_HOST']) ? 'HTTP_HOST' : 'SERVER_NAME',
        ];
        foreach ($keys as $key) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate each HTTP field without changing its meaning.
            $value = wp_unslash($_SERVER[$key] ?? null);
            if ($value === null) {
                continue;
            }
            if (!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0) {
                throw new \InvalidArgumentException('Invalid OAuth request metadata.');
            }
            // The validated OAuth query is passed separately. Only the path belongs in the PSR URI.
            if ($key === 'REQUEST_URI') {
                $value = explode('?', $value, 2)[0];
            }
            $valid = match ($key) {
                'REQUEST_METHOD' => in_array($value, ['GET', 'HEAD', 'POST', 'DELETE', 'OPTIONS'], true),
                'REQUEST_URI' => str_starts_with($value, '/') && strpbrk($value, " #\\") === false,
                'REQUEST_SCHEME' => in_array($value, ['http', 'https'], true),
                'HTTPS' => in_array(strtolower($value), ['', 'on', 'off', '1', '0'], true),
                'HTTP_HOST', 'SERVER_NAME' => self::hostOrigin($value, 'http') !== null,
                'SERVER_PORT' => preg_match('/^[0-9]{1,5}$/D', $value) === 1 && (int) $value > 0
                    && (int) $value <= 65535,
                'SERVER_PROTOCOL' => preg_match('~^HTTP/[0-9](?:\.[0-9])?$~D', $value) === 1,
            };
            if (!$valid) {
                throw new \InvalidArgumentException('Invalid OAuth request metadata.');
            }
            if ($key === 'HTTPS') {
                // WordPress also accepts "1" and "ON"; Nyholm recognizes only "on".
                $value = in_array(strtolower($value), ['on', '1'], true) ? 'on' : 'off';
            }
            $server[$key] = $value;
        }
        $server['REQUEST_METHOD'] ??= 'GET';
        return $server;
    }

    private static function validRedirectAuthorization(string $header): bool
    {
        // RFC 6750 bearer syntax; the MCP validator separately requires our signed JWT.
        if (preg_match('#\ABearer +[A-Za-z0-9._~+/-]+=*\z#i', $header) === 1) {
            return true;
        }
        if (!preg_match('#\ABasic +([A-Za-z0-9+/]+={0,2})\z#i', $header, $match)) {
            return false;
        }
        // RFC 7617: the decoded user/password have a colon separator and no control characters.
        $credentials = base64_decode($match[1], true);
        return $credentials !== false
            && strpos($credentials, ':') > 0
            && preg_match('/[\x00-\x1f\x7f]/', $credentials) === 0;
    }
    public static function authorizationServer(Repository $repository): AuthorizationServer
    {
        $verified = Runtime::verified($repository->store);
        if (!hash_equals($repository->identity, $verified['identity'])) {
            throw new \RuntimeException('OAuth identity changed.');
        }
        $keys = $verified['keys'];
        $server = new AuthorizationServer(
            $repository,
            $repository,
            $repository,
            new CryptKey($keys['private']),
            Vendor\Defuse\Crypto\Key::loadFromAsciiSafeString($keys['encryption']),
        );
        $code = new AuthCodeGrant($repository, $repository, new DateInterval('PT5M'));
        $code->setRefreshTokenTTL(new DateInterval('P30D'));
        $refresh = new RefreshTokenGrant($repository);
        $refresh->setRefreshTokenTTL(new DateInterval('P30D'));
        $server->enableGrantType($code, new DateInterval('PT5M'));
        $server->enableGrantType($refresh, new DateInterval('PT5M'));
        return $server;
    }
    /** Return only the validated protocol fields without changing opaque values. */
    public static function validateAuthorizationParameters(array $params): array
    {
        $keys = [
            'client_id',
            'redirect_uri',
            'state',
            'resource',
            'scope',
            'response_type',
            'code_challenge',
            'code_challenge_method',
        ];
        foreach ($keys as $key) {
            if (!isset($params[$key]) || !is_string($params[$key]) || strlen($params[$key]) > 2048) {
                throw new \InvalidArgumentException('Missing or invalid authorization parameter.');
            }
        }
        if (
            !self::allowsWebsiteRequest()
            || $params['resource'] !== self::resource()
            || $params['scope'] !== 'mcp'
            || $params['response_type'] !== 'code'
            || $params['code_challenge_method'] !== 'S256'
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $params['code_challenge'])
            || $params['state'] === ''
        ) {
            throw new \InvalidArgumentException(
                'Authorization requires this resource, mcp scope and PKCE S256.',
            );
        }
        return array_intersect_key($params, array_fill_keys($keys, true));
    }
    public function token(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            if (!self::allowsRequest()) {
                throw new \RuntimeException('OAuth is unavailable.');
            }
            $store = new Store();
            $verified = Runtime::verified($store);
            $params = $request->get_body_params();
            foreach ($params as $value) {
                if (!is_string($value) || strlen($value) > 16384) {
                    throw OAuthServerException::invalidRequest('request');
                }
            }
            if ((string) $request->get_header('authorization') !== '' && isset($params['client_secret'])) {
                throw OAuthServerException::invalidRequest('client_secret');
            }
            if (
                !is_array($params)
                || ($params['resource'] ?? null) !== self::resource()
                || !in_array($params['grant_type'] ?? null, ['authorization_code', 'refresh_token'], true)
            ) {
                throw OAuthServerException::invalidRequest('resource');
            }
            $repository = new Repository($store, identity: $verified['identity']);
            $server = self::authorizationServer($repository);
            $psrRequest = self::request(post: $params);
            $response = $store->transaction(static function () use ($repository, $server, $psrRequest) {
                $repository->assertIdentity();
                if (!self::allowsRequest() || $repository->resource !== self::resource()) {
                    throw new \RuntimeException('OAuth transport is unavailable.');
                }
                return $server->respondToAccessTokenRequest($psrRequest, new Vendor\Nyholm\Psr7\Response());
            });
            return new \WP_REST_Response(
                json_decode((string) $response->getBody(), true),
                $response->getStatusCode(),
                ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'],
            );
        } catch (OAuthServerException $error) {
            $response = $error->generateHttpResponse(new Vendor\Nyholm\Psr7\Response());
            $headers = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];
            if ($response->hasHeader('WWW-Authenticate')) {
                $headers['WWW-Authenticate'] = $response->getHeaderLine('WWW-Authenticate');
            }
            return new \WP_REST_Response(
                json_decode((string) $response->getBody(), true),
                $response->getStatusCode(),
                $headers,
            );
        } catch (Throwable) {
            return new \WP_REST_Response(['error' => 'temporarily_unavailable'], 503, [
                'Cache-Control' => 'no-store',
            ]);
        }
    }
    public function register(\WP_REST_Request $request): \WP_REST_Response
    {
        $headers = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];
        try {
            if (!self::allowsRequest()) {
                return new \WP_REST_Response(['error' => 'temporarily_unavailable'], 503, $headers);
            }
            $store = new Store();
            $identity = Runtime::identity($store);
            if (strlen($request->get_body()) > 8192) {
                return new \WP_REST_Response(['error' => 'invalid_client_metadata'], 413, $headers);
            }
            $type = strtolower(trim(explode(';', (string) $request->get_header('content-type'))[0]));
            $input = $request->get_json_params();
            if ($type !== 'application/json' || !is_array($input)) {
                throw new \InvalidArgumentException('invalid_client_metadata');
            }
            $metadata = Registration::metadata($input);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as an IP and HMACed, never displayed or stored as plaintext.
            $address = wp_unslash($_SERVER['REMOTE_ADDR'] ?? '');
            $client = Registration::create($store, $metadata, $address, $identity);
            return new \WP_REST_Response($client, 201, $headers);
        } catch (\InvalidArgumentException $error) {
            $code = 'invalid_client_metadata';
            if ($error->getMessage() === 'invalid_redirect_uri') {
                $code = 'invalid_redirect_uri';
            }
            return new \WP_REST_Response(['error' => $code], 400, $headers);
        } catch (\OverflowException) {
            return new \WP_REST_Response(
                ['error' => 'temporarily_unavailable'],
                429,
                array_merge($headers, ['Retry-After' => '3600']),
            );
        } catch (Throwable) {
            return new \WP_REST_Response(['error' => 'temporarily_unavailable'], 503, $headers);
        }
    }
    public function routes(): void
    {
        register_rest_route('on-my-behalf/v1', '/oauth/register', [
            'methods' => 'POST',
            'permission_callback' => [$this, 'requestPermission'],
            'callback' => [$this, 'register'],
        ]);
        foreach (
            ['token' => 'POST', 'protected-resource' => 'GET', 'authorization-server' => 'GET'] as $route => $methods
        ) {
            register_rest_route('on-my-behalf/v1', '/oauth/' . $route, [
                'methods' => $methods,
                'permission_callback' => [$this, 'requestPermission'],
                'callback' => $route === 'token' ? [$this, 'token'] : fn() => $this->metadata($route),
            ]);
        }
    }
    public function metadata(string $type): \WP_REST_Response
    {
        if (!self::allowsRequest()) {
            return new \WP_REST_Response(['error' => 'temporarily_unavailable'], 503, [
                'Cache-Control' => 'no-store',
            ]);
        }
        try {
            Runtime::keys();
        } catch (Throwable) {
            return new \WP_REST_Response(['error' => 'temporarily_unavailable'], 503, [
                'Cache-Control' => 'no-store',
            ]);
        }
        if ($type === 'protected-resource') {
            return new \WP_REST_Response([
                'resource' => self::resource(),
                'authorization_servers' => [self::issuer()],
                'scopes_supported' => ['mcp'],
                'bearer_methods_supported' => ['header'],
            ]);
        }
        return new \WP_REST_Response([
            'issuer' => self::issuer(),
            'authorization_endpoint' => self::authorizationUrl(),
            'token_endpoint' => self::tokenUrl(),
            'registration_endpoint' => self::registrationUrl(),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'scopes_supported' => ['mcp'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
        ]);
    }
    public function wellKnown(): void
    {
        $path = self::requestPath();
        $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        $types = [
            '/.well-known/oauth-authorization-server' . $base => 'authorization-server',
            '/.well-known/oauth-protected-resource' .
            wp_parse_url(self::resource(), PHP_URL_PATH) => 'protected-resource',
        ];
        if (!is_string($path) || !isset($types[$path])) {
            return;
        }
        $response = $this->metadata($types[$path]);
        nocache_headers();
        wp_send_json($response->get_data(), $response->get_status());
    }
}
