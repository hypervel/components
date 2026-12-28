<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Filesystem\LeasedStream;
use Hypervel\ObjectPool\CallbackObjectPool;
use Hypervel\ObjectPool\Lease;
use Hypervel\ObjectPool\PoolOptions;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_slice;
use function dirname;
use function fclose;
use function feof;
use function fread;
use function fseek;
use function fstat;
use function ftell;
use function fwrite;
use function gc_collect_cycles;
use function in_array;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function realpath;
use function rewind;
use function str_replace;
use function stream_get_contents;
use function stream_get_wrappers;
use function stream_select;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function stream_set_timeout;
use function stream_set_write_buffer;
use function stream_socket_pair;
use function var_export;

class LeasedStreamTest extends TestCase
{
    use VerifiesDoubles;

    /** @var list<CallbackObjectPool> */
    private array $pools = [];

    protected function tearDownInCoroutine(): void
    {
        foreach ($this->pools as $pool) {
            $pool->close();
        }
    }

    public function testReadEofAndRewindDoNotReleaseUntilClose(): void
    {
        [$pool, $lease, $inner] = $this->leaseWithStream('contents');
        $stream = LeasedStream::wrap($inner, $lease);

        $this->assertSame('contents', stream_get_contents($stream));
        $this->assertTrue(feof($stream));
        $this->assertSame(1, $pool->getBorrowedCount());

        rewind($stream);
        $this->assertSame('contents', stream_get_contents($stream));
        $this->assertSame(1, $pool->getBorrowedCount());

        fclose($stream);
        $this->assertSame(0, $pool->getBorrowedCount());
        $this->assertSame(1, $pool->getIdleCount());
    }

    public function testExplicitCloseAndStreamResourceDestructionReleaseExactlyOnce(): void
    {
        $releaseCount = 0;
        [$pool, $lease, $inner] = $this->leaseWithStream(
            'contents',
            function () use (&$releaseCount): void {
                ++$releaseCount;
            },
        );
        $stream = LeasedStream::wrap($inner, $lease);

        fclose($stream);
        unset($stream);
        gc_collect_cycles();

        $this->assertSame(1, $releaseCount);
        $this->assertSame(0, $pool->getBorrowedCount());
    }

    public function testAbandonedWrapperClosesInnerStreamAndReleasesLease(): void
    {
        [$pool, $lease, $inner] = $this->leaseWithStream('contents');
        $stream = LeasedStream::wrap($inner, $lease);

        unset($stream);
        gc_collect_cycles();

        $this->assertFalse(is_resource($inner));
        $this->assertSame(0, $pool->getBorrowedCount());
        $this->assertSame(1, $pool->getIdleCount());
    }

    public function testSeekTellAndStatForwardToTheInnerStream(): void
    {
        [$pool, $lease, $inner] = $this->leaseWithStream('0123456789');
        $stream = LeasedStream::wrap($inner, $lease);

        $this->assertSame(0, ftell($stream));
        $this->assertSame(0, fseek($stream, 4));
        $this->assertSame(4, ftell($stream));
        $this->assertSame('45', fread($stream, 2));
        $this->assertSame(10, fstat($stream)['size']);

        fclose($stream);
    }

    public function testStreamCastKeepsStreamSelectWorking(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        [$inner, $writer] = $sockets;
        $pool = $this->pool();
        $lease = new Lease($pool, $pool->borrow());
        $stream = LeasedStream::wrap($inner, $lease);
        fwrite($writer, 'ready');
        $read = [$stream];
        $write = null;
        $except = null;

        $this->assertSame(1, stream_select($read, $write, $except, 0, 100_000));
        $this->assertSame('ready', fread($stream, 5));

        fclose($writer);
        fclose($stream);
    }

