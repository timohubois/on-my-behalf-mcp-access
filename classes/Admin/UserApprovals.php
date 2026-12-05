<?php

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use OnMyBehalf\OAuth\UserRevocations;
use DomainException;
use Throwable;
use WP_User;

defined('ABSPATH') || exit;

final class UserApprovals
{
    private const string REVIEW = 'on_my_behalf_review_user_approvals';
    private const string REVOKE = 'on_my_behalf_revoke_user_approvals';

    public function __construct()
    {
        add_action('edit_user_profile', [$this, 'profile']);
        add_action('admin_post_' . self::REVIEW, [$this, 'review']);
        add_action('admin_post_' . self::REVOKE, [$this, 'revoke']);
    }

    public function profile(WP_User $user): void
    {
        if (!UserRevocations::canInspect($user->ID)) {
            return;
        }
        echo '<h2 id="mcp-approvals">' .
            esc_html__('MCP application approvals', 'on-my-behalf-mcp-access') .
            '</h2>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fixed informational notice after redirect.
        if (filter_var(wp_unslash($_GET['mcp_revoked'] ?? ''), FILTER_VALIDATE_INT) === 1) {
            wp_admin_notice(esc_html__('Selected approvals revoked.', 'on-my-behalf-mcp-access'), [
                'type' => 'success',
            ]);
        }
        try {
            $grants = UserRevocations::inspect($user->ID);
        } catch (Throwable) {
            echo '<p>' .
                esc_html__('Application approvals could not be read.', 'on-my-behalf-mcp-access') .
                '</p>';
            return;
        }
        if (!$grants) {
            echo '<p>' .
                esc_html__('This user has no current application approvals.', 'on-my-behalf-mcp-access') .
                '</p>';
            return;
        }
        $url = add_query_arg(['action' => self::REVIEW, 'target' => $user->ID], admin_url('admin-post.php'));
        echo '<ul>';
        foreach ($grants as $grant) {
            echo '<li>';
            self::details($grant);
            echo ' <a href="' .
                esc_url(add_query_arg(['mode' => 'one', 'selection' => rawurlencode($grant['id'])], $url)) .
                '">' .
                esc_html__('Revoke', 'on-my-behalf-mcp-access') .
                '</a></li>';
        }
        echo '</ul><p><a href="' .
            esc_url(add_query_arg('mode', 'all', $url)) .
            '">' .
            esc_html__('Revoke all approvals', 'on-my-behalf-mcp-access') .
            '</a></p>';
    }

    private static function details(array $grant): void
    {
        echo '<strong>' . esc_html($grant['label']) . '</strong><br>';
        echo esc_html__('Approval ID', 'on-my-behalf-mcp-access') .
            ' <code>' .
            esc_html($grant['id']) .
            '</code><br>';
        echo esc_html__('Client ID', 'on-my-behalf-mcp-access') .
            ' <code>' .
            esc_html($grant['client_id']) .
            '</code><br>';
        echo esc_html__('Resource', 'on-my-behalf-mcp-access') .
            ' <code>' .
            esc_html($grant['resource']) .
            '</code><br>';
        echo esc_html__('Approved abilities', 'on-my-behalf-mcp-access') .
            ' <code>' .
            esc_html(implode(', ', $grant['abilities'])) .
            '</code>';
    }

    private static function target(array $request): int
    {
        $raw = $request['target'] ?? null;
        $target = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (
            !$target
            || (string) $target !== $raw
            || !in_array($request['mode'] ?? null, ['one', 'all'], true)
        ) {
            wp_die(esc_html__('Invalid approval selection.', 'on-my-behalf-mcp-access'), '', [
                'response' => 400,
            ]);
        }
        if (!UserRevocations::canInspect($target)) {
            wp_die(esc_html__('You cannot manage approvals for this user.', 'on-my-behalf-mcp-access'), '', [
                'response' => 403,
            ]);
        }
        return $target;
    }

