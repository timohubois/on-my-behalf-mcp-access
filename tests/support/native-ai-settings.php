<?php

/** Use the same settings controller as WordPress AI's Tools → MCP Access screen. */

declare(strict_types=1);

namespace OnMyBehalf\Tests;

use WP_REST_Request;

require_once __DIR__ . '/native-fixture.php';
require_once __DIR__ . '/assertions.php';

function aiSettings(?array $overrides = null): array
{
    $request = new WP_REST_Request($overrides === null ? 'GET' : 'POST', '/ai/v1/mcp/settings');
    if ($overrides !== null) {
        $request->set_body_params(['overrides' => $overrides]);
    }
    $response = rest_do_request($request);
    if ($response->get_status() !== 200) {
        fail('The WordPress AI settings controller must accept the fixture administrator request.');
    }
    return array_column($response->get_data()['abilities'], null, 'name');
}
