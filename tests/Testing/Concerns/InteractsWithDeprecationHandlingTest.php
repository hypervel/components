<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Concerns;

use ErrorException;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Foundation\Testing\Concerns\InteractsWithDeprecationHandling;
use Hypervel\Tests\TestCase;

use function error_get_last;
use function get_error_handler;
use function restore_error_handler;
use function set_error_handler;
use function trigger_error;

class InteractsWithDeprecationHandlingTest extends TestCase
{
    use InteractsWithDeprecationHandling;

    protected bool $deprecationsFound = false;

    /**
     * Install the test deprecation handler.
     */
    protected function setUp(): void
    {
        parent::setUp();

        set_error_handler(function (): void {
            $this->deprecationsFound = true;
        });
    }

    /**
     * Restore the test error handlers.
     */
    protected function tearDown(): void
    {
        $this->deprecationsFound = false;

        HandleExceptions::flushHandlersState($this);

        parent::tearDown();
    }

    public function testWithDeprecationHandling(): void
    {
        $this->withDeprecationHandling();

        trigger_error('Something is deprecated', E_USER_DEPRECATED);

        $this->assertTrue($this->deprecationsFound);
    }

    public function testWithoutDeprecationHandling(): void
    {
        $this->withoutDeprecationHandling();

        $this->expectExceptionObject(new ErrorException('Something is deprecated'));

        trigger_error('Something is deprecated', E_USER_DEPRECATED);
    }

    public function testRepeatedTogglesRestoreTheOriginalHandlerAndItsErrorLevels(): void
    {
        $sentinel = get_error_handler();
        $handler = static fn (): never => throw new ErrorException('Unexpected warning');
        set_error_handler($handler, E_USER_DEPRECATED);

        $this->withoutDeprecationHandling()->withoutDeprecationHandling();
        @trigger_error('Suppressed', E_USER_WARNING);
        $this->assertSame('Suppressed', error_get_last()['message'] ?? null);
        $this->withDeprecationHandling()->withDeprecationHandling();

        $this->assertSame($handler, get_error_handler());
        @trigger_error('Still suppressed', E_USER_WARNING);
        restore_error_handler();
        $this->assertSame($sentinel, get_error_handler());
    }

    public function testRestorationWaitsForANewerHandlerToBeRemoved(): void
    {
        $original = get_error_handler();
        $this->withoutDeprecationHandling();
        $newer = static fn (): bool => true;
        set_error_handler($newer);

        $this->withDeprecationHandling();
        $this->assertSame($newer, get_error_handler());
        restore_error_handler();
        $this->withDeprecationHandling();
        $this->assertSame($original, get_error_handler());
    }

    public function testItCanRestoreANullHandler(): void
    {
        $original = set_error_handler(null);

        try {
            $this->withoutDeprecationHandling()->withoutDeprecationHandling()->withDeprecationHandling();
            $this->assertNull(get_error_handler());
        } finally {
            restore_error_handler();
        }

        $this->assertSame($original, get_error_handler());
    }
}
