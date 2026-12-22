<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Providers;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;
use Hypervel\Core\Events\BeforeWorkerStart;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\ArrayMaintenanceMode;
use Hypervel\Foundation\Console\CliDumper;
use Hypervel\Foundation\DevCommands;
use Hypervel\Foundation\Http\HtmlDumper;
use Hypervel\Foundation\MaintenanceModeManager;
use Hypervel\Foundation\Providers\FoundationServiceProvider;
use Hypervel\Foundation\WorkerCachedMaintenanceMode;
use Hypervel\Http\Request;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\DateFactory;
use Hypervel\Support\Facades\Date;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;
use Swoole\Server;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\VarDumper\VarDumper;

use function array_column;
use function array_filter;
use function array_key_exists;
use function get_error_handler;
use function Hypervel\Coroutine\wait;
use function restore_error_handler;
use function set_error_handler;
use function symlink;
use function trigger_error;

class FoundationServiceProviderTest extends TestCase
{
    use VerifiesDoubles;

    public function testRequestHasValidSignatureMacroIsRegistered(): void
    {
        $this->assertTrue(Request::hasMacro('hasValidSignature'));
    }

    public function testRequestHasValidRelativeSignatureMacroIsRegistered(): void
    {
        $this->assertTrue(Request::hasMacro('hasValidRelativeSignature'));
    }

    public function testRequestHasValidSignatureWhileIgnoringMacroIsRegistered(): void
    {
        $this->assertTrue(Request::hasMacro('hasValidSignatureWhileIgnoring'));
    }

    public function testRequestHasValidRelativeSignatureWhileIgnoringMacroIsRegistered(): void
    {
        $this->assertTrue(Request::hasMacro('hasValidRelativeSignatureWhileIgnoring'));
    }

    public function testRequestValidateMacroIsRegistered(): void
    {
        $this->assertTrue(Request::hasMacro('validate'));
    }

    public function testRequestValidateWithBagMacroIsRegistered(): void
    {
        $this->assertTrue(Request::hasMacro('validateWithBag'));
    }

    public function testConsoleScheduleSingletonIsRegistered(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $this->assertInstanceOf(Schedule::class, $schedule);
        $this->assertSame($schedule, $this->app->make(Schedule::class));
    }

    public function testDevelopmentCommandsAreRegistered(): void
    {
        $artisan = $this->app->make(Kernel::class)->getArtisan();

        $this->assertTrue($artisan->has('dev'));
        $this->assertTrue($artisan->has('dev:list'));
    }

    public function testDefaultDevelopmentProcessesAreRegistered(): void
    {
        $this->assertFileDoesNotExist(base_path('package.json'));
        $this->assertSame(['server', 'queue'], array_column(DevCommands::commands(), 'name'));
    }

    public function testClockSingletonIsRegistered(): void
    {
        $clock = $this->app->make(ClockInterface::class);

        $this->assertInstanceOf(ClockInterface::class, $clock);
        $this->assertSame($clock, $this->app->make(ClockInterface::class));
    }

    public function testClockReturnsCarbonImmutable(): void
    {
        $this->assertSame(
            CarbonImmutable::class,
            $this->app->make(ClockInterface::class)->now()::class
        );
    }

    public function testClockHonorsCarbonTestTime(): void
    {
        Carbon::setTestNow($expected = CarbonImmutable::parse('2026-07-03 12:34:56', 'UTC'));

        $this->assertSame(
            $expected->format('Y-m-d H:i:s.u P'),
            $this->app->make(ClockInterface::class)->now()->format('Y-m-d H:i:s.u P')
        );
    }

    public function testClockAgreesWithDateFacadeAndNowHelper(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-07-03 12:34:56', 'UTC'));

        $clockNow = $this->app->make(ClockInterface::class)->now();

        $this->assertSame(CarbonImmutable::class, $clockNow::class);
        $this->assertSame(now()->format('Y-m-d H:i:s.u P'), $clockNow->format('Y-m-d H:i:s.u P'));
        $this->assertSame(Date::now()->format('Y-m-d H:i:s.u P'), $clockNow->format('Y-m-d H:i:s.u P'));
    }

