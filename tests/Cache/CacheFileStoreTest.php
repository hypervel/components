<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use __PHP_Incomplete_Class;
use Closure;
use Hypervel\Cache\FileStore;
use Hypervel\Cache\SerializableClassPolicy;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\LockableFile;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Sleep;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Cache\Fixtures\CanceledDeserialization;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Process\Process;
use Throwable;

use function dirname;
use function file_put_contents;
use function hash;
use function json_decode;
use function serialize;
use function substr;
use function symlink;
use function touch;
use function usleep;

class CacheFileStoreTest extends TestCase
{
    use VerifiesDoubles;

    protected string $tempDir;

    protected Filesystem $filesystem;

    /**
     * Prepare an isolated cache directory.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('CacheFileStoreTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);
    }

    /**
     * Remove the test's cache files.
     */
    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testNullIsReturnedIfFileDoesntExist(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $value = $store->get('foo');
        $this->assertNull($value);
    }

    public function testLockInspectionDoesNotDeleteAReplacementOwner(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $files = new class extends Filesystem {
            public ?Closure $afterRead = null;

            /**
             * Allow another owner to acquire after the shared read completes.
             */
            public function get(string $path, bool $lock = false): string
            {
                $contents = parent::get($path, $lock);

                if ($callback = $this->afterRead) {
                    $this->afterRead = null;
                    $callback();
                }

                return $contents;
            }
        };
        $store = new FileStore($files, $this->tempDir);
        $first = $store->lock('key', 1, 'first');
        $second = $store->lock('key', 60, 'second');
        $this->assertTrue($first->acquire());
        Sleep::for(2)->seconds();
        $files->afterRead = function () use ($second): void {
            $this->assertTrue($second->acquire());
        };

        $this->assertFalse($first->isLocked());
        $this->assertTrue($second->isOwnedByCurrentProcess());
    }

    public function testLockReleaseKeepsOwnershipUntilDeletion(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $files = new class extends Filesystem {
            public ?Closure $beforeDelete = null;

            /**
             * Attempt takeover after ownership verification but before deletion.
             */
            public function delete(array|string $paths): bool
            {
                if ($callback = $this->beforeDelete) {
                    $this->beforeDelete = null;
                    $callback();
                }

                return parent::delete($paths);
            }
        };
        $store = new FileStore($files, $this->tempDir);
        $first = $store->lock('key', 1, 'first');
        $second = $store->lock('key', 60, 'second');
        $this->assertTrue($first->acquire());
        $files->beforeDelete = function () use ($second): void {
            Sleep::for(2)->seconds();
            $this->assertFalse($second->acquire());
        };

        $this->assertTrue($first->release());
        $this->assertSame([], $files->allFiles($this->tempDir));
        $this->assertTrue($second->acquire());
        $this->assertFalse($first->release());
        $this->assertTrue($second->isOwnedByCurrentProcess());
    }

    public function testWaitingLockReleaseDoesNotDeleteAReplacementOwner(): void
    {
        $store = new FileStore(new Filesystem, $this->tempDir);
        $first = $store->lock('key', 60, 'first');
        $second = $store->lock('key', 60, 'second');
        $this->assertTrue($first->acquire());
        $path = $store->path('file-store-lock:key');
        $holder = new LockableFile($path, 'c+');
        $holder->getExclusiveLock();
        $released = new Channel(1);

        try {
            Coroutine::create(static function () use ($first, $released): void {
                $released->push([$first->release()]);
            });

            $this->assertFalse($released->pop(0.05));
            unlink($path);
            $this->assertTrue($second->acquire());
        } finally {
            $holder->close();
            $result = $released->pop(1.0);
            $released->close();
        }

        // An array distinguishes a completed false result from a channel timeout.
        $this->assertSame([false], $result);
        $this->assertTrue($second->isOwnedByCurrentProcess());
    }

