<?php

/** Production profile/revocation paths against the standalone user, hook and SQL doubles. */

declare(strict_types=1);

require_once __DIR__ . '/../support/fail-on-diagnostics.php';
require __DIR__ . '/../support/admin-access-fixture.php';

use OnMyBehalf\Admin\UserApprovals;
use OnMyBehalf\Admin\McpAccess;
use OnMyBehalf\OAuth\Approvals;
use OnMyBehalf\OAuth\Store;
use OnMyBehalf\OAuth\UserRevocations;
use OnMyBehalf\Utils\UserAccess;

require_once __DIR__ . '/../support/assertions.php';
$assert = \OnMyBehalf\Tests\assertions();
$response = static function (callable $handler, int $status): string {
    try {
        $handler();
    } catch (AdminFailure $error) {
        if ($error->status !== $status) {
            throw $error;
        }
        return $error->getMessage();
    }
    throw new RuntimeException('Expected admin response.');
};
$checkFilter = true;
add_filter('OnMyBehalf/isMcpAccessAvailableForUser', static function ($allowed, WP_User $user) use (&$checkFilter) {
    return $user->ID === 8 ? $checkFilter : false;
});
$assert(
    UserAccess::isAvailable(get_userdata(8)) && !UserAccess::isAvailable(get_userdata(7)),
    'Eligibility uses the explicit account.',
);
$checkFilter = 1;
$assert(
    !UserAccess::isAvailable(get_userdata(8)),
    'Only boolean true keeps an eligible principal available.',
);
$checkFilter = true;
adminSeed('grant', array_replace(adminGrant(str_repeat('d', 48), 8), ['revoked' => true]));
$assert(
    count(Approvals::readOwnGrants(new Store(), 7)) === 2,
    'A revoked approval cannot block another account’s applications.',
);
$state['read'] = false;
$assert(
    !UserAccess::isAvailable(get_userdata(8)) && !UserAccess::isAvailable(new \OnMyBehalf\Tests\StandaloneUser(0)),
    'A filter cannot grant native read or create a principal.',
);
$state['ready'] = false;
$ui = new UserApprovals();
$state['manage_options'] = true;
$_GET = ['target' => '8', 'mode' => 'all'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$response([$ui, 'review'], 403);
$state['editable_targets'] = [8];
$state['manage_options'] = false;
$assert(
    !Approvals::canManage(8) && !UserRevocations::canInspect(7),
    'Personal and administrative operations retain separate authority.',
);
$target = get_userdata(8);
$seed = adminGrant(FOREIGN_GRANT, 8) + ['private_field' => 'hidden fixture metadata'];
adminSeed('grant', $seed);
$writes = SelfServiceAdminDB::$writes;
ob_start();
$ui->profile($target);
$profile = ob_get_clean();
$assert(
    str_contains($profile, 'Editorial &lt;Studio&gt;')
        && str_contains($profile, FOREIGN_GRANT)
        && !str_contains($profile, '<form')
        && !str_contains($profile, 'hidden fixture')
        && !str_contains($profile, 'https://app.test/callback'),
    'Profile exposes escaped target metadata and links only.',
);
$assert(!isset($state['hooks']['edit_user_profile_update']), 'Update User cannot dispatch revocation.');
SelfServiceAdminDB::$table = false;
$response([$ui, 'review'], 503);
SelfServiceAdminDB::$table = true;
$registration = SelfServiceAdminDB::$rows['client:client-a'];
SelfServiceAdminDB::$rows['client:client-a']['data'] = '{broken';
$metadata = UserRevocations::inspect(8);
$assert(
    $metadata[0]['label'] === 'client-a',
    'An unreadable client label falls back to the public ID, leaving the approval revocable.',
);
SelfServiceAdminDB::$rows['client:client-a'] = $registration;
$review = $response([$ui, 'review'], 200);
$assert(
    str_contains($review, 'Confirm revocation')
        && str_contains($review, 'Cancel')
        && SelfServiceAdminDB::$writes === $writes,
    'Confirmation is read only.',
);
$response([$ui, 'revoke'], 405);
$doc = new DOMDocument();
$doc->loadHTML($review);
$formFields = [];
foreach ((new DOMXPath($doc))->query('//form//input | //form//button') as $field) {
    $formFields[$field->getAttribute('name')] = $field->getAttribute('value');
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $formFields;
$confirmed = $formFields;
$_POST['target'] = '08';
$response([$ui, 'revoke'], 400);
$_POST = $confirmed;
foreach (['wrong', [$confirmed['_wpnonce']], ' ' . $confirmed['_wpnonce']] as $invalid) {
    $_POST['_wpnonce'] = $invalid;
    $response([$ui, 'revoke'], 403);
}
$_POST = array_replace($confirmed, ['mode' => 'one', 'selection' => "bad\nid"]);
$response([$ui, 'revoke'], 400);
$_POST = $confirmed;
$state['editable_targets'] = [];
$response([$ui, 'revoke'], 403);
$state['editable_targets'] = [8];
adminSeed('grant', adminGrant(GRANT_C, 8));
$response([$ui, 'revoke'], 409);
$assert(
    SelfServiceAdminDB::$writes === $writes,
    'Swapped intent, lost authority and new approval after confirmation leave all rows intact.',
);
$store = new Store();
UserRevocations::revoke(8, 'one', GRANT_C);
$assert(
    $store->get('grant', GRANT_C)['revoked'] && !$store->get('grant', FOREIGN_GRANT)['revoked'],
    'One revokes just the selected approval.',
);
$alias = str_repeat('e', 48);
SelfServiceAdminDB::$rows['grant:' . $alias] = array_replace(SelfServiceAdminDB::$rows['grant:' . FOREIGN_GRANT], [
    'id' => $alias,
]);
$response([$ui, 'revoke'], 503);
unset(SelfServiceAdminDB::$rows['grant:' . $alias]);
try {
    $ui->revoke();
    throw new RuntimeException('Expected confirmed profile redirect.');
} catch (AdminRedirect $redirect) {
    $assert(
        str_contains($redirect->url, 'user-edit.php?user_id=8')
            && str_ends_with($redirect->url, '#mcp-approvals'),
        'Confirmed success returns to the target Edit User section.',
    );
}
$assert(
    $store->get('grant', FOREIGN_GRANT) === array_replace($seed, ['revoked' => true])
        && !$store->get('grant', GRANT_A)['revoked'],
    'All preserves metadata and same-client approvals belonging to other users.',
);
$response([$ui, 'revoke'], 409);
$state['on_transaction'] = static function () use (&$state): void {
    $state['editable_targets'] = [];
};
adminSeed('grant', $seed);
try {
    UserRevocations::revoke(8, 'one', FOREIGN_GRANT);
    throw new RuntimeException('Authority lost while waiting for serialization.');
} catch (DomainException $error) {
    $assert(
        $error->getCode() === 403 && !$store->get('grant', FOREIGN_GRANT)['revoked'],
        'Target edit authority is rechecked after acquiring the lock.',
    );
}
$state['read'] = true;
$state['ready'] = true;
unset($state['hooks']['OnMyBehalf/isMcpAccessAvailableForUser']);
$state['on_transaction'] = static function (): void {
    add_filter('OnMyBehalf/isMcpAccessAvailableForUser', static fn(): bool => false);
};
$writes = SelfServiceAdminDB::$writes;
try {
    Approvals::updateAbilities(7, GRANT_A, ['on-my-behalf/update-post'], 'allow');
    throw new RuntimeException('Allow unexpectedly succeeded.');
} catch (InvalidArgumentException) {
    $assert(SelfServiceAdminDB::$writes === $writes, 'Allow rechecks availability inside the transaction.');
}
unset($state['on_transaction']);
$_SERVER['REQUEST_METHOD'] = 'GET';
$getArgs = [
    'page' => 'on-my-behalf-access',
    'view' => 'actions',
    'user_id' => '7',
    'on_my_behalf_connection' => GRANT_A,
];
$_GET = $getArgs;
$_REQUEST = $getArgs;
$_POST = [];
$page = new McpAccess();
$page->menu();
$page->load();
ob_start();
$page->page();
$editor = ob_get_clean();
$assert(
    str_contains($editor, 'data-on-my-behalf-row-operation="disallow"')
        && !str_contains($editor, 'data-on-my-behalf-row-operation="allow"'),
    'A disabled user sees the saved approval and its Disallow control.',
);
$grant = Approvals::updateAbilities(7, GRANT_A, ['on-my-behalf/get-posts'], 'disallow');
$assert($grant['abilities'] === [], 'A disabled user can still reduce personal approval.');
echo "Administrative revocation, authority, snapshot and explicit-principal checks passed (standalone doubles).\n";