    public function testClockReturnsCarbonImmutableWhenDateFacadeUsesBaseCarbonImmutable(): void
    {
        Date::useClass(BaseCarbonImmutable::class);

        $this->assertSame(
            CarbonImmutable::class,
            $this->app->make(ClockInterface::class)->now()::class
        );
    }

    public function testDateFactorySingletonIsRegistered(): void
    {
        $date = $this->app->make('date');

        $this->assertSame(DateFactory::class, $date::class);
        $this->assertSame($date, $this->app->make('date'));
        $this->assertSame($date, Date::getFacadeRoot());
    }

    public function testMaintenanceModeRefreshIntervalIsConfigured(): void
    {
        $this->assertSame(5, $this->app->make('config')->integer('app.maintenance.refresh_interval'));

        config(['app.maintenance.refresh_interval' => 11]);
        $this->app->forgetInstance(MaintenanceModeContract::class);

        $mode = $this->app->make(MaintenanceModeContract::class);

        $this->assertInstanceOf(WorkerCachedMaintenanceMode::class, $mode);
        $this->assertSame(
            11,
            (new ReflectionClass($mode))->getProperty('refreshInterval')->getValue($mode)
        );
    }

    #[WithConfig('app.maintenance.driver', 'array')]
    #[WithConfig('app.maintenance.refresh_interval', 0)]
    public function testWorkerStartupDiscardsMaintenanceStateReadDuringBoot(): void
    {
        $this->assertFalse($this->app->isDownForMaintenance());
        $driver = $this->app->make(MaintenanceModeManager::class)->driver();
        $driver->activate(['retry' => 5]);

        $this->app->make('events')->dispatch(new BeforeWorkerStart(Double::for(Server::class)->strict()->instance(), 0));

        $this->assertTrue($this->app->isDownForMaintenance());
    }

    public function testArrayMaintenanceModeDriverIsAvailable(): void
    {
        $this->app->make('config')->set('app.maintenance.driver', 'array');

        $driver = (new MaintenanceModeManager($this->app))->driver();

        $this->assertInstanceOf(ArrayMaintenanceMode::class, $driver);
    }

    #[DataProvider('dumperFormatValues')]
    public function testSetDumperFormatInstallsHypervelHandlerAndRestoresEnvironment(
        string $format,
        string $expectedDumper,
    ): void {
        $handlerProperty = new ReflectionProperty(VarDumper::class, 'handler');
        $originalHandler = $handlerProperty->getValue();
        $originalFormatExists = array_key_exists('VAR_DUMPER_FORMAT', $_SERVER);
        $originalFormat = $_SERVER['VAR_DUMPER_FORMAT'] ?? null;
        $sentinelHandler = static function (): void {
        };

        unset($_SERVER['VAR_DUMPER_FORMAT']);
        VarDumper::setHandler($sentinelHandler);
        $_SERVER['VAR_DUMPER_FORMAT'] = $format;

        try {
            (new FoundationServiceProvider($this->app))->registerDumper();

            $this->assertSame($format, $_SERVER['VAR_DUMPER_FORMAT']);
            $handler = $handlerProperty->getValue();
            $this->assertNotSame($sentinelHandler, $handler);
            $capturedDumpers = array_filter(
                (new ReflectionFunction($handler))->getStaticVariables(),
                static fn (mixed $value): bool => $value instanceof $expectedDumper,
            );
            $this->assertCount(1, $capturedDumpers);
        } finally {
            unset($_SERVER['VAR_DUMPER_FORMAT']);
            VarDumper::setHandler($originalHandler);

            if ($originalFormatExists) {
                $_SERVER['VAR_DUMPER_FORMAT'] = $originalFormat;
            }
        }
    }

