<?php

/** Native per-view column ownership and personal page-size validation. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use WP_Screen;

defined('ABSPATH') || exit;

final class ScreenOptions
{
    /** Core keeps one complete hidden-column array per screen; these views have different headers. */
    public static function setView(string $view): void
    {
        $screen = get_current_screen();
        if (
            !$screen
            || !in_array(
                $screen->base,
                ['profile_page_on-my-behalf-access', 'users_page_on-my-behalf-access'],
                true,
            )
        ) {
            return;
        }
        // Retain the native base, parentage and hook suffix for Applications.
        $screen->id = $screen->base;
        if (in_array($view, ['abilities', 'actions'], true)) {
            $screen->id .= '-' . $view;
        }
        if ($view === 'abilities' && current_user_can('manage_options')) {
            add_filter(
                'default_hidden_columns',
                static fn(array $columns, WP_Screen $current): array => $current === $screen
                    ? array_merge($columns, ['required-capabilities'])
                    : $columns,
                10,
                2,
            );
        }
    }

    public function perPage(mixed $status, string $option, mixed $value): int|false
    {
        if (
            !in_array(
                $option,
                [
                    'on_my_behalf_actions_per_page',
                    'on_my_behalf_approvals_per_page',
                    'on_my_behalf_applications_per_page',
                ],
                true,
            )
        ) {
            return false;
        }
        if (!is_string($value) && !is_int($value)) {
            return false;
        }
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
    }
}
