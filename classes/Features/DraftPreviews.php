<?php

/**
 * Authorizes one saved draft's main frontend query without changing identity or persisted status.
 * The paired result filters bridge core's anonymous-draft visibility check.
 */

declare(strict_types=1);

namespace OnMyBehalf\Features;

use OnMyBehalf\Utils\PreviewLinks;
use WP;
use WP_Post;
use WP_Query;

defined('ABSPATH') || exit;

final class DraftPreviews
{
    private const string CACHE_CONTROL = 'private, no-store, no-cache, must-revalidate, max-age=0';

    private int $post_id = 0;

    public function __construct()
    {
        add_action('parse_request', [$this, 'authorize'], 0);
        add_filter('wp_headers', [$this, 'protectHeaders'], PHP_INT_MAX);
        add_filter('posts_results', [$this, 'allowSelectedDraft'], PHP_INT_MAX, 2);
        add_filter('the_posts', [$this, 'restoreNativeStatus'], PHP_INT_MAX, 2);
    }

    private static function hasQueryParameter(string $name): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; no values are consumed.
        return isset($_GET[$name]);
    }

    public function authorize(WP $wp): void
    {
        if (
            !self::hasQueryParameter('on_my_behalf_preview_id')
            && !self::hasQueryParameter('on_my_behalf_preview_token')
        ) {
            return;
        }

        nocache_headers();
        header('Cache-Control: ' . self::CACHE_CONTROL);
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');

        // Preserve the native preview URL marker so compatible page caches recognize this as a preview.
        if (!self::hasQueryParameter('preview') || ($wp->query_vars['preview'] ?? null) !== 'true') {
            $this->deny();
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict decimal validation below; do not transform signed input.
        $id = $_GET['on_my_behalf_preview_id'] ?? '';
        if (
            !is_string($id)
            || !preg_match('/^[1-9][0-9]*$/D', $id)
            || (string) (int) $id !== $id
            || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
            || isset($wp->query_vars['s'])
            || isset($wp->query_vars['rest_route'])
            || !empty($wp->query_vars['error'])
            || is_admin()
            || (defined('REST_REQUEST') && REST_REQUEST)
        ) {
            $this->deny();
        }
        foreach (['feed', 'embed', 'tb', 'robots', 'favicon', 'sitemap'] as $endpoint) {
            if (!empty($wp->query_vars[$endpoint])) {
                $this->deny();
            }
        }
        foreach (['p', 'page_id'] as $selector) {
            $value = $wp->query_vars[$selector] ?? $id;
            if ((!is_string($value) && !is_int($value)) || (string) $value !== $id) {
                $this->deny();
            }
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only HMAC authorization below; validate the exact token bytes.
        $token = $_GET['on_my_behalf_preview_token'] ?? '';
        $preview = is_string($token) ? PreviewLinks::resolve((int) $id, $token) : null;
        if ($preview === null) {
            $this->deny();
        }
        $post = $preview['post'];
        if (($wp->query_vars['post_type'] ?? $post->post_type) !== $post->post_type) {
            $this->deny();
        }
        if ($preview['expired'] && (!is_user_logged_in() || !current_user_can('edit_post', $post->ID))) {
            $this->expired($post, $token);
        }

        $this->post_id = $post->ID;
        $selector = 'p';
        if ($post->post_type === 'page') {
            $selector = 'page_id';
        }
        // Only the main singular query receives access, never searches, feeds or secondary queries.
        // Do not enable native revision-preview context: render the currently saved draft.
        $wp->query_vars = [
            $selector => $post->ID,
            'post_type' => $post->post_type,
            'post_status' => $post->post_status,
            'posts_per_page' => 1,
            'cache_results' => false,
        ];
    }

    /** Core selects headers after parse_request, including its anonymous comment-moderation cache branch. */
    public function protectHeaders(array $headers): array
    {
        if (!$this->post_id) {
            return $headers;
        }
        return array_merge($headers, wp_get_nocache_headers(), [
            'Cache-Control' => self::CACHE_CONTROL,
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }

    public function allowSelectedDraft(array $posts, WP_Query $query): array
    {
        if (!$this->post_id || !$query->is_main_query()) {
            return $posts;
        }
        if (
            !$query->is_singular()
            || count($posts) !== 1
            || (int) $posts[0]->ID !== $this->post_id
            || $posts[0]->post_status !== 'draft'
        ) {
            $this->deny();
        }
        // Pass only core's singular status visibility check; do not mutate a cached WP_Post or the database.
        $post = new WP_Post($posts[0]);
        $post->post_status = 'publish';
        return [$post];
    }

    public function restoreNativeStatus(array $posts, WP_Query $query): array
    {
        if (!$this->post_id || !$query->is_main_query()) {
            return $posts;
        }
        $post = get_post($this->post_id);
        if (
            !$query->is_singular()
            || count($posts) !== 1
            || (int) $posts[0]->ID !== $this->post_id
            || !($post instanceof WP_Post)
            || !PreviewLinks::supports($post)
        ) {
            $this->deny();
        }
        // Theme and rendering hooks receive the actual saved draft, not a synthetic published record.
        return [$post];
    }

    private function expired(WP_Post $post, string $token): never
    {
        if (!is_user_logged_in()) {
            // Rebuild the validated preview URL, never copy a request-supplied redirect or other query parameters.
            $return = wp_validate_redirect(PreviewLinks::url($post, $token) ?? '', '');
            if ($return !== '') {
                $nextStep = __(
                    'If you can edit this draft, sign in to keep reviewing. Otherwise, ask the sender for a new link.',
                    'on-my-behalf-mcp-access',
                );
                wp_die(
                    esc_html(__('This preview link has expired.', 'on-my-behalf-mcp-access') . ' ' . $nextStep),
                    '',
                    [
                        'response' => 410,
                        'link_url' => esc_url(wp_login_url($return)),
                        'link_text' => esc_html__('Sign in to WordPress', 'on-my-behalf-mcp-access'),
                    ],
                );
            }
        }
        wp_die(
            esc_html__('This preview link has expired. Ask the sender for a new link.', 'on-my-behalf-mcp-access'),
            '',
            ['response' => 410],
        );
    }

    private function deny(): never
    {
        wp_die(esc_html__('This preview is unavailable.', 'on-my-behalf-mcp-access'), '', [
            'response' => 404,
        ]);
    }
}
