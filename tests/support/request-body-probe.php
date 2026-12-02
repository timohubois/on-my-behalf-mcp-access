<?php

/** Observe if OAuth handlers touch a request body they should reject without reading. */

declare(strict_types=1);

namespace OnMyBehalf\Tests;

use RuntimeException;
use WP_REST_Request;

require_once __DIR__ . '/wordpress-source.php';
require_once wordpressSourceRoot() . '/wp-includes/rest-api/class-wp-rest-request.php';

final class RequestBodyProbe extends WP_REST_Request
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Override the native request body accessor.
    public function get_body_params(): never
    {
        $this->unexpectedRead();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Override the native request body accessor.
    public function get_body(): never
    {
        $this->unexpectedRead();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Override the native request body accessor.
    public function get_json_params(): never
    {
        $this->unexpectedRead();
    }

    private function unexpectedRead(): never
    {
        $GLOBALS['rest_body_reads'] = ($GLOBALS['rest_body_reads'] ?? 0) + 1;
        throw new RuntimeException('Rejected request read body.');
    }
}
