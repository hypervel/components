#!/usr/bin/env bash

# Run all four databases in isolation, or one configured connection.
#
# Usage:
#   ./bin/run-database-tests.sh all
#   ./bin/run-database-tests.sh mysql
#   ./bin/run-database-tests.sh pgsql -p 3 --filter=EloquentPrunableTest
#
# The shared suite covers core database tests outside the driver directories
# and package Database/*Test.php files. The connection's suite adds tests under
# its matching driver directories.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

case "${1:-}" in
    all)
        shift
        if [[ ! -x vendor/bin/paratest ]]; then
            echo 'Run composer install before starting the database suites.' >&2
            exit 1
        fi

        compose=(docker compose --env-file /dev/null -p "hypervel-database-$$-$RANDOM" -f tests/Integration/Database/Fixtures/compose.yaml)
        trap '"${compose[@]}" down --volumes --timeout 10' EXIT
        "${compose[@]}" up -d --wait --wait-timeout 90 pgsql mysql mariadb
        "${compose[@]}" run --rm -T tests "$@"
        exit
        ;;
    mysql) clients=(mysql mysqldump) ;;
    mariadb) clients=(mariadb mariadb-dump) ;;
    pgsql) clients=(psql pg_dump) ;;
    sqlite) clients=(sqlite3) ;;
    *)
        echo "Usage: $0 <all|mysql|mariadb|pgsql|sqlite> [ParaTest options]" >&2
        exit 2
        ;;
esac
export DB_CONNECTION="$1"
shift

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

echo "Running database tests on $DB_CONNECTION"
exec vendor/bin/paratest --testsuite="database,$DB_CONNECTION" "$@"
