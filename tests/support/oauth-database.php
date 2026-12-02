<?php

/** Minimal wpdb contract backed by a fresh owned database on an explicitly supplied local UNIX socket. */

declare(strict_types=1);

// phpcs:disable WordPress.DB.RestrictedClasses.mysql__PDO -- Use PDO for the socket-only fixture database behind the wpdb double.

// phpcs:ignore PSR1.Classes.ClassDeclaration.MissingNamespace -- This double uses the original API class name and namespace.
final class OAuthNativeDB extends wpdb
{
    public string $prefix = 'test_';
    public string $last_error = '';
    public PDO $pdo;
    /** Attempted data-changing statements, including failed/rolled-back writes; not DDL or transaction control. */
    public int $writes = 0;
    private string $socket;
    private string $database;
    public function __construct(string $socket)
    {
        if (!str_starts_with($socket, '/tmp/on-my-behalf-oauth-db.')) {
            throw new RuntimeException('Only the owned test socket is allowed.');
        }
        $this->socket = $socket;
        $this->database = 'on_my_behalf_test_' . bin2hex(random_bytes(8));
        $this->pdo = $this->connect();
        $this->pdo->exec('CREATE DATABASE `' . $this->database . '`');
        $this->reconnect();
    }
    private function connect(): PDO
    {
        return new PDO('mysql:unix_socket=' . $this->socket, 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
    public function reconnect(): void
    {
        $this->pdo = $this->connect();
        $this->pdo->exec('USE `' . $this->database . '`');
    }
    public function dispose(): void
    {
        $this->pdo->exec('DROP DATABASE `' . $this->database . '`');
    }
    public function prepare(string $sql, ...$args): string
    {
        // Credential option stand-ins stay in memory, separate from real OAuth-table SQL.
        if (str_contains($sql, 'option_value')) {
            return wp_json_encode([$sql, $args]);
        }
        $index = 0;
        return preg_replace_callback(
            '/%[isd]/',
            function ($match) use ($args, &$index) {
                $arg = $args[$index++];
                return match ($match[0]) {
                    '%i' => '`' . str_replace('`', '``', $arg) . '`',
                    '%d' => (string) (int) $arg,
                    default => $this->pdo->quote((string) $arg),
                };
            },
            $sql,
        );
    }
    public function query(string $sql): int|false
    {
        $this->last_error = '';
        if (str_starts_with($sql, '[')) {
            [$query, $args] = json_decode($sql, true, 512, JSON_THROW_ON_ERROR);
            if (str_starts_with($query, 'INSERT IGNORE INTO %i (option_name')) {
                return add_option($args[1], $args[2], '', $args[3]) ? 1 : 0;
            }
            if (str_starts_with($query, 'UPDATE %i SET option_value')) {
                return ($GLOBALS['test_options'][$args[3]] ?? null) === $args[5]
                    && update_option($args[3], $args[1], $args[2])
                    ? 1
                    : 0;
            }
            if (
                str_starts_with($query, 'DELETE FROM %i WHERE option_name')
                && ($GLOBALS['test_options'][$args[1]] ?? null) === $args[3]
            ) {
                unset($GLOBALS['test_options'][$args[1]]);
                return 1;
            }
            throw new RuntimeException('Unexpected in-memory credential query.');
        }
        if (preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE)\b/i', $sql)) {
            ++$this->writes;
        }
        return $this->pdo->exec($sql);
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_var(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_row(string $sql, $format = null): mixed
    {
        $row = $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return $format === ARRAY_A ? $row : (object) $row;
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_results(string $sql, $format = null): array
    {
        if (str_starts_with($sql, '[')) {
            [$query, $args] = json_decode($sql, true, 512, JSON_THROW_ON_ERROR);
            if (!str_starts_with($query, 'SELECT option_name, option_value')) {
                throw new RuntimeException('Unexpected in-memory credential read.');
            }
            $this->last_error =
                $GLOBALS['key_read_failure'] ?? false ? 'synthetic credential read failure' : '';
            return oauthTestOptionRows(array_slice($args, 1));
        }
        $this->last_error = '';
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Match the API name exercised by the test double.
    public function get_col(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }
    public function replace(string $table, array $row): int
    {
        ++$this->writes;
        $statement = $this->pdo->prepare(
            'REPLACE INTO `' . $table . '` (kind,id,data,expires) VALUES (?,?,?,?)',
        );
        $statement->execute([$row['kind'], $row['id'], $row['data'], $row['expires']]);
        return $statement->rowCount();
    }
}
