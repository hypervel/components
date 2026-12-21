<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Server;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Contracts\Server\BootstrapsForServer;
use Hypervel\Contracts\Server\OnRequestInterface;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Grpc\Exceptions\ProtocolException;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\GrpcOperationResult;
use Hypervel\Grpc\GrpcOperationRunner;
use Hypervel\Grpc\Protocol\MediaType;
use Hypervel\Grpc\Protocol\MetadataCodec;
use Hypervel\Grpc\Protocol\ServiceMethod;
use Hypervel\Grpc\Protocol\StatusCodec;
use Hypervel\Grpc\ServerGrpcOperation;
use Hypervel\Grpc\StatusCode;
use Hypervel\Http\Request;
use Hypervel\HttpServer\RequestBridge;
use Hypervel\HttpServer\ResponseBridge;
use Hypervel\Server\TlsOptions;
use Hypervel\Support\FailureReporter;
use InvalidArgumentException;
use RuntimeException;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

use function array_key_exists;
use function is_string;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * Serve the isolated gRPC router on its dedicated HTTP/2 listener.
 *
 * @internal
 */
class Server implements OnRequestInterface, BootstrapsForServer
{
    private GrpcRouter $router;

    private ResponseFactory $responses;

    private ExceptionMapper $exceptions;

    private CallContextStore $contexts;

    private int $maxMetadataSize;

    private string $scheme;

    private string $serverName;

    private string $serverAddress;

    private int $serverPort;

    private GrpcOperationRunner $operations;

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * Bootstrap the application and compile the isolated route collection.
     */
    public function bootstrapForServer(string $serverName): void
    {
        $this->container->make(KernelContract::class)->bootstrap();
        $this->router = $this->container->make(GrpcRouter::class);
        $this->router->syncMiddlewareFrom($this->container->make('router'));
        $config = $this->container->make('config');
        require $config->string('grpc.server.routes');
        $this->router->compileAndWarm();
        $this->responses = $this->container->make(ResponseFactory::class);
        $this->exceptions = $this->container->make(ExceptionMapper::class);
        $this->contexts = $this->container->make(CallContextStore::class);
        $this->operations = $this->container->make(GrpcOperationRunner::class);

        $this->maxMetadataSize = $config->integer('grpc.server.max_metadata_size');
        $this->serverName = $serverName;
        $this->serverAddress = $config->string('grpc.server.host');
        $this->serverPort = $config->integer('grpc.server.port');
        /** @var array<string, mixed> $tlsConfiguration */
        $tlsConfiguration = $config->array('grpc.server.tls');
        $this->scheme = TlsOptions::fromArray($tlsConfiguration)->enabled() ? 'https' : 'http';
    }