    public function testGetPreservesCancellationFromFilesystemRead(): void
    {
        $cancellation = new CanceledException('read canceled');
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('get')->willThrowException($cancellation);
        $store = new FileStore($files, __DIR__);

        try {
            $store->get('foo');
            $this->fail('Reading the cache file was expected to be canceled.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testRemainingSecondsPreservesCancellationFromFilesystemRead(): void
    {
        $cancellation = new CanceledException('read canceled');
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('get')->willThrowException($cancellation);
        $store = new FileStore($files, __DIR__);

        try {
            $store->remainingSeconds('foo');
            $this->fail('Reading the cache expiry was expected to be canceled.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup wraps cancellation')]
    public function testCanceledDeserializationDoesNotDeleteTheCachedValue(bool $wrapped): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('foo', new CanceledDeserialization($wrapped), 60);
        $caught = null;

        try {
            $store->get('foo');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertNotNull($caught);
        $this->assertTrue(Coroutine::causedByCancellation($caught));
        $this->assertFileExists($store->path('foo'));
    }

    #[TestWith(['get', false], 'value direct cancellation')]
    #[TestWith(['get', true], 'value wrapped cancellation')]
    #[TestWith(['getLockOwner', false], 'owner direct cancellation')]
    #[TestWith(['getLockOwner', true], 'owner wrapped cancellation')]
    public function testSerializableClassPolicyCancellationEscapesReads(string $method, bool $wrapped): void
    {
        $cancellation = $wrapped
            ? new RuntimeException('Policy cleanup failed.', previous: new CanceledException)
            : new CanceledException('policy canceled');
        $files = $this->mockFilesystem();
        $files->expects($this->once())
            ->method('get')
            ->willReturn('9999999999' . serialize('value'));
        $store = new FileStore(
            $files,
            __DIR__,
            serializableClassPolicy: new SerializableClassPolicy(
                static fn (): never => throw $cancellation,
            ),
        );
        $caught = null;

        try {
            $store->{$method}('foo');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
    }

    public function testPutCreatesMissingDirectories(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $hash = hash('xxh128', 'foo');
        $path = $this->tempDir . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;

        $this->assertTrue($store->put('foo', '0000000000', 0));
        $this->assertFileExists($path);
    }

    #[TestWith([0])]
    #[TestWith([10000000000])]
    public function testZeroAndVeryLongLifetimesUseThePermanentTimestamp(int $seconds): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $this->assertTrue($store->put('O--L / key', 'gold', $seconds));
        $this->assertSame('9999999999' . serialize('gold'), file_get_contents($store->path('O--L / key')));
    }

    public function testExpiredItemsReturnNullAndGetDeletedEvenWhenReadOnly(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $path = $store->path('foo');
        $this->filesystem->makeDirectory(dirname($path), 0777, true, true);
        file_put_contents($path, '0000000000');
        chmod($path, 0444);

        $value = $store->get('foo');

        $this->assertNull($value);
        $this->assertFileDoesNotExist($path);
    }

    public function testExpiredReadCannotDeleteAConcurrentCounter(): void
    {
        $files = Double::for(new Filesystem)->passthru();
        $store = new FileStore($files, $this->tempDir);
        $store->put('counter', 10, -60);
        $path = $store->path('counter');
        $files->expects('get')->with($path, true)->resolves(function () use ($path, $store): string {
            $expired = file_get_contents($path);
            $this->assertSame(1, $store->increment('counter'));

            return $expired;
        });

        $this->assertNull($store->get('counter'));
        $this->assertSame(1, (new FileStore($this->filesystem, $this->tempDir))->get('counter'));
    }

    public function testValidItemReturnsContents(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('foo', 'Hello World', 10);

        $this->assertSame('Hello World', $store->get('foo'));
    }

    public function testSerializableClassesControlCachedObjects(): void
    {
        $denyingFiles = $this->mockFilesystem();
        $denyingFiles->expects($this->once())
            ->method('get')
            ->willReturn('9999999999' . serialize(new stdClass));
        $allowingFiles = $this->mockFilesystem();
        $allowingFiles->expects($this->once())
            ->method('get')
            ->willReturn('9999999999' . serialize(new stdClass));

        $denyingStore = new FileStore($denyingFiles, __DIR__, null, false);
        $allowingStore = new FileStore(
            $allowingFiles,
            __DIR__,
            serializableClasses: [stdClass::class],
        );

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $denyingStore->get('foo'));
        $this->assertInstanceOf(stdClass::class, $allowingStore->get('foo'));
    }

    public function testSerializableClassPolicyControlsCachedObjects(): void
    {
        $denyingFiles = $this->mockFilesystem();
        $denyingFiles->expects($this->once())
            ->method('get')
            ->willReturn('9999999999' . serialize(new stdClass));
        $allowingFiles = $this->mockFilesystem();
        $allowingFiles->expects($this->once())
            ->method('get')
            ->willReturn('9999999999' . serialize(new stdClass));

        $denyingStore = new FileStore(
            $denyingFiles,
            __DIR__,
            serializableClassPolicy: new SerializableClassPolicy(static fn (): false => false),
        );
        $allowingStore = new FileStore(
            $allowingFiles,
            __DIR__,
            serializableClassPolicy: new SerializableClassPolicy(static fn (): array => [stdClass::class]),
        );

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $denyingStore->get('foo'));
        $this->assertInstanceOf(stdClass::class, $allowingStore->get('foo'));
    }

    public function testLockStoreRetainsBothSerializationPolicies(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->allows('exists')->returns(true);
        $serializableClasses = [stdClass::class];
        $policy = new SerializableClassPolicy(static fn (): false => false);
        $store = new FileStore(
            $files,
            __DIR__,
            serializableClasses: $serializableClasses,
            serializableClassPolicy: $policy,
        );
        $lock = $store->lock('foo');

        $storeProperty = new ReflectionProperty($lock, 'store');
        $lockStore = $storeProperty->getValue($lock);
        $classesProperty = new ReflectionProperty($lockStore, 'serializableClasses');
        $policyProperty = new ReflectionProperty($lockStore, 'serializableClassPolicy');

        $this->assertSame($serializableClasses, $classesProperty->getValue($lockStore));
        $this->assertSame($policy, $policyProperty->getValue($lockStore));
    }

    #[TestWith([1111111101, 10, '1111111111'])]
    #[TestWith([990464400, 3, '0990464403'])]
    public function testPutStoresTenDigitExpiryBeforeThePayload(int $now, int $seconds, string $header): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC($now));
        $store = new FileStore($this->filesystem, $this->tempDir);

        $this->assertTrue($store->put('foo', 'Hello World', $seconds));
        $this->assertSame($header . serialize('Hello World'), file_get_contents($store->path('foo')));
    }

