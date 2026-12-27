<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Bootstrap;

use Error;
use ErrorException;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Config\Repository as Config;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Log\LogManager;
use Hypervel\Support\Env;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Monolog\ErrorHandler;
use Monolog\Handler\NullHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Symfony\Component\Console\Output\StreamOutput;
use Throwable;
use WeakReference;

use function array_filter;
use function array_slice;
use function count;
use function error_clear_last;
use function error_get_last;
use function error_reporting;
use function fclose;
use function file_get_contents;
use function fwrite;
use function gc_collect_cycles;
use function get_error_handler;
use function get_exception_handler;
use function ini_get;
use function ini_set;
use function mkdir;
use function restore_error_handler;
use function restore_exception_handler;
use function set_error_handler;
use function set_exception_handler;
use function sprintf;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_set_timeout;
use function stream_socket_pair;
use function stream_socket_shutdown;
use function substr_count;
use function trigger_error;

class HandleExceptionsTest extends TestCase
{
    use VerifiesDoubles;

    protected $app;

    protected Config $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app = Application::setInstance(new Application);

        $this->app->instance('config', $this->config = new Config([
            'logging' => [
                'deprecations' => [
                    'channel' => 'null',
                    'trace' => false,
                ],
                'channels' => [
                    'null' => [
                        'driver' => 'monolog',
                        'handler' => NullHandler::class,
                    ],
                ],
            ],
        ]));

