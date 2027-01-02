<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Hypervel\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Hypervel\Http\Request;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

use function Hypervel\Coroutine\parallel;
use function usleep;

class DeferredCallbackIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
    }

    public function testRestoringDeferredWorkKeepsEachRequestsCallbacksSeparate(): void
    {
        $this->assertFalse($this->app->resolvedScoped(DeferredCallbackCollection::class));
        $called = false;
        defer(function () use (&$called): void {
            $called = true;
        });
        $this->assertTrue($called);

        $this->withDefer();

        $request = static function (): array {
            $called = false;
            defer(function () use (&$called): void {
                $called = true;
            });
            usleep(5000);
            $before = $called;
            (new InvokeDeferredCallbacks)->terminate(new Request, new Response);

            return [$before, $called];
        };

        $this->assertSame([[false, true], [false, true]], parallel([$request, $request]));
    }
}
