<?php

/** Encode controlled standalone fixture values without bootstrapping site options. */

declare(strict_types=1);

function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Invalid fixture data should fail at serialization, not be repaired.
    return json_encode($value, $flags | JSON_THROW_ON_ERROR, $depth);
}
