<?php

/** Rejects ambiguous record IDs before WordPress coerces ability inputs. */

declare(strict_types=1);

namespace OnMyBehalf\Features;

use WP_Error;

defined('ABSPATH') || exit;

final class AbilitySelectors
{
    private const array FIELDS = [
        'on-my-behalf/create-preview-link' => ['post_id'],
        'on-my-behalf/get-post-lock' => ['post_id'],
        'on-my-behalf/set-post-lock' => ['post_id'],
        'on-my-behalf/get-post-revisions' => ['post_id'],
        'on-my-behalf/restore-post-revision' => ['post_id', 'revision_id'],
        'on-my-behalf/update-post' => ['post_id'],
        'on-my-behalf/trash-post' => ['post_id'],
        'on-my-behalf/untrash-post' => ['post_id'],
        'on-my-behalf/get-media' => ['id'],
        'on-my-behalf/update-media' => ['id', 'post'],
        'on-my-behalf/upload-media' => ['post'],
        'on-my-behalf/get-fields' => ['post_id'],
        'on-my-behalf/get-field-definition' => ['post_id'],
        'on-my-behalf/get-layout' => ['post_id'],
        'on-my-behalf/get-field' => ['post_id', 'revision_id'],
        'on-my-behalf/save-acf-fields' => ['post_id'],
    ];

    public function __construct()
    {
        add_filter('wp_ability_validate_input', [$this, 'validate'], 10, 3);
    }

    public function validate(mixed $valid, mixed $input, string $ability): mixed
    {
        if ($valid !== true || !isset(self::FIELDS[$ability])) {
            return $valid;
        }
        // Core accepts both array and object representations of the input object.
        $input = (array) $input;
        foreach (self::FIELDS[$ability] as $field) {
            if (array_key_exists($field, $input) && !self::isExactInteger($input[$field])) {
                return new WP_Error(
                    'on_my_behalf_invalid_record_id',
                    sprintf(
                        /* translators: %s: Ability parameter name. */
                        __(
                            'Use a whole integer in range for %s, without a decimal or exponent.',
                            'on-my-behalf-mcp-access',
                        ),
                        $field,
                    ),
                    ['status' => 400],
                );
            }
        }
        return $valid;
    }

    private static function isExactInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }
        // A decoded float may already have lost precision. Preserve only integers and plain decimal integer strings.
        if (!is_string($value)) {
            return false;
        }
        $digits = trim($value, " \t\r\n\v\f");
        // PHP promotes an out-of-range decimal integer string to float. Do not cast and saturate it to an ID.
        return preg_match('/\A[+-]?[0-9]+\z/', $digits) === 1 && is_int($digits + 0);
    }
}
