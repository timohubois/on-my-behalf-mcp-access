<?php

/**
 * Registers component inspection, guidance and prompts for an initialized Flynt theme.
 */

declare(strict_types=1);

namespace OnMyBehalf\Integrations;

use OnMyBehalf\Abilities\Flynt\GetComponents;
use OnMyBehalf\Prompts\Flynt\ComposeContent\Prompt as ComposeContent;
use OnMyBehalf\Prompts\Flynt\EditContent\Prompt as EditContent;
use OnMyBehalf\Resources\Flynt\ContentGuide\ContentGuide;

defined('ABSPATH') || exit;

final class Flynt
{
    public function __construct()
    {
        add_action('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        add_action('wp_abilities_api_init', [$this, 'registerAbilities']);
    }

    public function registerCategory(): void
    {
        wp_register_ability_category('on-my-behalf-flynt', [
            'label' => __('Flynt', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Flynt components, content guidance and editorial workflows.',
                'on-my-behalf-mcp-access',
            ),
        ]);
    }

    public function registerAbilities(): void
    {
        if (!GetComponents::isAvailable()) {
            return;
        }

        new GetComponents();
        new ContentGuide();
        new EditContent();
        new ComposeContent();
    }
}
