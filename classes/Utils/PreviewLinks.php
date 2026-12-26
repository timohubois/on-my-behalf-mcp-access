<?php

/**
 * Issues short-lived, draft-only URLs backed by an application's existing OAuth approval.
 */

declare(strict_types=1);

namespace OnMyBehalf\Utils;

use OnMyBehalf\OAuth\Grant;
use OnMyBehalf\OAuth\Registration;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Store;
use Throwable;
use WP_Error;
use WP_Post;
use WP_User;

defined('ABSPATH') || exit;

final class PreviewLinks
{
    public const string ABILITY = 'on-my-behalf/create-preview-link';
    private const int LIFETIME = HOUR_IN_SECONDS;
    private const string SIGNATURE_CONTEXT = 'on-my-behalf-preview/v1';

    public static function supports(WP_Post $post): bool
    {
        $type = get_post_type_object($post->post_type);
        return $post->post_status === 'draft'
            && $type
            && is_post_type_viewable($type)
            && EditorialContent::supportsType($post->post_type);
    }

    public static function canManage(array $input): bool
    {
        return self::issuingApproval($input) !== null;
    }

    private static function issuingApproval(array $input): ?array
    {
        $id = $input['post_id'] ?? 0;
        if (!is_int($id) || $id < 1 || !Server::isResourceRequest()) {
            return null;
        }
        // The MCP transport has already verified the bearer. This is a fresh read of its approval.
        $grant = Server::connection();
        if (
            $grant === null
            || !self::allowsPreview($grant)
            || $grant['user_id'] !== get_current_user_id()
            || !current_user_can('edit_post', $id)
            || !get_post($id)
        ) {
            return null;
        }
        return $grant;
    }

    private static function allowsPreview(array $grant): bool
    {
        return Grant::isLive($grant)
            && $grant['resource'] === Server::resource()
            && in_array(self::ABILITY, $grant['abilities'], true)
            && isset(AbilityAccess::catalog()[self::ABILITY]);
    }

    private static function signature(int $id, string $approval, int $expires): ?string
    {
        // OAuth already requires these keys. Do not use wp_salt(), whose fallback may write options.
        if (
            !defined('AUTH_KEY')
            || !is_string(AUTH_KEY)
            || strlen(AUTH_KEY) < 32
            || !defined('AUTH_SALT')
            || !is_string(AUTH_SALT)
            || strlen(AUTH_SALT) < 32
        ) {
            return null;
        }
        $key = hash_hkdf('sha256', AUTH_KEY, 32, self::SIGNATURE_CONTEXT, AUTH_SALT);
        // Bind the configured frontend address as well as the MCP resource, not the viewer's Host header.
        $data = serialize([
            get_current_blog_id(),
            get_option('home'),
            Server::resource(),
            $id,
            $approval,
            $expires,
        ]);
        return hash_hmac('sha256', $data, $key);
    }

