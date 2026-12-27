<?php

declare(strict_types=1);

namespace Hypervel\Tests\Log;

use Closure;
use DateTimeImmutable;
use ErrorException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Log\Handlers\RotatingFileHandler;
use Hypervel\Log\Handlers\StreamHandler;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Process\Process;
use Throwable;
use UnexpectedValueException;

use function closedir;
use function fclose;
use function file_get_contents;
use function Hypervel\Coroutine\parallel;
use function is_resource;
use function mkdir;
use function opendir;
use function readdir;
use function realpath;
use function restore_error_handler;
use function rewinddir;
use function rtrim;
use function set_error_handler;
use function stream_set_blocking;
use function stream_wrapper_unregister;
use function strlen;
use function substr;
use function substr_count;
use function symlink;
use function time;
use function touch;
use function trigger_error;

class StreamHandlerTest extends TestCase
{
    private const string STREAM_SCHEME = 'hypervel-log-test';

    private string $directory;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = ParallelTesting::tempDir('StreamHandlerTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->directory);
        $files->makeDirectory($this->directory, recursive: true);

        stream_wrapper_register(self::STREAM_SCHEME, LogStreamWrapper::class);
        LogStreamWrapper::reset();
    }

    /**
     * Clean up the test environment.
     */
    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::STREAM_SCHEME);
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function testYieldingOpenDoesNotCaptureASiblingCoroutineWarning(): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        LogStreamWrapper::$opening = static function () use ($entered, $release): bool {
            $entered->push(true);
            $release->pop();

            return false;
        };

        $warnings = [];
        $exceptionMessage = null;
        set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });

        try {
            parallel([
                function () use (&$exceptionMessage): void {
                    try {
                        (new Logger('test', [
                            new StreamHandler(self::STREAM_SCHEME . '://failing'),
                        ]))->error('message');
                    } catch (UnexpectedValueException $exception) {
                        $exceptionMessage = $exception->getMessage();
                    }
                },
                function () use ($entered, $release): void {
                    $entered->pop();
                    trigger_error('warning from sibling coroutine', E_USER_WARNING);
                    $release->push(true);
                },
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertContains([E_USER_WARNING, 'warning from sibling coroutine'], $warnings);
        $this->assertStringContainsString(self::STREAM_SCHEME . '://failing', $exceptionMessage);
        $this->assertStringNotContainsString('warning from sibling coroutine', $exceptionMessage);
    }

    public function testStreamOpenPropagatesCleanupWarningsDuringCancellation(): void
    {
        $blocked = new Channel(1);
        $result = new Channel(1);
        LogStreamWrapper::$opening = static function () use ($blocked): bool {
            try {
                return $blocked->pop();
            } finally {
                trigger_error('Stream cleanup failed', E_USER_WARNING);
            }
        };
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });

        try {
            $writer = Coroutine::create(static function () use ($result): void {
                try {
                    (new Logger('test', [new StreamHandler(self::STREAM_SCHEME . '://cancelled')]))->info('message');
                } catch (Throwable $exception) {
                    $result->push($exception);
                }
            });

            $this->assertTrue(EngineCoroutine::cancelById($writer, throwException: true));
            $exception = $result->pop(1);
            $this->assertInstanceOf(ErrorException::class, $exception);
            $this->assertSame('Stream cleanup failed', $exception->getMessage());
            $this->assertInstanceOf(CanceledException::class, $exception->getPrevious());
        } finally {
            restore_error_handler();
        }
    }

    public function testOpenFailureIsNormalizedWithReturningAndThrowingErrorHandlers(): void
    {
        LogStreamWrapper::$failOpen = true;
        $messages = [];

        set_error_handler(static fn (): bool => true);

        try {
            $messages[] = $this->captureOpenFailureMessage('failed record');
        } finally {
            restore_error_handler();
        }

        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });

        try {
            $messages[] = $this->captureOpenFailureMessage('failed record');
        } finally {
            restore_error_handler();
        }

        $this->assertSame($messages[0], $messages[1]);
        $this->assertStringStartsWith(
            'The stream or file "' . self::STREAM_SCHEME . '://open-failure" could not be opened using mode "a".',
            $messages[0]
        );
    }

    public function testFailedWriteReopensOnceAndRetries(): void
    {
        LogStreamWrapper::$failFirstWrite = true;

        (new Logger('test', [
            new StreamHandler(self::STREAM_SCHEME . '://retry'),
        ]))->info('retry me');

        $this->assertSame(2, LogStreamWrapper::$openCount);
        $this->assertSame(2, LogStreamWrapper::$writeCount);
        $this->assertStringContainsString('retry me', LogStreamWrapper::$written);
    }

    public function testPartialWritesCompleteTheFormattedRecordExactlyOnce(): void
    {
        LogStreamWrapper::$maximumWriteLength = 3;
        $handler = new StreamHandler(self::STREAM_SCHEME . '://partial');
        $handler->setFormatter(new LineFormatter('%message%'));

        (new Logger('test', [$handler]))->info('complete record');

        $this->assertGreaterThan(1, LogStreamWrapper::$writeCount);
        $this->assertSame('complete record', LogStreamWrapper::$written);
    }

    public function testFailureAfterAPositivePrefixDoesNotRetryOrDuplicateThePrefix(): void
    {
        LogStreamWrapper::$failAfterBytes = 6;
        $handler = new StreamHandler(self::STREAM_SCHEME . '://prefix-failure');
        $handler->setFormatter(new LineFormatter('%message%'));

        try {
            (new Logger('test', [$handler]))->info('prefix failure');
            $this->fail('Expected the log write to fail.');
        } catch (UnexpectedValueException $exception) {
            $this->assertStringContainsString(
                'Writing to the log file "' . self::STREAM_SCHEME . '://prefix-failure" failed after 6 of 14 bytes.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(1, LogStreamWrapper::$openCount);
        $this->assertSame('prefix', LogStreamWrapper::$written);
    }

    public function testLockIsHeldOnceAcrossPartialWrites(): void
    {
        LogStreamWrapper::$maximumWriteLength = 2;
        $handler = new StreamHandler(self::STREAM_SCHEME . '://locked', useLocking: true);
        $handler->setFormatter(new LineFormatter('%message%'));

        (new Logger('test', [$handler]))->info('locked record');

        $this->assertSame([LOCK_EX, LOCK_UN], LogStreamWrapper::$lockOperations);
        $this->assertSame('locked record', LogStreamWrapper::$written);
    }

    public function testInodeRefreshDoesNotConsumeTheWriteFailureRetry(): void
    {
        $url = self::STREAM_SCHEME . '://inode-refresh';
        $handler = new StreamHandler($url);
        $handler->setFormatter(new LineFormatter('%message%'));
        $logger = new Logger('test', [$handler]);

        $logger->info('first');

        LogStreamWrapper::$inode = 2;
        $logger->info('second');

        LogStreamWrapper::$inode = 3;
        LogStreamWrapper::$zeroWritesRemaining = 1;
        $logger->info('third');

        $this->assertSame(4, LogStreamWrapper::$openCount);
        $this->assertSame(1, substr_count(LogStreamWrapper::$written, 'first'));
        $this->assertSame(1, substr_count(LogStreamWrapper::$written, 'second'));
        $this->assertSame(1, substr_count(LogStreamWrapper::$written, 'third'));
    }

    public function testFirstRecordFollowsAnExternallyReplacedDirectorySymlink(): void
    {
        foreach (['old', 'new'] as $name) {
            mkdir($this->directory . '/' . $name);
            touch($this->directory . '/' . $name . '/app.log');
        }

        $current = $this->directory . '/current';
        symlink('old', $current);
        $path = $current . '/app.log';
        realpath($path);
        (new Process(['ln', '-sfn', 'new', $current]))->mustRun();

        (new Logger('test', [new StreamHandler($path)]))->info('first record');

        $this->assertStringContainsString('first record', file_get_contents($this->directory . '/new/app.log'));
        $this->assertSame('', file_get_contents($this->directory . '/old/app.log'));
    }

    #[TestWith(['stream_stat'])]
    #[TestWith(['url_stat'])]
    #[TestWith(['stream_lock'])]
    #[TestWith(['stream_write'])]
    public function testConcurrentCloseAndReopenPreservesBothRecordsAndTheNewStream(string $operation): void
    {
        $handler = new StreamHandler(self::STREAM_SCHEME . '://overlap', useLocking: true);
        $handler->setFormatter(new LineFormatter('%message%'));
        $logger = new Logger('test', [$handler]);

        if ($operation !== 'stream_stat') {
            $logger->info('first');
        }

        $original = $handler->getStream();
        $replacement = null;
        LogStreamWrapper::$onOperation = static function (string $method) use ($operation, $handler, $logger, &$replacement): void {
            if ($method !== $operation) {
                return;
            }

            LogStreamWrapper::$onOperation = null;
            [$replacement] = parallel([static function () use ($handler, $logger) {
                $handler->close();
                ++LogStreamWrapper::$inode;
                $logger->info('sibling');

                return $handler->getStream();
            }]);

            if ($operation === 'stream_write') {
                LogStreamWrapper::$zeroWritesRemaining = 1;
            }
        };

        $logger->info('resumed');

        $this->assertSame($operation === 'stream_stat' ? 'siblingresumed' : 'firstsiblingresumed', LogStreamWrapper::$written);
        $this->assertFalse(is_resource($original));
        $this->assertSame($replacement, $handler->getStream());
        $this->assertSame(2, LogStreamWrapper::$openCount);
    }

    public function testCallerOwnedNonblockingResourceFailsWithoutClosingOrReplaying(): void
    {
        LogStreamWrapper::$failAfterBytes = 6;
        $resource = fopen(self::STREAM_SCHEME . '://caller-resource', 'w');
        $this->assertTrue(stream_set_blocking($resource, false));
        $handler = new StreamHandler($resource);
        $handler->setFormatter(new LineFormatter('%message%'));

        try {
            try {
                (new Logger('test', [$handler]))->info('caller failure');
                $this->fail('Expected the log write to fail.');
            } catch (UnexpectedValueException $exception) {
                $this->assertStringContainsString(
                    'Writing to the log stream failed after 6 of 14 bytes.',
                    $exception->getMessage(),
                );
            }

            $handler->close();

            $this->assertTrue(is_resource($resource));
            $this->assertSame('caller', LogStreamWrapper::$written);
        } finally {
            fclose($resource);
        }
    }

    public function testCreateDirSwallowsFileExistsExceptionUnderConcurrency(): void
    {
        $directory = $this->directory . '/race';
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });

        try {
            $callbacks = [];

            for ($index = 0; $index < 10; ++$index) {
                $callbacks[] = static function () use ($directory, $index): void {
                    $handler = new StreamHandler($directory . '/app-' . $index . '.log');

                    try {
                        (new Logger('test', [$handler]))->info('message');
                    } finally {
                        $handler->close();
                    }
                };
            }

            parallel($callbacks);

            $this->assertDirectoryExists($directory);
        } finally {
            restore_error_handler();
        }
    }

    public function testDirectoryCreationFailureThrowsDeterministically(): void
    {
        $file = $this->directory . '/parent';
        touch($file);
        set_error_handler(static fn (): bool => true);

        try {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessageIsOrContains('and it could not be created');

            (new Logger('test', [new StreamHandler($file . '/child/app.log')]))->info('message');
        } finally {
            restore_error_handler();
        }
    }

    public function testRotatingHandlerWritesAndPrunesLogsInTheConfiguredDirectory(): void
    {
        $directory = $this->directory . '/logs [app]\daily';
        mkdir($directory);
        touch($directory . '/app-2000-01-01.log');
        $handler = new RotatingFileHandler($directory . '/app.log', 1);

        try {
            (new Logger('test', [$handler]))->info('rotating message');
        } finally {
            $handler->close();
        }

        $files = (new Filesystem)->files($directory);
        $this->assertCount(1, $files);
        $this->assertStringContainsString('rotating message', $files[0]->getContents());
    }

    public function testNestedLogRotationPrunesEmptyDirectoriesAndSkipsSymlinkedDirectories(): void
    {
        $logs = $this->directory . '/logs';
        mkdir($logs . '/2000/01', 0777, true);
        touch($logs . '/2000/01/01-app.log');
        mkdir($this->directory . '/elsewhere/01', 0777, true);
        $outsideLog = $this->directory . '/elsewhere/01/01-app.log';
        touch($outsideLog);
        symlink($this->directory . '/elsewhere', $logs . '/1999');

        $handler = new RotatingFileHandler($logs . '/app.log', 1, dateFormat: 'Y/m/d', filenameFormat: '{date}-{filename}');
        (new Logger('test', [$handler]))->info('rotating message');

        $this->assertDirectoryDoesNotExist($logs . '/2000');
        $this->assertFileExists($outsideLog);
    }

    public function testUnreadableNestedLogDirectoryDoesNotInterruptLogging(): void
    {
        mkdir($this->directory . '/2000');
        $root = self::STREAM_SCHEME . '://logs';
        $directory = $this->directory;
        LogStreamWrapper::$openDirectory = static fn (string $path) => rtrim($path, '/') === $root ? opendir($directory) : false;

        $handler = new RotatingFileHandler($root . '/app.log', 1, dateFormat: 'Y/m/d', filenameFormat: '{date}-{filename}');
        $handler->handle(new LogRecord(new DateTimeImmutable('+1 year'), 'test', Level::Info, 'rotating message'));

        $this->assertStringContainsString('rotating message', LogStreamWrapper::$written);
    }

    public function testNestedLogRotationPropagatesCancellationDuringDirectoryDiscovery(): void
    {
        mkdir($this->directory . '/2000');
        $entered = new Channel(1);
        $blocked = new Channel(1);
        $result = new Channel(1);
        $root = self::STREAM_SCHEME . '://logs';
        LogStreamWrapper::$openDirectory = function (string $path) use ($root, $entered, $blocked) {
            if (rtrim($path, '/') === $root . '/2000') {
                $entered->push(true);
                $blocked->pop();
            }

            return opendir($this->directory . substr(rtrim($path, '/'), strlen($root)));
        };
        $handler = new RotatingFileHandler($root . '/app.log', 1, dateFormat: 'Y/m/d', filenameFormat: '{date}-{filename}');
        $writer = Coroutine::create(static function () use ($handler, $result): void {
            try {
                $handler->handle(new LogRecord(new DateTimeImmutable('+1 year'), 'test', Level::Info, 'rotate'));
                $result->push(null);
            } catch (Throwable $exception) {
                $result->push($exception);
            }
        });

        $this->assertTrue($entered->pop(1));
        $this->assertTrue(EngineCoroutine::cancelById($writer, throwException: true));
        $this->assertInstanceOf(CanceledException::class, $result->pop(1));
    }

    private function captureOpenFailureMessage(string $message): string
    {
        try {
            (new Logger('test', [
                new StreamHandler(self::STREAM_SCHEME . '://open-failure'),
            ]))->error($message);
        } catch (UnexpectedValueException $exception) {
            return $exception->getMessage();
        }

        $this->fail('Expected the stream open to fail.');
    }
}

