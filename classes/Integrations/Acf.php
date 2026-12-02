<?php

/**
 * Registers field discovery and editing only when ACF REST formatting is available.
 */

declare(strict_types=1);

namespace OnMyBehalf\Integrations;

use OnMyBehalf\Abilities\Acf\GetField;
use OnMyBehalf\Abilities\Acf\GetFieldDefinition;
use OnMyBehalf\Abilities\Acf\GetFields;
use OnMyBehalf\Abilities\Acf\GetLayout;
use OnMyBehalf\Abilities\Acf\SaveFields;

defined('ABSPATH') || exit;

final class Acf
{
    public function __construct()
    {
        add_action('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        add_action('wp_abilities_api_init', [$this, 'registerAbilities']);
    }

    public function registerCategory(): void
    {
        wp_register_ability_category('on-my-behalf-acf', [
            'label' => __('ACF', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Native ACF fields, layouts, values, and authorized content saving.',
                'on-my-behalf-mcp-access',
            ),
        ]);
    }

    public function registerAbilities(): void
    {
        if (!function_exists('acf_format_value_for_rest')) {
            return;
        }

        new GetFields();
        new GetLayout();
        new GetField();
        new GetFieldDefinition();
        new SaveFields();
    }
}
