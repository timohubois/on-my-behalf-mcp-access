<?php

/** Attaches OAuth authentication, metadata and credential cleanup hooks. */

declare(strict_types=1);

namespace OnMyBehalf\Features;

use OnMyBehalf\OAuth\Setup;
use OnMyBehalf\OAuth\Grant;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Store;
use Throwable;

/** Construction attaches hooks only: no dependency loading, schema writes or provisioning. */
defined('ABSPATH') || exit;

final class OAuth
{
    /** Native activation (including separately authorized CLI activation), never a page-load action. */
    public static function activate(bool $networkWide = false): void
    {
        if (!$networkWide) {
            Setup::activate();
        }
    }

    /** Native deactivation stops scheduled work, retaining original keys and all authority records. */
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('on_my_behalf_oauth_cleanup');
    }

    public function __construct()
    {
        $server = new Server();
        add_filter('application_password_is_api_request', [$server, 'applicationPasswordApiRequest'], 30);
        add_filter('rest_allowed_cors_headers', [$server, 'observeRequest'], 10, 2);
        add_filter('rest_authentication_errors', [$server, 'authenticationErrors'], 110);
        add_filter('rest_pre_dispatch', [$server, 'suspend'], PHP_INT_MIN, 3);
        add_filter('rest_pre_dispatch', [$server, 'resume'], PHP_INT_MAX, 3);
        add_filter('rest_request_after_callbacks', [$server, 'resume'], PHP_INT_MAX, 3);
        add_filter('rest_post_dispatch', [$server, 'finishRequest'], 10, 3);
        add_action('rest_api_init', [$server, 'routes']);
        add_action('parse_request', [$server, 'wellKnown'], 0);
        add_action('on_my_behalf_oauth_cleanup', [$this, 'cleanup']);
        add_action('deleted_user', [$this, 'deleteUser']);
        add_action('wpmu_delete_user', [$this, 'deleteUser']);
    }

    public function cleanup(): void
    {
        try {
            (new Store())->cleanup();
        } catch (Throwable) {
            // Optional maintenance cannot break WordPress cron or native abilities.
        }
    }

    public function deleteUser(int $userId): void
    {
        try {
            $store = new Store();
            $store->transaction(function () use ($store, $userId): void {
                foreach ($store->keyedGrants() as $record) {
                    $grant = $record['data'];
                    if (Grant::isValid($grant) && $grant['id'] === $record['id'] && $grant['user_id'] === $userId) {
                        $grant['revoked'] = true;
                        $store->put('grant', $grant['id'], $grant, $grant['expires']);
                    }
                }
            });
        } catch (Throwable) {
            // A missing user is also rejected by the live eligibility check on every request.
        }
    }
}