    public function testSupportedStreamOptionsForwardAndUnsupportedOptionsFail(): void
    {
        if (! in_array(RecordingStreamWrapper::PROTOCOL, stream_get_wrappers(), true)) {
            $this->assertTrue(stream_wrapper_register(RecordingStreamWrapper::PROTOCOL, RecordingStreamWrapper::class));
        }

        RecordingStreamWrapper::$options = [];
        $inner = fopen(RecordingStreamWrapper::PROTOCOL . '://stream', 'r+');
        $this->assertIsResource($inner);
        $pool = $this->pool();
        $stream = LeasedStream::wrap($inner, new Lease($pool, $pool->borrow()));

        $this->assertTrue(stream_set_blocking($stream, false));
        $this->assertTrue(stream_set_timeout($stream, 1, 500_000));
        $this->assertSame(0, stream_set_write_buffer($stream, 8192));
        $this->assertSame(0, stream_set_write_buffer($stream, 0));
        $this->assertSame(-1, stream_set_read_buffer($stream, 0));
        $options = RecordingStreamWrapper::$options;

        $this->assertCount(4, $options);
        $this->assertSame([
            [STREAM_OPTION_BLOCKING, 0, null],
            [STREAM_OPTION_READ_TIMEOUT, 1, 500_000],
            [STREAM_OPTION_WRITE_BUFFER, STREAM_BUFFER_FULL, 8192],
        ], array_slice($options, 0, 3));
        // PHP forwards C BUFSIZ (8192 on glibc, 1024 on macOS libc) as the third value for
        // STREAM_BUFFER_NONE, even though LeasedStream ignores it. Assert only the option and mode
        // because the size is platform-owned and semantically unused.
        $this->assertSame(
            [STREAM_OPTION_WRITE_BUFFER, STREAM_BUFFER_NONE],
            array_slice($options[3], 0, 2),
        );

        fclose($stream);
    }

