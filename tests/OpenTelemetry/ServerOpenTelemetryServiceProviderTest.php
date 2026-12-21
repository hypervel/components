<?php

declare(strict_types=1);

namespace Hypervel\Tests\OpenTelemetry;

use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\ArtisanStarting;
use Hypervel\Console\Events\BeforeExecute;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\ServerProcess\Events\AfterProcessHandle;
use Hypervel\ServerProcess\Events\BeforeProcessHandle;

use function getenv;
use function putenv;

class ServerOpenTelemetryServiceProviderTest extends TestCase
{
    protected string|false $originalRunningInConsole;

    protected function setUp(): void
    {
        $this->originalRunningInConsole = getenv('APP_RUNNING_IN_CONSOLE');
        putenv('APP_RUNNING_IN_CONSOLE=false');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->originalRunningInConsole === false
                ? putenv('APP_RUNNING_IN_CONSOLE')
                : putenv("APP_RUNNING_IN_CONSOLE={$this->originalRunningInConsole}");
        }
    }

    public function testServerModeRegistersNoStandaloneCliLifecycle(): void
    {
        $events = $this->app->make(Dispatcher::class);

        $this->assertFalse($this->app->runningInConsole());
        $this->assertFalse($events->hasListeners(BeforeExecute::class));
        $this->assertFalse($events->hasListeners(AfterExecute::class));
        $this->assertFalse($events->hasListeners(ArtisanStarting::class));
        $this->assertTrue($events->hasListeners(AfterWorkerStart::class));
        $this->assertTrue($events->hasListeners(BeforeProcessHandle::class));
        $this->assertTrue($events->hasListeners(AfterProcessHandle::class));
    }
}
