<?php

declare(strict_types=1);

use Hypervel\HttpServer\ResponseBridge;
use Swoole\Constant;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as HttpFoundationRequest;
use Symfony\Component\HttpFoundation\Response as HttpFoundationResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (posix_setsid() === -1) {
    throw new RuntimeException('Unable to isolate the fixture process group.');
}

define('BASE_PATH', __DIR__);
$config = require dirname(__DIR__, 3) . '/src/foundation/config/server.php';
$settings = $config['settings'];
unset($settings[Constant::OPTION_PID_FILE], $settings['document_root']);
$settings['enable_static_handler'] = false;
$settings[Constant::OPTION_WORKER_NUM] = 1;
$settings[Constant::OPTION_REACTOR_NUM] = 1;
$settings[Constant::OPTION_LOG_FILE] = '/dev/stderr';

if ($settings[Constant::OPTION_HTTP_COMPRESSION]) {
    $settings[Constant::OPTION_HTTP_COMPRESSION_MIN_LENGTH] = 100;
}

$server = new Server('127.0.0.1', 0, $config['mode']);
$server->set($settings);
$server->on('WorkerStart', static function (Server $server): void {
    fwrite(STDOUT, 'READY ' . $server->ports[0]->port . "\n");
});
$server->on('Request', static function (Request $request, Response $response): void {
    $body = str_repeat('0123456789', 10);
    $headers = ['Content-Type' => 'text/plain'];
    $result = match ($request->server['request_uri']) {
        '/' => new HttpFoundationResponse(str_repeat('0123456789', 300000), headers: $headers),
        '/buffered' => new HttpFoundationResponse($body, headers: $headers + ['Content-Length' => strlen($body), 'Vary' => 'Origin']),
        '/short' => new HttpFoundationResponse(substr($body, 1), headers: $headers),
        // Level zero keeps the encoded body above the compression threshold.
        '/encoded' => new HttpFoundationResponse(gzencode($body, 0), headers: $headers + ['Content-Encoding' => 'gzip']),
        '/stream' => new StreamedResponse(static function () use ($body): void {
            echo $body;
        }, headers: $headers),
        '/file' => (new BinaryFileResponse(__FILE__, headers: $headers))->prepare(HttpFoundationRequest::create('/file')),
    };

    ResponseBridge::send($result, $response, $request->server['server_protocol']);
});
$server->start();
