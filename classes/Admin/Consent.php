<?php

/** Native session-bound OAuth consent and approval presentation. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\Utils\AbilityAccess;
use OnMyBehalf\Utils\UserAccess;
use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\OAuth\Client;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Store;
use OnMyBehalf\OAuth\Repository;
use OnMyBehalf\OAuth\Registration;
use OnMyBehalf\OAuth\User;
use OnMyBehalf\OAuth\Vendor\Nyholm\Psr7\Response;
use Throwable;
use InvalidArgumentException;

defined('ABSPATH') || exit;

final class Consent
{
    public static function consentPolicy(string $redirect): string
    {
        Registration::validateRedirect($redirect);
        // Chromium applies form-action to the redirect chain, not only the same-origin consent POST.
        return "frame-ancestors 'none'; base-uri 'none'; form-action 'self' " . self::returnOrigin($redirect);
    }

    /** The origin of an already validated client callback. */
    public static function returnOrigin(string $redirect): string
    {
        $parts = wp_parse_url($redirect);
        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        return $origin;
    }

    private static function protectPage(): void
    {
        nocache_headers();
        // Omit URL paths and queries from referrers without making native form POST origins opaque.
        header('Referrer-Policy: strict-origin');
        header('X-Frame-Options: DENY');
    }

    public function authorize(): void
    {
        self::protectPage();
        header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'none'", false);

        $permission = Server::websiteRequestPermission();
        if (is_wp_error($permission)) {
            wp_die(esc_html($permission->get_error_message()), '', [
                'response' => (int) $permission->get_error_data()['status'],
            ]);
        }
        if (!is_user_logged_in() || wp_get_session_token() === '') {
            auth_redirect();
            exit;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare exact HTTP methods; text sanitization must not turn malformed input into a consent submission.
        $method = wp_unslash($_SERVER['REQUEST_METHOD'] ?? '');
        try {
            if (!Server::allowsWebsiteRequest() || !UserAccess::isAvailable(wp_get_current_user())) {
                throw new InvalidArgumentException('MCP access is unavailable for this account.');
            }
        } catch (Throwable) {
            self::failure();
        }

        if ($method === 'POST') {
            $input = wp_unslash($_POST);
            $tx = $input['transaction'] ?? null;
            if (!is_string($tx) || !preg_match('/^[a-f0-9]{64}$/D', $tx)) {
                self::failure();
            }
            check_admin_referer('on_my_behalf_consent_' . $tx);

            $decision = $input['decision'] ?? null;
            if (!in_array($decision, ['approve', 'deny'], true)) {
                wp_die(
                    esc_html__(
                        'The consent form was incomplete. Use your browser’s Back button and select fewer abilities.',
                        'on-my-behalf-mcp-access',
                    ),
                    esc_html__('Application connection failed', 'on-my-behalf-mcp-access'),
                    ['response' => 400, 'back_link' => true],
                );
                exit;
            }
        } elseif ($method === 'GET') {
            try {
                $params = Server::validateAuthorizationParameters(wp_unslash($_GET));
                $adminPage = McpAccess::url(get_current_user_id());
            } catch (Throwable) {
                self::failure();
            }
            if ($adminPage === '') {
                self::failure();
            }
        } else {
            self::failure();
        }

        [$store, $repository, $server] = self::connectionContext();
        try {
            if ($method === 'POST') {
                $approved = $decision === 'approve';
                $response = $store->transaction(function () use ($store, $repository, $server, $input, $tx, $approved) {
                    if (!UserAccess::isAvailable(wp_get_current_user())) {
                        throw new InvalidArgumentException('MCP access is unavailable for this account.');
                    }
                    $record = self::pendingConsent($store, $repository, $tx);
                    $params = Server::validateAuthorizationParameters($record['params']);
                    $auth = $server->validateAuthorizationRequest(Server::request(query: $params));
                    // League trims query parameters; state is an opaque value bound to this consent.
                    $auth->setState($params['state']);
                    header('Content-Security-Policy: ' . self::consentPolicy($params['redirect_uri']), false);
                    $auth->setUser(new User(get_current_user_id()));

                    // Cancel needs no current provider catalog or validation of unused approval fields.
                    $selected = $approved ? self::submittedAbilities($input) : [];
                    $label = '';
                    if ($approved && array_key_exists('approval_name', $input)) {
                        $rawLabel = $input['approval_name'];
                        if (!is_string($rawLabel)) {
                            throw new InvalidArgumentException('Invalid approval name.');
                        }
                        if ($rawLabel !== $auth->getClient()->getName()) {
                            // Bound a new persisted label like registration names.
                            // Unchanged native names need no override.
                            if (strlen($rawLabel) > 100 || preg_match('//u', $rawLabel) !== 1) {
                                throw new InvalidArgumentException('Invalid approval name.');
                            }
                            $label = sanitize_text_field($rawLabel);
                        }
                    }

                    $record['params'] = $params;
                    $record['used'] = true;
                    $record['expires'] = time() + 600;
                    $store->put('consent', $tx, $record, $record['expires']);
                    if ($approved) {
                        $grant = [
                            'id' => bin2hex(random_bytes(24)),
                            'user_id' => get_current_user_id(),
                            'client_id' => $params['client_id'],
                            'resource' => Server::resource(),
                            'abilities' => $selected,
                            'revoked' => false,
                            'expires' => 0,
                            'policy' => 'self-service',
                        ];
                        if ($label !== '' && $label !== $auth->getClient()->getName()) {
                            $grant['label'] = $label;
                        }
                        $store->put('grant', $grant['id'], $grant);
                        $client = $store->get('client', $params['client_id']);
                        if (!empty($client['dynamic'])) {
                            // Keep a registration used by a real approval; this grants no access to other accounts.
                            $client['expires'] = 0;
                            $store->put('client', $client['id'], $client);
                        }
                        $repository->grant = $grant;
                    }

                    $auth->setAuthorizationApproved($approved);
                    try {
                        return $server->completeAuthorizationRequest($auth, new Response());
                    } catch (\OnMyBehalf\OAuth\Vendor\League\OAuth2\Server\Exception\OAuthServerException $error) {
                        if ($approved) {
                            throw $error;
                        }
                        return $error->generateHttpResponse(new Response());
                    }
                });
                // League has verified the registered callback, allowing only the native loopback port exception.
                // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- OAuth intentionally returns to the external registered callback validated by our League grant.
                wp_redirect(
                    $response->getHeaderLine('Location'),
                    $response->getStatusCode(),
                    'on-my-behalf-mcp-access',
                );
                exit;
            }

            $server->validateAuthorizationRequest(Server::request(query: $params));
            $tx = bin2hex(random_bytes(32));
            $record = [
                'params' => $params,
                'user_id' => get_current_user_id(),
                'session' => hash('sha256', wp_get_session_token()),
                'used' => false,
                'identity' => $repository->identity,
                'expires' => time() + 600,
            ];
            $store->transaction(static function () use ($store, $repository, $tx, $record): void {
                $repository->assertIdentity();
                if (
                    !Server::allowsWebsiteRequest()
                    || !UserAccess::isAvailable(wp_get_current_user())
                    || $record['user_id'] !== get_current_user_id()
                    || !hash_equals($record['session'], hash('sha256', wp_get_session_token()))
                    || $repository->getClientEntity($record['params']['client_id']) === null
                ) {
                    throw new InvalidArgumentException('MCP access is unavailable for this account.');
                }
                $store->put('consent', $tx, $record, $record['expires']);
            });
        } catch (Throwable) {
            self::failure();
        }

        // The native admin URL must match the validated authorization origin.
        // Core's safe redirect uses the home host and rejects IPv6 literals.
        $screen = add_query_arg(['view' => 'consent', 'transaction' => $tx], $adminPage);
        if (
            !Server::matchesAuthorizationOrigin($screen)
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The generated URL must match the validated admin origin, including its scheme and port.
            || !wp_redirect($screen, 302, 'on-my-behalf-mcp-access')
        ) {
            self::failure();
        }
        exit;
    }

    /** Load the pending request before WordPress sends the admin header. */
    public static function loadScreen(mixed $tx): array
    {
        self::protectPage();
        $permission = Server::websiteRequestPermission();
        if (is_wp_error($permission)) {
            wp_die(esc_html($permission->get_error_message()), '', [
                'response' => (int) $permission->get_error_data()['status'],
            ]);
        }
        try {
            if (
                !isset($_SERVER['REQUEST_METHOD'])
                || $_SERVER['REQUEST_METHOD'] !== 'GET'
                || !is_string($tx)
                || !preg_match('/^[a-f0-9]{64}$/D', $tx)
                || wp_get_session_token() === ''
                || !UserAccess::isAvailable(wp_get_current_user())
            ) {
                throw new InvalidArgumentException('Invalid consent view.');
            }
        } catch (Throwable) {
            self::failure();
        }
        [$store, $repository, $server] = self::connectionContext();
        try {
            $params = Server::validateAuthorizationParameters(self::pendingConsent($store, $repository, $tx)['params']);
            $auth = $server->validateAuthorizationRequest(Server::request(query: $params));
            $client = $auth->getClient();
            $applicationName = $client->getName();
            $canRefresh = $client instanceof Client && $client->supportsGrantType('refresh_token');
            $abilities = array_intersect_key(
                AbilityAccess::catalog(),
                array_fill_keys(AbilityAccess::allowedAbilities(get_current_user_id()), true),
            );
            header('Content-Security-Policy: ' . self::consentPolicy($params['redirect_uri']), false);
        } catch (Throwable) {
            self::failure();
        }
        return [$tx, $applicationName, $params['redirect_uri'], $abilities, $canRefresh];
    }

    /** Only runtime/storage/credential construction failures indicate blocked website setup. */
    private static function connectionContext(): array
    {
        try {
            Runtime::load();
            $store = new Store();
            $repository = new Repository($store, websiteRequest: true);
            return [$store, $repository, Server::authorizationServer($repository)];
        } catch (Throwable) {
            wp_die(
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Settings escapes the message text and the optional native Setup link.
                Settings::blockedConnectionMessage(),
                esc_html__('Connection setup needs attention', 'on-my-behalf-mcp-access'),
                ['response' => 503],
            );
            exit;
        }
    }

    private static function pendingConsent(Store $store, Repository $repository, string $tx): array
    {
        $repository->assertIdentity();
        $record = $store->get('consent', $tx);
        if (
            !$record
            || ($record['used'] ?? null) !== false
            || ($record['identity'] ?? null) !== $repository->identity
            || ($record['user_id'] ?? null) !== get_current_user_id()
            || !is_string($record['session'] ?? null)
            || !hash_equals($record['session'], hash('sha256', wp_get_session_token()))
        ) {
            throw new InvalidArgumentException('Consent expired or already used.');
        }
        return $record;
    }

    private static function submittedAbilities(array $input): array
    {
        $selected = $input['abilities'] ?? [];
        // JavaScript packs the existing checkbox values into one field to avoid PHP's input-count limit.
        if (array_key_exists('selected_abilities', $input)) {
            if (array_key_exists('abilities', $input) || !is_string($input['selected_abilities'])) {
                throw new InvalidArgumentException('Invalid ability selection.');
            }
            $selected = json_decode($input['selected_abilities'], false, 2, JSON_THROW_ON_ERROR);
        }

        return Approvals::selectedAbilities($selected, AbilityAccess::allowedAbilities(get_current_user_id()));
    }

    private static function failure(): never
    {
        // Do not reflect protocol values, codes, state or tokens into an error page.
        wp_die(
            esc_html__(
                'Application connection failed. Restart the connection from your application.',
                'on-my-behalf-mcp-access',
            ),
            esc_html__('Application connection failed', 'on-my-behalf-mcp-access'),
            ['response' => 400],
        );
        exit;
    }

    private static function renderRequestFields(string $tx, string $nonce): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' .
            esc_attr($nonce) .
            '"><input type="hidden" name="transaction" value="' . esc_attr($tx) . '">';
    }

    public static function renderForm(
        string $tx,
        string $applicationName,
        string $redirect,
        array $abilities,
        bool $canRefresh = false,
    ): void {
        $user = wp_get_current_user();
        echo '<div class="wrap on-my-behalf-admin on-my-behalf-consent"><h1>' .
            esc_html__('Authorize Application', 'on-my-behalf-mcp-access') .
            '</h1>';
        echo '<div class="card auth-app-card">';
        echo '<h2 class="title">' .
            esc_html(
                sprintf(
                    /* translators: %s: the application’s self-reported name. */
                    __('%s wants to connect to your account', 'on-my-behalf-mcp-access'),
                    $applicationName,
                ),
            ) .
            '</h2>';
        // Names are self-asserted for every registration method.
        // Ownership and a secret do not verify software identity.
        echo '<p>' .
            esc_html__('Only approve a connection you started.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__(
                'The application supplies this name; WordPress hasn’t verified it.',
                'on-my-behalf-mcp-access',
            ) .
            '</p>';
        echo '<dl class="on-my-behalf-consent-summary"><dt>' .
            esc_html__('Website', 'on-my-behalf-mcp-access') .
            '</dt><dd><strong>' .
            esc_html(get_bloginfo('name')) .
            '</strong> <span class="description">(' .
            esc_html(home_url('/')) .
            ')</span></dd>';
        echo '<dt>' .
            esc_html__('Signed in as', 'on-my-behalf-mcp-access') .
            '</dt><dd>' .
            esc_html($user->display_name) .
            ' (' .
            esc_html($user->user_login) .
            ')</dd>';
        echo '<dt>' .
            esc_html__('Return to', 'on-my-behalf-mcp-access') .
            '</dt><dd><code>' .
            esc_html(self::returnOrigin($redirect)) .
            '</code></dd></dl>';
        echo '<details><summary>' .
            esc_html__('Connection details', 'on-my-behalf-mcp-access') .
            '</summary><p>' .
            esc_html__('Full return address:', 'on-my-behalf-mcp-access') .
            ' <code>' .
            esc_html($redirect) .
            '</code></p>';
        $renewal = $canRefresh
            ? __('The application can renew access automatically.', 'on-my-behalf-mcp-access') . ' ' .
                __('After 30 days without renewal, reconnect from the application.', 'on-my-behalf-mcp-access')
            : __('This application must reconnect after its access token expires.', 'on-my-behalf-mcp-access');
        echo '<p class="description">' . esc_html($renewal) . '</p></details>';
        $url = Server::authorizationUrl();
        $nonce = wp_create_nonce('on_my_behalf_consent_' . $tx);
        echo '<form class="form-wrap" id="on-my-behalf-consent-form" method="post" action="' . esc_url($url) . '">';
        self::renderRequestFields($tx, $nonce);
        // The disabled default submitter prevents implicit Enter submission even without JavaScript.
        echo '<button type="submit" disabled hidden></button>';
        echo '<div data-on-my-behalf-choose><h2 tabindex="-1">' .
            esc_html__('Choose what to allow', 'on-my-behalf-mcp-access') .
            '</h2>';
        echo '<p>' .
            esc_html__('Choose only the abilities this application needs.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__('All abilities start unchecked.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__('Your WordPress permissions still apply.', 'on-my-behalf-mcp-access') .
            '</p>';
        echo '<p class="description">' .
            esc_html__('Tool labels are based on provider hints.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__(
                'A read-only tool can still return private information or links that grant access.',
                'on-my-behalf-mcp-access',
            ) .
            '</p>';
        AbilityPresets::render(AbilityPresets::forChoices($abilities));
        AbilitySelection::render($abilities);
        echo '</div><div hidden data-on-my-behalf-review>';
        echo '<div class="on-my-behalf-review-heading"><h2 tabindex="-1">' .
            esc_html__('Review selected abilities', 'on-my-behalf-mcp-access') .
            '</h2>';
        echo '<button type="button" class="button-link" data-on-my-behalf-edit>' .
            esc_html__('Edit selection', 'on-my-behalf-mcp-access') .
            '</button></div>';
        echo '<p data-on-my-behalf-review-description>' .
            esc_html__('Only the abilities listed below will be allowed.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__('Read-only tools can still return private information.', 'on-my-behalf-mcp-access') .
            '</p>';
        echo '<p hidden data-on-my-behalf-review-empty>' .
            esc_html__('This application will have no abilities.', 'on-my-behalf-mcp-access') .
            '</p>';
        echo '<ul class="on-my-behalf-review-list" data-on-my-behalf-reviewed-abilities></ul></div>';
        echo '<div class="on-my-behalf-decision" data-on-my-behalf-decision><p class="description" ' .
            'role="status" data-on-my-behalf-selection-count></p>';
        echo '<div class="form-field on-my-behalf-approval-name" data-on-my-behalf-name><label ' .
            'for="on-my-behalf-approval-name">' .
            esc_html__('Name in your Applications list (optional)', 'on-my-behalf-mcp-access') .
            '</label>';
        echo '<input type="text" id="on-my-behalf-approval-name" name="approval_name" value="' .
            esc_attr($applicationName) .
            '" autocomplete="off" aria-describedby="on-my-behalf-approval-name-description">';
        echo '<p class="description" id="on-my-behalf-approval-name-description">' .
            esc_html__('Leave blank to use the application’s name.', 'on-my-behalf-mcp-access') .
            '</p></div>';
        echo '<p id="on-my-behalf-consent-access-warning">' .
            esc_html__(
                'The application can connect to this site and act as you later without asking again.',
                'on-my-behalf-mcp-access',
            ) . ' ' . esc_html__(
                'It can do this even when you’re signed out of WordPress.',
                'on-my-behalf-mcp-access',
            ) . ' ' . esc_html__(
                'Approved abilities may let the application receive private data or change content.',
                'on-my-behalf-mcp-access',
            ) . ' ' . esc_html__(
                'They can include administrative tasks, such as the ability to change site settings.',
                'on-my-behalf-mcp-access',
            ) . ' ' . esc_html__('Only approve applications you trust.', 'on-my-behalf-mcp-access') .
            '</p>';
        echo '<noscript><p class="description">' .
            esc_html__(
                'If you leave all abilities unchecked, the application will have no abilities.',
                'on-my-behalf-mcp-access',
            ) .
            '</p></noscript>';
        echo '<p data-on-my-behalf-after-approval>' .
            esc_html__(
                'You can change or revoke access later in MCP Access → Applications.',
                'on-my-behalf-mcp-access',
            ) .
            '</p>';
        echo '<p class="on-my-behalf-toolbar"><button type="submit" class="button button-primary" ' .
            'aria-describedby="on-my-behalf-consent-access-warning" name="decision" value="approve">' .
            esc_html__('Approve selected abilities', 'on-my-behalf-mcp-access') .
            '</button>';
        echo '<button type="button" class="button button-primary" hidden data-on-my-behalf-review-button>' .
            esc_html__('Review selected abilities', 'on-my-behalf-mcp-access') .
            '</button>';
        echo '<button type="submit" class="button-link" name="decision" value="deny" ' .
            'form="on-my-behalf-consent-cancel-form">' .
            esc_html__('Cancel connection', 'on-my-behalf-mcp-access') .
            '</button></p></div></form>';

        // Cancel posts only the request binding and intent, regardless of checkbox count or JavaScript.
        echo '<form id="on-my-behalf-consent-cancel-form" method="post" action="' . esc_url($url) . '">';
        self::renderRequestFields($tx, $nonce);
        echo '</form></div></div>';
    }
}