    public function testInvalidResourceIsRejectedWithoutTakingLeaseOwnership(): void
    {
        $pool = $this->pool();
        $lease = new Lease($pool, $pool->borrow());

        try {
            LeasedStream::wrap('not-a-resource', $lease);
            $this->fail('Expected the invalid resource to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('LeasedStream::wrap() expects an open stream resource.', $exception->getMessage());
        }

        $this->assertSame(1, $pool->getBorrowedCount());
        $lease->release();
    }

    public function testReleaseFailureDuringCloseIsReportedAndSwallowed(): void
    {
        $container = new Container;
        Container::setInstance($container);
        $failure = new RuntimeException('release cleanup failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($failure));
        $container->instance(ExceptionHandler::class, $handler);
        $pool = $this->pool();
        $lease = new Lease($pool, $pool->borrow(), function () use ($failure): never {
            throw $failure;
        });
        $inner = fopen('php://temp', 'r+');
        $this->assertIsResource($inner);
        $stream = LeasedStream::wrap($inner, $lease);

        fclose($stream);

        $this->assertSame(0, $pool->getManagedCount());
        $this->assertSame(0, $pool->getBorrowedCount());
    }

    public function testProtocolCollisionClosesResourceAndFinalizesLeaseTransactionally(): void
    {
        $result = $this->runFailureProbe(<<<'PHP'
stream_wrapper_register(LeasedStream::PROTOCOL, ForeignLeasedStreamWrapper::class);
PHP);

        $this->assertTrue($result['resource_closed']);
        $this->assertSame(0, $result['borrowed']);
        $this->assertSame(1, $result['idle']);
        $this->assertStringContainsString('already registered by other code', $result['message']);
    }

    public function testReleaseCancellationSupersedesAWrapperConstructionFailure(): void
    {
        $result = $this->runFailureProbe(
            'stream_wrapper_register(LeasedStream::PROTOCOL, ForeignLeasedStreamWrapper::class);',
            releaseCallback: <<<'PHP'
static function (): never {
    throw new \Swoole\Coroutine\CanceledException('release canceled');
}
PHP,
        );

        $this->assertTrue($result['resource_closed']);
        $this->assertSame(0, $result['borrowed']);
        $this->assertSame(CanceledException::class, $result['class']);
        $this->assertSame('release canceled', $result['message']);
    }

    public function testRegistrationFailureClosesResourceAndFinalizesLeaseTransactionally(): void
    {
        $result = $this->runFailureProbe('', <<<'PHP'
namespace Hypervel\Filesystem {
    function stream_wrapper_register(string $protocol, string $class, int $flags = 0): bool
    {
        return false;
    }
}
PHP);

        $this->assertTrue($result['resource_closed']);
        $this->assertSame(0, $result['borrowed']);
        $this->assertSame(1, $result['idle']);
        $this->assertStringContainsString('Unable to register', $result['message']);
    }

    public function testOpenFailureClosesResourceAndFinalizesLeaseTransactionally(): void
    {
        $result = $this->runFailureProbe('', <<<'PHP'
namespace Hypervel\Filesystem {
    function fopen(string $filename, string $mode, bool $useIncludePath = false, mixed $context = null): false
    {
        return false;
    }
}
PHP);

        $this->assertTrue($result['resource_closed']);
        $this->assertSame(0, $result['borrowed']);
        $this->assertSame(1, $result['idle']);
        $this->assertStringContainsString('Unable to open', $result['message']);
    }

    /**
     * @return array{resource_closed: bool, borrowed: int, idle: int, class: class-string<Throwable>, message: string}
     */
    private function runFailureProbe(
        string $setup,
        string $namespaceFunctions = '',
        string $releaseCallback = 'null',
    ): array {
        $autoload = var_export(realpath(__DIR__ . '/../../vendor/autoload.php'), true);
        $code = $namespaceFunctions . <<<'PHP'

namespace {
    require __AUTOLOAD__;

    use Hypervel\Filesystem\LeasedStream;
    use Hypervel\ObjectPool\Lease;
    use Hypervel\ObjectPool\PoolOptions;
    use Hypervel\ObjectPool\CallbackObjectPool;

    class ForeignLeasedStreamWrapper
    {
        public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
        {
            return true;
        }
    }

    $pool = new CallbackObjectPool(
        static fn (): object => new stdClass,
        PoolOptions::fromArray([]),
    );
    $lease = new Lease($pool, $pool->borrow(), __RELEASE_CALLBACK__);
    $resource = \fopen('php://temp', 'r+');
    __SETUP__
    $class = RuntimeException::class;
    $message = '';

    try {
        LeasedStream::wrap($resource, $lease);
    } catch (Throwable $exception) {
        $class = $exception::class;
        $message = $exception->getMessage();
    }

    echo json_encode([
        'resource_closed' => ! is_resource($resource),
        'borrowed' => $pool->getBorrowedCount(),
        'idle' => $pool->getIdleCount(),
        'class' => $class,
        'message' => $message,
    ], JSON_THROW_ON_ERROR);
}
PHP;
        $code = str_replace(
            ['__AUTOLOAD__', '__RELEASE_CALLBACK__', '__SETUP__'],
            [$autoload, $releaseCallback, $setup],
            $code,
        );
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(0, $exitCode, $errors);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * @return array{0: CallbackObjectPool, 1: Lease, 2: resource}
     */
    private function leaseWithStream(string $contents, ?Closure $releaseCallback = null): array
    {
        $pool = $this->pool();
        $lease = new Lease($pool, $pool->borrow(), $releaseCallback);
        $inner = fopen('php://temp', 'r+');
        $this->assertIsResource($inner);
        fwrite($inner, $contents);
        rewind($inner);

        return [$pool, $lease, $inner];
    }

    /**
     * Create a tracked object pool.
     */
    private function pool(): CallbackObjectPool
    {
        $this->pools[] = $pool = new CallbackObjectPool(
            static fn (): object => new stdClass,
            PoolOptions::fromArray([]),
        );

        return $pool;
    }
}

class RecordingStreamWrapper
{
    public const string PROTOCOL = 'hypervel-leased-options-inner';

    /** @var resource */
    public $context;

    /** @var list<array{int, int, ?int}> */
    public static array $options = [];

    /**
     * Open the recording stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Record a stream option forwarded to this wrapper.
     */
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        static::$options[] = [$option, $arg1, $arg2];

        return true;
    }
}
