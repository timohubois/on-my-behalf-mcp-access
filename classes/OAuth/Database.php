<?php

/** Dedicated native database connection; OAuth statements must never reconnect or retry. */

declare(strict_types=1);

namespace OnMyBehalf\OAuth;

use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class Database extends \wpdb
{
    private bool $connectionLost = false;

    public function __construct(
        string $dbuser,
        #[\SensitiveParameter] string $dbpassword,
        string $dbname,
        string $dbhost,
    ) {
        try {
            parent::__construct($dbuser, $dbpassword, $dbname, $dbhost);
        } catch (Throwable $error) {
            // Native initialization can register the query filter before Store owns this instance.
            try {
                $this->close();
            } catch (Throwable) {
                // Preserve the original initialization failure.
            }
            throw $error;
        }
    }

    public function close(): bool
    {
        try {
            return parent::close();
        } finally {
            // wpdb::prepare() leaves a query filter that retains this instance.
            remove_filter('query', [$this, 'remove_placeholder_escape'], 0);
        }
    }

    /** wpdb retries error 2006. Other connection-loss errors must also stop subsequent SQL. */
    public function query($query): int|bool
    {
        if ($this->connectionLost) {
            throw new RuntimeException('OAuth database connection was lost; the operation was not retried.');
        }
        $result = parent::query($query);
        if ($result === false && $this->dbh instanceof \mysqli) {
            // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb exposes only a diagnostic string for errors other than its reconnect case.
            $code = mysqli_errno($this->dbh);
            if (in_array($code, [1927, 2006, 2013, 2055, 4031], true)) {
                $this->check_connection();
            }
        }
        return $result;
    }

    /** WordPress normally reconnects and retries here, which would lose our transaction and lock. */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Overrides wpdb::check_connection().
    public function check_connection(mixed $allow_bail = true): bool
    {
        $this->connectionLost = true;
        throw new RuntimeException('OAuth database connection was lost; the operation was not retried.');
    }

    /** Optional OAuth failures must not render a WordPress database error page or credentials. */
    public function bail(mixed $message, mixed $error_code = '500'): bool
    {
        throw new RuntimeException('OAuth database connection is unavailable.');
    }

    public function hasLostConnection(): bool
    {
        return $this->connectionLost;
    }
}