    public static function dumperFormatValues(): array
    {
        return [
            'CLI' => ['cli', CliDumper::class],
            'HTML' => ['html', HtmlDumper::class],
            'blank' => ['', CliDumper::class],
            'unknown' => ['unknown', CliDumper::class],
        ];
    }

    #[TestWith([CliDumper::class])]
    #[TestWith([HtmlDumper::class])]
    public function testOverlappingDumpsKeepForwardingWarningsToTheOriginalHandler(string $dumperClass): void
    {
        $format = $_SERVER['VAR_DUMPER_FORMAT'] ?? null;
        unset($_SERVER['VAR_DUMPER_FORMAT']);
        $original = VarDumper::setHandler(null);
        $warnings = [];
        $previous = set_error_handler(static function (int $level, string $message) use (&$warnings): void {
            $warnings[] = $message;
        });

        try {
            $dumperClass::register(__DIR__, '');
            $handler = (new ReflectionProperty(VarDumper::class, 'handler'))->getValue();
            $dumper = (new ReflectionFunction($handler))->getStaticVariables()['dumper'];

            if ($dumper instanceof CliDumper) {
                (new ReflectionProperty($dumper, 'output'))->setValue($dumper, new NullOutput);
            } else {
                $dumper->setOutput('php://memory');
            }

            $value = new class {
                public function __debugInfo(): array
                {
                    trigger_error('before', E_USER_WARNING);
                    wait(static fn () => VarDumper::dump(new RuntimeException('nested')));
                    trigger_error('after', E_USER_WARNING);

                    return [];
                }
            };

            VarDumper::dump($value);
            $this->assertSame(['before', 'after'], $warnings);
        } finally {
            restore_error_handler();
            VarDumper::setHandler($original);
            if ($format !== null) {
                $_SERVER['VAR_DUMPER_FORMAT'] = $format;
            }
        }

        $this->assertSame($previous, get_error_handler());
    }

    #[TestWith([false], 'view inside the application')]
    #[TestWith([true], 'view outside the application with a matching path prefix')]
    public function testDumperResolvesBladeSourceFromSymlinkedCompiledDirectory(bool $outsideApplication): void
    {
        $filesystem = new Filesystem;
        $root = ParallelTesting::tempDir('FoundationDumperSource');
        $originalBasePath = $this->app->basePath();
        $directory = $outsideApplication
            ? $root . '/app-dump-sources'
            : $root . '/app/storage/framework/dump-sources';
        $filesystem->deleteDirectory($root);
        $originalFormatExists = array_key_exists('VAR_DUMPER_FORMAT', $_SERVER);
        $originalFormat = $_SERVER['VAR_DUMPER_FORMAT'] ?? null;
        unset($_SERVER['VAR_DUMPER_FORMAT']);
        $originalHandler = VarDumper::setHandler(null);

        try {
            $this->app->setBasePath($root . '/app');
            $filesystem->ensureDirectoryExists($directory);
            symlink($directory, $directory . '/linked');
            config(['view.compiled' => $directory . '/linked/compiled']);
            $this->app->forgetInstance('blade.compiler');
            $this->app->make('view.engine.resolver')->forget('blade');

            $_SERVER['VAR_DUMPER_FORMAT'] = 'html';
            (new FoundationServiceProvider($this->app))->registerDumper();
            $path = $directory . '/example.blade.php';
            $filesystem->put($path, "/**PATH /another/view.blade.php ENDPATH**/ @dump('example value')");

            $output = $this->app->make('view')->file($path)->render();

            $this->assertStringContainsString(
                $outsideApplication ? $path : 'storage/framework/dump-sources/example.blade.php',
                $output,
            );
        } finally {
            unset($_SERVER['VAR_DUMPER_FORMAT']);
            VarDumper::setHandler($originalHandler);

            if ($originalFormatExists) {
                $_SERVER['VAR_DUMPER_FORMAT'] = $originalFormat;
            }

            $this->app->setBasePath($originalBasePath);
            $filesystem->deleteDirectory($root);
        }
    }
}
