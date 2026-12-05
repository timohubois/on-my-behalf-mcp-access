<?php

/** Offers shortcuts over the existing consent choices without granting access. */

declare(strict_types=1);

namespace OnMyBehalf\Admin;

use WP_Ability;

defined('ABSPATH') || exit;

final class AbilityPresets
{
    private const array FLYNT_EDITING = [
        'on-my-behalf/get-posts',
        'on-my-behalf/create-post',
        'on-my-behalf/update-post',
        'on-my-behalf/get-post-lock',
        'on-my-behalf/set-post-lock',
        'on-my-behalf/get-post-revisions',
        'on-my-behalf/restore-post-revision',
        'on-my-behalf/create-preview-link',
        'on-my-behalf/search-media',
        'on-my-behalf/get-media',
        'on-my-behalf/upload-media',
        'on-my-behalf/update-media',
        'on-my-behalf/get-fields',
        'on-my-behalf/get-field-definition',
        'on-my-behalf/get-layout',
        'on-my-behalf/get-field',
        'on-my-behalf/save-acf-fields',
        'on-my-behalf/flynt-content-guide',
        'on-my-behalf/compose-flynt-content',
        'on-my-behalf/edit-flynt-content',
    ];

    /**
     * @param array<string, WP_Ability> $choices The abilities already offered to the signed-in user.
     * @return list<array{label: string, description: string, abilities: list<string>}>
     */
    public static function forChoices(array $choices): array
    {
        if ($choices === []) {
            return [];
        }

        $ids = array_keys($choices);
        $presets = [];
        if (isset($choices['on-my-behalf/flynt-content-guide'], $choices['on-my-behalf/save-acf-fields'])) {
            $presets['flynt-editing'] = [
                'label' => __('Flynt editing', 'on-my-behalf-mcp-access'),
                'description' => __(
                    'Add available abilities for content editing, media, revisions, and shareable draft previews.',
                    'on-my-behalf-mcp-access',
                ) . ' ' . __(
                    'This can change live content. Anyone with a valid preview link can view the draft.',
                    'on-my-behalf-mcp-access',
                ),
                'abilities' => array_values(array_intersect(self::FLYNT_EDITING, $ids)),
            ];
        }

        $presets['yolo'] = [
            'label' => __('YOLO', 'on-my-behalf-mcp-access'),
            'description' => __(
                'Select every ability offered here, including those from WordPress and other plugins.',
                'on-my-behalf-mcp-access',
            ) . ' ' . __(
                'This can expose private data, change live content or settings, and create shareable draft links.',
                'on-my-behalf-mcp-access',
            ),
            'abilities' => $ids,
        ];

        /**
         * Filters optional consent shortcuts, not available abilities or application approvals.
         *
         * @param array $presets    Presets keyed by `flynt-editing` (when available) and `yolo` by default.
         *                          Each entry has a label, description and explicit `abilities` IDs.
         * @param array $offeredIds Ability IDs offered on this consent screen for the current account.
         */
        return self::offeredPresets(apply_filters('OnMyBehalf/consentAbilityPresets', $presets, $ids), $choices);
    }

    /** @return list<array{label: string, description: string, abilities: list<string>}> */
    private static function offeredPresets(mixed $presets, array $choices): array
    {
        if (!is_array($presets)) {
            return [];
        }

        $offered = [];
        foreach ($presets as $preset) {
            if (!is_array($preset)) {
                continue;
            }
            $label = $preset['label'] ?? null;
            $description = $preset['description'] ?? null;
            $abilities = $preset['abilities'] ?? null;
            if (
                !is_string($label) || trim($label) === '' || !is_string($description) || trim($description) === ''
                || !is_array($abilities)
            ) {
                continue;
            }

            $ids = array_filter($abilities, static fn($id): bool => is_string($id) && isset($choices[$id]));
            if ($ids !== []) {
                $offered[] = [
                    'label' => trim($label),
                    'description' => trim($description),
                    'abilities' => array_values(array_unique($ids)),
                ];
            }
        }
        return $offered;
    }

    /** @param list<array{label: string, description: string, abilities: list<string>}> $presets */
    public static function render(array $presets): void
    {
        if ($presets === []) {
            return;
        }

        $descriptionId = wp_unique_id('on-my-behalf-preset-description-');
        ?>
        <div class="on-my-behalf-consent-preset" hidden data-on-my-behalf-preset>
            <?php if (count($presets) === 1) : ?>
                <?php $preset = $presets[0]; ?>
                <p id="<?php echo esc_attr($descriptionId); ?>"><?php echo esc_html($preset['description']); ?></p>
                <button type="button" class="button" aria-describedby="<?php echo esc_attr($descriptionId); ?>"
                    data-on-my-behalf-add-preset
                    data-abilities="<?php echo esc_attr(implode(' ', $preset['abilities'])); ?>">
                    <?php echo esc_html($preset['label']); ?>
                </button>
            <?php else : ?>
                <?php $selectId = wp_unique_id('on-my-behalf-preset-select-'); ?>
                <label for="<?php echo esc_attr($selectId); ?>" class="on-my-behalf-block-label"><?php
                    esc_html_e('Start from a preset', 'on-my-behalf-mcp-access');
                ?></label>
                <select id="<?php echo esc_attr($selectId); ?>" data-on-my-behalf-preset-select
                    aria-describedby="<?php echo esc_attr($descriptionId); ?>">
                    <option value=""><?php esc_html_e('Choose a preset', 'on-my-behalf-mcp-access'); ?></option>
                    <?php foreach ($presets as $index => $preset) : ?>
                        <option value="<?php echo esc_attr((string) $index); ?>"
                            data-abilities="<?php echo esc_attr(implode(' ', $preset['abilities'])); ?>"
                            data-description="<?php echo esc_attr($preset['description']); ?>">
                            <?php echo esc_html($preset['label']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p id="<?php echo esc_attr($descriptionId); ?>" data-on-my-behalf-preset-description role="status"></p>
                <button type="button" class="button" disabled data-on-my-behalf-add-preset
                    aria-describedby="<?php echo esc_attr($descriptionId); ?>">
                    <?php esc_html_e('Add abilities', 'on-my-behalf-mcp-access'); ?>
                </button>
                <p class="description">
                    <?php esc_html_e(
                        'A preset adds to your selection. You can change any choice before approving.',
                        'on-my-behalf-mcp-access',
                    ); ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }
}
