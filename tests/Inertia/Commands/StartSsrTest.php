<?php

declare(strict_types=1);

namespace Hypervel\Tests\Inertia\Commands;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Inertia\Commands\StartSsr;
use Hypervel\Inertia\Ssr\HttpGateway;
use Hypervel\Inertia\Ssr\SsrException;
use Hypervel\Tests\Inertia\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Process\Process;

use function dirname;
use function file_put_contents;

class StartSsrTest extends TestCase
{
    use VerifiesDoubles;

    /** @var null|list<string> */
    protected ?array $processCommand = null;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('inertia.ssr.enabled', true);
        config()->set('inertia.ssr.bundle', __FILE__);
    }

    /**
     * @param list<string> $command
     */
    protected function fakeProcess(array $command = ['true']): void
    {
        $this->app->bind(Process::class, function ($app, $params) use ($command) {
            $this->processCommand = $params['command'];

            return new Process($command);
        });
    }

    public function testErrorWhenSsrIsDisabled(): void
    {
        config()->set('inertia.ssr.enabled', false);

        $this->artisan('inertia:start-ssr')
            ->assertLine('Inertia SSR is not enabled. Enable it via the `inertia.ssr.enabled` config option.')
            ->assertExitCode(1);
    }

    public function testErrorWhenConfiguredBundleNotFound(): void
    {
        config()->set('inertia.ssr.bundle', '/nonexistent/path/ssr.mjs');

        $this->artisan('inertia:start-ssr')
            ->assertLine('Inertia SSR bundle not found at the configured path: "/nonexistent/path/ssr.mjs"')
            ->assertExitCode(1);
    }

    public function testErrorWhenNoBundleConfiguredAndDetectionFails(): void
    {
        config()->set('inertia.ssr.bundle', null);

        $this->artisan('inertia:start-ssr')
            ->assertLine('Inertia SSR bundle not found. Set the correct Inertia SSR bundle path in your `inertia.ssr.bundle` config.')
            ->assertExitCode(1);
    }

    public function testBundleIsAutoDetectedWhenNotConfigured(): void
    {
        $this->fakeProcess();
        config(['inertia.ssr' => ['enabled' => true]]);

        $bundlePath = base_path('bootstrap/ssr/ssr.mjs');
        @mkdir(dirname($bundlePath), recursive: true);
        file_put_contents($bundlePath, '');

        try {
            $this->artisan('inertia:start-ssr')->assertExitCode(0);

            $this->assertSame($bundlePath, $this->processCommand[1]);
        } finally {
            @unlink($bundlePath);
            @rmdir(base_path('bootstrap/ssr'));
        }
    }

    public function testRuntimeDefaultsToNode(): void
    {
        $this->fakeProcess();
        config()->set('inertia.ssr', [
            'enabled' => true,
            'bundle' => __FILE__,
        ]);

        $this->artisan('inertia:start-ssr')->assertExitCode(0);

        $this->assertSame('node', $this->processCommand[0]);
    }

    public function testRuntimeCanBeConfigured(): void
    {
        $this->fakeProcess();
        config()->set('inertia.ssr.runtime', 'bun');

        $this->artisan('inertia:start-ssr')->assertExitCode(0);

        $this->assertSame('bun', $this->processCommand[0]);
    }

    public function testRuntimeCanBeAnAbsolutePath(): void
    {
        $this->fakeProcess();
        config()->set('inertia.ssr.runtime', '/usr/local/bin/node');

        $this->artisan('inertia:start-ssr')->assertExitCode(0);

        $this->assertSame('/usr/local/bin/node', $this->processCommand[0]);
    }

    public function testRuntimeOptionOverridesConfig(): void
    {
        $this->fakeProcess();
        config()->set('inertia.ssr.runtime', 'bun');

        $this->artisan('inertia:start-ssr', ['--runtime' => '/custom/path/node'])->assertExitCode(0);

        $this->assertSame('/custom/path/node', $this->processCommand[0]);
    }

    public function testEnsureRuntimeExistsFailsWhenRuntimeNotFound(): void
    {
        config()->set('inertia.ssr.ensure_runtime_exists', true);
        config()->set('inertia.ssr.runtime', 'nonexistent-runtime-binary');

        $this->artisan('inertia:start-ssr')
            ->assertLine('SSR runtime "nonexistent-runtime-binary" could not be found.')
            ->assertExitCode(1);
    }

    public function testEnsureRuntimeExistsPassesWhenRuntimeFound(): void
    {
        $this->fakeProcess();
        config()->set('inertia.ssr.ensure_runtime_exists', true);
        config()->set('inertia.ssr.runtime', 'php');

        $this->artisan('inertia:start-ssr')->assertExitCode(0);
    }

    public function testRuntimeIsNotCheckedByDefault(): void
    {
        $this->fakeProcess();
        config()->set('inertia.ssr.runtime', 'nonexistent-runtime-binary');

        $this->artisan('inertia:start-ssr')->assertExitCode(0);

        $this->assertSame('nonexistent-runtime-binary', $this->processCommand[0]);
    }

    public function testSsrServerIsStoppedBeforeStartingByDefault(): void
    {
        $this->fakeProcess();

        $mock = Double::for(HttpGateway::class)->strict();
        $mock->expects('checkHealth')->returns(true);
        $mock->expects('shutdown')->returns(true);
        $this->app->instance(HttpGateway::class, $mock);

        $this->artisan('inertia:start-ssr')->assertExitCode(0);
    }

    public function testSsrServerIsNotStoppedWhenTheNoStopBeforeStartOptionIsUsed(): void
    {
        $this->fakeProcess();

        $mock = Double::for(HttpGateway::class)->strict();
        $mock->expects('checkHealth')->never();
        $mock->expects('shutdown')->never();
        $this->app->instance(HttpGateway::class, $mock);

        $this->artisan('inertia:start-ssr', ['--no-stop-before-start' => true])->assertExitCode(0);
    }

    public function testReturnsFailureWhenTheChildProcessFails(): void
    {
        $this->fakeProcess([PHP_BINARY, '-r', 'exit(1);']);

        $this->artisan('inertia:start-ssr')->assertExitCode(1);
    }

    public function testStopsTheChildWhenReportingFails(): void
    {
        $process = new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "SSR error\n"); sleep(10);']);
        $this->app->bind(Process::class, static fn (): Process => $process);
        $failure = new RuntimeException('Reporting failed.');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::type(SsrException::class), [])->throws($failure);
        $this->app->instance(ExceptionHandler::class, $handler);

        try {
            try {
                (void) $this->artisan('inertia:start-ssr', ['--no-stop-before-start' => true]);
                $this->fail('The reporting failure was not propagated.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertFalse($process->isRunning());
        } finally {
            $process->stop(0);
        }
    }

    public function testRegistersTerminationSignalsThroughTheCommandRegistry(): void
    {
        $this->fakeProcess();

        $registry = Double::for(SignalRegistry::class)->strict();
        $registry->expects('register')
            ->with(Argument::type(StartSsr::class), [SIGINT, SIGQUIT, SIGTERM], Argument::type('callable'));
        $registry->expects('unregister')->with(Argument::type(StartSsr::class), null);

        $command = $this->app->make(StartSsr::class);
        (new ReflectionProperty($command, 'signalRegistry'))->setValue($command, $registry);

        $this->artisan('inertia:start-ssr')->assertExitCode(0);
    }
}
