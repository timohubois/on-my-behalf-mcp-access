<?php

/** Native action controls for explicit OAuth consent. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

defined('ABSPATH') || exit;

final class AbilitySelection
{
    /** @param array<string, \WP_Ability> $abilities Complete native choices, keyed by exact identity. */
    public static function sorted(array $abilities): array
    {
        uasort($abilities, static function (\WP_Ability $a, \WP_Ability $b): int {
            $order = strnatcasecmp($a->get_label(), $b->get_label());
            if ($order !== 0) {
                return $order;
            }
            return strcmp($a->get_name(), $b->get_name());
        });
        return $abilities;
    }

    /** Human-facing type labels shared by mixed catalogs and approval choices. */
    public static function typeLabel(\WP_Ability $ability): string
    {
        $labels = [
            'tool' => __('Tool', 'on-my-behalf-mcp-access'),
            'resource' => __('Resource', 'on-my-behalf-mcp-access'),
            'prompt' => __('Prompt', 'on-my-behalf-mcp-access'),
        ];
        return $labels[$ability->get_meta()['mcp']['type'] ?? 'tool'];
    }

    public static function enqueue(): void
    {
        $entry = dirname(__DIR__, 2) . '/on-my-behalf-mcp-access.php';
        wp_enqueue_style(
            'on-my-behalf-admin',
            plugins_url('assets/admin.css', $entry),
            ['common', 'forms', 'buttons', 'list-tables'],
            (string) filemtime(dirname($entry) . '/assets/admin.css'),
        );
        wp_enqueue_script(
            'on-my-behalf-admin',
            plugins_url('assets/admin.js', $entry),
            ['clipboard', 'wp-a11y', 'wp-i18n'],
            (string) filemtime(dirname($entry) . '/assets/admin.js'),
            ['in_footer' => true],
        );
        wp_set_script_translations('on-my-behalf-admin', 'on-my-behalf-mcp-access');
    }

    /** @param array<string, \WP_Ability> $abilities Original exposed native objects, restricted by the caller. */
    public static function render(array $abilities): void
    {
        $groups = [];
        foreach ($abilities as $id => $ability) {
            $groups[$ability->get_category()][$id] = $ability;
        }
        $searchId = wp_unique_id('on-my-behalf-action-search-');
        ?>
        <div class="on-my-behalf-actions" data-on-my-behalf-actions>
            <?php if ($groups !== []) : ?>
                <p hidden data-on-my-behalf-filter>
                    <label class="on-my-behalf-block-label" for="<?php echo esc_attr($searchId); ?>"><?php
                        esc_html_e('Filter abilities', 'on-my-behalf-mcp-access');
                    ?></label>
                    <input type="search" class="large-text" id="<?php echo esc_attr($searchId); ?>"
                        data-on-my-behalf-search autocomplete="off">
                </p>
                <p class="description" role="status" data-on-my-behalf-results></p>
            <?php endif; ?>
            <?php if ($groups === []) : ?>
                <p><?php esc_html_e('No abilities are available.', 'on-my-behalf-mcp-access'); ?></p>
            <?php endif; ?>
            <?php foreach ($groups as $category => $items) : ?>
                <?php $categoryLabel = wp_get_ability_category($category)?->get_label() ?? $category; ?>
                <section class="on-my-behalf-action-group" data-on-my-behalf-group>
                    <h3><?php echo esc_html($categoryLabel); ?></h3>
                    <?php foreach (self::sorted($items) as $id => $ability) : ?>
                        <?php
                        $descriptionId = wp_unique_id('on-my-behalf-action-description-');
                        $typeId = wp_unique_id('on-my-behalf-action-type-');
                        $choiceId = wp_unique_id('on-my-behalf-action-choice-');
                        $label = $ability->get_label();
                        $meta = $ability->get_meta();
                        $typeLabel = self::typeLabel($ability);
                        // Provider hints describe likely effects; they do not grant or restrict access.
                        if (($meta['mcp']['type'] ?? 'tool') === 'tool') {
                            $readOnly = $meta['annotations']['readonly'] ?? null;
                            if ($readOnly === true) {
                                $typeLabel = __('Read-only tool', 'on-my-behalf-mcp-access');
                            } elseif ($readOnly === false) {
                                $typeLabel = __('Tool: may change data', 'on-my-behalf-mcp-access');
                            }
                        }
                        ?>
                        <div class="on-my-behalf-action" data-on-my-behalf-action>
                            <input type="checkbox" id="<?php echo esc_attr($choiceId); ?>"
                                name="abilities[]" value="<?php echo esc_attr($id); ?>"
                                aria-describedby="<?php echo esc_attr($typeId . ' ' . $descriptionId); ?>"
                                data-on-my-behalf-choice>
                            <div data-on-my-behalf-choice-copy>
                                <label for="<?php echo esc_attr($choiceId); ?>"><strong><?php
                                    echo esc_html($label);
                                ?></strong></label>
                                <p class="description" id="<?php echo esc_attr($typeId); ?>"><?php
                                    echo esc_html($typeLabel);
                                ?></p>
                                <p id="<?php echo esc_attr($descriptionId); ?>"><?php
                                    echo esc_html($ability->get_description());
                                ?></p>
                                <p class="description"><span class="screen-reader-text"><?php
                                    esc_html_e('Technical ID:', 'on-my-behalf-mcp-access');
                                ?> </span><code><?php echo esc_html($id); ?></code></p>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        </div>
        <?php
    }
}
