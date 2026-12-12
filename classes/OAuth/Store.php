<?php

/** Serializes authoritative OAuth state using a dedicated native database connection. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use RuntimeException;
use Throwable;
use UnexpectedValueException;

defined('ABSPATH') || exit;

final class Store
{
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named locks, exact SQL rows and guarded option writes have no cache-safe WordPress API.
    private \wpdb $database;
    private bool $ownsDatabase = false;
    private string $table;
    private string $lock;
    private bool $locked = false;
    private bool $inTransaction = false;
    private bool $unusable = false;
    private array $keyOptionsWritten = [];
    public ?string $replayedFamily = null;

    public function __construct(?\wpdb $database = null)
    {
        global $wpdb;
        if (
            $database === null
            && (get_class($wpdb) !== \wpdb::class
                || $wpdb->dbhost !== DB_HOST
                || $wpdb->dbname !== DB_NAME
                || $wpdb->dbuser !== DB_USER)
        ) {
            throw new RuntimeException('OAuth requires native wpdb on the configured WordPress database.');
        }
        $this->table = $wpdb->prefix . 'on_my_behalf_oauth';
        $this->lock = substr('on_my_behalf_oauth_' . hash('sha256', DB_NAME . ':' . $this->table), 0, 64);
        $this->database = $database ?? new Database(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->ownsDatabase = $database === null;
        $this->database->suppress_errors();
    }

    public function __destruct()
    {
        $this->close();
    }

    /** Release the owned transport at the end of this Store's work. */
    public function close(): void
    {
        if (!$this->ownsDatabase) {
            return;
        }
        $this->ownsDatabase = false;
        $this->unusable = true;
        // Closing the transport sends no transaction control, lock release or retry statement.
        try {
            $this->database->close();
        } catch (Throwable) {
            // Preserve the original outcome.
        }
    }

    private function tableStatus(): ?object
    {
        $wpdb = $this->connection();
        $table = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $this->table));
        $this->confirmRead();
        if ($table !== null && $table->Name !== $this->table) {
            throw new RuntimeException('OAuth storage target is ambiguous.');
        }
        return $table;
    }

    /** Read-only exact existence check. */
    public function hasTable(): bool
    {
        return $this->tableStatus() !== null;
    }

    public function assertTable(): void
    {
        $table = $this->tableStatus();
        if ($table === null || strtoupper((string) $table->Engine) !== 'INNODB') {
            throw new RuntimeException('OAuth requires its original InnoDB table.');
        }
        $wpdb = $this->connection();
        $columns = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $this->table), ARRAY_A);
        $this->confirmRead();
        $expected = ['kind' => 'varchar(16)', 'id' => 'varchar(128)', 'data' => 'longtext'];
        if (count($columns) !== 4) {
            throw new RuntimeException('OAuth storage columns are incompatible.');
        }
        foreach ($columns as $column) {
            $field = $column['Field'];
            $type = strtolower($column['Type']);
            if ($field === 'expires' && preg_match('/^bigint(?:\(\d+\))? unsigned$/D', $type)) {
                $expected[$field] = $type;
            }
            if ($column['Null'] !== 'NO' || ($expected[$field] ?? null) !== $type) {
                throw new RuntimeException('OAuth storage columns are incompatible.');
            }
        }
        $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $this->table), ARRAY_A);
        $this->confirmRead();
        $primary = [];
        foreach ($indexes as $index) {
            if ((int) $index['Non_unique'] !== 0) {
                continue;
            }
            if ($index['Key_name'] !== 'PRIMARY' || $index['Sub_part'] !== null) {
                throw new RuntimeException('OAuth storage has an incompatible unique key.');
            }
            $primary[(int) $index['Seq_in_index']] = $index['Column_name'];
        }
        ksort($primary);
        if ($primary !== [1 => 'kind', 2 => 'id']) {
            throw new RuntimeException('OAuth storage has an incompatible primary key.');
        }
    }

    /** Fixed fresh schema only. Never alters an existing table or runs DDL inside a transaction. */
    public function install(): void
    {
        if (!$this->locked || $this->inTransaction || $this->hasTable()) {
            throw new RuntimeException('OAuth schema creation requires serialized, absent storage.');
        }
        $wpdb = $this->connection();
        $this->confirmWrite(
            $wpdb->query(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta uses the global connection and may alter existing schema outside this lock.
                    'CREATE TABLE %i (
                kind varchar(16) NOT NULL,
                id varchar(128) NOT NULL,
                data longtext NOT NULL,
                expires bigint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (kind,id),
                KEY expires (expires)
            ) ENGINE=InnoDB',
                    $this->table,
                ) . ' ' . $wpdb->get_charset_collate(),
            ),
        );
        $this->assertTable();
    }

    public function serialized(callable $work): mixed
    {
        if ($this->locked) {
            throw new RuntimeException('Nested OAuth lock scopes are forbidden.');
        }
        $wpdb = $this->connection();
        try {
            $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $this->lock));
            $this->confirmRead();
        } catch (Throwable $error) {
            $this->abandonConnection();
            throw $error;
        }
        if ((string) $acquired !== '1') {
            throw new RuntimeException('OAuth storage is busy or the lock is unavailable.');
        }
        $this->locked = true;
        try {
            return $work();
        } finally {
            $this->locked = false;
            if (!$this->unusable && $this->connectionWasLost()) {
                $this->abandonConnection();
            }
            if (!$this->unusable) {
                try {
                    $released = $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lock));
                    if ((string) $released !== '1' || $wpdb->last_error !== '') {
                        $this->abandonConnection();
                    }
                } catch (Throwable) {
                    $this->abandonConnection();
                }
            }
            if ($this->keyOptionsWritten !== []) {
                foreach ([...array_keys($this->keyOptionsWritten), 'notoptions', 'alloptions'] as $name) {
                    try {
                        wp_cache_delete($name, 'options');
                    } catch (Throwable) {
                        // Raw identity reads remain authoritative if native cache invalidation fails.
                    }
                }
                $this->keyOptionsWritten = [];
            }
        }
    }

    public function transaction(callable $work): mixed
    {
        return $this->serialized(function () use ($work): mixed {
            $this->assertTable();
            $this->replayedFamily = null;
            try {
                return $this->atomic($work);
            } finally {
                $this->replayedFamily = null;
            }
        });
    }

    /** An explicit confirmed transaction within the held lock. */
    public function atomic(callable $work): mixed
    {
        if (!$this->locked || $this->inTransaction) {
            throw new RuntimeException('OAuth transactions require the current lock and cannot nest.');
        }
        try {
            $this->control('START TRANSACTION');
        } catch (Throwable $error) {
            $this->abandonConnection();
            throw $error;
        }
        $this->inTransaction = true;
        try {
            $result = $work();
        } catch (Throwable $error) {
            if ($this->connectionWasLost() || $this->unusable) {
                $this->abandonConnection();
                throw $error;
            }
            try {
                $this->control('ROLLBACK');
            } catch (Throwable) {
                $this->abandonConnection();
                throw new RuntimeException(
                    'OAuth rollback could not be confirmed. Inspect persisted state before retrying.',
                );
            } finally {
                $this->inTransaction = false;
            }
            if ($this->replayedFamily !== null) {
                $id = $this->replayedFamily;
                $this->replayedFamily = null;
                $this->atomic(function () use ($id): void {
                    $grant = $this->get('grant', $id);
                    if ($grant !== null && Grant::isLive($grant) && $grant['id'] === $id) {
                        $grant['revoked'] = true;
                        $this->put('grant', $id, $grant, $grant['expires']);
                        if ($this->get('grant', $id) !== $grant) {
                            throw new RuntimeException('OAuth replay containment could not be verified.');
                        }
                    }
                });
            }
            throw $error;
        }
        try {
            $this->control('COMMIT');
        } catch (Throwable) {
            $this->abandonConnection();
            throw new RuntimeException(
                'OAuth commit could not be confirmed. Inspect persisted state before retrying.',
            );
        } finally {
            $this->inTransaction = false;
        }
        return $result;
    }

    private function control(string $sql): void
    {
        $this->confirmWrite($this->connection()->query($sql));
    }

    private function connection(): \wpdb
    {
        if ($this->unusable || $this->connectionWasLost()) {
            throw new RuntimeException('OAuth database connection is no longer usable.');
        }
        return $this->database;
    }

    private function connectionWasLost(): bool
    {
        return $this->database instanceof Database && $this->database->hasLostConnection();
    }

    private function abandonConnection(): void
    {
        $this->unusable = true;
        $this->close();
    }

    /** Read the exact uncached option snapshot in one statement, including existing empty values. */
    public function readKeyOptions(array $names): array
    {
        $wpdb = $this->connection();
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Each exact option name has one generated placeholder.
            $wpdb->prepare(
                'SELECT option_name, option_value FROM %i WHERE option_name IN (' .
                    implode(',', array_fill(0, count($names), '%s')) .
                    ')',
                $GLOBALS['wpdb']->options,
                ...$names,
            ),
            ARRAY_A,
        );
        $this->confirmRead();
        $options = array_fill_keys($names, null);
        foreach ($rows as $row) {
            $name = $row['option_name'];
            if (
                !array_key_exists($name, $options)
                || !is_string($row['option_value'])
                || $options[$name] !== null
            ) {
                throw new RuntimeException('OAuth option storage is ambiguous.');
            }
            $options[$name] = $row['option_value'];
        }
        return $options;
    }

    public function readKeyOption(string $name): ?string
    {
        return $this->readKeyOptions([$name])[$name];
    }

    /** add_option() uses a cache-sensitive upsert. The original identity requires an insert-only write. */
    public function insertKeyOption(string $name, string $value): bool
    {
        $this->requireTransaction();
        $wpdb = $this->connection();
        $this->keyOptionsWritten[$name] = true;
        $result = $wpdb->query(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)',
                $GLOBALS['wpdb']->options,
                $name,
                $value,
                'off',
            ),
        );
        $this->confirmWrite($result);
        return $result === 1;
    }

    /** Replace or drop only the exact confirmed option bytes, including the option name. */
    public function changeKeyOption(string $name, string $expected, ?string $value): bool
    {
        $this->requireTransaction();
        $wpdb = $this->connection();
        $this->keyOptionsWritten[$name] = true;
        if ($value === null) {
            $result = $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i WHERE option_name=%s AND BINARY option_name=%s AND BINARY option_value=%s',
                    $GLOBALS['wpdb']->options,
                    $name,
                    $name,
                    $expected,
                ),
            );
        } else {
            $result = $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET option_value=%s, autoload=%s WHERE option_name=%s AND BINARY option_name=%s ' .
                    'AND BINARY option_value=%s',
                    $GLOBALS['wpdb']->options,
                    $value,
                    'off',
                    $name,
                    $name,
                    $expected,
                ),
            );
        }
        $this->confirmWrite($result);
        return $result === 1;
    }

    private function record(string $kind, string $id): ?array
    {
        $wpdb = $this->connection();
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT kind, id, data, expires FROM %i WHERE kind=%s AND id=%s',
                $this->table,
                $kind,
                $id,
            ),
            ARRAY_A,
        );
        $this->confirmRead();
        if ($row !== null && ($row['kind'] !== $kind || $row['id'] !== $id)) {
            throw new RuntimeException('OAuth record identity is ambiguous.');
        }
        return $row;
    }

    /** Includes expired evidence, so a newly issued identifier never replaces it. */
    public function hasRecord(string $kind, string $id): bool
    {
        return $this->record($kind, $id) !== null;
    }

    public function get(string $kind, string $id): ?array
    {
        $row = $this->record($kind, $id);
        if ($row === null || ((int) $row['expires'] > 0 && (int) $row['expires'] <= time())) {
            return null;
        }
        return self::decode($row['data']);
    }

    public function put(string $kind, string $id, array $data, int $expires = 0): void
    {
        $this->requireTransaction();
        $wpdb = $this->connection();
        // A native case/accent-insensitive key could otherwise replace a different physical record.
        $this->record($kind, $id);
        $encoded = wp_json_encode($data);
        if (!is_string($encoded)) {
            throw new RuntimeException('OAuth record could not be encoded.');
        }
        $changed = $wpdb->replace($this->table, [
            'kind' => $kind,
            'id' => $id,
            'data' => $encoded,
            'expires' => $expires,
        ]);
        $this->confirmWrite($changed);
        if ($changed !== 1 && $changed !== 2) {
            throw new RuntimeException('OAuth record write could not be confirmed.');
        }
    }

    public function rows(string $kind): array
    {
        if ($kind === 'grant') {
            return array_column($this->keyedGrants(), 'data');
        }
        $wpdb = $this->connection();
        $rows = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT data FROM %i WHERE kind=%s AND BINARY kind=%s AND (expires=0 OR expires>%d)',
                $this->table,
                $kind,
                $kind,
                time(),
            ),
        );
        $this->confirmRead();
        return array_map(self::decode(...), $rows);
    }

    /** Complete grant payloads with their separate exact physical IDs. */
    public function keyedGrants(): array
    {
        $wpdb = $this->connection();
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT kind, id, data FROM %i WHERE kind=%s', $this->table, 'grant'),
            ARRAY_A,
        );
        $this->confirmRead();
        return array_map(static function (array $row): array {
            if ($row['kind'] !== 'grant') {
                throw new RuntimeException('OAuth grant kind is ambiguous.');
            }
            return ['id' => $row['id'], 'data' => self::decode($row['data'])];
        }, $rows);
    }

    /** Unfiltered evidence includes expired, unsupported and unreadable rows. */
    public function retainedRows(): array
    {
        $wpdb = $this->connection();
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT kind, id, data, expires FROM %i ORDER BY kind, id', $this->table),
            ARRAY_A,
        );
        $this->confirmRead();
        return $rows;
    }

    private static function decode(string $raw): array
    {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new UnexpectedValueException('OAuth record is invalid.');
        }
        return $data;
    }

    public function cleanup(): void
    {
        $identity = Runtime::identity($this);
        $this->transaction(function () use ($identity): void {
            Runtime::assertIdentity($identity, $this);
            $wpdb = $this->connection();
            $now = time();
            $protocolRows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT kind, id, data, expires FROM %i WHERE kind IN ('code','token','refresh','consent') " .
                    "AND expires>0 AND expires<=%d",
                    $this->table,
                    $now,
                ),
                ARRAY_A,
            );
            $this->confirmRead();
            $this->deleteExpiredRows($protocolRows, $identity);
            unset($protocolRows);
            // Bound these separate batches without delaying credential cleanup on a busy site.
            // Each batch exceeds a day's normal maximum of 50 new registrations per hour.
            $marker = '%' . $wpdb->esc_like('"identity":"' . $identity . '"') . '%';
            foreach (['client', 'registration'] as $kind) {
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        'SELECT kind, id, data, expires FROM %i WHERE kind=%s AND BINARY kind=%s ' .
                        'AND expires>0 AND expires<=%d AND data LIKE %s ORDER BY expires, id LIMIT 1500',
                        $this->table,
                        $kind,
                        $kind,
                        $now,
                        $marker,
                    ),
                    ARRAY_A,
                );
                $this->confirmRead();
                $this->deleteExpiredRows($rows, $identity);
                unset($rows);
            }
        });
    }

    private function deleteExpiredRows(array $rows, string $identity): void
    {
        $wpdb = $this->connection();
        foreach ($rows as $row) {
            if (!self::isExpiredTemporaryRecord($row, $identity)) {
                continue;
            }
            $this->confirmWrite(
                $wpdb->query(
                    $wpdb->prepare(
                        'DELETE FROM %i WHERE kind=%s AND id=%s AND BINARY kind=%s AND BINARY id=%s AND ' .
                        'BINARY data=%s AND expires=%d',
                        $this->table,
                        $row['kind'],
                        $row['id'],
                        $row['kind'],
                        $row['id'],
                        $row['data'],
                        $row['expires'],
                    ),
                ),
            );
        }
    }

    private static function isExpiredTemporaryRecord(array $row, string $identity): bool
    {
        try {
            $data = self::decode($row['data']);
        } catch (\JsonException | UnexpectedValueException) {
            return false;
        }
        // The SQL pattern only limits candidates; ownership and expiry must match exactly.
        if (($data['identity'] ?? null) !== $identity || ($data['expires'] ?? null) !== (int) $row['expires']) {
            return false;
        }
        $id = $row['id'];
        return match ($row['kind']) {
            'client' => preg_match('/^[a-f0-9]{48}$/D', $id) === 1
                && ($data['id'] ?? null) === $id
                && ($data['dynamic'] ?? null) === true
                && ($data['confidential'] ?? null) === false
                && ($data['secret_hash'] ?? null) === ''
                && ($data['revoked'] ?? null) === false,
            'registration' => ($id === 'global' || preg_match('/^peer-[a-f0-9]{64}$/D', $id) === 1)
                && is_int($data['count'] ?? null)
                && $data['count'] > 0
                && $data['count'] <= ($id === 'global' ? 50 : 10),
            'consent' => preg_match('/^[a-f0-9]{64}$/D', $id) === 1
                && is_bool($data['used'] ?? null)
                && is_array($data['params'] ?? null)
                && is_int($data['user_id'] ?? null)
                && is_string($data['session'] ?? null),
            'code', 'token', 'refresh' => preg_match('/^[a-f0-9]{80}$/D', $id) === 1
                && is_bool($data['used'] ?? null)
                && is_string($data['grant_id'] ?? null)
                && preg_match('/^[a-f0-9]{48}$/D', $data['grant_id']) === 1,
            default => false,
        };
    }

    private function requireTransaction(): void
    {
        if (!$this->locked || !$this->inTransaction) {
            throw new RuntimeException('OAuth writes require a serialized transaction.');
        }
    }

    private function confirmRead(): void
    {
        if ($this->connection()->last_error !== '') {
            throw new RuntimeException('OAuth storage read failed.');
        }
    }

    private function confirmWrite(int|bool $result): void
    {
        if ($result === false || $this->connection()->last_error !== '') {
            throw new RuntimeException('OAuth storage write failed.');
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}
