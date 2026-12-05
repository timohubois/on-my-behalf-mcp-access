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

/** Safe to autoload without loading any optional runtime dependencies. */
defined('ABSPATH') || exit;

final class Server
{
    private static ?array $connection = null;
    private static ?Repository $authenticatedRepository = null;
    private static ?string $authorizationDigest = null;
    private static bool $checkingConnection = false;
    private static ?int $blog = null;
    private static bool $authenticated = false;
    private static bool $authenticating = false;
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
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact authority is parsed and compared below, without repairing malformed Host input.
        $host = wp_unslash($_SERVER['HTTP_HOST'] ?? null);
        if (
            ($local && !in_array(wp_unslash($_SERVER['REMOTE_ADDR'] ?? null), ['127.0.0.1', '::1'], true))
            || !is_string($host)
            || strpbrk($host, '/?#@') !== false
            || str_ends_with($host, ':')
        ) {
            return false;
        }
        $scheme = 'http';
        if (is_ssl()) {
            $scheme = 'https';
        }
        return self::urlOrigin($scheme . '://' . $host) === self::urlOrigin($expectedUrl)
            && self::hasAllowedOrigin();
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
    public static function connection(): ?array
    {
        if (
            !self::$authenticated
            || self::$checkingConnection
            || self::$blog !== get_current_blog_id()
            || self::$authenticatedRepository === null
            || !self::allowsRequest()
            || self::$connection['resource'] !== self::resource()
        ) {
            return null;
        }
        $authorization = self::authorizationHeader();
        if (!hash_equals(self::$authorizationDigest ?? '', hash('sha256', $authorization))) {
            return null;
        }
        self::$checkingConnection = true;
        try {
            $grant = self::$authenticatedRepository->currentAccessGrant();
            if (
                $grant === null
                || $grant['id'] !== self::$connection['id']
                || $grant['user_id'] !== self::$connection['user_id']
                || $grant['client_id'] !== self::$connection['client_id']
            ) {
                return null;
            }
            return $grant;
        } catch (Throwable) {
            return null;
        } finally {
            self::$checkingConnection = false;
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

    public static function bearer(): bool
    {
        return preg_match('/^\s*Bearer(?:\s|$)/i', self::authorizationHeader()) === 1;
    }
    public static function isResourceRequest(): bool
    {
        return self::isRoute(McpServer::REST_PATH, self::resource());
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
    public function determineUser(mixed $user): mixed
    {
        // Native capability filters can resolve the current user before this outer authentication finishes.
        // Nested resolutions must stay anonymous, not revalidate the bearer or inherit another identity.
        if (self::$authenticating || self::$checkingConnection) {
            return 0;
        }
        if (!self::bearer() || !self::isResourceRequest()) {
            return $user;
        }
        self::$connection = null;
        self::$authenticatedRepository = null;
        self::$authorizationDigest = null;
        self::$authenticated = false;
        self::$authenticating = true;
        try {
            if (!self::allowsRequest()) {
                return 0;
            }
            $store = new Store();
            $verifiedIdentity = Runtime::verified($store);
            $keys = $verifiedIdentity['keys'];
            $repository = new Repository($store, identity: $verifiedIdentity['identity']);
            $validator = new Validator($repository);
            $validator->setPublicKey(new CryptKey($keys['public']));
            $resourceServer = new ResourceServer($repository, new CryptKey($keys['public']), $validator);
            $request = self::request();
            $verified = $resourceServer->validateAuthenticatedRequest($request);
            $grant = $verified->getAttribute('on_my_behalf_connection');
            $repository->assertIdentity();
            self::$connection = $grant;
            self::$authenticatedRepository = $repository;
            self::$authorizationDigest = hash('sha256', $request->getHeaderLine('Authorization'));
            self::$blog = get_current_blog_id();
            self::$authenticated = true;
            return $grant['user_id'];
        } catch (Throwable) {
            return 0;
        } finally {
            self::$authenticating = false;
        }
    }
    public function authenticationErrors(mixed $result): mixed
    {
        if (!self::isResourceRequest()) {
            return $result;
        }
        $permission = self::requestPermission();
        if (is_wp_error($permission)) {
            return $permission;
        }
        // Native REST handles OPTIONS before endpoint dispatch; this does not authenticate MCP execution.
        // Core applies method overrides before dispatch, so those requests still require a bearer.
        if (
            isset($_SERVER['REQUEST_METHOD'])
            && $_SERVER['REQUEST_METHOD'] === 'OPTIONS'
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence only: method overrides remove this public exemption; no submitted value is processed.
            && !isset($_GET['_method'])
            && !isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])
        ) {
            return $result;
        }
        // Cookie nonce handling may have cleared the current user; restore only this verified bearer identity.
        if (self::bearer() && self::connection() !== null && !is_wp_error($result)) {
            wp_set_current_user(self::$connection['user_id']);
            return true;
        }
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
        $server = $_SERVER;
        $server['REQUEST_METHOD'] ??= 'GET';
        // Nyholm automatically copies Apache's REDIRECT_ variables when getallheaders() is unavailable.
        unset($server['REDIRECT_HTTP_AUTHORIZATION']);
        $headers = function_exists('getallheaders')
            ? getallheaders()
            : ServerRequestCreator::getHeadersFromServer($server);
        $request = $creator->fromArrays($server, $headers, get: $query, post: $post);
        if (!$request->hasHeader('Authorization') && !isset($server['HTTP_AUTHORIZATION'])) {
            $header = self::authorizationHeader();
            if (self::validRedirectAuthorization($header)) {
                $request = $request->withHeader('Authorization', $header);
            }
        }
        return $request;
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