    public static function create(array $input): array|WP_Error
    {
        $grant = self::issuingApproval($input);
        if ($grant === null) {
            return new WP_Error(
                'on_my_behalf_forbidden',
                __('You cannot share this draft.', 'on-my-behalf-mcp-access'),
            );
        }
        $post = get_post($input['post_id']);
        if (!($post instanceof WP_Post) || !self::supports($post)) {
            return new WP_Error(
                'on_my_behalf_preview_scope',
                __('Preview links support saved drafts of viewable posts and pages only.', 'on-my-behalf-mcp-access'),
            );
        }
        try {
            $expires = time() + self::LIFETIME;
            $approval = bin2hex($grant['id']);
            $signature = self::signature($post->ID, $approval, $expires);
            if ($signature === null) {
                return new WP_Error(
                    'on_my_behalf_preview_error',
                    __('Preview creation failed.', 'on-my-behalf-mcp-access'),
                );
            }
            $token = 'v1.' . $expires . '.' . $approval . '.' . $signature;
            $url = self::url($post, $token);
            if ($url === null) {
                return new WP_Error(
                    'on_my_behalf_preview_error',
                    __('Preview creation failed.', 'on-my-behalf-mcp-access'),
                );
            }
            return [
                'post' => $post->to_array(),
                'preview_url' => $url,
                'notes' => [
                    __(
                        'Anyone with this link can view the current saved draft for up to one hour.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    __('The app must still be approved to create preview links.', 'on-my-behalf-mcp-access') . ' ' .
                    __(
                        'The account that approved the app must still be able to edit the draft.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    __('Request a new link when needed.', 'on-my-behalf-mcp-access'),
                    __(
                        'This is native frontend rendering, not a frozen snapshot or approval to publish.',
                        'on-my-behalf-mcp-access',
                    ) . ' ' .
                    __('Treat the URL as a secret; it contains the preview token.', 'on-my-behalf-mcp-access'),
                ],
            ];
        } catch (Throwable) {
            return new WP_Error(
                'on_my_behalf_preview_error',
                __('Preview creation failed.', 'on-my-behalf-mcp-access'),
            );
        }
    }

    public static function url(WP_Post $post, string $token): ?string
    {
        // Core's default preview base follows the current request scheme, even in WP-CLI.
        $permalink = get_permalink($post);
        if (!is_string($permalink) || $permalink === '') {
            return null;
        }
        $url = get_preview_post_link(
            $post,
            [
                'on_my_behalf_preview_id' => $post->ID,
                'on_my_behalf_preview_token' => $token,
            ],
            $permalink,
        );
        if (!is_string($url) || $url === '') {
            return null;
        }

        // A preview URL filter must retain the native marker required when the link is opened.
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $params);
        return ($params['preview'] ?? null) === 'true' ? $url : null;
    }

    /**
     * Identify the draft and check the approval. An expired result requires the viewer’s native edit permission.
     *
     * @return array{post: WP_Post, expired: bool}|null
     */
    public static function resolve(int $id, string $token): ?array
    {
        if (
            $id < 1
            || is_multisite()
            || !preg_match(
                '/^v1\.([1-9][0-9]{0,10})\.((?:[a-f0-9]{2}){1,128})\.([a-f0-9]{64})$/D',
                $token,
                $parts,
            )
        ) {
            return null;
        }
        [, $expiry, $approval, $signature] = $parts;
        $now = time();
        $expires = (int) $expiry;
        if ($expires > $now + self::LIFETIME) {
            return null;
        }

        try {
            $expected = self::signature($id, $approval, $expires);
            if ($expected === null || !hash_equals($expected, $signature)) {
                return null;
            }
            $approvalId = hex2bin($approval);
            $store = new Store();
            try {
                // Reset can close the site-wide gate before it finishes revoking individual approvals.
                if (!Runtime::isPublished($store->readKeyOption(Runtime::SETUP_OPTION))) {
                    return null;
                }
                // Approval IDs are immutable; updates change the actions or revoke the approval.
                // No bearer exchange or cached approval. Read just these existing rows.
                $grant = $store->get('grant', $approvalId);
                if ($grant === null || !self::allowsPreview($grant) || $grant['id'] !== $approvalId) {
                    return null;
                }
                $client = $store->get('client', $grant['client_id']);
                if ($client === null || !Registration::isLiveClient($client, $grant['client_id'])) {
                    return null;
                }
            } finally {
                $store->close();
            }
            $expired = $expires <= time();
            if (!$expired) {
                // Only bearer access relies on the approving account's permissions, not the viewer's.
                $user = get_userdata($grant['user_id']);
                if (
                    !($user instanceof WP_User)
                    || !UserAccess::isAvailable($user)
                    || !user_can($user, 'edit_post', $id)
                ) {
                    return null;
                }
            }
            $post = get_post($id);
            return $post instanceof WP_Post && self::supports($post)
                ? ['post' => $post, 'expired' => $expired]
                : null;
        } catch (Throwable) {
            return null;
        }
    }
}