    public function review(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
            wp_die(esc_html__('Review requires a GET request.', 'on-my-behalf-mcp-access'), '', [
                'response' => 405,
            ]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection, restricted to the authorized target below.
        $query = wp_unslash($_GET);
        $target = self::target($query);
        try {
            $grants = UserRevocations::inspect($target);
        } catch (Throwable) {
            wp_die(esc_html__('Application approvals could not be read.', 'on-my-behalf-mcp-access'), '', [
                'response' => 503,
            ]);
        }
        $mode = $query['mode'];
        if ($mode === 'one') {
            $grants = array_filter(
                $grants,
                static fn(array $grant): bool => $grant['id'] === ($query['selection'] ?? null),
            );
        }
        if (!$grants) {
            wp_die(
                esc_html__('This selection is unavailable. Reload the user profile.', 'on-my-behalf-mcp-access'),
                '',
                ['response' => 409],
            );
        }
        $selection = UserRevocations::snapshot($grants);
        if ($mode === 'one') {
            $selection = $query['selection'];
        }
        ob_start();
        echo '<h1>' . esc_html__('Revoke application approvals?', 'on-my-behalf-mcp-access') . '</h1>';
        echo '<p>' .
            esc_html(
                sprintf(
                    /* translators: 1: number of approvals, 2: account name, 3: native user ID. */
                    __('Selected approvals: %1$d for %2$s (user %3$d).', 'on-my-behalf-mcp-access'),
                    count($grants),
                    get_userdata($target)->display_name,
                    $target,
                ),
            ) .
            '</p><ul>';
        foreach ($grants as $grant) {
            echo '<li>';
            self::details($grant);
            echo '</li>';
        }
        echo '</ul><p>' .
            esc_html__('Revocation stops future use and refresh of these approvals.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__('Work already running may finish.', 'on-my-behalf-mcp-access') . ' ' .
            esc_html__('The user can approve a new connection later.', 'on-my-behalf-mcp-access') .
            '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        foreach (
            [
                'action' => self::REVOKE,
                'target' => $target,
                'mode' => $mode,
                'selection' => $selection,
            ] as $key => $value
        ) {
            echo '<input type="hidden" name="' .
                esc_attr($key) .
                '" value="' .
                esc_attr((string) $value) .
                '">';
        }
        wp_nonce_field(self::REVOKE . "_{$target}_{$mode}_{$selection}", '_wpnonce', false);
        echo '<button type="submit" name="confirm" value="1">' .
            esc_html__('Confirm revocation', 'on-my-behalf-mcp-access') .
            '</button></form>';
        echo '<p><a href="' .
            esc_url(get_edit_user_link($target) . '#mcp-approvals') .
            '">' .
            esc_html__('Cancel', 'on-my-behalf-mcp-access') .
            '</a></p>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Native confirmation document assembled with context-escaped fields above.
        wp_die(ob_get_clean(), esc_html__('Review approvals', 'on-my-behalf-mcp-access'), [
            'response' => 200,
        ]);
    }

    public function revoke(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html__('Revocation requires a POST request.', 'on-my-behalf-mcp-access'), '', [
                'response' => 405,
            ]);
        }
        $post = wp_unslash($_POST);
        $target = self::target($post);
        $mode = $post['mode'];
        $selection = $post['selection'] ?? null;
        if (
            ($post['action'] ?? null) !== self::REVOKE
            || ($post['confirm'] ?? null) !== '1'
            || !is_string($selection)
            || $selection === ''
            || strlen($selection) > 128
        ) {
            wp_die(esc_html__('Invalid approval selection.', 'on-my-behalf-mcp-access'), '', [
                'response' => 400,
            ]);
        }
        if ($mode === 'all' && !preg_match('/^[a-f0-9]{64}$/D', $selection)) {
            wp_die(esc_html__('Invalid approval selection.', 'on-my-behalf-mcp-access'), '', [
                'response' => 400,
            ]);
        }
        $rawNonce = $post['_wpnonce'] ?? null;
        $nonce = is_string($rawNonce) ? sanitize_text_field($rawNonce) : '';
        if ($nonce !== $rawNonce || !wp_verify_nonce($nonce, self::REVOKE . "_{$target}_{$mode}_{$selection}")) {
            wp_die(esc_html__('Review the selection again before revoking.', 'on-my-behalf-mcp-access'), '', [
                'response' => 403,
            ]);
        }
        try {
            UserRevocations::revoke($target, $mode, $selection);
        } catch (DomainException $error) {
            wp_die(
                esc_html__(
                    'The selection or your authority changed. Reload the user profile.',
                    'on-my-behalf-mcp-access',
                ),
                '',
                ['response' => (int) $error->getCode()],
            );
        } catch (Throwable) {
            wp_die(
                esc_html__(
                    'Revocation could not be confirmed. Reload and inspect current access before trying again.',
                    'on-my-behalf-mcp-access',
                ),
                '',
                ['response' => 503],
            );
        }
        wp_safe_redirect(
            add_query_arg('mcp_revoked', '1', get_edit_user_link($target)) . '#mcp-approvals',
            303,
        );
        exit;
    }
}
