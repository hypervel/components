<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing;

use DomainException;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Routing\Pipeline;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use RuntimeException;
use Throwable;

class RoutingPipelineTest extends TestCase
{
    use VerifiesDoubles;

    public function testReportingFailureRetainsTheOriginalException(): void
    {
        $original = new RuntimeException('original');
        $failure = new LogicException('reporting failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($original))->throws($failure);
        $handler->expects('render')->never();

        $caught = $this->handleAndCatch($handler, $original);

        $this->assertSame($failure, $caught);
        $this->assertSame($original, $caught->getPrevious());
    }

    public function testRenderingFailureRetainsTheOriginalException(): void
    {
        $original = new RuntimeException('original');
        $failure = new LogicException('rendering failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($original));
        $handler->expects('render')->with(Argument::type(Request::class), Argument::same($original))->throws($failure);

        $caught = $this->handleAndCatch($handler, $original);

        $this->assertSame($failure, $caught);
        $this->assertSame($original, $caught->getPrevious());
    }

    public function testHandlingFailureRetainsItsExistingChainBeforeTheOriginalException(): void
    {
        $original = new RuntimeException('original');
        $existing = new DomainException('existing');
        $failure = new LogicException('reporting failed', previous: $existing);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($original))->throws($failure);

        $caught = $this->handleAndCatch($handler, $original);

        $this->assertSame($failure, $caught);
        $this->assertSame($existing, $caught->getPrevious());
        $this->assertSame($original, $caught->getPrevious()?->getPrevious());
    }

    public function testRethrowingTheOriginalExceptionDoesNotCreateASelfReferentialChain(): void
    {
        $original = new RuntimeException('original');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($original))->throws($original);

        $caught = $this->handleAndCatch($handler, $original);

        $this->assertSame($original, $caught);
        $this->assertNull($caught->getPrevious());
    }

    public function testSuccessfulHandlingReturnsTheRenderedResponse(): void
    {
        $original = new RuntimeException('original');
        $response = new Response('handled', 500);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($original));
        $handler->expects('render')->with(Argument::type(Request::class), Argument::same($original))->returns($response);

        $this->assertSame($response, $this->pipeline($handler)->handleThrowable(new Request, $original));
    }

    public function testExceptionHandlingConvertsResponsableUsingTheInvocationRequest(): void
    {
        $original = new RuntimeException('original');
        $request = Request::create('/failing-path');
        $custom = new class(['error' => true], 500) extends JsonResponse {
            public ?string $convertedPath = null;

            public function toResponse(mixed $request): static
            {
                $this->convertedPath = $request->path();

                return $this;
            }
        };

        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($original));
        $handler->expects('render')->with(Argument::same($request), Argument::same($original))->returns($custom);

        $container = new Container;
        $container->instance(ExceptionHandler::class, $handler);
        $container->bind(Request::class, fn () => $this->fail('Container Request should not be resolved.'));

        $result = (new ExposedRoutingPipeline($container))->handleThrowable($request, $original);

        $this->assertSame($custom, $result);
        $this->assertSame('failing-path', $custom->convertedPath);
    }

    public function testHandleCarrySkipsRequestResolutionForBuiltInResponsableResponses(): void
    {
        $requestResolutions = 0;
        $request = Request::create('/test');
        $container = new Container;
        $container->bind(Request::class, function () use (&$requestResolutions, $request): Request {
            ++$requestResolutions;

            return $request;
        });

        $pipeline = new ExposedRoutingPipeline($container);
        $json = new JsonResponse(['ok' => true]);
        $redirect = new RedirectResponse('/home');

        $this->assertSame($json, $pipeline->carryValue($json));
        $this->assertSame($redirect, $pipeline->carryValue($redirect));
        $this->assertSame(0, $requestResolutions);

        $custom = new class(['ok' => true]) extends JsonResponse {
            public bool $converted = false;

            public function toResponse(mixed $request): static
            {
                $this->converted = true;

                return $this;
            }
        };

        $this->assertSame($custom, $pipeline->carryValue($custom));
        $this->assertTrue($custom->converted);
        $this->assertSame(1, $requestResolutions);
    }

    /**
     * Handle an exception and return the handling failure.
     */
    private function handleAndCatch(ExceptionHandler $handler, Throwable $original): Throwable
    {
        try {
            $this->pipeline($handler)->handleThrowable(new Request, $original);
        } catch (Throwable $failure) {
            return $failure;
        }

        $this->fail('Expected exception handling to fail.');
    }

    /**
     * Create a routing pipeline with the given exception handler.
     */
    private function pipeline(ExceptionHandler $handler): ExposedRoutingPipeline
    {
        $container = new Container;
        $container->instance(ExceptionHandler::class, $handler);

        return new ExposedRoutingPipeline($container);
    }
}

class ExposedRoutingPipeline extends Pipeline
{
    /**
     * Handle the given exception through the routing boundary.
     */
    public function handleThrowable(Request $request, Throwable $throwable): mixed
    {
        return $this->handleException($request, $throwable);
    }

    /**
     * Handle a carried pipe value through the routing boundary.
     */
    public function carryValue(mixed $carry): mixed
    {
        return $this->handleCarry($carry);
    }
}