class LogStreamWrapper
{
    /** @var null|Closure(string):void */
    public static ?Closure $onOperation = null;

    /** @var null|Closure():bool */
    public static ?Closure $opening = null;

    /** @var null|Closure(string):(false|resource) */
    public static ?Closure $openDirectory = null;

    public static bool $failOpen = false;

    public static bool $failFirstWrite = false;

    public static ?int $maximumWriteLength = null;

    public static ?int $failAfterBytes = null;

    public static int $zeroWritesRemaining = 0;

    public static int $inode = 1;

    public static int $openCount = 0;

    public static int $writeCount = 0;

    public static string $written = '';

    /**
     * @var list<int>
     */
    public static array $lockOperations = [];

    public mixed $context;

    /** @var false|resource */
    private mixed $directory;

    public static function reset(): void
    {
        self::$onOperation = null;
        self::$opening = null;
        self::$openDirectory = null;
        self::$failOpen = false;
        self::$failFirstWrite = false;
        self::$maximumWriteLength = null;
        self::$failAfterBytes = null;
        self::$zeroWritesRemaining = 0;
        self::$inode = 1;
        self::$openCount = 0;
        self::$writeCount = 0;
        self::$written = '';
        self::$lockOperations = [];
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->directory = (self::$openDirectory)($path);

        return is_resource($this->directory);
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->directory);
    }

    public function dir_rewinddir(): bool
    {
        rewinddir($this->directory);

        return true;
    }

    public function dir_closedir(): bool
    {
        closedir($this->directory);

        return true;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        ++self::$openCount;

        if (self::$failOpen) {
            return false;
        }

        if (self::$opening !== null) {
            return (self::$opening)();
        }

        return true;
    }

    public function stream_write(string $data): int|false
    {
        self::$onOperation?->__invoke(__FUNCTION__);
        ++self::$writeCount;

        if (self::$failFirstWrite && self::$writeCount === 1) {
            return false;
        }

        if (self::$zeroWritesRemaining > 0) {
            --self::$zeroWritesRemaining;

            return 0;
        }

        if (self::$failAfterBytes !== null) {
            $remaining = self::$failAfterBytes - strlen(self::$written);

            if ($remaining <= 0) {
                return 0;
            }

            $data = substr($data, 0, $remaining);
        }

        if (self::$maximumWriteLength !== null) {
            $data = substr($data, 0, self::$maximumWriteLength);
        }

        self::$written .= $data;

        return strlen($data);
    }

    public function stream_lock(int $operation): bool
    {
        self::$onOperation?->__invoke(__FUNCTION__);
        self::$lockOperations[] = $operation;

        return true;
    }

    public function stream_set_option(int $option, int $argumentOne, ?int $argumentTwo): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_stat(): array
    {
        self::$onOperation?->__invoke(__FUNCTION__);

        return $this->stat();
    }

    public function url_stat(string $path, int $flags): array
    {
        $stat = $this->stat();
        self::$onOperation?->__invoke(__FUNCTION__);

        return $stat;
    }

    private function stat(): array
    {
        return [
            'dev' => 0,
            'ino' => self::$inode,
            'mode' => self::$openDirectory === null ? 0100666 : 0040755,
            'nlink' => 1,
            'uid' => 0,
            'gid' => 0,
            'rdev' => 0,
            'size' => strlen(self::$written),
            'atime' => time(),
            'mtime' => time(),
            'ctime' => time(),
            'blksize' => -1,
            'blocks' => -1,
        ];
    }
}