    public function testGetPayloadReadsZeroPaddedTimestampsCorrectly(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(990464400));

        $store = new FileStore($this->filesystem, $this->tempDir);
        $path = $store->path('foo');
        $this->filesystem->makeDirectory(dirname($path), 0777, true, true);
        file_put_contents($path, '0990464403' . serialize('Hello World'));

        $this->assertSame('Hello World', $store->get('foo'));
    }

    public function testFractionalSecondWritesPreserveTheRequestedValueAndLockLifetime(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1000.900000'));

        $store = new FileStore($this->filesystem, $this->tempDir);
        $lock = $store->lock('boundary', 1, 'owner');

        $this->assertTrue($store->put('foo', 'bar', 1));
        $this->assertTrue($lock->acquire());
        $this->assertStringStartsWith('0000001002', file_get_contents($store->path('foo')));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1001.000000'));

        $this->assertSame('bar', $store->get('foo'));
        $this->assertTrue($lock->isOwnedByCurrentProcess());

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1002.000000'));

        $this->assertNull($store->get('foo'));
        $this->assertFalse($lock->isOwnedByCurrentProcess());
    }

    public function testIncrementPreservesAbsoluteExpiryAtFractionalSecond(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1000.900000'));

        $store = new FileStore($this->filesystem, $this->tempDir);

        $this->assertTrue($store->put('counter', 1, 1));
        $this->assertSame(2, $store->increment('counter'));
        $this->assertStringStartsWith('0000001002', file_get_contents($store->path('counter')));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1001.000000'));

        $this->assertSame(2, $store->get('counter'));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1002.000000'));

        $this->assertNull($store->get('counter'));
    }

    #[TestWith(['Hello World'])]
    #[TestWith([null])]
    public function testTouchExtendsTtl(?string $content): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('foo', $content, 1);

        $this->assertTrue($store->touch('foo', 60));
        $this->assertSame('0000000160' . serialize($content), file_get_contents($store->path('foo')));
    }

    public function testStoreItemProperlySetsPermissions(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $store = new FileStore($files, $this->tempDir, 0644);
        $path = $store->path('foo');
        $files->allows('exists')->returns(true);
        $files->expects('chmod')->with($path)->returns('0600', '0644')->times(3);
        $files->expects('chmod')->with($path, 0644)->returns(true);

        $this->assertTrue($store->put('foo', 'foo', 10));
        $this->assertTrue($store->put('foo', 'bar', 10));
        $this->assertTrue($store->put('foo', 'baz', 10));
    }

    public function testStoreItemDirectoryProperlySetsPermissions(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $store = new FileStore($files, $this->tempDir, 0606);
        $path = $store->path('foo');
        $directory = dirname($path);
        $files->expects('exists')->with($directory)->returns(false);
        $files->expects('chmod')->with($path)->returns('0606');
        $files->expects('makeDirectory')->with($directory, 0777, true, true);
        $files->expects('chmod')->with(dirname($directory))->returns('0600');
        $files->expects('chmod')->with(dirname($directory), 0606)->returns(true);
        $files->expects('chmod')->with($directory)->returns('0600');
        $files->expects('chmod')->with($directory, 0606)->returns(true);

        $this->assertTrue($store->put('foo', 'foo', 10));
    }

    public function testAddReturnsFalseWhenFileLockCannotBeAcquired(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $lockableFile = new LockableFile($store->path('foo'), 'c+');

        try {
            $lockableFile->getExclusiveLock();

            $this->assertFalse($store->add('foo', 'bar', 10));
        } finally {
            $lockableFile->close();
        }
    }

    public function testAddPadsShortTimestampsToTenDigits(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(990464400));

        $store = new FileStore($this->filesystem, $this->tempDir);

        $this->assertTrue($store->add('foo', 'bar', 3));
        $this->assertStringStartsWith('0990464403', file_get_contents($store->path('foo')));
        $this->assertSame('bar', $store->get('foo'));
    }

    public function testMissingTouchAndRefreshDoNotCreateFiles(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);

        $this->assertFalse($store->touch('key', 60));
        $this->assertFalse($store->refreshIfOwned('key', 'owner', 60));
        $this->assertDirectoryDoesNotExist(dirname($store->path('key')));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRefreshWaitsForTheWriterAndChecksTheCurrentOwner(bool $replace): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('key', 'owner', 60);
        $holder = new LockableFile($store->path('key'), 'r+');
        $holder->getExclusiveLock();
        $finished = new Channel(1);

        try {
            Coroutine::create(static function () use ($store, $finished): void {
                $finished->push([$store->refreshIfOwned('key', 'owner', 10)]);
            });

            $this->assertFalse($finished->pop(0.05));
            if ($replace) {
                $holder->truncate()->write('0000000160' . serialize('replacement'));
            }
        } finally {
            $holder->close();
            $result = $finished->pop(1.0);
            $finished->close();
        }

        $this->assertSame([! $replace], $result);
        $this->assertSame($replace ? 'replacement' : 'owner', $store->getLockOwner('key'));
        $this->assertSame($replace ? 60.0 : 10.0, $store->remainingSeconds('key'));
    }

    public function testCanceledTouchDoesNotChangeTheEntryOrKeepItsLock(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->forever('key', 'value');
        $holder = new LockableFile($store->path('key'), 'r+');
        $holder->getExclusiveLock();
        $finished = new Channel(1);

        try {
            $waiter = Coroutine::create(static function () use ($store, $finished): void {
                try {
                    $store->touch('key', 1);
                    $finished->push(false);
                } catch (CanceledException) {
                    $finished->push(true);
                }
            });
            usleep(10_000);
            $this->assertTrue(SwooleCoroutine::cancel($waiter, true));
            $this->assertTrue($finished->pop(1.0));
        } finally {
            $holder->close();
            $finished->close();
        }

        $this->assertSame('9999999999' . serialize('value'), file_get_contents($store->path('key')));
        $this->assertTrue($store->touch('key', 60));
    }

    #[TestWith(['acquire'])]
    #[TestWith(['refresh'])]
    public function testLockOperationsRejectAFileReplacedAfterOpening(string $operation): void
    {
        // Isolate the native flock interception so it cannot affect another test.
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/Fixtures/replaced_lock_file.php',
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            $this->tempDir,
            $operation,
        ], timeout: 10);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame([
            'succeeded' => false,
            'replacementOwned' => true,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testRefreshPadsShortTimestampsToTenDigits(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(990464400));

        $store = new FileStore($this->filesystem, $this->tempDir);

        $this->assertTrue($store->put('foo', 'owner', 60));
        $this->assertTrue($store->refreshIfOwned('foo', 'owner', 3));
        $this->assertStringStartsWith('0990464403', file_get_contents($store->path('foo')));
        $this->assertSame('owner', $store->get('foo'));
    }

    public function testForeversAreStoredWithHighTimestamp(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $this->assertTrue($store->forever('foo', 'Hello World'));
        $this->assertSame('9999999999' . serialize('Hello World'), file_get_contents($store->path('foo')));
    }

    public function testForeversAreNotRemovedOnIncrement(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC('1000.900000'));

        $store = new FileStore($this->filesystem, $this->tempDir);

        $this->assertTrue($store->forever('counter', 1));
        $this->assertSame(2, $store->increment('counter'));
        $this->assertStringStartsWith('9999999999', file_get_contents($store->path('counter')));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addYears(100));

        $this->assertSame(2, $store->get('counter'));
    }

    public function testConcurrentIncrementsReadTheCounterUnderTheWriteLock(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->forever('counter', 0);
        $holder = new LockableFile($store->path('counter'), 'r');
        $holder->getSharedLock();
        $results = new Channel(2);

        try {
            for ($index = 0; $index < 2; ++$index) {
                Coroutine::create(static function () use ($store, $results): void {
                    $results->push($store->increment('counter'));
                });
            }
            $this->assertFalse($results->pop(0.05));
        } finally {
            $holder->close();
            $values = [$results->pop(1.0), $results->pop(1.0)];
            $results->close();
        }

        $this->assertEqualsCanonicalizing([1, 2], $values);
        $this->assertSame(2, $store->get('counter'));
    }

    public function testIncrementExpiredKeys(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('foo', 77, 10);
        CarbonImmutable::setTestNow($now->addSeconds(20));

        $this->assertSame(3, $store->increment('foo', 3));
        $this->assertSame('9999999999' . serialize(3), file_get_contents($store->path('foo')));
    }

    #[TestWith([1, 3, 4])]
    #[TestWith([2, -2, 0])]
    #[TestWith([0, PHP_INT_MIN, PHP_INT_MIN])]
    public function testSignedIncrementOnAPermanentValue(int $initial, int $amount, int $expected): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->forever('foo', $initial);

        $this->assertSame($expected, $store->increment('foo', $amount));
        $this->assertSame('9999999999' . serialize($expected), file_get_contents($store->path('foo')));
    }

    #[TestWith(['foo'])]
    #[TestWith(['01'])]
    #[TestWith([null])]
    #[TestWith([PHP_INT_MAX])]
    public function testInvalidCounterAndOverflowLeaveTheFileUnchanged(mixed $value): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('counter', $value, 60);

        $this->assertFalse($store->increment('counter'));
        $this->assertSame($value, $store->get('counter'));
    }

    public function testShortWritesCannotLeaveAHeaderBlockingTheNextAdd(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('refresh', 'owner', 120);
        $process = new Process([PHP_BINARY, __DIR__ . '/Fixtures/short_cache_write.php', $this->tempDir], timeout: 10);
        $process->mustRun();

        $this->assertSame(serialize('owner'), substr(file_get_contents($store->path('refresh')), 10));
        foreach (['put', 'add', 'increment'] as $key) {
            $this->assertSame('', file_get_contents($store->path($key)));
            $this->assertTrue($store->add($key, 'replacement', null));
            $this->assertSame('replacement', $store->get($key));
        }
    }

    public function testIncrementNonExistentKeys(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $this->assertSame(1, $store->increment('foo'));
        $this->assertSame('9999999999' . serialize(1), file_get_contents($store->path('foo')));
    }

    public function testIncrementDoesNotExtendCacheLife(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(100));
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('foo', 1, 50);
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(101));

        $this->assertSame(2, $store->increment('foo'));
        $this->assertSame('0000000150' . serialize(2), file_get_contents($store->path('foo')));
    }

    public function testRemoveDeletesFileDoesntExist(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $this->assertTrue($store->forget('missing'));
    }

    public function testRemoveDeletesFile(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('foobar', 'Hello Baby', 10);

        $this->assertFileExists($store->path('foobar'));

        $store->forget('foobar');

        $this->assertFileDoesNotExist($store->path('foobar'));
    }

    public function testFlushCleansDirectory(): void
    {
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('isDirectory')->with(__DIR__)->willReturn(true);
        $files->expects($this->once())->method('directories')->with(__DIR__)->willReturn(['foo']);
        $files->expects($this->once())->method('deleteDirectory')->with('foo')->willReturn(true);

        $store = new FileStore($files, __DIR__);
        $result = $store->flush();
        $this->assertTrue($result, 'Flush failed');
    }

    public function testFlushFailsDirectoryClean(): void
    {
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('isDirectory')->with(__DIR__)->willReturn(true);
        $files->expects($this->once())->method('directories')->with(__DIR__)->willReturn(['foo']);
        $files->expects($this->once())->method('deleteDirectory')->with('foo')->willReturn(false);

        $store = new FileStore($files, __DIR__);
        $result = $store->flush();
        $this->assertFalse($result, 'Flush should not have cleared directories');
    }

    public function testFlushIgnoreNonExistingDirectory(): void
    {
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('isDirectory')->with(__DIR__ . '--wrong')->willReturn(false);

        $store = new FileStore($files, __DIR__ . '--wrong');
        $result = $store->flush();
        $this->assertFalse($result, 'Flush should not clean directory');
    }

    public function testFlushingLocksCleansDirectory(): void
    {
        $lockDir = __DIR__ . '/locks';
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('isDirectory')->with($lockDir)->willReturn(true);
        $files->expects($this->once())->method('directories')->with($lockDir)->willReturn(['foo']);
        $files->expects($this->once())->method('deleteDirectory')->with('foo')->willReturn(true);

        $store = new FileStore($files, __DIR__);
        $store->setLockDirectory($lockDir);
        $result = $store->flushLocks();
        $this->assertTrue($result, 'Flushing locks failed');
    }

    public function testFlushingLocksFailsDirectoryClean(): void
    {
        $lockDir = __DIR__ . '/locks';
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('isDirectory')->with($lockDir)->willReturn(true);
        $files->expects($this->once())->method('directories')->with($lockDir)->willReturn(['foo']);
        $files->expects($this->once())->method('deleteDirectory')->with('foo')->willReturn(false);

        $store = new FileStore($files, __DIR__);
        $store->setLockDirectory($lockDir);
        $result = $store->flushLocks();
        $this->assertFalse($result, 'Flushing locks should not have cleared directories');
    }

    public function testFlushingLocksIgnoreNonExistingDirectory(): void
    {
        $lockDir = __DIR__ . '/locks';
        $files = $this->mockFilesystem();
        $files->expects($this->once())->method('isDirectory')->with($lockDir)->willReturn(false);

        $store = new FileStore($files, __DIR__);
        $store->setLockDirectory($lockDir);
        $result = $store->flushLocks();
        $this->assertFalse($result, 'Flushing locks should not clean locks directory');
    }

    public function testSupportsFlushingLocksRequiresSeparateLockDirectory(): void
    {
        $store = new FileStore(new Filesystem, $this->tempDir);

        $this->assertFalse($store->supportsFlushingLocks());
        $store->setLockDirectory($this->tempDir);
        $this->assertFalse($store->supportsFlushingLocks());

        $store->setLockDirectory('/locks');

        $this->assertTrue($store->supportsFlushingLocks());
    }

    public function testFlushLocksThrowsExceptionWhenLockDirectoryIsSame(): void
    {
        $store = new FileStore(new Filesystem, $this->tempDir);
        $store->setLockDirectory($this->tempDir);

        $this->expectException(RuntimeException::class);

        $store->flushLocks();
    }

    public function testForgetRemovesOnlyTheRequestedFile(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $store->put('other', 'unrelated', 60);

        $this->assertTrue($store->forget('foo'));
        $this->assertFileExists($store->path('other'));

        $store->put('foo', 'value', 60);
        $this->assertFileExists($store->path('foo'));
        $this->assertTrue($store->forget('foo'));
        $this->assertFileDoesNotExist($store->path('foo'));
        $this->assertSame('unrelated', $store->get('other'));
    }

    public function testForgetDoesNotMistakeAnInaccessiblePathForAMissingKey(): void
    {
        $store = new FileStore($this->filesystem, $this->tempDir);
        $shard = dirname($store->path('foo'), 2);
        symlink($shard, $shard);

        $this->assertFalse($store->forget('foo'));
    }

    public function testForgetReportsFailedFileDeletion(): void
    {
        $files = $this->mockFilesystem();
        $store = new FileStore($files, $this->tempDir);

        $path = $store->path('foo');
        $this->filesystem->makeDirectory(dirname($path), 0777, true);
        touch($path);
        $files->expects($this->once())->method('delete')->with($store->path('foo'))->willReturn(false);

        $this->assertFalse($store->forget('foo'));
    }

    /**
     * Create a filesystem mock.
     */
    protected function mockFilesystem(): Filesystem&MockObject
    {
        return $this->createMock(Filesystem::class);
    }
}