    /**
     * Handle one request on the dedicated gRPC listener.
     */
    public function onRequest(SwooleRequest $swooleRequest, SwooleResponse $swooleResponse): void
    {
        $response = null;
        $emissionStarted = false;
        $operationHandle = null;
        $terminalException = null;
        $emissionFailure = null;
        $cancellation = null;

        try {
            CoordinatorManager::until(Constants::WORKER_START)->yield();

            $rawMethod = $this->rawMethod($swooleRequest);
            $rawPath = $this->rawPath($swooleRequest);

            if ($this->operations->hasObservers()) {
                $operationHandle = $this->operations->start(new ServerGrpcOperation(
                    $rawMethod,
                    $rawPath,
                    $swooleRequest->header,
                    $this->serverName,
                    $this->serverAddress,
                    $this->serverPort,
                ));
            }

            $response = $this->preflight($swooleRequest, $rawMethod, $rawPath);

            if ($response === null) {
                $request = RequestBridge::createFromSwoole($swooleRequest);
                RequestContext::set($request);

                try {
                    $response = $this->router->dispatch($request);
                } catch (NotFoundHttpException) {
                    $response = $this->responses->error($this->unimplemented());
                }
            }

            if ($response instanceof GrpcHttpResponse || $response instanceof GrpcStreamedResponse) {
                $response = $this->responses->finalizeForEmission($response);
            }

            $emissionStarted = true;
            $this->emitResponse($response, $swooleResponse, $request ?? null);
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                $cancellation = $throwable;

                throw $throwable;
            }

            $terminalException = $throwable;

            if ($response instanceof GrpcStreamedResponse) {
                $response->complete();
            }

            if ($emissionStarted) {
                $emissionFailure = $throwable;
                $this->exceptions->report($throwable);
                $this->completeWritableResponse($swooleResponse);

                return;
            }

            try {
                $response = $this->responses->error($this->exceptions->map($throwable));
                $emissionStarted = true;
                $this->emitResponse($response, $swooleResponse, $request ?? null);
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $cancellation = $throwable;

                    throw $throwable;
                }

                $emissionFailure = $throwable;
                $this->exceptions->report($emissionFailure);
                $this->completeWritableResponse($swooleResponse);
            }
        } finally {
            if ($response instanceof GrpcStreamedResponse) {
                $response->complete();
            }

            $this->contexts->forget();

            if ($operationHandle !== null && $cancellation === null) {
                $operationHandle->finish($this->operationResult($response, $terminalException, $emissionFailure));
            } elseif ($operationHandle !== null) {
                // A canceled call sent no final status; a handler failure that preceded it stays the outcome.
                try {
                    $operationHandle->finish(new GrpcOperationResult(null, $terminalException ?? $cancellation, 1));
                } catch (Throwable $throwable) {
                    // The unwinding cancellation keeps precedence; an observer failure is still reported.
                    FailureReporter::report($throwable);
                }
            }
        }
    }

    /**
     * Send the response with compression left to the gRPC message encoder.
     */
    private function emitResponse(Response $response, SwooleResponse $swooleResponse, ?Request $request): void
    {
        // HTTP compression is server-wide. An empty Content-Encoding opts out in
        // Swoole without adding a header to the gRPC metadata.
        if ($swooleResponse->header('content-encoding', '') === false) {
            throw new RuntimeException('Unable to disable HTTP compression for the gRPC response.');
        }

        ResponseBridge::send($response, $swooleResponse, protocol: 'HTTP/2', request: $request);
    }

    /**
     * Build the final logical server result after response emission.
     */
    private function operationResult(
        ?Response $response,
        ?Throwable $terminalException,
        ?Throwable $emissionFailure,
    ): GrpcOperationResult {
        if ($emissionFailure !== null) {
            return new GrpcOperationResult(null, $emissionFailure, 1);
        }

        if ($response instanceof GrpcHttpResponse || $response instanceof GrpcStreamedResponse) {
            $finalFields = $response->trailers();

            foreach (['grpc-status', 'grpc-message', 'grpc-status-details-bin'] as $name) {
                if (array_key_exists($name, $finalFields)) {
                    continue;
                }

                $value = $response->headers->get($name);

                if ($value !== null) {
                    $finalFields[$name] = $value;
                }
            }

            $status = StatusCodec::parse($finalFields, $response->getStatusCode(), true);
        } elseif ($response instanceof Response) {
            $status = StatusCodec::fromHttpStatus($response->getStatusCode());
        } else {
            $status = null;
        }

        return new GrpcOperationResult($status, $terminalException, 1);
    }

    /**
     * Reject requests that cannot enter gRPC route dispatch.
     */
    private function preflight(
        SwooleRequest $request,
        string $method,
        string $path,
    ): ?Response {
        if (($request->server['server_protocol'] ?? null) !== 'HTTP/2') {
            return new Response('', Response::HTTP_VERSION_NOT_SUPPORTED);
        }

        if ($method !== 'POST') {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        $contentType = $request->header['content-type'] ?? null;
        $mediaType = is_string($contentType) ? MediaType::parse($contentType) : null;

        if ($mediaType === null || ! $mediaType->isProtobuf()) {
            return new Response('', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        if ($this->requestMetadataSize($request, $method, $path) > $this->maxMetadataSize) {
            return $this->responses->error(new RpcException(
                StatusCode::ResourceExhausted,
                'The inbound gRPC metadata exceeds the configured limit.',
            ));
        }

        $te = $request->header['te'] ?? null;

        if (! is_string($te) || strtolower(trim($te, " \t")) !== 'trailers') {
            return $this->responses->error(new RpcException(
                StatusCode::Internal,
                'The gRPC request must include te: trailers.',
            ));
        }

        if (! $this->isCanonicalPath($path)) {
            return $this->responses->error($this->unimplemented());
        }

        return null;
    }

    /**
     * Calculate the transport-observable inbound HTTP/2 header-list size.
     */
    private function requestMetadataSize(SwooleRequest $request, string $method, string $path): int
    {
        $authority = $request->header['host'] ?? '';

        if (! is_string($authority)) {
            throw new ProtocolException('The gRPC request authority is malformed.');
        }

        $headers = [
            ':method' => $method,
            ':scheme' => $this->scheme,
            ':authority' => $authority,
            ':path' => $path,
        ];

        foreach ($request->header as $name => $value) {
            $name = strtolower((string) $name);

            if ($name !== 'host' && ! str_starts_with($name, ':')) {
                $headers[$name] = $value;
            }
        }

        try {
            return MetadataCodec::wireSize($headers);
        } catch (InvalidArgumentException $exception) {
            throw new ProtocolException('The gRPC request metadata is malformed.', previous: $exception);
        }
    }

    /**
     * Determine whether a request path is one exact canonical service method.
     */
    private function isCanonicalPath(string $path): bool
    {
        if (! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '?')) {
            return false;
        }

        try {
            return ServiceMethod::parse($path)->path() === $path;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Return the untouched transport method.
     */
    private function rawMethod(SwooleRequest $request): string
    {
        $method = $request->server['request_method'] ?? '';

        return is_string($method) ? $method : '';
    }

    /**
     * Return the untouched path, including the exposed query string.
     */
    private function rawPath(SwooleRequest $request): string
    {
        $path = $request->server['request_uri'] ?? '';

        if (! is_string($path)) {
            return '';
        }

        $query = $request->server['query_string'] ?? null;

        if (is_string($query) && $query !== '' && ! str_contains($path, '?')) {
            return "{$path}?{$query}";
        }

        return $path;
    }

    /**
     * Build the standard unknown-method failure.
     */
    private function unimplemented(): RpcException
    {
        return new RpcException(
            StatusCode::Unimplemented,
            'The requested gRPC method is not implemented.',
        );
    }

    /**
     * Best-effort close a response after emission has started.
     */
    private function completeWritableResponse(SwooleResponse $response): void
    {
        try {
            if ($response->isWritable()) {
                $response->end();
            }
        } catch (Throwable) {
            // A partially emitted HTTP/2 stream cannot be replaced or repaired.
        }
    }
}
