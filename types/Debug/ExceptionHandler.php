<?php

declare(strict_types=1);

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Exceptions;
use Symfony\Component\HttpFoundation\Response;

use function PHPStan\Testing\assertType;

function assertExceptionHandlerContractTypes(
    ExceptionHandler $handler,
    Handler $concreteHandler,
    Throwable $exception,
): void {
    assertType('array<mixed>', $handler->contextForException($exception));
    assertType('array<mixed>', $handler->buildContextForException($exception));

    assertType('array<mixed>', $concreteHandler->contextForException($exception));
    assertType('array<mixed>', $concreteHandler->buildContextForException($exception));

    assertType('array<mixed>', Exceptions::contextForException($exception));
    assertType('array<mixed>', Exceptions::buildContextForException($exception));

    $handler->afterResponse(static function ($response, $thrown, $request): Response {
        assertType(Response::class, $response);
        assertType(Throwable::class, $thrown);
        assertType(Request::class, $request);

        return $response;
    });

    $handler->afterResponse(static function (): void {
    });

    Exceptions::afterResponse(static function ($response, $thrown, $request): void {
        assertType(Response::class, $response);
        assertType(Throwable::class, $thrown);
        assertType(Request::class, $request);
    });
}
