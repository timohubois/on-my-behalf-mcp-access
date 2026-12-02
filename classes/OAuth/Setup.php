<?php

/** Explicit maintenance of the site's original OAuth identity. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use RuntimeException;
use Throwable;
use WP_Error;

defined('ABSPATH') || exit;

final class Setup
{
    private const array OPTIONS = [Runtime::SETUP_OPTION, Runtime::KEY_OPTION, Runtime::FINGERPRINT_OPTION];

    public static function check(): array|WP_Error
    {
        if (!current_user_can('manage_options')) {
            return self::error('forbidden');
        }
        if (is_multisite()) {
            return self::error('unavailable');
        }
        try {
            $store = new Store();
            return $store->serialized(static fn(): array => self::inspect($store)['result']);
        } catch (Throwable) {
            return self::error('unavailable');
        }
    }

    public static function initialize(string $binding): true|WP_Error
    {
        return self::maintain($binding, false);
    }

    public static function reset(string $binding): true|WP_Error
    {
        return self::maintain($binding, true);
    }

    /** Healthy reactivation retains identity. Only a genuinely fresh setup can be created here. */
    public static function activate(): void
    {
        if (is_multisite() || !current_user_can('manage_options')) {
            return;
        }
        try {
            $store = new Store();
            $ready = $store->serialized(static function () use ($store): bool {
                if (!current_user_can('manage_options')) {
                    return false;
                }
                $setup = self::inspect($store);
                if ($setup['result']['state'] === 'ready') {
                    return true;
                }
                if (
                    $setup['result']['state'] !== 'fresh'
                    || !in_array('initialize', $setup['result']['actions'], true)
                ) {
                    return false;
                }
                self::initializeLocked($store, $setup);
                return true;
            });
            if ($ready) {
                self::scheduleCleanup();
            }
        } catch (Throwable) {
            // Native activation can finish. Setup can inspect the last persisted phase.
        }
    }

    private static function maintain(string $binding, bool $reset): true|WP_Error
    {
        if (!current_user_can('manage_options')) {
            return self::error('forbidden');
        }
        if (is_multisite()) {
            return self::error('unavailable');
        }
        $phase = '';
        try {
            $store = new Store();
            $result = $store->serialized(static function () use (
                $store,
                $binding,
                $reset,
                &$phase,
            ): true|WP_Error {
                if (!current_user_can('manage_options')) {
                    return self::error('forbidden');
                }
                $setup = self::inspect($store);
                if (!hash_equals($setup['result']['binding'], $binding)) {
                    return self::error('stale');
                }
                if ($reset) {
                    if (!in_array('reset', $setup['result']['actions'], true)) {
                        return self::error('restore_required');
                    }
                    return self::resetLocked($store, $setup, $phase);
                }
                if (!in_array('initialize', $setup['result']['actions'], true)) {
                    return self::error('restore_required');
                }
                $phase = 'initialize';
                self::initializeLocked($store, $setup);
                return true;
            });
            if ($result === true && !$reset) {
                self::scheduleCleanup();
            }
            return $result;
        } catch (Throwable) {
            if ($phase !== '') {
                return self::error('uncertain', $phase);
            }
            return self::error('unavailable');
        }
    }

    /** Called under the shared lock. Data outside result never leaves this controller. */
    private static function inspect(Store $store): array
    {
        $options = $store->readKeyOptions(self::OPTIONS);
        $marker = $options[Runtime::SETUP_OPTION];
        $bundle = $options[Runtime::KEY_OPTION];
        $fingerprint = $options[Runtime::FINGERPRINT_OPTION];
        $table = $store->hasTable();
        if ($table) {
            $store->assertTable();
        }
        $transport = self::transportAvailable();
        $actions = [];
        $findings = [];
        if (!$transport) {
            $findings[] = 'transport_unavailable';
        }
        $prerequisites = true;
        $original = null;
        try {
            Runtime::assertCredentialPrerequisites();
        } catch (Throwable) {
            $prerequisites = false;
            $findings[] = 'credential_prerequisites_unavailable';
        }
        if ($bundle !== null && $prerequisites) {
            try {
                $original = Runtime::fingerprint(Runtime::decode($bundle));
            } catch (Throwable) {
                $findings[] = 'original_credentials_unverified';
            }
        }
        $matches = $original !== null && $fingerprint !== null && hash_equals($original, $fingerprint);
        $ready = $table && $matches && Runtime::isPublished($marker);
        $retained = null;
        $epoch = null;
        $state = 'blocked';
        if ($ready) {
            // The confirmation is site-wide for this identity. Rows added before the reset gate
            // are included under the same lock without making a busy site's confirmation unusable.
            $state = 'ready';
        } else {
            $rows = [];
            if ($table) {
                $rows = $store->retainedRows();
            }
            $retained = self::retainedDigest($table, $rows);
            $epoch = self::resetId($marker, 'resetting');
            if ($epoch !== null) {
                $state = 'reset_in_progress';
            } elseif ($marker === null && $bundle === null && $fingerprint === null && $rows === []) {
                $state = 'fresh';
            } elseif ($table && $matches && $marker === 'incomplete') {
                $state = 'resumable';
            } elseif (
                $marker !== null
                && preg_match(
                    '/^pending:1:(fresh|[a-f0-9]{64}):([a-f0-9]{64}):([a-f0-9]{64})$/D',
                    $marker,
                    $pending,
                ) === 1
            ) {
                if (
                    $table
                    && $original !== null
                    && ($fingerprint === null || $matches)
                    && hash_equals($pending[2], hash('sha256', $bundle))
                    && hash_equals($pending[3], $retained)
                ) {
                    $state = 'resumable';
                    $epoch = $pending[1];
                }
            } elseif (
                $marker !== null
                && preg_match('/^reset:1:([a-f0-9]{64}):([a-f0-9]{64})$/D', $marker, $receipt) === 1
            ) {
                if (
                    $bundle === null
                    && $fingerprint === null
                    && self::receiptMatches($receipt[2], $table, $rows)
                    && self::inertGrants($rows)
                ) {
                    $state = 'reset_complete';
                    $epoch = $receipt[1];
                }
            }
            if ($state === 'blocked') {
                $findings[] = 'restore_required';
            }
        }
        if (
            in_array($state, ['fresh', 'resumable', 'reset_complete'], true)
            && $transport
            && $prerequisites
        ) {
            $actions[] = 'initialize';
        }
        if (!in_array($state, ['fresh', 'reset_complete'], true)) {
            $actions[] = 'reset';
        }
        $result = self::result($state, $actions, $findings, $transport);
        // Opaque, site-specific confirmation bound to the observed raw evidence. The UI also
        // binds the operation and operator with a native nonce. Neither receives the raw data.
        $result['binding'] = hash(
            'sha256',
            serialize([
                DB_NAME,
                $GLOBALS['wpdb']->prefix,
                Server::issuer(),
                $options,
                $table,
                $retained,
                $result,
            ]),
        );
        return [
            'result' => $result,
            'options' => $options,
            'table' => $table,
            'original' => $original,
            'epoch' => $epoch,
        ];
    }

    private static function initializeLocked(Store $store, array $setup): void
    {
        $expected = $setup['options'][Runtime::SETUP_OPTION];
        $epoch = $setup['epoch'] ?? 'fresh';
        $fingerprint = $setup['original'];
        if ($setup['result']['state'] !== 'resumable') {
            $generated = Runtime::generate();
            if (!$setup['table']) {
                $store->install();
            }
            $rows = $store->retainedRows();
            $retained = self::retainedDigest(true, $rows);
            if (
                $setup['options'] !== $store->readKeyOptions(self::OPTIONS)
                || (!$setup['table'] && $rows !== [])
                || ($setup['result']['state'] === 'fresh' && $rows !== [])
            ) {
                throw new RuntimeException('OAuth evidence changed before initialization.');
            }
            if ($setup['result']['state'] === 'reset_complete') {
                $receiptDigest = substr($expected, -64);
                if (!self::receiptMatches($receiptDigest, true, $rows) || !self::inertGrants($rows)) {
                    throw new RuntimeException('Retained OAuth state changed before initialization.');
                }
            }
            $expectedPending =
                'pending:1:' . $epoch . ':' . hash('sha256', $generated['bundle']) . ':' . $retained;
            self::writeOption($store, Runtime::SETUP_OPTION, $expected, $expectedPending);
            $expected = $expectedPending;
            self::writeOption($store, Runtime::KEY_OPTION, null, $generated['bundle']);
            $fingerprint = $generated['fingerprint'];
        }
        if ($setup['options'][Runtime::FINGERPRINT_OPTION] === null) {
            self::writeOption($store, Runtime::FINGERPRINT_OPTION, null, $fingerprint);
        }
        $verified = self::inspect($store);
        if (
            $verified['result']['state'] !== 'resumable'
            || $verified['original'] !== $fingerprint
            || $verified['options'][Runtime::SETUP_OPTION] !== $expected
        ) {
            throw new RuntimeException('Original OAuth identity could not be verified before publication.');
        }
        $ready = Runtime::SETUP_VERSION;
        if ($epoch !== 'fresh') {
            $ready = 'ready:1:' . $epoch;
        }
        self::writeOption($store, Runtime::SETUP_OPTION, $expected, $ready);
        Runtime::identity($store);
    }

    private static function resetLocked(Store $store, array $setup, string &$phase): true|WP_Error
    {
        $options = $setup['options'];
        $marker = $options[Runtime::SETUP_OPTION];
        $rows = [];
        if ($setup['table']) {
            $rows = $store->retainedRows();
        }
        try {
            $grants = self::grantsToRevoke($rows);
        } catch (RuntimeException) {
            return self::error('restore_required');
        }
        $epoch = self::resetId($marker, 'resetting') ?? bin2hex(random_bytes(32));
        $gate = 'resetting:1:' . $epoch;
        $phase = 'reset_gate';
        if ($marker !== $gate) {
            self::writeOption($store, Runtime::SETUP_OPTION, $marker, $gate);
        }
        $options[Runtime::SETUP_OPTION] = $gate;
        if ($options !== $store->readKeyOptions(self::OPTIONS)) {
            throw new RuntimeException('OAuth reset gate could not be verified.');
        }
        $phase = 'reset_authority';
        if ($grants !== []) {
            $store->atomic(static function () use ($store, $grants, &$rows): void {
                foreach ($grants as $index => $grant) {
                    $grant['revoked'] = true;
                    $store->put('grant', $grant['id'], $grant, $grant['expires']);
                    $rows[$index]['data'] = wp_json_encode($grant);
                }
                if ($store->retainedRows() !== $rows) {
                    throw new RuntimeException(
                        'OAuth grant revocation or retained rows could not be verified.',
                    );
                }
            });
        }
        if ($store->hasTable() !== $setup['table'] || ($setup['table'] && $store->retainedRows() !== $rows)) {
            throw new RuntimeException('OAuth retained rows changed during reset.');
        }
        $phase = 'reset_credentials';
        foreach ([Runtime::KEY_OPTION, Runtime::FINGERPRINT_OPTION] as $name) {
            if ($options[$name] !== null) {
                self::writeOption($store, $name, $options[$name], null);
                $options[$name] = null;
            }
        }
        if (
            $options !== $store->readKeyOptions(self::OPTIONS)
            || $store->hasTable() !== $setup['table']
            || ($setup['table'] && $store->retainedRows() !== $rows)
        ) {
            throw new RuntimeException('OAuth reset completion state could not be verified.');
        }
        $phase = 'reset_receipt';
        $receipt = 'reset:1:' . $epoch . ':' . self::retainedDigest($setup['table'], $rows);
        self::writeOption($store, Runtime::SETUP_OPTION, $gate, $receipt);
        if (self::inspect($store)['result']['state'] !== 'reset_complete') {
            throw new RuntimeException('OAuth reset receipt could not be verified.');
        }
        return true;
    }

    /** Unknown historical kinds are retained. Ambiguous supported grant addresses block mutation. */
    private static function grantsToRevoke(array $rows): array
    {
        $grants = [];
        foreach ($rows as $index => $row) {
            if ($row['kind'] !== 'grant') {
                continue;
            }
            $grant = json_decode($row['data'], true, 32);
            if (!is_array($grant)) {
                throw new RuntimeException('Retained OAuth grant cannot be classified.');
            }
            if (!Grant::isValid($grant)) {
                continue;
            }
            if ($row['id'] !== $grant['id'] || (string) $row['expires'] !== '0') {
                throw new RuntimeException('Retained OAuth grant identity is ambiguous.');
            }
            if ($grant['revoked'] === false) {
                $grants[$index] = $grant;
            }
        }
        return $grants;
    }

    private static function inertGrants(array $rows): bool
    {
        try {
            return self::grantsToRevoke($rows) === [];
        } catch (RuntimeException) {
            return false;
        }
    }

    private static function receiptMatches(string $digest, bool $table, array $rows): bool
    {
        if (hash_equals($digest, self::retainedDigest($table, $rows))) {
            return true;
        }
        // A reset that explicitly recorded absent storage may be followed by confirmed empty
        // fresh DDL and then an interrupted initialization. Each retained byte still agrees.
        return $table && $rows === [] && hash_equals($digest, self::retainedDigest(false, []));
    }

    private static function retainedDigest(bool $table, array $rows): string
    {
        return hash('sha256', serialize([$table, $rows]));
    }

    private static function resetId(?string $marker, string $phase): ?string
    {
        if ($marker !== null && preg_match('/^' . $phase . ':1:([a-f0-9]{64})$/D', $marker, $parts) === 1) {
            return $parts[1];
        }
        return null;
    }

    private static function writeOption(Store $store, string $name, ?string $expected, ?string $value): void
    {
        $store->atomic(static function () use ($store, $name, $expected, $value): void {
            if ($expected === null) {
                $written = $value !== null && $store->insertKeyOption($name, $value);
            } else {
                $written = $store->changeKeyOption($name, $expected, $value);
            }
            if (!$written || $store->readKeyOption($name) !== $value) {
                throw new RuntimeException('OAuth option change could not be verified.');
            }
        });
        if ($store->readKeyOption($name) !== $value) {
            throw new RuntimeException('Committed OAuth option change could not be verified.');
        }
    }

    private static function transportAvailable(): bool
    {
        return Server::hasAllowedUrls() && (PHP_SAPI === 'cli' || Server::allowsWebsiteRequest());
    }

    private static function scheduleCleanup(): void
    {
        try {
            if (!wp_next_scheduled('on_my_behalf_oauth_cleanup')) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'on_my_behalf_oauth_cleanup');
            }
        } catch (Throwable) {
            // Native cron scheduling is separate from the confirmed OAuth identity.
        }
    }

    private static function result(string $state, array $actions, array $findings, bool $transport): array
    {
        return [
            'state' => $state,
            'actions' => $actions,
            'findings' => $findings,
            'transport_available' => $transport,
        ];
    }

    private static function error(string $code, string $phase = ''): WP_Error
    {
        $message = match ($code) {
            'forbidden' => __('You cannot manage OAuth setup for this site.', 'on-my-behalf-mcp-access'),
            'stale' => __(
                'OAuth setup changed. Check the current setup before confirming again.',
                'on-my-behalf-mcp-access',
            ),
            'restore_required' => __(
                'The requested action is unavailable for this setup state.',
                'on-my-behalf-mcp-access',
            ) . ' ' .
                __('Check the current setup or restore the original records.', 'on-my-behalf-mcp-access'),
            'uncertain' => __(
                'OAuth changes may have persisted. Check the current setup before taking another action.',
                'on-my-behalf-mcp-access',
            ),
            default => __('OAuth setup storage or requirements could not be verified.', 'on-my-behalf-mcp-access'),
        };
        return new WP_Error('on_my_behalf_setup_' . $code, $message, ['phase' => $phase]);
    }
}
