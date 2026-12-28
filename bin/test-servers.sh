#!/usr/bin/env bash

# Start test servers for integration testing.
#
# Usage: ./bin/test-servers.sh [engine]
#
# Starts HTTP (19501), TCP (19502), WebSocket (19503), HTTP v2 (19505),
# Hypervel HTTP Server (19506), mTLS (19507), and SNI-only TLS (19508).
#
# Press Ctrl+C to stop all servers.

set -e

if (( $# > 1 )) || [[ $# == 1 && $1 != engine ]]; then
    echo "Usage: $0 [engine]" >&2
    exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"

# Track child PIDs for cleanup (these are session leaders via setsid)
PIDS=()
SIGNAL_RECEIVED=0

cleanup() {
    # One-shot guard — prevent double-run from INT+EXIT
    trap - INT TERM EXIT

    echo ""
    echo "Stopping test servers..."
    rm -f /tmp/test-servers-ready

    # Send SIGTERM to each server's process group (negative PID).
    # setsid makes each server a session leader, so -$pid targets
    # the master process and all its worker children.
    for pid in "${PIDS[@]}"; do
        kill -TERM -- "-$pid" 2>/dev/null || true
    done

    # Grace period for Swoole's graceful shutdown path.
    # Must be longer than server.settings.max_wait_time (default 3s).
    sleep 5

    for pid in "${PIDS[@]}"; do
        kill -9 -- "-$pid" 2>/dev/null || true
    done

    # Only force exit 0 for intentional signal shutdown (Ctrl+C).
    # On error (set -e), let the original exit status propagate.
    if [ "$SIGNAL_RECEIVED" -eq 1 ]; then
        exit 0
    fi
}

trap 'SIGNAL_RECEIVED=1; cleanup' INT TERM
trap cleanup EXIT

# Wait for a server to respond on a given port before continuing.
# Polls every second for up to 30 seconds.
wait_for_server() {
    local port=$1
    local label=$2
    local max=30

    for i in $(seq 1 $max); do
        if curl -sf "http://127.0.0.1:${port}/up" > /dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done

    echo "ERROR: ${label} on port ${port} failed to start within ${max}s"
    exit 1
}

# Wait for a server to accept TCP connections without assuming an HTTP route.
wait_for_tcp() {
    local port=$1
    local label=$2
    local max=30

    for i in $(seq 1 $max); do
        if { exec 3<>"/dev/tcp/127.0.0.1/${port}"; } 2>/dev/null; then
            exec 3>&-
            exec 3<&-
            return 0
        fi
        sleep 1
    done

    echo "ERROR: ${label} on port ${port} failed to start within ${max}s"
    exit 1
}

start_engine() {
    echo "Starting engine test servers..."

    setsid php "$PROJECT_DIR/tests/Integration/Engine/Fixtures/http_server.php" &
    PIDS+=($!)
    echo "  HTTP server started on port 19501 (PID: $!)"

    setsid php "$PROJECT_DIR/tests/Integration/Engine/Fixtures/tcp_packet_server.php" &
    PIDS+=($!)
    echo "  TCP packet server started on port 19502 (PID: $!)"

    setsid php "$PROJECT_DIR/tests/Integration/Engine/Fixtures/websocket_server.php" &
    PIDS+=($!)
    echo "  WebSocket server started on port 19503 (PID: $!)"

    setsid php "$PROJECT_DIR/tests/Integration/Engine/Fixtures/http_server_v2.php" &
    PIDS+=($!)
    echo "  HTTP v2 server started on port 19505 (PID: $!)"

    setsid php "$PROJECT_DIR/tests/Integration/HttpServer/Fixtures/server.php" &
    PIDS+=($!)
    echo "  Hypervel HTTP Server starting on port 19506 (PID: $!)..."

    setsid php "$PROJECT_DIR/tests/Integration/HttpServer/Fixtures/tls_server.php" mtls 19507 &
    PIDS+=($!)
    echo "  mTLS test server starting on port 19507 (PID: $!)..."

    setsid php "$PROJECT_DIR/tests/Integration/HttpServer/Fixtures/tls_server.php" sni 19508 &
    PIDS+=($!)
    echo "  SNI-only TLS test server starting on port 19508 (PID: $!)..."

    wait_for_tcp 19501 "HTTP"
    wait_for_tcp 19502 "TCP packet"
    wait_for_tcp 19503 "WebSocket"
    wait_for_tcp 19505 "HTTP v2"
    wait_for_server 19506 "Hypervel HTTP Server"
    wait_for_tcp 19507 "mTLS"
    wait_for_tcp 19508 "SNI-only TLS"
}

start_engine

# Signal readiness for CI — the sentinel file tells callers all servers are up
touch /tmp/test-servers-ready

echo ""
echo "All servers running. Press Ctrl+C to stop."
echo ""

# Wait for all background processes
wait
