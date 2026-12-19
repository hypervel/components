<?php

declare(strict_types=1);

$directory = __DIR__ . '/../../Integration/HttpServer/Fixtures/Tls';
$mode = $argv[1];
$protocols = $mode === 'tls12' ? STREAM_CRYPTO_METHOD_TLSv1_2_SERVER : STREAM_CRYPTO_METHOD_TLS_SERVER;
$host = $mode === 'wrong-name' ? '127.0.0.2' : '127.0.0.1';
$context = stream_context_create(['ssl' => [
    'local_cert' => $directory . '/server.crt',
    'local_pk' => $directory . '/server.key',
    'verify_peer' => $mode === 'mutual',
    'verify_peer_name' => false,
    'cafile' => $directory . '/ca.crt',
]]);
$server = stream_socket_server("tcp://{$host}:0", $error, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    throw new RuntimeException($message, $error);
}

echo stream_socket_get_name($server, false), "\n";
fflush(STDOUT);

// Close after each reply without advertising it, so the next send has to check liveness.
for ($attempt = 0; $attempt < 5; ++$attempt) {
    $socket = @stream_socket_accept($server, 5);
    if ($socket === false) {
        break;
    }

    try {
        stream_set_timeout($socket, 3);
        $slow = $mode === 'reconnect' && $attempt > 0;
        if ($slow) {
            usleep(200000);
        }

        if (! @stream_socket_enable_crypto($socket, true, $protocols)) {
            continue;
        }
        while (($line = fgets($socket)) !== "\r\n") {
            if ($line === false) {
                continue 2;
            }
        }
        if ($slow) {
            usleep(200000);
        }
        $protocol = stream_get_meta_data($socket)['crypto']['protocol'];
        @fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($protocol) . "\r\n\r\n{$protocol}");
    } finally {
        fclose($socket);
    }
}

fclose($server);
