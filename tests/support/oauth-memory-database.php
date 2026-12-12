<?php

/** Deterministic wpdb/connection double for lifecycle and protocol entry points. */

declare(strict_types=1);

require_once __DIR__ . '/standalone-database.php';

// phpcs:disable PSR1.Classes.ClassDeclaration -- Keep the related class doubles together, including WordPress globals.

abstract class OAuthFixtureDB extends wpdb
{
    public function __construct()
    {
        parent::__construct(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->prefix = 'test_';
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_var($sql = null, $x = 0, $y = 0): mixed
    {
        return $this->readValue($sql);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_row($sql = null, $format = OBJECT, $y = 0): mixed
    {
        return $this->readRow($sql, $format);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_results($sql = null, $format = OBJECT): array
    {
        return $this->readRows($sql, $format);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_col($sql = null, $x = 0): array
    {
        return $this->readColumn($sql);
    }

    abstract protected function readValue(string $sql): mixed;
    abstract protected function readRow(string $sql, string $format): mixed;
    abstract protected function readRows(string $sql, string $format): array;
    abstract protected function readColumn(string $sql): array;
}

final class OAuthTestDB extends OAuthFixtureDB
{
    public array $rows = [];
    public bool $tablePresent = true;
    public string $engine = 'InnoDB';
    public bool $metadataFailure = false;
    public bool $readFailure = false;
    public bool $replaceFailure = false;
    public bool $commitFailure = false;
    public bool $rollbackFailure = false;
    public bool $releaseFailure = false;
    public bool $connectionLost = false;
    public bool $transactionalOptions = false;
    public int $writes = 0;
    public int $starts = 0;
    public int $commits = 0;
    public int $schemaQueries = 0;
    public $queries = [];
    public $writeFilter = null;
    public $beforeTransaction = null;
    public $beforeLock = null;
    public $beforeQuery = null;
    private bool $inTransaction = false;
    private array $snapshot = [];
    private array $optionSnapshot = [];

    public function prepare($sql, ...$args): string
    {
        return wp_json_encode([$sql, $args]);
    }

    public function transactionOpen(): bool
    {
        return $this->inTransaction;
    }

    public function query($sql): int|false
    {
        $args = [];
        if (str_starts_with($sql, '[')) {
            [$sql, $args] = json_decode($sql, true, 32, JSON_THROW_ON_ERROR);
        }
        $this->queries[] = $sql;
        $this->last_error = '';
        if ($this->beforeQuery && ($this->beforeQuery)($sql, $args) === false) {
            return false;
        }
        if ($sql === 'START TRANSACTION') {
            ++$this->starts;
            if ($this->beforeTransaction) {
                ($this->beforeTransaction)($this);
            }
            $this->snapshot = $this->rows;
            $this->optionSnapshot = $GLOBALS['test_options'];
            $this->inTransaction = true;
        }
        if ($sql === 'ROLLBACK') {
            if ($this->rollbackFailure) {
                return false;
            }
            if ($this->inTransaction) {
                $this->rows = $this->snapshot;
                if ($this->transactionalOptions) {
                    $GLOBALS['test_options'] = $this->optionSnapshot;
                }
                $this->inTransaction = false;
            }
        }
        if ($sql === 'COMMIT') {
            ++$this->commits;
            $this->inTransaction = false;
            // The write persists even though acknowledgement is lost.
            if ($this->commitFailure) {
                return false;
            }
        }
        if ($sql === 'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)') {
            if (isset($GLOBALS['before_key_insert'])) {
                $GLOBALS['before_key_insert']($args[1]);
            }
            if ($GLOBALS['key_write_failure'] ?? false) {
                return false;
            }
            return add_option($args[1], $args[2], '', $args[3]) ? 1 : 0;
        }
        if (str_starts_with($sql, 'UPDATE %i SET option_value')) {
            if (($GLOBALS['test_options'][$args[3]] ?? null) !== $args[5] || $args[3] !== $args[4]) {
                return 0;
            }
            return update_option($args[3], $args[1], $args[2]) ? 1 : 0;
        }
        if (str_starts_with($sql, 'DELETE FROM %i WHERE option_name')) {
            if (($GLOBALS['test_options'][$args[1]] ?? null) !== $args[3] || $args[1] !== $args[2]) {
                return 0;
            }
            unset($GLOBALS['test_options'][$args[1]]);
            $GLOBALS['option_writes'][] = [$args[1], null];
            return 1;
        }
        if (str_starts_with($sql, 'CREATE TABLE')) {
            ++$this->schemaQueries;
            $this->tablePresent = true;
        }
        if (str_starts_with($sql, 'DELETE FROM %i WHERE kind')) {
            $key = $args[1] . ':' . $args[2];
            $row = $this->rows[$key] ?? null;
            if (
                !$row
                || $row['kind'] !== $args[3]
                || $row['id'] !== $args[4]
                || $row['data'] !== $args[5]
                || $row['expires'] !== $args[6]
            ) {
                return 0;
            }
            ++$this->writes;
            unset($this->rows[$key]);
        }
        return 1;
    }

    protected function readValue(string $sql): string
    {
        [$query] = json_decode($sql, true, 32, JSON_THROW_ON_ERROR);
        $this->queries[] = $query;
        $this->last_error = '';
        if (str_starts_with($query, 'SELECT GET_LOCK') && $this->beforeLock) {
            ($this->beforeLock)($this);
        }
        if (str_starts_with($query, 'SELECT RELEASE_LOCK') && $this->releaseFailure) {
            return '0';
        }
        return '1';
    }

    protected function readRow(string $sql, string $format): array|object|null
    {
        [$query, $args] = json_decode($sql, true, 32, JSON_THROW_ON_ERROR);
        $this->queries[] = $query;
        $this->last_error = '';
        if (str_starts_with($query, 'SHOW TABLE STATUS')) {
            $this->last_error = $this->metadataFailure ? 'private metadata failure' : '';
            return $this->tablePresent ? (object) ['Name' => $args[0], 'Engine' => $this->engine] : null;
        }
        if ($this->readFailure || !$this->tablePresent) {
            $this->last_error = 'private storage read failure';
            return null;
        }
        return $this->rows[strtolower($args[1] . ':' . $args[2])] ??
            ($this->rows[$args[1] . ':' . $args[2]] ?? null);
    }

    protected function readRows(string $sql, string $format): array
    {
        [$query, $args] = json_decode($sql, true, 32, JSON_THROW_ON_ERROR);
        $this->queries[] = $query;
        $this->last_error = '';
        if (str_starts_with($query, 'SELECT option_name, option_value')) {
            $this->last_error = $GLOBALS['key_read_failure'] ?? false ? 'private option read failure' : '';
            return oauthTestOptionRows(array_slice($args, 1));
        }
        if ($this->readFailure || !$this->tablePresent) {
            $this->last_error = 'private storage read failure';
            return [];
        }
        if (str_starts_with($query, 'SHOW COLUMNS')) {
            return array_map(
                static fn(string $field, string $type): array => [
                    'Field' => $field,
                    'Type' => $type,
                    'Null' => 'NO',
                ],
                ['kind', 'id', 'data', 'expires'],
                ['varchar(16)', 'varchar(128)', 'longtext', 'bigint(20) unsigned'],
            );
        }
        if (str_starts_with($query, 'SHOW INDEX')) {
            return [
                [
                    'Non_unique' => '0',
                    'Key_name' => 'PRIMARY',
                    'Sub_part' => null,
                    'Seq_in_index' => '1',
                    'Column_name' => 'kind',
                ],
                [
                    'Non_unique' => '0',
                    'Key_name' => 'PRIMARY',
                    'Sub_part' => null,
                    'Seq_in_index' => '2',
                    'Column_name' => 'id',
                ],
            ];
        }
        $rows = $this->rows;
        if (str_contains($query, 'ORDER BY kind, id')) {
            ksort($rows, SORT_STRING);
        } elseif (str_contains($query, 'kind IN')) {
            $rows = array_filter(
                $rows,
                static fn(array $row): bool => in_array($row['kind'], ['code', 'token', 'refresh', 'consent'], true)
                    && $row['expires'] > 0
                    && $row['expires'] <= $args[1],
            );
        } elseif (str_contains($query, 'data LIKE')) {
            $rows = array_filter(
                $rows,
                static fn(array $row): bool => $row['kind'] === $args[1] && $row['kind'] === $args[2]
                    && $row['expires'] > 0 && $row['expires'] <= $args[3]
                    && str_contains($row['data'], trim($args[4], '%')),
            );
            usort($rows, static fn(array $a, array $b): int => [$a['expires'], $a['id']] <=> [$b['expires'], $b['id']]);
            $rows = array_slice($rows, 0, 1500);
        } else {
            $rows = array_filter($rows, static fn(array $row): bool => strtolower($row['kind']) === $args[1]);
        }
        return array_values($rows);
    }

    protected function readColumn(string $sql): array
    {
        [, $args] = json_decode($sql, true, 32, JSON_THROW_ON_ERROR);
        $this->last_error = '';
        return array_column(
            array_filter(
                $this->rows,
                static fn(array $row): bool => $row['kind'] === $args[1]
                    && ($row['expires'] === 0 || $row['expires'] > $args[3]),
            ),
            'data',
        );
    }

    public function replace($table, $record, $format = null): int|false
    {
        ++$this->writes;
        if ($this->replaceFailure) {
            return false;
        }
        if ($this->writeFilter) {
            $record = ($this->writeFilter)($record);
        }
        $this->rows[$record['kind'] . ':' . $record['id']] = $record;
        return 1;
    }
}

class OAuthAdminDB extends OAuthFixtureDB
{
    private OAuthFixtureDB $backing;

    public function __construct(...$ignored)
    {
        parent::__construct();
        $this->backing = $GLOBALS['oauth_test_db'];
    }

    public function prepare($sql, ...$args): string
    {
        return $this->backing->prepare($sql, ...$args);
    }

    public function query($sql): int|false
    {
        $result = $this->backing->query($sql);
        $this->last_error = $this->backing->last_error;
        return $result;
    }

    protected function readValue(string $sql): mixed
    {
        $result = $this->backing->readValue($sql);
        $this->last_error = $this->backing->last_error;
        return $result;
    }

    protected function readRow(string $sql, string $format): mixed
    {
        $result = $this->backing->readRow($sql, $format);
        $this->last_error = $this->backing->last_error;
        return $result;
    }

    protected function readRows(string $sql, string $format): array
    {
        $result = $this->backing->readRows($sql, $format);
        $this->last_error = $this->backing->last_error;
        return $result;
    }

    protected function readColumn(string $sql): array
    {
        $result = $this->backing->readColumn($sql);
        $this->last_error = $this->backing->last_error;
        return $result;
    }

    public function replace($table, $record, $format = null): int|false
    {
        $result = $this->backing->replace($table, $record, $format);
        $this->last_error = $this->backing->last_error;
        return $result;
    }

    public function hasLostConnection(): bool
    {
        return $GLOBALS['oauth_test_db']->connectionLost ?? false;
    }

    public function close(): bool
    {
        return true;
    }
}

class_alias(OAuthAdminDB::class, 'OnMyBehalf\OAuth\Database');

$GLOBALS['wpdb'] = standaloneDatabase('test_', 'memory_only_options');
