#!/usr/bin/env bash
# Owned disposable MariaDB only; no TCP listener and no Devstack database access.
set -euo pipefail
cd "$(dirname "$0")/../.."
: "${MARIADB_BIN:?Set MARIADB_BIN to the directory containing mariadbd and mariadb-install-db}"
owned="$(mktemp -d /tmp/on-my-behalf-oauth-db.XXXXXX)"
db_pid=""
cleanup() {
  if [[ -n "$db_pid" ]]; then kill "$db_pid" 2>/dev/null || true; wait "$db_pid" 2>/dev/null || true; fi
  rm -rf "$owned"
}
trap cleanup EXIT
"$MARIADB_BIN/mariadb-install-db" --no-defaults --datadir="$owned/data" --auth-root-authentication-method=normal >"$owned/install.log" 2>&1
"$MARIADB_BIN/mariadbd" --no-defaults --datadir="$owned/data" --socket="$owned/mysql.sock" --skip-networking --pid-file="$owned/pid" --log-error="$owned/error.log" &
db_pid=$!
for attempt in {1..100}; do
  if "$MARIADB_BIN/mariadb-admin" --no-defaults --socket="$owned/mysql.sock" -u root ping >/dev/null 2>&1; then break; fi
  sleep 0.1
done
ON_MY_BEHALF_OAUTH_TEST_SOCKET="$owned/mysql.sock" php tests/standalone/oauth.php
