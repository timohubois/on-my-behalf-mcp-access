<?php

/** Native draft previews across separate HTTP requests on an explicitly owned disposable frontend. */

use OnMyBehalf\Features\DraftPreviews;
use OnMyBehalf\OAuth\Grant;
use OnMyBehalf\OAuth\Runtime;
use OnMyBehalf\OAuth\Server;
use OnMyBehalf\OAuth\Store;
use OnMyBehalf\OAuth\UserRevocations;
use OnMyBehalf\Utils\PreviewLinks;

use function OnMyBehalf\Tests\aiSettings;

$ownedRoot = require __DIR__ . '/../support/native-fixture.php';
require_once __DIR__ . '/../support/native-ai-settings.php';
if (!defined('WP_CLI') || !WP_CLI || !current_user_can('manage_options')) {
    throw new RuntimeException('Owned development fixture and administrator required.');
}
$count = 0;
require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions($count);
$actor = get_current_user_id();
$bearer = getenv('ON_MY_BEHALF_OWNED_TOKEN');
$grant_id = getenv('ON_MY_BEHALF_TEST_PREVIEW_APPROVAL');
$assert(
    is_string($bearer)
        && $bearer !== ''
        && is_string($grant_id)
        && preg_match('/^[a-f0-9]{48}$/D', $grant_id),
    'Select a newly enrolled, deliberately revocable preview approval and its fresh fixture bearer.',
);
$store = new Store();
$grant = $store->get('grant', $grant_id);
$assert(
    is_array($grant)
        && Grant::isLive($grant)
        && $grant['id'] === $grant_id
        && $grant['resource'] === Server::resource()
        && in_array(PreviewLinks::ABILITY, $grant['abilities'], true),
    'Approval belongs to this fixture resource and already allows preview.',
);
$approver = get_userdata($grant['user_id']);
$assert(
    $approver instanceof WP_User && $approver->ID !== $actor && $approver->roles === ['editor'],
    'Select an owned editor distinct from the test administrator.',
);
$approval_edited = false;
$role_edited = false;
$set_preview = static function (bool $allowed) use ($store, $grant): void {
    // Controlled fixture change to only the elected approval; revocation below uses the real operation.
    $store->transaction(static function () use ($store, $grant, $allowed): void {
        $current = $store->get('grant', $grant['id']);
        if (
            !$current
            || !Grant::isLive($current)
            || $current['id'] !== $grant['id']
            || $current['user_id'] !== $grant['user_id']
            || $current['client_id'] !== $grant['client_id']
            || $current['resource'] !== $grant['resource']
        ) {
            throw new RuntimeException('Refusing to edit a missing or changed fixture approval.');
        }
        $current['abilities'] = $allowed
            ? $grant['abilities']
            : array_values(array_diff($current['abilities'], [PreviewLinks::ABILITY]));
        $store->put('grant', $grant['id'], $current, $current['expires']);
    });
};
$ids = [];
$users = [];
$terms = [];
$run = wp_generate_uuid4();
$marker = 'Owned saved preview ' . $run;
$stale = 'Owned stale revision ' . $run;
$mu_root = realpath(WPMU_PLUGIN_DIR);
$assert(
    is_string($mu_root) && str_starts_with($mu_root . '/', $ownedRoot . '/sites/'),
    'MU instrumentation directory must physically belong to the selected fixture.',
);
$mu = $mu_root . '/owned-preview-' . $run . '.php';
$probe_prefix = $ownedRoot . '/preview-' . $run . '-';
$assert(!file_exists($mu) && !is_link($mu), 'Never replace an existing MU plugin.');
$assert(
    !post_type_exists('mcp_review_case') && !post_type_exists('mcp_review_hidden'),
    'Custom fixture types must be unused.',
);
$create = wp_get_ability(PreviewLinks::ABILITY);
$assert($create instanceof WP_Ability, 'Preview creation is natively registered.');
$mcp = static fn (array $message, array $headers = []) => wp_remote_post(Server::resource(), [
    'headers' => $headers + [
        'Authorization' => 'Bearer ' . $bearer,
        'Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2025-11-25',
    ],
    'body' => wp_json_encode(['jsonrpc' => '2.0'] + $message, JSON_THROW_ON_ERROR),
    'redirection' => 0,
    'timeout' => 20,
]);
$initialize = $mcp([
    'id' => 0,
    'method' => 'initialize',
    'params' => [
        'protocolVersion' => '2025-11-25',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'Disposable preview integration', 'version' => '1.0.0'],
    ],
]);
$session = wp_remote_retrieve_header($initialize, 'mcp-session-id');
$assert(
    wp_remote_retrieve_response_code($initialize) === 200 && is_string($session) && $session !== '',
    'The official Adapter opens an MCP session for the fixture approval.',
);
$sessionHeaders = ['Mcp-Session-Id' => $session];
$initialized = $mcp(['method' => 'notifications/initialized'], $sessionHeaders);
$assert(wp_remote_retrieve_response_code($initialized) === 202, 'The fixture session is initialized.');
$issue = static function (array $input) use ($mcp, $sessionHeaders, $assert): ?array {
    $response = $mcp([
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'on-my-behalf-create-preview-link', 'arguments' => (object) $input],
    ], $sessionHeaders);
    $status = is_wp_error($response) ? $response->get_error_code() : wp_remote_retrieve_response_code($response);
    $assert($status === 200, 'Fixture bearer and MCP transport remain available; received ' . $status . '.');
    $data = json_decode(wp_remote_retrieve_body($response), true, 512, JSON_THROW_ON_ERROR);
    $result = $data['result']['structuredContent'] ?? null;
    return is_array($result) && is_string($result['preview_url'] ?? null) ? $result : null;
};
$owned_post = static function ($type, $status, $title, $content = '') use (&$ids, $assert): int {
    $id = wp_insert_post(
        ['post_type' => $type, 'post_status' => $status, 'post_title' => $title, 'post_content' => $content],
        true,
    );
    $assert(is_int($id) && $id > 0, 'Fresh owned post created.');
    $ids[] = $id;
    return $id;
};
$fetch = static fn($url, $method = 'GET', $cookies = []) => wp_remote_request($url, [
    'method' => $method,
    'cookies' => $cookies,
    'redirection' => 0,
    'timeout' => 20,
]);
$denied = static function ($response) use ($assert, $marker): void {
    $assert(
        !is_wp_error($response) && 404 === wp_remote_retrieve_response_code($response),
        'Invalid frontend authority is denied.',
    );
    $assert(
        !str_contains(wp_remote_retrieve_body($response), $marker),
        'Denial reveals no saved draft content.',
    );
    $assert(
        str_contains(wp_remote_retrieve_header($response, 'cache-control'), 'no-store'),
        'Denied response is not cacheable.',
    );
    $assert(
        'no-referrer' === wp_remote_retrieve_header($response, 'referrer-policy'),
        'Denied response leaks no referrer.',
    );
    $assert(
        str_contains(wp_remote_retrieve_header($response, 'x-robots-tag'), 'noindex'),
        'Denied response is noindex.',
    );
};
$probe_request = static function ($url, $cookies = []) use ($fetch, $assert, $probe_prefix): array {
    $request_id = wp_generate_uuid4();
    $probe = $probe_prefix . $request_id . '.json';
    $assert(!file_exists($probe) && !is_link($probe), 'Request evidence path must be unused.');
    try {
        $response = $fetch(add_query_arg('owned_preview_probe', $request_id, $url), 'GET', $cookies);
        $assert(
            !is_wp_error($response) && 200 === wp_remote_retrieve_response_code($response),
            'Instrumented native frontend request succeeds.',
        );
        $assert(is_file($probe) && !is_link($probe), 'This request must produce fresh native evidence.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read an owned fixture file without the WordPress filesystem transport.
        $data = json_decode(file_get_contents($probe), true, 512, JSON_THROW_ON_ERROR);
        $assert(
            is_array($data) && ($data['request_id'] ?? null) === $request_id,
            'Evidence belongs to this exact request.',
        );
        return [$response, $data];
    } finally {
        if (is_file($probe) && !is_link($probe)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Manage the test’s exclusive probe file on the owned fixture.
            unlink($probe);
        }
    }
};
$die_handler = static fn() => static function (): never {
    throw new RuntimeException('owned-preview-denied');
};
$mu_created = false;
try {
    $id = $owned_post('page', 'draft', 'Owned preview draft ' . $run, '<p>' . $marker . '</p>');
    $other = $owned_post('page', 'draft', 'Owned unrelated draft ' . $run);
    $public = $owned_post('post', 'publish', 'Owned public preview ' . $run, '<p>Public feed fixture</p>');
    if (function_exists('acf_get_field') && acf_get_field('field_pageComponents_pageComponents')) {
        update_field(
            'field_pageComponents_pageComponents',
            [
                [
                    'acf_fc_layout' => 'blockWysiwyg',
                    'field_pageComponents_pageComponents_blockWysiwyg_contentHtml' =>
                        '<p>' . $marker . '</p>',
                ],
            ],
            $id,
        );
        wp_update_post(['ID' => $id, 'post_status' => 'draft']);
        $revision = acf_get_post_latest_revision($id);
        $assert(
            $revision instanceof WP_Post,
            'Flynt revision exists for the divergent saved-value regression.',
        );
        update_field(
            'field_pageComponents_pageComponents',
            [
                [
                    'acf_fc_layout' => 'blockWysiwyg',
                    'field_pageComponents_pageComponents_blockWysiwyg_contentHtml' => '<p>' . $stale . '</p>',
                ],
            ],
            $revision->ID,
        );
    }
    // One per-run native probe, with an exclusive per-request evidence file. No stale-file fallback.
    $script = <<<'PHP'
    <?php
    if (realpath(ABSPATH) !== __ABSPATH__) { return; }
    add_action('init', static function () {
        register_post_type('mcp_review_case', [
            'public' => true,
            'show_ui' => false,
            'supports' => ['title', 'editor'],
        ]);
        register_post_type('mcp_review_hidden', ['public' => false, 'show_ui' => true]);
    });
    add_filter('query', static function ($sql) {
        if (
            str_starts_with($sql, 'SELECT kind, id, data, expires FROM `')
            && str_contains($sql, 'on_my_behalf_oauth`')
        ) {
            $GLOBALS['owned_preview_probe']['approval_reads'] =
                ($GLOBALS['owned_preview_probe']['approval_reads'] ?? 0) + 1;
        }
        return $sql;
    });
    add_action('wp_loaded', static function () {
        add_filter('posts_results', static function ($posts, $query) {
            if ($query->is_main_query() && (int) ($_GET['on_my_behalf_preview_id'] ?? 0) === __ID__) {
                $cached = wp_cache_get(__ID__, 'posts');
                $GLOBALS['owned_preview_probe']['before_visibility'] = [get_post(__ID__)->post_status,
                    $cached->post_status ?? null, $posts[0]->post_status ?? null, get_current_user_id()];
            }
            return $posts;
        }, PHP_INT_MAX, 2);
        add_filter('the_posts', static function ($posts, $query) {
            if ($query->is_main_query() && (int) ($_GET['on_my_behalf_preview_id'] ?? 0) === __ID__) {
                $cached = wp_cache_get(__ID__, 'posts');
                $GLOBALS['owned_preview_probe']['after_visibility'] = [get_post(__ID__)->post_status,
                    $cached->post_status ?? null, $posts[0]->post_status ?? null, get_current_user_id()];
            }
            return $posts;
        }, PHP_INT_MAX, 2);
    });
    add_action('template_redirect', static function () {
        $request_id = $_GET['owned_preview_probe'] ?? null;
        if (!is_string($request_id) || !preg_match('/^[a-f0-9-]{36}$/D', $request_id)) { return; }
        $data = $GLOBALS['owned_preview_probe'] ?? [];
        $data['request_id'] = $request_id;
        foreach ([__ID__, __OTHER__] as $secondary_id) {
            $secondary = new WP_Query(['page_id' => $secondary_id]);
            $data['secondary_ids'][] = wp_list_pluck($secondary->posts, 'ID');
        }
        $data['native_status'] = get_post(__ID__)->post_status;
        $data['cached_status'] = wp_cache_get(__ID__, 'posts')->post_status ?? null;
        $data['queried_status'] = get_queried_object()->post_status ?? null;
        $data['user_id'] = get_current_user_id();
        $data['revision_context'] = is_preview();
        $file = fopen(__PREFIX__ . $request_id . '.json', 'x');
        if (false === $file) { throw new RuntimeException('Refusing to replace preview evidence.'); }
        try { fwrite($file, wp_json_encode($data)); } finally { fclose($file); }
    }, 5);
    PHP;
    $script = str_replace(
        ['__ABSPATH__', '__ID__', '__OTHER__', '__PREFIX__'],
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quote literals in the generated local fixture script.
        [var_export(realpath(ABSPATH), true), $id, $other, var_export($probe_prefix, true)],
        $script,
    );
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Manage the test’s exclusive probe file on the owned fixture.
    $file = fopen($mu, 'x');
    $assert(false !== $file, 'Create only a new owned MU probe.');
    $mu_created = true;
    try {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write the owned fixture probe through its exclusive file handle.
        $assert(strlen($script) === fwrite($file, $script), 'Complete native probe installed.');
    } finally {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusive fixture file handle.
        fclose($file);
    }

    $before = get_post($id)->to_array();
    $meta = get_post_meta($id);
    $assert(
        404 === wp_remote_retrieve_response_code($fetch(add_query_arg('page_id', $id, home_url('/')))),
        'Unshared singular draft is not public.',
    );
    $assert(
        is_wp_error($create->execute(['post_id' => $id])),
        'Direct native calls cannot issue public links.',
    );
    $stored = $store->retainedRows();
    $options = static fn() => $GLOBALS['wpdb']->get_results(
        $GLOBALS['wpdb']->prepare(
            'SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s ORDER BY option_name',
            $GLOBALS['wpdb']->options,
            '%' . $GLOBALS['wpdb']->esc_like('on_my_behalf') . '%',
        ),
        ARRAY_A,
    );
    $before_options = $options();
    $earliest = time() + HOUR_IN_SECONDS;
    $link = $issue(['post_id' => $id]);
    $assert(
        is_array($link)
            && json_decode(wp_json_encode($before, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR) ===
                $link['post'],
        'Creation returns the complete unchanged native draft across MCP serialization.',
    );
    $assert(
        ['post', 'preview_url', 'notes'] === array_keys($link),
        'Keep native post and preview metadata separate.',
    );
    parse_str(wp_parse_url($link['preview_url'], PHP_URL_QUERY), $params);
    $assert(($params['preview'] ?? null) === 'true', 'The share link retains the native preview URL parameter.');
    $token = $params['on_my_behalf_preview_token'];
    [, $deadline, $approval, $signature] = explode('.', $token);
    $assert(
        hex2bin($approval) === $grant_id
            && (int) $deadline >= $earliest
            && (int) $deadline <= time() + HOUR_IN_SECONDS,
        'The actual bearer issued exactly a one-hour link for the elected fixture approval.',
    );
    $resolved = PreviewLinks::resolve($id, $token);
    $assert(
        $resolved !== null && $resolved['post']->ID === $id && !$resolved['expired'],
        'The independently opened link resolves the correct post.',
    );
    [$response, $data] = $probe_request($link['preview_url']);
    $assert(
        str_contains(wp_remote_retrieve_body($response), $marker)
            && !str_contains(wp_remote_retrieve_body($response), $stale),
        'Anonymous native theme renders the saved draft, not a divergent ACF revision.',
    );
    $assert(
        ['draft', 'draft', 'publish', 0] === $data['before_visibility'],
        'Only a detached query result crosses the native visibility gate.',
    );
    $assert(
        ['draft', 'draft', 'draft', 0] === $data['after_visibility'],
        'Native/cache draft status and anonymous identity stay intact.',
    );
    $assert(
        'draft' === $data['native_status'] && [[], []] === $data['secondary_ids'],
        'Separate native queries for this and another draft gain no access.',
    );
    $assert(2 === $data['approval_reads'], 'Authorization reads the exact grant and client once each.');
    $assert(
        '' === wp_remote_retrieve_header($response, 'set-cookie')
            && '' === wp_remote_retrieve_header($response, 'location'),
        'No exchange cookie or redirect.',
    );
    $assert(
        str_contains(wp_remote_retrieve_header($response, 'cache-control'), 'no-store'),
        'Successful preview is not cacheable.',
    );
    $assert(
        'no-referrer' === wp_remote_retrieve_header($response, 'referrer-policy'),
        'Successful preview leaks no referrer.',
    );
    $assert(
        str_contains(wp_remote_retrieve_header($response, 'x-robots-tag'), 'noindex'),
        'Successful preview is noindex.',
    );
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($link['preview_url'], 'HEAD')),
        'HEAD is supported.',
    );
    $setup_marker = $store->readKeyOption(Runtime::SETUP_OPTION);
    $assert(Runtime::isPublished($setup_marker), 'Fixture starts with published setup.');
    $reset_gate = 'resetting:1:' . bin2hex(random_bytes(32));
    $change_setup_marker = static function (string $expected, string $next) use ($store): bool {
        return $store->transaction(
            static fn() => $store->changeKeyOption(Runtime::SETUP_OPTION, $expected, $next),
        );
    };
    // Persist only the gate to model a reset interrupted before the grant revocation transaction.
    $assert($change_setup_marker($setup_marker, $reset_gate), 'Fixture closes the published setup gate.');
    try {
        $assert($store->get('grant', $grant_id) === $grant, 'The fixture approval is still unchanged.');
        $denied($fetch($link['preview_url']));
    } finally {
        $assert($change_setup_marker($reset_gate, $setup_marker), 'Restore the test fixture marker.');
    }
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($link['preview_url'])),
        'The fixture link still works when the original published marker is restored.',
    );

    $moderation_url = add_query_arg(
        ['unapproved' => '1', 'moderation-hash' => 'owned-preview-cache-case'],
        $link['preview_url'],
    );
    foreach (['GET', 'HEAD'] as $method) {
        $moderation_response = $fetch($moderation_url, $method);
        $assert(
            !is_wp_error($moderation_response)
                && 200 === wp_remote_retrieve_response_code($moderation_response),
            'A valid preview survives the native anonymous comment-moderation header branch.',
        );
        $cache = wp_remote_retrieve_header($moderation_response, 'cache-control');
        $assert(
            str_contains($cache, 'no-store') && str_contains($cache, 'private'),
            'Final core headers cannot replace the preview privacy and no-store policy.',
        );
        $expires = strtotime(wp_remote_retrieve_header($moderation_response, 'expires'));
        $assert(
            false !== $expires && $expires < time(),
            'The native moderation branch cannot leave a future preview expiry.',
        );
        $assert(
            'no-referrer' === wp_remote_retrieve_header($moderation_response, 'referrer-policy'),
            'The final preview header boundary retains no-referrer.',
        );
    }
    $assert(
        200 ===
            wp_remote_retrieve_response_code(
                $fetch(
                    add_query_arg(['utm_source' => 'review', 'review_note' => 'human'], $link['preview_url']),
                ),
            ),
        'Unrelated query parameters do not block preview access.',
    );

    $bad = substr($token, 0, -1) . (str_ends_with($token, '0') ? '1' : '0');
    $expired_at = time() - 1;
    $expired_payload = serialize([
        get_current_blog_id(),
        get_option('home'),
        Server::resource(),
        $id,
        $approval,
        $expired_at,
    ]);
    $key = hash_hkdf('sha256', AUTH_KEY, 32, 'on-my-behalf-preview/v1', AUTH_SALT);
    $expired = 'v1.' . $expired_at . '.' . $approval . '.' . hash_hmac('sha256', $expired_payload, $key);
    $legacy = hash_hmac(
        'sha256',
        'on-my-behalf-preview|' . get_current_blog_id() . '|' . $id,
        wp_salt('auth'),
    );
    foreach (
        [
            '',
            'bad',
            $bad,
            $legacy,
            strtoupper($token),
            substr($token, 1),
            $token . '0',
            [$token],
            'v1.' . $deadline . '.00.' . $signature,
        ] as $value
    ) {
        $denied($fetch(add_query_arg('on_my_behalf_preview_token', $value, $link['preview_url'])));
    }
    $expired_url = add_query_arg('on_my_behalf_preview_token', $expired, $link['preview_url']);
    $expired_response = $fetch($expired_url);
    $expired_body = html_entity_decode(wp_remote_retrieve_body($expired_response));
    $assert(
        410 === wp_remote_retrieve_response_code($expired_response) && !str_contains($expired_body, $marker),
        'An expired link does not render for an anonymous visitor.',
    );
    $assert(
        str_contains($expired_body, wp_login_url($expired_url))
            && str_contains($expired_body, 'Sign in to WordPress'),
        'The expired page uses native login with a return to the same draft preview.',
    );
    $assert(
        str_contains(wp_remote_retrieve_header($expired_response, 'cache-control'), 'no-store')
            && 'no-referrer' === wp_remote_retrieve_header($expired_response, 'referrer-policy'),
        'The expiry page is private and does not send its referrer.',
    );
    foreach (
        ['', '0', '-1', '+' . $id, '0' . $id, $id . '.0', 'not-a-post', str_repeat('9', 100), [$id], $other] as $value
    ) {
        $denied($fetch(add_query_arg('on_my_behalf_preview_id', $value, $link['preview_url'])));
    }
    foreach ([$token . "\n", "\t" . $token, $token . "\0", str_repeat('a', 10000)] as $value) {
        $assert(
            PreviewLinks::resolve($id, $value) === null,
            'Raw malformed signatures cannot be normalized into authority.',
        );
    }
    $assert(PreviewLinks::resolve(0, $token) === null, 'Zero cannot fall back to a global post.');
    foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        $denied($fetch($link['preview_url'], $method));
    }
    $denied($fetch(remove_query_arg('preview', $link['preview_url'])));
    $denied($fetch(add_query_arg('preview', 'false', $link['preview_url'])));
    $denied($fetch(add_query_arg('preview', ['true'], $link['preview_url'])));
    $denied($fetch(remove_query_arg('on_my_behalf_preview_token', $link['preview_url'])));
    $denied($fetch(add_query_arg('on_my_behalf_preview_id', $id, home_url('/'))));
    foreach (
        [
            's' => 'owned',
            'rest_route' => '/wp/v2/pages/' . $id,
            'feed' => 'rss2',
            'embed' => 'true',
            'page_id' => $other,
        ] as $key => $value
    ) {
        $denied($fetch(add_query_arg($key, $value, $link['preview_url'])));
    }
    $route = add_query_arg(
        ['on_my_behalf_preview_id' => $id, 'on_my_behalf_preview_token' => $token],
        rest_url('wp/v2/pages/' . $id),
    );
    $denied($fetch($route));
    $admin = $fetch(
        add_query_arg(
            [
                'post' => $id,
                'action' => 'edit',
                'on_my_behalf_preview_id' => $id,
                'on_my_behalf_preview_token' => $token,
            ],
            admin_url('post.php'),
        ),
    );
    $assert(
        !is_wp_error($admin) && in_array(wp_remote_retrieve_response_code($admin), [302, 401, 403], true),
        'Token grants no native admin login.',
    );
    $assert(
        !str_contains(wp_remote_retrieve_body($admin), $marker),
        'Admin denial reveals no draft content.',
    );
    $rest = $fetch(rest_url('wp/v2/pages/' . $id));
    $assert(
        !is_wp_error($rest) && in_array(wp_remote_retrieve_response_code($rest), [401, 403, 404], true),
        'Ordinary anonymous REST stays protected.',
    );
    foreach (
        [add_query_arg('s', 'Owned preview', home_url('/')), add_query_arg('feed', 'rss2', home_url('/'))] as $url
    ) {
        $ordinary = $fetch($url);
        $assert(
            !is_wp_error($ordinary) && 200 === wp_remote_retrieve_response_code($ordinary),
            'Ordinary search/feed succeeds before checking non-disclosure.',
        );
        $body = wp_remote_retrieve_body($ordinary);
        $assert(
            !str_contains($body, $marker)
                && !str_contains($body, 'Owned preview draft ' . $run)
                && !str_contains($body, 'Owned unrelated draft ' . $run),
            'Successful search/feed exposes neither owned draft.',
        );
    }
    $assert(
        200 === wp_remote_retrieve_response_code($fetch(get_permalink($public))),
        'Public content remains unaffected.',
    );
    foreach ([null, '1', 0, -1, true, [], ['ID' => $id]] as $value) {
        $assert($issue(['post_id' => $value]) === null, 'Malformed ability IDs are refused.');
    }
    $assert(
        $issue([]) === null && $issue(['post_id' => $id, 'unexpected' => true]) === null,
        'Missing IDs and unknown arguments are refused.',
    );

    $editor = wp_insert_user([
        'user_login' => 'owned_preview_' . $run,
        'user_pass' => wp_generate_password(32),
        'role' => 'editor',
    ]);
    $assert(is_int($editor) && $editor > 0, 'Owned editor created.');
    $users[] = $editor;
    $session = WP_Session_Tokens::get_instance($editor)->create(time() + 300);
    $cookie = new WP_Http_Cookie([
        'name' => LOGGED_IN_COOKIE,
        'value' => wp_generate_auth_cookie($editor, time() + 300, 'logged_in', $session),
    ]);
    [$response, $data] = $probe_request($link['preview_url'], [$cookie]);
    $assert(
        str_contains(wp_remote_retrieve_body($response), $marker)
            && !str_contains(wp_remote_retrieve_body($response), $stale),
        'Authenticated editor also receives the actual saved draft.',
    );
    $assert(
        $editor === $data['user_id']
            && 'draft' === $data['cached_status']
            && 'draft' === $data['queried_status'],
        'Authenticated identity and native/cached status are not impersonated.',
    );
    $assert(false === $data['revision_context'], 'Saved preview does not activate revision-preview context.');
    [$response, $expired_data] = $probe_request($expired_url, [$cookie]);
    // The request IDs were checked independently; only the native query state should match.
    unset($data['request_id'], $expired_data['request_id']);
    $assert(
        200 === wp_remote_retrieve_response_code($response)
            && str_contains(wp_remote_retrieve_body($response), $marker)
            && !str_contains(wp_remote_retrieve_body($response), $stale)
            && $expired_data === $data,
        'A signed-in editor still sees the same saved preview at the expired URL through native permissions.',
    );
    [, $native] = $probe_request(get_preview_post_link($id, [], get_permalink($id)), [$cookie]);
    $assert(
        $editor === $native['user_id'] && $native['revision_context'] === true,
        'Native signed-in Preview still uses its own preview context without a share token.',
    );
    [$response, $data] = $probe_request($link['preview_url']);
    $assert(
        0 === $data['user_id'] && str_contains(wp_remote_retrieve_body($response), $marker),
        'A subsequent separate anonymous request remains anonymous.',
    );
    $assert(
        $before === get_post($id)->to_array()
            && $meta === get_post_meta($id)
            && $stored === $store->retainedRows()
            && $before_options === $options(),
        'Issuing and opening persisted no draft, metadata, approval, credential or plugin option changes.',
    );

    aiSettings([PreviewLinks::ABILITY => false]);
    try {
        $denied($fetch($link['preview_url']));
        $assert($issue(['post_id' => $id]) === null, 'Hiding preview in WordPress AI blocks new links.');
        $assert($store->get('grant', $grant_id) === $grant, 'Site exposure changes leave approval intact.');
    } finally {
        aiSettings([PreviewLinks::ABILITY => true]);
    }
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($link['preview_url']))
            && $issue(['post_id' => $id]) !== null,
        'Re-enabling preview restores the issued link and issuance on the same live approval.',
    );

    $experiment = 'wpai_feature_mcp-adapter_enabled';
    $enabled = get_option($experiment);
    $assert($enabled && update_option($experiment, '0'), 'Disable the WordPress AI MCP Access experiment.');
    try {
        $denied($fetch($link['preview_url']));
    } finally {
        $assert(update_option($experiment, $enabled), 'Restore the MCP Access experiment.');
    }
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($link['preview_url'])),
        'Restoring the experiment allows the same unexpired preview again.',
    );

    $role_edited = true;
    $approver->set_role('author');
    $assert(
        user_can($approver, 'read') && !user_can($approver, 'edit_post', $id),
        'Author stays eligible but cannot edit this draft page.',
    );
    $denied($fetch($link['preview_url']));
    $denied($fetch($link['preview_url'], 'GET', [$cookie]));
    $assert(
        $issue(['post_id' => $id]) === null,
        'Losing object permission also blocks renewal under the same bearer.',
    );
    $approver->set_role('editor');
    $role_edited = false;
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($link['preview_url'])),
        'Restoring object permission allows opens within the original expiry.',
    );

    $approval_edited = true;
    $set_preview(false);
    $denied($fetch($link['preview_url']));
    $assert($issue(['post_id' => $id]) === null, 'Disallowing preview also blocks renewal.');
    $set_preview(true);
    $approval_edited = false;
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($link['preview_url'])),
        'Reallowing on the same live approval can restore the original unexpired link.',
    );
    $renewed = $issue(['post_id' => $id]);
    $assert(
        is_array($renewed) && 200 === wp_remote_retrieve_response_code($fetch($renewed['preview_url'])),
        'The still-approved application can renew the link.',
    );

    register_post_type('mcp_review_case', [
        'public' => true,
        'show_ui' => false,
        'supports' => ['title', 'editor'],
    ]);
    $type_switch = $owned_post('page', 'draft', 'Owned preview type switch', '<p>' . $marker . '</p>');
    $type_link = $issue(['post_id' => $type_switch]);
    $assert(
        is_array($type_link) && 200 === wp_remote_retrieve_response_code($fetch($type_link['preview_url'])),
        'The draft page has a working share link before changing its type.',
    );
    parse_str(wp_parse_url($type_link['preview_url'], PHP_URL_QUERY), $type_params);
    $type_token = $type_params['on_my_behalf_preview_token'];
    try {
        $updated = wp_update_post(['ID' => $type_switch, 'post_type' => 'mcp_review_case'], true);
        $assert(
            $updated === $type_switch && 'mcp_review_case' === get_post_type($type_switch)
                && 'draft' === get_post_status($type_switch) && user_can($approver, 'edit_post', $type_switch),
            'The same saved draft is now a viewable custom type the approver can still edit.',
        );
        $assert($issue(['post_id' => $type_switch]) === null, 'Viewable custom types cannot be shared.');
        $assert(
            PreviewLinks::resolve($type_switch, $type_token) === null,
            'The existing valid signature cannot authorize an unsupported post type.',
        );
        $denied($fetch($type_link['preview_url']));
    } finally {
        $restored = wp_update_post(['ID' => $type_switch, 'post_type' => 'page'], true);
        $assert($restored === $type_switch && 'page' === get_post_type($type_switch), 'Restore the owned draft page.');
    }
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($type_link['preview_url'])),
        'Restoring the supported type restores access through the same link.',
    );
    register_post_type('mcp_review_hidden', ['public' => false, 'show_ui' => true]);
    $hidden = $owned_post('mcp_review_hidden', 'draft', 'Owned hidden type');
    $assert($issue(['post_id' => $hidden]) === null, 'Non-viewable UI type cannot be shared.');
    $term_post = $owned_post('post', 'draft', 'Owned term preview');
    $tag = wp_insert_term('Owned preview tag ' . $run, 'post_tag');
    $assert(!is_wp_error($tag), 'Owned term created.');
    $terms[] = (int) $tag['term_id'];
    $term_link = $issue(['post_id' => $term_post]);
    $assert(is_array($term_link), 'Draft post can be shared.');
    wp_set_object_terms($term_post, $terms[0], 'post_tag');
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($term_link['preview_url'])),
        'Term assignment does not change the token.',
    );
    wp_remove_object_terms($term_post, $terms[0], 'post_tag');
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($term_link['preview_url'])),
        'Term removal does not change the token.',
    );

    $changed = 'Changed and saved ' . $run;
    wp_update_post([
        'ID' => $id,
        'post_title' => 'Renamed owned draft',
        'post_content' => '<p>' . $changed . '</p>',
    ]);
    if (function_exists('acf_get_field') && acf_get_field('field_pageComponents_pageComponents')) {
        update_field(
            'field_pageComponents_pageComponents',
            [
                [
                    'acf_fc_layout' => 'blockWysiwyg',
                    'field_pageComponents_pageComponents_blockWysiwyg_contentHtml' =>
                        '<p>' . $changed . '</p>',
                ],
            ],
            $id,
        );
    }
    $latest = $fetch($link['preview_url']);
    $assert(
        200 === wp_remote_retrieve_response_code($latest)
            && str_contains(wp_remote_retrieve_body($latest), $changed)
            && !str_contains(wp_remote_retrieve_body($latest), $marker),
        'The original URL shows newly saved content, not a stale snapshot.',
    );
    foreach (['publish', 'pending', 'private', 'trash'] as $status) {
        wp_update_post(['ID' => $id, 'post_status' => $status]);
        $denied($fetch($link['preview_url']));
        $assert($issue(['post_id' => $id]) === null, 'Issuance requires draft status.');
    }
    wp_update_post(['ID' => $id, 'post_status' => 'draft']);
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($link['preview_url'])),
        'Returning to draft restores the same link.',
    );

    // The late result hook must reject publication/deletion between query selection and rendering.
    $had_query = array_key_exists('wp_the_query', $GLOBALS);
    $original_query = $GLOBALS['wp_the_query'] ?? null;
    try {
        $reflection = new ReflectionClass(DraftPreviews::class);
        $feature = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('post_id')->setValue($feature, $id);
        $query = new WP_Query();
        $query->is_singular = true;
        $GLOBALS['wp_the_query'] = $query;
        $selected = get_post($id);
        $result = $feature->restoreNativeStatus([$selected], $query);
        $assert(
            $result[0] instanceof WP_Post && 'draft' === $result[0]->post_status,
            'Late boundary returns a real saved native draft.',
        );
        add_filter('wp_die_handler', $die_handler, PHP_INT_MAX);
        wp_update_post(['ID' => $id, 'post_status' => 'publish']);
        $was_denied = false;
        try {
            $feature->restoreNativeStatus([$selected], $query);
        } catch (RuntimeException $error) {
            $was_denied = 'owned-preview-denied' === $error->getMessage();
        }
        $assert($was_denied, 'Late publication is refused before theme rendering.');
        wp_delete_post($id, true);
        $was_denied = false;
        try {
            $feature->restoreNativeStatus([$selected], $query);
        } catch (RuntimeException $error) {
            $was_denied = 'owned-preview-denied' === $error->getMessage();
        }
        $assert($was_denied, 'Late deletion is refused instead of returning null to the theme.');
    } finally {
        remove_filter('wp_die_handler', $die_handler, PHP_INT_MAX);
        if ($had_query) {
            $GLOBALS['wp_the_query'] = $original_query;
        } else {
            unset($GLOBALS['wp_the_query']);
        }
    }
    $denied($fetch($link['preview_url']));
    $assert(
        200 === wp_remote_retrieve_response_code($fetch($term_link['preview_url'])),
        'The approval still works for a different owned saved draft.',
    );
    aiSettings([PreviewLinks::ABILITY => false]);
    try {
        UserRevocations::revoke($approver->ID, 'one', $grant_id);
    } finally {
        aiSettings([PreviewLinks::ABILITY => true]);
    }
    // Restoring site exposure cannot reactivate links from a revoked approval.
    $denied($fetch($term_link['preview_url']));
    $denied($fetch($type_link['preview_url']));
} finally {
    wp_set_current_user($actor);
    if ($role_edited) {
        $approver->set_role('editor');
    }
    if ($approval_edited) {
        $set_preview(true);
    }
    $store->close();
    remove_filter('wp_die_handler', $die_handler, PHP_INT_MAX);
    if ($mu_created && is_file($mu)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Manage the test’s exclusive probe file on the owned fixture.
        unlink($mu);
    }
    foreach ($ids as $id) {
        wp_delete_post($id, true);
    }
    foreach ($terms as $term) {
        wp_delete_term($term, 'post_tag');
    }
    unregister_post_type('mcp_review_case');
    unregister_post_type('mcp_review_hidden');
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($users as $user) {
        wp_delete_user($user);
    }
}
WP_CLI::success(sprintf('%d native draft-preview assertions passed; owned fixtures cleaned.', $count));