        (new ReflectionClass(Application::class))
            ->getProperty('hasBeenBootstrapped')
            ->setValue($this->app, true);
    }

    protected function handleExceptions(): HandleExceptions
    {
        return tap(new HandleExceptions, function ($instance) {
            (new ReflectionClass($instance))->getProperty('app')->setValue($instance, $this->app);
        });
    }

    /**
     * Route the null channel to a logger that records its messages.
     */
    protected function getRealLogger(): TestHandler
    {
        $handler = new TestHandler;

        $manager = new LogManager($this->app);
        $manager->extend('capture', fn (): Monolog => new Monolog('testbench', [$handler]));

        $this->config->set('logging.channels.null', ['driver' => 'capture']);
        $this->app->instance(LogManager::class, $manager);

        return $handler;
    }

    protected function tearDown(): void
    {
        Application::setInstance(null);
        HandleExceptions::flushState($this);
        Env::getRepository()->clear('LOG_DEPRECATIONS_WHILE_TESTING');

        parent::tearDown();
    }

    public function testPhpDeprecations(): void
    {
        $handler = $this->getRealLogger();

        $this->handleExceptions()->handleError(
            E_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertTrue($handler->hasWarningThatContains(sprintf(
            '%s in %s on line %s',
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        )));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeprecationLoggingPreservesCancellationDuringLoggerResolution(bool $throwingCleanup): void
    {
        $cancellation = new CanceledException('canceled');
        $cancellation = $throwingCleanup ? new RuntimeException('cleanup failed', 0, $cancellation) : $cancellation;
        $this->app->bind(LogManager::class, fn () => throw $cancellation);

        try {
            $this->handleExceptions()->handleDeprecationError(
                'Deprecated behavior',
                __FILE__,
                __LINE__,
            );

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    /**
     * Install the application handlers above a known stack entry.
     */
    private function bootstrapHandlers(): callable
    {
        set_error_handler($sentinel = static fn (): bool => false);
        $this->app->instance('env', 'testing');
        Env::getRepository()->set('LOG_DEPRECATIONS_WHILE_TESTING', 'true');
        $this->app->bootstrapWith([HandleExceptions::class]);

        return $sentinel;
    }

    #[WithoutErrorHandler]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWarningsRemainIsolatedWhileANullChannelListenerIsSuspended(bool $restoreFirst): void
    {
        $sentinel = $this->bootstrapHandlers();
        $handler = get_error_handler();
        $paused = new Channel;
        $resume = new Channel;
        $this->app->make('events')->listen(MessageLogged::class, static function () use ($paused, $resume): void {
            $paused->push(true);
            $resume->pop(2);
        });

        $reporter = Coroutine::create(static fn (): bool => trigger_error('Report', E_USER_DEPRECATED));
        try {
            $this->assertTrue($paused->pop(2));
            $this->assertSame($handler, get_error_handler());
            $this->assertWarningConverted();

            set_error_handler(static fn (): bool => true);
            if ($restoreFirst) {
                restore_error_handler();
            }
        } finally {
            $resume->push(true);
            $this->assertTrue(Coroutine::joinUninterruptibly([$reporter], 2));
        }
        if (! $restoreFirst) {
            restore_error_handler();
        }

        $this->assertSame($handler, get_error_handler());
        $this->assertWarningConverted();
        restore_error_handler();
        $this->assertSame($sentinel, get_error_handler());
    }

    /**
     * Check that a real PHP warning still reaches the framework.
     */
    private function assertWarningConverted(): void
    {
        try {
            trigger_error('Sibling warning', E_USER_WARNING);
            $this->fail('The warning did not reach Hypervel.');
        } catch (ErrorException $exception) {
            $this->assertSame('Sibling warning', $exception->getMessage());
        }
    }

    #[WithoutErrorHandler]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOverlappingForwardedReportsKeepTheMonologHandlerAndStackDepth(): void
    {
        $directory = ParallelTesting::tempDir('DeprecationReports');
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $files->makeDirectory($directory, 0777, true);
        $this->config->set('logging.channels.deprecations', ['driver' => 'single', 'path' => $directory . '/reports.log']);
        $sentinel = $this->bootstrapHandlers();
        $records = new TestHandler;
        (new ErrorHandler(new Monolog('errors', [$records])))->registerErrorHandler();
        $monolog = get_error_handler();
        $paused = new Channel;
        $first = new Channel;
        $second = new Channel;
        $this->app->make('events')->listen(MessageLogged::class, static function (MessageLogged $event) use ($paused, $first, $second): void {
            $paused->push(true);
            (str_starts_with($event->message, 'First') ? $first : $second)->pop(3);
        });

        [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_timeout($reader, 2);
        try {
            $outer = Coroutine::create(static fn (): bool => trigger_error('First report', E_USER_DEPRECATED));
            $this->assertTrue($paused->pop(2));
            $read = Coroutine::create(static function () use ($reader, &$contents): void {
                $contents = Utils::tryGetContents($reader);
            });
            $inner = Coroutine::create(static fn (): bool => trigger_error('Second report', E_USER_DEPRECATED));
            $this->assertTrue($paused->pop(2));
            fwrite($writer, 'contents');
            stream_socket_shutdown($writer, STREAM_SHUT_WR);
            $this->assertTrue(Coroutine::joinUninterruptibly([$read], 2));
            $this->assertSame('contents', $contents);
            $second->push(true);
            $this->assertTrue(Coroutine::joinUninterruptibly([$inner], 2));
            $first->push(true);
            $this->assertTrue(Coroutine::joinUninterruptibly([$outer], 2));

            $this->assertSame(2, substr_count(file_get_contents($directory . '/reports.log'), 'report in '));
            $this->assertSame($monolog, get_error_handler());
            $this->assertWarningConverted();
            $this->assertTrue($records->hasWarningThatContains('Sibling warning'));
            restore_error_handler();
            restore_error_handler();
            $this->assertSame($sentinel, get_error_handler());
        } finally {
            $second->close();
            $first->close();
            fclose($writer);
            Coroutine::joinUninterruptibly(array_filter([$outer ?? null, $read ?? null, $inner ?? null]), 3);
            fclose($reader);
            $files->deleteDirectory($directory);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[WithoutErrorHandler]
    public function testReportingGuardAppliesOnlyToTheReporterAndClearsAfterFailure(bool $cancel): void
    {
        $this->bootstrapHandlers();
        $failure = $cancel ? new CanceledException : new RuntimeException;
        $messages = [];
        $this->app->make('events')->listen(MessageLogged::class, function (MessageLogged $event) use (&$messages, &$handled, $failure): void {
            $messages[] = $event->message;
            if (count($messages) === 1) {
                @trigger_error('Nested report', E_USER_DEPRECATED);
                $handled = get_error_handler()(E_USER_WARNING, 'Nested warning', __FILE__, __LINE__);
                Coroutine::fork(static function () use (&$messages): void {
                    try {
                        trigger_error('Child warning', E_USER_WARNING);
                    } catch (ErrorException $exception) {
                        $messages[] = $exception->getMessage();
                    }
                });
                throw $failure;
            }
        });

        try {
            trigger_error('Outer report', E_USER_DEPRECATED);
            $this->assertFalse($cancel);
        } catch (CanceledException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertFalse($handled);
        $this->assertSame(['Child warning'], array_slice($messages, 1));
        $this->assertWarningConverted();
    }

    public function testShutdownDoesNotRetainTheHandlerOfADiscardedApplication(): void
    {
        $previous = new class {
            /**
             * Register a handler callable only from this scope.
             */
            public function __construct()
            {
                set_error_handler([$this, 'handle']);
            }

            /**
             * Ignore the error.
             */
            private function handle(): bool
            {
                return true;
            }
        };
        $reference = WeakReference::create($previous);
        $app = $this->bootstrappableApplication();
        (new HandleExceptions)->bootstrap($app);
        HandleExceptions::release($app);
        restore_error_handler();
        unset($previous);
        gc_collect_cycles();

        $this->assertNull($reference->get());
    }

    public function testPhpDeprecationsWithStackTraces(): void
    {
        $handler = $this->getRealLogger();

        $this->config->set('logging.deprecations', [
            'channel' => 'null',
            'trace' => true,
        ]);

        $this->handleExceptions()->handleError(
            E_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertTrue($handler->hasWarningThatContains('str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated'));

        $exception = $handler->getRecords()[0]->context['exception'];

        $this->assertInstanceOf(ErrorException::class, $exception);
        $this->assertSame(E_DEPRECATED, $exception->getSeverity());
        $this->assertSame('/home/user/hypervel/routes/web.php', $exception->getFile());
        $this->assertSame(17, $exception->getLine());
        $this->assertNotEmpty($exception->getTrace());
    }

    public function testEnsuresDeprecationsDriver(): void
    {
        // The stack writes to the capture channel because an unconfigured channel
        // falls back to the emergency logger, which writes to stdout.
        $handler = $this->getRealLogger();

        $this->config->set('logging.channels.stack', [
            'driver' => 'stack',
            'channels' => ['null'],
            'ignore_exceptions' => false,
        ]);
        $this->config->set('logging.deprecations', [
            'channel' => 'stack',
            'trace' => false,
        ]);

        $this->handleExceptions()->handleError(
            E_USER_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertTrue($handler->hasWarningThatContains(sprintf(
            '%s in %s on line %s',
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        )));
        $this->assertSame(
            [
                'driver' => 'stack',
                'channels' => ['null'],
                'ignore_exceptions' => false,
            ],
            $this->config->get('logging.channels.deprecations')
        );
    }

    public function testNullValueAsChannelUsesNullDriver(): void
    {
        $this->app->instance(LogManager::class, new LogManager($this->app));

        $this->config->set('logging.deprecations', [
            'channel' => null,
            'trace' => false,
        ]);

        $this->handleExceptions()->handleError(
            E_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertSame(
            [
                'driver' => 'monolog',
                'handler' => NullHandler::class,
            ],
            $this->config->get('logging.channels.deprecations')
        );
    }

    public function testMissingDeprecationOptionsUseTheNullChannelWithoutATrace(): void
    {
        $logger = Double::for(LogManager::class)->strict();
        $this->app->instance(LogManager::class, $logger);
        $this->config->set('logging.deprecations', []);

        $logger->expects('channel')->with('deprecations')->returns($logger);
        $logger->expects('warning')->with(sprintf(
            '%s in %s on line %s',
            'Deprecated behavior',
            __FILE__,
            42,
        ));

        $this->handleExceptions()->handleDeprecationError(
            'Deprecated behavior',
            __FILE__,
            42,
        );

        $this->assertSame(
            [
                'driver' => 'monolog',
                'handler' => NullHandler::class,
            ],
            $this->config->get('logging.channels.deprecations'),
        );
    }

    #[DataProvider('invalidDeprecationConfigurationProvider')]
    public function testInvalidDeprecationConfigurationFailsLoudly(mixed $configuration, string $key): void
    {
        $this->app->instance(LogManager::class, Double::for(LogManager::class)->strict());
        $this->config->set('logging.deprecations', $configuration);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($key);

        $this->handleExceptions()->handleDeprecationError(
            'Deprecated behavior',
            __FILE__,
            __LINE__,
        );
    }

    /**
     * Provide unsupported deprecation configuration shapes.
     */
    public static function invalidDeprecationConfigurationProvider(): array
    {
        return [
            'legacy scalar' => ['null', 'logging.deprecations'],
            'unknown channel' => [['channel' => 'missing', 'trace' => false], 'logging.channels.missing'],
        ];
    }

    public function testUserDeprecations(): void
    {
        $handler = $this->getRealLogger();

        $this->handleExceptions()->handleError(
            E_USER_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertTrue($handler->hasWarningThatContains(sprintf(
            '%s in %s on line %s',
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        )));
    }

    public function testUserDeprecationsWithStackTraces(): void
    {
        $handler = $this->getRealLogger();

        $this->config->set('logging.deprecations', [
            'channel' => 'null',
            'trace' => true,
        ]);

        $this->handleExceptions()->handleError(
            E_USER_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertTrue($handler->hasWarningThatContains('str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated'));

        $exception = $handler->getRecords()[0]->context['exception'];

        $this->assertInstanceOf(ErrorException::class, $exception);
        $this->assertSame(E_USER_DEPRECATED, $exception->getSeverity());
        $this->assertSame('/home/user/hypervel/routes/web.php', $exception->getFile());
        $this->assertSame(17, $exception->getLine());
        $this->assertNotEmpty($exception->getTrace());
    }

    public function testEnsuresNullDeprecationsDriver(): void
    {
        $this->app->instance(LogManager::class, new LogManager($this->app));

        $this->handleExceptions()->handleError(
            E_USER_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertSame(
            NullHandler::class,
            $this->config->get('logging.channels.deprecations.handler')
        );
    }

    public function testEnsuresNullLogDriver(): void
    {
        $this->app->instance(LogManager::class, new LogManager($this->app));

        $this->config->set('logging.channels.null', null);

        $this->handleExceptions()->handleError(
            E_USER_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertSame(
            NullHandler::class,
            $this->config->get('logging.channels.deprecations.handler')
        );
    }

    public function testDoNotOverrideExistingNullLogDriver(): void
    {
        $this->app->instance(LogManager::class, new LogManager($this->app));

        $this->config->set('logging.channels.null', [
            'driver' => 'monolog',
            'handler' => CustomNullHandler::class,
        ]);

        $this->handleExceptions()->handleError(
            E_USER_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertSame(
            CustomNullHandler::class,
            $this->config->get('logging.channels.deprecations.handler')
        );
    }

    public function testNoDeprecationsDriverIfNoDeprecationsHereSend(): void
    {
        $this->assertNull($this->config->get('logging.channels.deprecations'));
    }

    public function testErrors(): void
    {
        $logger = Double::for(LogManager::class)->strict();
        $this->app->instance(LogManager::class, $logger);

        $logger->expects('channel')->never();
        $logger->expects('warning')->never();

        $this->expectExceptionObject(new ErrorException('Something went wrong'));

        $this->handleExceptions()->handleError(
            E_ERROR,
            'Something went wrong',
            '/home/user/hypervel/src/Providers/AppServiceProvider.php',
            17
        );
    }

    public function testSuppressedErrorsAreAvailableViaErrorGetLast(): void
    {
        set_error_handler([$this->handleExceptions(), 'handleError']);

        try {
            error_clear_last();

            $result = @file_get_contents(__DIR__ . '/missing-file.txt');
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($result);
        $this->assertStringContainsString('Failed to open stream: No such file or directory', error_get_last()['message'] ?? '');
    }

    public function testConsoleThrowableRendersToStandardError(): void
    {
        $exception = new RuntimeException('Test exception');

        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('renderForConsole')->with(
            Argument::satisfies(function (mixed $output): bool {
                if (! $output instanceof StreamOutput) {
                    return false;
                }

                return stream_get_meta_data($output->getStream())['uri'] === 'php://stderr';
            }),
            Argument::same($exception),
        );
        $this->app->instance(ExceptionHandler::class, $handler);

        $method = new ReflectionMethod($handleExceptions = $this->handleExceptions(), 'renderForConsole');
        $method->invoke($handleExceptions, $exception);
    }

    public function testNonConsoleExceptionIsReportedWithoutRenderingAResponse(): void
    {
        $exception = new RuntimeException('uncaught coroutine failure');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($exception));
        $handler->expects('render')->never();
        $handler->expects('renderForConsole')->never();
        $app = Double::for($this->app, override: true)->passthru();
        $this->app = $app->instance();
        $app->expects('make')->with(ExceptionHandler::class)->returns($handler);
        $app->expects('runningInConsole')->returns(false);

        $this->handleExceptions()->handleException($exception);
    }

    public function testNonConsoleReporterFailureFallsBackToThePhpErrorLog(): void
    {
        $directory = ParallelTesting::tempDir('HandleExceptionsTest');
        (new Filesystem)->deleteDirectory($directory);
        mkdir($directory, 0777, true);
        $errorLog = $directory . '/php-error.log';
        $previousErrorLog = ini_set('error_log', $errorLog);
        $exception = new RuntimeException('uncaught coroutine failure');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($exception))->throws(new Error('reporting failed'));
        $handler->expects('render')->never();
        $handler->expects('renderForConsole')->never();
        $app = Double::for($this->app, override: true)->passthru();
        $this->app = $app->instance();
        $app->expects('make')->with(ExceptionHandler::class)->returns($handler);
        $app->expects('runningInConsole')->returns(false);

        try {
            $this->handleExceptions()->handleException($exception);
            $contents = file_get_contents($errorLog);

            $this->assertIsString($contents);
            $this->assertStringContainsString('uncaught coroutine failure', $contents);
            $this->assertStringNotContainsString('reporting failed', $contents);
        } finally {
            if ($previousErrorLog !== false) {
                ini_set('error_log', $previousErrorLog);
            }

            (new Filesystem)->deleteDirectory($directory);
        }
    }

    public function testIgnoresDeprecationsUntilConfigurationIsBound(): void
    {
        $app = Double::for(Application::class, override: true)->strict();
        $this->app = $app->instance();
        $app->expects('hasBeenBootstrapped')->returns(true);
        $app->expects('runningUnitTests')->returns(false);
        $app->expects('bound')->with('config')->returns(false);
        $app->expects('make')->never();

        $this->handleExceptions()->handleDeprecationError(
            'Deprecated behavior',
            __FILE__,
            __LINE__,
        );
    }

    #[TestWith([RuntimeException::class])]
    #[TestWith([Error::class])]
    public function testIgnoreDeprecationIfLoggerUnresolvable(string $exceptionClass): void
    {
        $attempted = false;
        $this->app->bind(LogManager::class, static function () use ($exceptionClass, &$attempted): never {
            $attempted = true;

            throw new $exceptionClass;
        });

        $this->handleExceptions()->handleError(
            E_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertTrue($attempted);
    }

    public function testIgnoreDeprecationIfLoggingFails(): void
    {
        // The real LogManager turns channel creation failures into its emergency
        // logger, so the mock is what reaches the handler's own failure guard.
        $logger = Double::for(LogManager::class)->strict();
        $this->app->instance(LogManager::class, $logger);

        $logger->expects('channel')->with('deprecations')->throws(new Error('Class "Monolog\Logger" not found'));

        $this->handleExceptions()->handleError(
            E_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeprecationLoggingPreservesCancellationDuringChannelCreation(bool $throwingCleanup): void
    {
        $cancellation = new CanceledException('canceled');
        $cancellation = $throwingCleanup ? new RuntimeException('cleanup failed', 0, $cancellation) : $cancellation;
        $logger = new LogManager($this->app);
        $logger->extend('canceling', static fn (): never => throw $cancellation);
        $this->config->set('logging.channels.deprecations', ['driver' => 'canceling']);
        $this->app->instance(LogManager::class, $logger);

        try {
            $this->handleExceptions()->handleDeprecationError('Deprecated behavior', __FILE__, __LINE__);

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testItIgnoreDeprecationLoggingWhenRunningUnitTests(): void
    {
        $resolved = false;
        $this->app->bind(LogManager::class, function () use (&$resolved) {
            $resolved = true;

            throw new RuntimeException;
        });
        $this->app->instance('env', 'testing');

        $this->handleExceptions()->handleError(
            E_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertFalse($resolved);
    }

    public function testItCanForceViaConfigDeprecationLoggingWhenRunningUnitTests(): void
    {
        $handler = $this->getRealLogger();
        $this->app->instance('env', 'testing');

        Env::getRepository()->set('LOG_DEPRECATIONS_WHILE_TESTING', 'true');

        $this->handleExceptions()->handleError(
            E_DEPRECATED,
            'str_contains(): Passing null to parameter #2 ($needle) of type string is deprecated',
            '/home/user/hypervel/routes/web.php',
            17
        );

        $this->assertTrue($handler->hasWarningRecords());
    }

    // REMOVED: forgetApp() is deprecated; flushState() owns application cleanup.
    public function testHandlerForgetsPreviousApp(): void
    {
        $instance = $this->handleExceptions();

        $appResolver = fn () => (new ReflectionClass($instance))->getProperty('app')->getValue($instance);

        $this->assertSame($this->app, $appResolver());

        $instance->bootstrap($newApp = tap(new Application, fn (Application $app): string => $app->instance('env', 'testing')));

        $this->assertNotSame($this->app, $appResolver());
        $this->assertSame($newApp, $appResolver());
    }

    public function testDeprecationErrorsAreIgnoredWhenAppIsNull(): void
    {
        $instance = $this->handleExceptions();

        HandleExceptions::flushState($this);

        $this->assertTrue((new ReflectionMethod($instance, 'shouldIgnoreDeprecationErrors'))->invoke($instance));

        // Should not throw when static::$app is null.
        $instance->handleError(
            E_USER_DEPRECATED,
            'Directly setting property "request" of "Hypervel\Http\Request" is deprecated',
            '/vendor/symfony/http-foundation/Request.php',
            100
        );
    }

    public function testReleaseRestoresThePreviousOwnerAndDisarmsTheReleasedBootstrapper(): void
    {
        $previousErrorHandler = get_error_handler();
        $previousExceptionHandler = get_exception_handler();
        $errorReporting = error_reporting();
        $displayErrors = ini_get('display_errors');

        $first = new RecordingHandleExceptions;
        $second = new RecordingHandleExceptions;
        $firstApp = $this->bootstrappableApplication();
        $secondApp = $this->bootstrappableApplication(testing: false);
        $laterErrorHandler = static fn (): bool => true;

        try {
            ini_set('display_errors', 'stderr');

            $first->bootstrap($firstApp);
            $second->bootstrap($secondApp);

            $errorHandler = get_error_handler();
            $exceptionHandler = get_exception_handler();

            // Bootstrapping the owning application again, as env:encrypt does, keeps its handlers.
            $second->bootstrap($secondApp);
            (new RecordingHandleExceptions)->bootstrap($secondApp);

            $this->assertSame($errorHandler, get_error_handler());
            $this->assertSame($exceptionHandler, get_exception_handler());
            $this->assertSame('Off', ini_get('display_errors'));

            set_error_handler($laterErrorHandler);

            HandleExceptions::release($secondApp);

            $this->assertSame('stderr', ini_get('display_errors'));
            $this->assertSame($laterErrorHandler, get_error_handler());
            $this->assertSame($this->installedHandler($first, 'exceptionHandler'), get_exception_handler());

            // Removing the later handler exposes the released error handler, which defers to the restored owner.
            restore_error_handler();

            $this->assertSame($errorHandler, get_error_handler());

            get_error_handler()(E_USER_WARNING, 'Retained handler.', __FILE__, __LINE__);
            trigger_error('Retained deprecation.', E_USER_DEPRECATED);

            $this->assertSame(['Retained handler.', 'Retained deprecation.'], $first->errors);
            $this->assertSame($errorHandler, get_error_handler());
            $this->assertSame([], $second->errors);

            restore_error_handler();

            $this->assertSame($this->installedHandler($first, 'errorHandler'), get_error_handler());

            $this->shutdownForwarder($second)();
            $this->shutdownForwarder($first)();

            $this->assertSame(0, $second->shutdowns);
            $this->assertSame(1, $first->shutdowns);

            HandleExceptions::release($firstApp);

            $this->assertSame($previousErrorHandler, get_error_handler());
            $this->assertSame($previousExceptionHandler, get_exception_handler());

            // Without an owner, released handlers leave errors and exceptions to PHP.
            $exception = new RuntimeException('Released handler.');

            try {
                $exceptionHandler($exception);
                $this->fail('Expected the released exception handler to rethrow the exception.');
            } catch (RuntimeException $caught) {
                $this->assertSame($exception, $caught);
            }

            $this->assertFalse($errorHandler(E_USER_WARNING, 'Released handler.', __FILE__, __LINE__));
            $this->assertSame([], $first->exceptions);
        } finally {
            $this->restoreHandlers($previousErrorHandler, $previousExceptionHandler);
            error_reporting($errorReporting);
            ini_set('display_errors', $displayErrors);
        }
    }

    public function testReleaseLeavesHandlersAndSettingsChangedAfterTheApplication(): void
    {
        $previousErrorHandler = get_error_handler();
        $previousExceptionHandler = get_exception_handler();
        $errorReporting = error_reporting();
        $displayErrors = ini_get('display_errors');

        $owner = new RecordingHandleExceptions;
        $released = new RecordingHandleExceptions;
        $ownerApp = $this->bootstrappableApplication();
        $releasedApp = $this->bootstrappableApplication(testing: false);
        $laterExceptionHandler = static function (Throwable $exception): void {};

        try {
            ini_set('display_errors', 'stderr');

            $owner->bootstrap($ownerApp);
            $released->bootstrap($releasedApp);

            $exceptionHandler = get_exception_handler();

            set_exception_handler($laterExceptionHandler);
            ini_set('display_errors', '1');

            HandleExceptions::release($releasedApp);

            $this->assertSame($laterExceptionHandler, get_exception_handler());
            $this->assertSame($this->installedHandler($owner, 'errorHandler'), get_error_handler());
            $this->assertSame('1', ini_get('display_errors'));

            // Removing the later handler exposes the released exception handler, which defers to the restored owner.
            restore_exception_handler();

            $this->assertSame($exceptionHandler, get_exception_handler());

            $exception = new RuntimeException('Retained handler.');

            get_exception_handler()($exception);

            $this->assertSame([$exception], $owner->exceptions);
            $this->assertSame([], $released->exceptions);

            HandleExceptions::release($ownerApp);
        } finally {
            $this->restoreHandlers($previousErrorHandler, $previousExceptionHandler);
            error_reporting($errorReporting);
            ini_set('display_errors', $displayErrors);
        }
    }

    /**
     * Create an application mock that the bootstrapper can install its handlers for.
     */
    protected function bootstrappableApplication(bool $testing = true): Application
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->allows('environment')->with('testing')->returns($testing);

        return $app->instance();
    }

    /**
     * Get a handler installed by the given bootstrapper.
     */
    protected function installedHandler(HandleExceptions $bootstrapper, string $property): mixed
    {
        return (new ReflectionClass($bootstrapper))->getProperty($property)->getValue($bootstrapper);
    }

    /**
     * Get a shutdown forwarder equivalent to the one the bootstrapper registers.
     */
    protected function shutdownForwarder(HandleExceptions $bootstrapper): callable
    {
        return (new ReflectionMethod($bootstrapper, 'forwardsTo'))->invoke($bootstrapper, 'handleShutdown');
    }

    /**
     * Restore the handlers that were active before the test installed its own.
     */
    protected function restoreHandlers(?callable $errorHandler, ?callable $exceptionHandler): void
    {
        while (get_exception_handler() !== $exceptionHandler && get_exception_handler() !== null) {
            restore_exception_handler();
        }

        while (get_error_handler() !== $errorHandler && get_error_handler() !== null) {
            restore_error_handler();
        }
    }
}

class CustomNullHandler extends NullHandler
{
}

class RecordingHandleExceptions extends HandleExceptions
{
    /**
     * The error messages this bootstrapper handled.
     *
     * @var list<string>
     */
    public array $errors = [];

    /**
     * The exceptions this bootstrapper handled.
     *
     * @var list<Throwable>
     */
    public array $exceptions = [];

    /**
     * The number of shutdowns this bootstrapper handled.
     */
    public int $shutdowns = 0;

    /**
     * Record a PHP error.
     */
    public function handleError(int $level, string $message, string $file = '', int $line = 0): bool
    {
        $this->errors[] = $message;

        return true;
    }

    /**
     * Record an uncaught exception.
     */
    public function handleException(Throwable $e): void
    {
        $this->exceptions[] = $e;
    }

    /**
     * Record the PHP shutdown event.
     */
    public function handleShutdown(): void
    {
        ++$this->shutdowns;
    }
}
