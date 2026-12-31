<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Integration;

use Exception;
use Hypervel\Sentry\Integration\ExceptionContextIntegration;
use Hypervel\Tests\Sentry\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\State\Scope;

use function compact;
use function Sentry\withScope;

class ExceptionContextIntegrationTest extends TestCase
{
    public function testExceptionContextIntegrationIsRegistered(): void
    {
        $integration = $this->getSentryHubFromContainer()->getIntegration(ExceptionContextIntegration::class);

        $this->assertInstanceOf(ExceptionContextIntegration::class, $integration);
    }

    #[DataProvider('invokeDataProvider')]
    public function testInvoke(Exception $exception, ?array $expectedContext): void
    {
        withScope(function (Scope $scope) use ($exception, $expectedContext): void {
            $scope->setExtra('order_id', 123);
            $event = Event::createEvent();

            $event = $scope->applyToEvent($event, EventHint::fromArray(compact('exception')));

            $this->assertNotNull($event);

            $exceptionContext = $event->getExtra()['exception_context'] ?? null;

            $this->assertSame($expectedContext, $exceptionContext);
            $this->assertSame(123, $event->getExtra()['order_id']);
        });
    }

    /**
     * Provide exceptions and the exception context expected on their events.
     */
    public static function invokeDataProvider(): iterable
    {
        yield 'Exception without context method -> no exception context' => [
            new Exception('Exception without context.'),
            null,
        ];

        $context = ['some' => 'context', 'password' => 'secret'];

        yield 'Exception with context method returning array of context' => [
            self::generateExceptionWithContext($context),
            ['some' => 'context', 'password' => 'REDACTED'],
        ];

        yield 'Exception with context method returning string of context' => [
            self::generateExceptionWithContext('Invalid context, expects array'),
            null,
        ];
    }

    /**
     * Generate an exception whose context method returns the given value.
     */
    private static function generateExceptionWithContext(mixed $context): Exception
    {
        return new class($context) extends Exception {
            /**
             * Create a new exception with the given context.
             */
            public function __construct(
                private readonly mixed $context,
            ) {
                parent::__construct('Exception with context.');
            }

            /**
             * Get the exception context.
             */
            public function context(): mixed
            {
                return $this->context;
            }
        };
    }
}
