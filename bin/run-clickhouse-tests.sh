#!/usr/bin/env bash

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

mounts=()
case "${1:-}" in
    single) ;;
    cluster) mounts=(-v /var/run/docker.sock:/var/run/docker.sock) ;;
    *) echo "Usage: $0 <single|cluster> [ParaTest options]" >&2; exit 2 ;;
esac
if [[ -x vendor/bin/paratest ]]; then
    mounts+=(-v "$PWD/vendor:/app/vendor:ro")
fi

compose=(docker compose --env-file /dev/null -p "hypervel-clickhouse-$$-$RANDOM" -f tests/Integration/ClickHouse/Fixtures/compose.yml --profile "$1")
cleanup() {
    if (( $? != 0 )); then
        "${compose[@]}" logs --no-color --tail 200 || true
    fi
    "${compose[@]}" --profile tests down --volumes --timeout 10 --rmi local
}
trap cleanup EXIT
"${compose[@]}" build "tests-$1"
"${compose[@]}" up -d --wait --wait-timeout 120
"${compose[@]}" run --rm -T "${mounts[@]}" "tests-$1" "$@"
