#!/usr/bin/env bash

# Run database integration tests for one Hypervel database connection.
#
# Usage:
#   ./bin/run-database-tests.sh mysql
#   ./bin/run-database-tests.sh pgsql -p 3 --filter=EloquentPrunableTest
#
# The shared suite covers core database tests outside the driver directories
# and package Database/*Test.php files. The connection's suite adds tests under
# its matching driver directories.

set -euo pipefail

case "${1:-}" in
    mysql) clients=(mysql mysqldump) ;;
    mariadb) clients=(mariadb mariadb-dump) ;;
    pgsql) clients=(psql pg_dump) ;;
    sqlite) clients=(sqlite3) ;;
    *)
        echo "Usage: $0 <mysql|mariadb|pgsql|sqlite> [ParaTest options]" >&2
        exit 2
        ;;
esac
export DB_CONNECTION="$1"
shift

cd "$(dirname "${BASH_SOURCE[0]}")/.."

missing=()
for client in "${clients[@]}"; do
    command -v "$client" >/dev/null || missing+=("$client")
done

if (( ${#missing[@]} )); then
    echo "Missing commands for $DB_CONNECTION schema tests: ${missing[*]}" >&2
    # Options can select tests that need no client. Let ParaTest enforce that selection.
    if (( $# == 0 )); then
        exit 1
    fi
fi

exec vendor/bin/paratest --testsuite="database,$DB_CONNECTION" "$@"
