#!/usr/bin/env bash

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

project="hypervel-ssh-$$-$RANDOM"
compose=(docker compose --env-file /dev/null -p "$project" -f tests/Integration/Ssh/Fixtures/compose.yaml)

cleanup() {
    if (( $? != 0 )); then
        "${compose[@]}" logs --no-color --tail 200 || true
    fi
    "${compose[@]}" down --volumes --timeout 10 --rmi local
}
trap cleanup EXIT

"${compose[@]}" build ssh-server-a tests
"${compose[@]}" up -d --wait --wait-timeout 90 ssh-server-a ssh-server-b ssh-server-c redis
mounts=()
if [[ -x vendor/bin/paratest ]]; then
    mounts=(-v "$PWD/vendor:/app/vendor:ro")
fi
"${compose[@]}" run --rm -T "${mounts[@]}" tests "$@"
