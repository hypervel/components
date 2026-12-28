#!/usr/bin/env bash

# Start host fixtures manually. Use bin/run-server-tests.sh for isolated tests.
#
# Usage:
#   ./bin/test-servers.sh              # Start all servers
#   ./bin/test-servers.sh engine       # Start engine servers only
#   ./bin/test-servers.sh grpc         # Start gRPC servers only
#   ./bin/test-servers.sh reverb       # Start Reverb servers only
#   ./bin/test-servers.sh engine grpc  # Start selected groups
#
# Groups:
#   engine  — HTTP (19501), TCP (19502), WebSocket (19503), HTTP v2 (19505),
#             Hypervel HTTP Server (19506), mTLS (19507), SNI-only TLS (19508)
#   grpc    — Hypervel plaintext (19520), grpc-go plaintext (19521),
#             Hypervel TLS (19522), grpc-go TLS (19523), tenancy (19530)
#   reverb  — Single-worker (19510), Redis scaling (19511), multi-worker (19512),
#             cross-server A (19513), cross-server B (19514),
#             scaling+multi-worker (19515)
#
# Press Ctrl+C to stop all servers.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
pids=()
cleanup() {
    trap - INT TERM EXIT
    # Stop whole groups, including Swoole and ParaTest workers.
    for pid in "${pids[@]}"; do
        kill -TERM -- "-$pid" 2>/dev/null || true
    done
    local deadline=$((SECONDS + 5))
    for pid in "${pids[@]}"; do
        while kill -0 -- "-$pid" 2>/dev/null; do
            if (( SECONDS >= deadline )); then
                kill -KILL -- "-$pid" 2>/dev/null || true
                break
            fi
            sleep 0.1
        done
    done
}
trap 'exit 130' INT
trap 'exit 143' TERM
trap cleanup EXIT

start() {
    local port=$1 probe=$2
    shift 2
    setsid "$@" &
    local pid=$!
    pids+=("$pid")

    while (( SECONDS < deadline )) && kill -0 "$pid" 2>/dev/null; do
        if [[ $probe == http ]]; then
            if curl -fs --max-time 1 "http://127.0.0.1:$port/up" >/dev/null; then
                return
            fi
        elif timeout 1 bash -c 'exec 3<>"/dev/tcp/127.0.0.1/$1"' probe "$port" 2>/dev/null; then
            return
        fi
        sleep 0.1
    done
    echo "Server on port $port failed to start: $*" >&2
    exit 1
}

start_engine() {
    local engine=tests/Integration/Engine/Fixtures
    local http=tests/Integration/HttpServer/Fixtures
    start 19501 tcp php "$engine/http_server.php"
    start 19502 tcp php "$engine/tcp_packet_server.php"
    start 19503 tcp php "$engine/websocket_server.php"
    start 19505 tcp php "$engine/http_server_v2.php"
    start 19506 http php "$http/server.php"
    start 19507 tcp php "$http/tls_server.php" mtls 19507
    start 19508 tcp php "$http/tls_server.php" sni 19508
}

start_grpc() {
    local grpc=tests/Integration/Grpc/Fixtures
    start 19520 tcp env GRPC_TEST_SERVER_PORT=19520 GRPC_TEST_SERVER_COMPRESSION=gzip php "$grpc/server.php"
    start 19522 tcp env GRPC_TEST_SERVER_PORT=19522 GRPC_TEST_SERVER_COMPRESSION=gzip \
        GRPC_TEST_SERVER_CERT="$grpc/Tls/server.crt" GRPC_TEST_SERVER_KEY="$grpc/Tls/server.key" php "$grpc/server.php"
    start 19530 tcp php "$grpc/Tenancy/server.php"
    start 19521 tcp env GRPC_GO_SERVER_PORT=19521 .tmp/grpc-interop/server
    start 19523 tcp env GRPC_GO_SERVER_PORT=19523 GRPC_GO_SERVER_CERT="$grpc/Tls/server.crt" \
        GRPC_GO_SERVER_KEY="$grpc/Tls/server.key" .tmp/grpc-interop/server
}

start_reverb() {
    local server=tests/Integration/Reverb/Fixtures/server.php
    start 19510 http env REVERB_SERVER_PORT=19510 php "$server"
    start 19511 http env REVERB_SERVER_PORT=19511 REVERB_SCALING_ENABLED=true php "$server"
    start 19512 http env REVERB_SERVER_PORT=19512 REVERB_TEST_WORKER_NUM=2 php "$server"
    start 19513 http env REVERB_SERVER_PORT=19513 REVERB_SCALING_ENABLED=true php "$server"
    start 19514 http env REVERB_SERVER_PORT=19514 REVERB_SCALING_ENABLED=true php "$server"
    start 19515 http env REVERB_SERVER_PORT=19515 REVERB_SCALING_ENABLED=true REVERB_TEST_WORKER_NUM=2 php "$server"
}

run_tests() {
    local group=$1
    shift
    export TEST_SERVER_HOST=127.0.0.1
    case "$group" in
        engine)
            vendor/bin/paratest --testsuite=engine "$@" --fail-on-empty-test-suite
            ;;
        grpc)
            vendor/bin/paratest "$@" --fail-on-empty-test-suite tests/Integration/Grpc
            .tmp/grpc-interop/client
            GRPC_GO_CLIENT_TARGET=127.0.0.1:19522 GRPC_GO_CLIENT_CA=tests/Integration/Grpc/Fixtures/Tls/ca.crt \
                GRPC_GO_CLIENT_SERVER_NAME=localhost .tmp/grpc-interop/client
            ;;
        reverb)
            vendor/bin/paratest --max-processes=15 "$@" --fail-on-empty-test-suite tests/Integration/Reverb
            ;;
    esac
}

test_args=()
if [[ ${1:-} == --run ]]; then
    shift
    test_args=("$@")
    server_groups=("${1:-}")
else
    server_groups=("$@")
    if (( $# == 0 )); then
        server_groups=(engine grpc reverb)
    fi
    if [[ " ${server_groups[*]} " == *" grpc "* ]]; then
        mkdir -p .tmp/grpc-interop
        (cd tests/Integration/Grpc/Fixtures/Interop && timeout 180 go build -o "$OLDPWD/.tmp/grpc-interop/" ./server ./client)
    fi
fi

for group in "${server_groups[@]}"; do
    deadline=$((SECONDS + 60))
    case "$group" in
        engine) start_engine ;;
        grpc) start_grpc ;;
        reverb) start_reverb ;;
        *) echo "Usage: $0 [engine|grpc|reverb ...] or $0 --run <engine|grpc|reverb> [ParaTest options]" >&2; exit 2 ;;
    esac
done

for pid in "${pids[@]}"; do
    kill -0 "$pid" || exit 1
done

tests=
if (( ${#test_args[@]} )); then
    # Give the background shell function its own process group.
    set -m
    run_tests "${test_args[@]}" &
    tests=$!
    pids+=("$tests")
    set +m
else
    echo "All servers running. Press Ctrl+C to stop."
fi

status=0
wait -n -p finished || status=$?
if [[ $finished == "$tests" ]]; then
    exit "$status"
fi
echo "Test server PID $finished exited unexpectedly (status $status)." >&2
exit 1
