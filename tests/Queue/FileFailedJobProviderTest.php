<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Exception;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Queue\Failed\FileFailedJobProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function chmod;
use function clearstatcache;
use function fclose;
use function file_put_contents;
use function fileperms;
use function glob;
use function json_encode;
use function mb_convert_encoding;
use function mkdir;
use function stream_socket_server;
use function umask;

class FileFailedJobProviderTest extends TestCase
{
    protected string $tempDirectory;

    protected string $path;

    protected FileFailedJobProvider $provider;

    protected Filesystem $filesystem;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDirectory = ParallelTesting::tempDir('FileFailedJobProviderTest');
        $this->filesystem->deleteDirectory($this->tempDirectory);
        mkdir($this->tempDirectory, 0777, true);
        $this->path = $this->tempDirectory . '/failed-jobs.json';
        $this->provider = new FileFailedJobProvider($this->path);
    }

    /**
     * Clean up the test environment.
     */
    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    public function testCanLogFailedJobs(): void
    {
        [$uuid, $exception] = $this->logFailedJob();

        $failedJobs = $this->provider->all();

        $this->assertEquals([
            (object) [
                'id' => $uuid,
                'connection' => 'connection',
                'queue' => 'queue',
                'payload' => json_encode(['uuid' => $uuid]),
                'exception' => (string) mb_convert_encoding((string) $exception, 'UTF-8'),
                'failed_at' => $failedJobs[0]->failed_at,
                'failed_at_timestamp' => $failedJobs[0]->failed_at_timestamp,
            ],
        ], $failedJobs);
    }

    #[DataProvider('payloadsWithoutUsableIdentifiers')]
    public function testLogGeneratesAnIdentifierWhilePreservingUnsupportedPayloads(string $payload): void
    {
        $id = $this->provider->log('connection', 'queue', $payload, new Exception('failed'));

        $this->assertIsString($id);
        $this->assertTrue(Str::isUuid($id));
        $this->assertSame($payload, $this->provider->find($id)->payload);
    }

    /**
     * Provide payloads without usable identifiers.
     */
    public static function payloadsWithoutUsableIdentifiers(): array
    {
        return [
            'malformed JSON' => ['{invalid'],
            'missing UUID' => [json_encode(['job' => 'example'])],
            'empty UUID' => [json_encode(['uuid' => ''])],
            'array UUID' => [json_encode(['uuid' => []])],
            'boolean UUID' => [json_encode(['uuid' => false])],
        ];
    }

    public function testCanRetrieveAllFailedJobs(): void
    {
        CarbonImmutable::setTestNow(now());

        [$uuidOne, $exceptionOne] = $this->logFailedJob();
        [$uuidTwo, $exceptionTwo] = $this->logFailedJob();

        $failedJobs = $this->provider->all();

        $this->assertEquals([
            (object) [
                'id' => $uuidTwo,
                'connection' => 'connection',
                'queue' => 'queue',
                'payload' => json_encode(['uuid' => $uuidTwo]),
                'exception' => (string) mb_convert_encoding((string) $exceptionTwo, 'UTF-8'),
                'failed_at' => $failedJobs[1]->failed_at,
                'failed_at_timestamp' => $failedJobs[1]->failed_at_timestamp,
            ],
            (object) [
                'id' => $uuidOne,
                'connection' => 'connection',
                'queue' => 'queue',
                'payload' => json_encode(['uuid' => $uuidOne]),
                'exception' => (string) mb_convert_encoding((string) $exceptionOne, 'UTF-8'),
                'failed_at' => $failedJobs[0]->failed_at,
                'failed_at_timestamp' => $failedJobs[0]->failed_at_timestamp,
            ],
        ], $failedJobs);
    }

    public function testCanRetrieveFailedJobIdsForAnExactQueueName(): void
    {
        [$zero] = $this->logFailedJob('connection', '0');
        [$doubleZero] = $this->logFailedJob('connection', '00');

        $this->assertSame([$zero], $this->provider->ids('0'));
        $this->assertSame([$doubleZero], $this->provider->ids('00'));
        $this->assertSame([$doubleZero, $zero], $this->provider->ids());
    }

    public function testCanFindFailedJobs(): void
    {
        [$uuid, $exception] = $this->logFailedJob();

        $failedJob = $this->provider->find($uuid);

        $this->assertEquals((object) [
            'id' => $uuid,
            'connection' => 'connection',
            'queue' => 'queue',
            'payload' => json_encode(['uuid' => (string) $uuid]),
            'exception' => (string) mb_convert_encoding((string) $exception, 'UTF-8'),
            'failed_at' => $failedJob->failed_at,
            'failed_at_timestamp' => $failedJob->failed_at_timestamp,
        ], $failedJob);
    }

    public function testNullIsReturnedIfJobNotFound(): void
    {
        $uuid = Str::uuid();

        $failedJob = $this->provider->find($uuid);

        $this->assertNull($failedJob);
    }

    public function testCanForgetFailedJobs(): void
    {
        [$uuid] = $this->logFailedJob();

        $this->provider->forget($uuid);

        $failedJob = $this->provider->find($uuid);

        $this->assertNull($failedJob);
    }

    public function testCanFlushFailedJobs(): void
    {
        $this->logFailedJob();
        $this->logFailedJob();

        $this->provider->flush();

        $failedJobs = $this->provider->all();

        $this->assertEmpty($failedJobs);
    }

    public function testCanFlushFailedJobsForASingleQueue(): void
    {
        $this->logFailedJob('connection', 'emails');
        $this->logFailedJob('connection', 'emails');
        $this->logFailedJob('connection', 'default');

        $this->provider->flush(queue: 'emails');

        $failedJobs = $this->provider->all();

        $this->assertCount(1, $failedJobs);
        $this->assertSame('default', $failedJobs[0]->queue);
    }

    public function testCanFlushFailedJobsForASingleQueueByHours(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        $this->logFailedJob('connection', 'emails');
        $this->logFailedJob('connection', 'default');

        CarbonImmutable::setTestNow($now->addHours(10));

        $this->logFailedJob('connection', 'emails');

        $this->provider->flush(5, 'emails');

        $this->assertCount(2, $this->provider->all());
        $this->assertSame(1, $this->provider->count(queue: 'emails'));
        $this->assertSame(1, $this->provider->count(queue: 'default'));
    }

    public function testCanPruneFailedJobs(): void
    {
        $this->logFailedJob();
        $this->logFailedJob();

        $this->provider->prune(now()->addDay());
        $failedJobs = $this->provider->all();
        $this->assertEmpty($failedJobs);

        $this->logFailedJob();
        $this->logFailedJob();

        $this->provider->prune(now()->subDay());
        $failedJobs = $this->provider->all();
        $this->assertCount(2, $failedJobs);
    }

    public function testCanPruneFailedJobsWithRelativeHours(): void
    {
        $this->logFailedJob();
        $this->logFailedJob();

        $this->provider->prune(now()->addHour());
        $failedJobs = $this->provider->all();
        $this->assertEmpty($failedJobs);

        $this->logFailedJob();
        $this->logFailedJob();

        $this->provider->prune(now()->subHour());
        $failedJobs = $this->provider->all();
        $this->assertCount(2, $failedJobs);
    }

    public function testEmptyFailedJobsByDefault(): void
    {
        $failedJobs = $this->provider->all();

        $this->assertEmpty($failedJobs);
    }

    public function testUnreadableFailedJobsPathThrows(): void
    {
        $server = stream_socket_server("unix://{$this->path}");

        $this->assertIsResource($server);

        try {
            $this->provider->all();

            $this->fail('Expected the failed jobs read to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to read the failed jobs file [{$this->path}].", $exception->getMessage());
        } finally {
            fclose($server);
        }
    }

    public function testMalformedFailedJobsFileThrows(): void
    {
        file_put_contents($this->path, '{invalid');

        $this->expectException(JsonException::class);

        $this->provider->all();
    }

    public function testNonArrayFailedJobsFileThrows(): void
    {
        file_put_contents($this->path, '{"id":"job"}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("The failed jobs file [{$this->path}] does not contain a JSON array.");

        $this->provider->all();
    }

    public function testPublicationPreservesExistingFilePermissions(): void
    {
        file_put_contents($this->path, '[]');
        chmod($this->path, 0664);

        $this->logFailedJob();
        clearstatcache(true, $this->path);

        $this->assertSame(0664, fileperms($this->path) & 0777);
    }

    public function testPublicationCreatesFilesUsingTheCurrentUmask(): void
    {
        $previousUmask = umask(0027);

        try {
            $this->logFailedJob();
            clearstatcache(true, $this->path);

            $this->assertSame(0640, fileperms($this->path) & 0777);
        } finally {
            umask($previousUmask);
        }
    }

    public function testFailedPublicationRemovesItsTemporaryFile(): void
    {
        mkdir($this->path);
        $provider = new ExposedFileFailedJobProvider($this->path);

        try {
            $provider->publish([]);

            $this->fail('Expected the failed jobs publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to publish the failed jobs file [{$this->path}].", $exception->getMessage());
        }

        $this->assertSame([], glob($this->tempDirectory . '/failed-jobs.json.*'));
    }

    public function testJobsCanBeCounted(): void
    {
        $this->assertSame(0, $this->provider->count());

        $this->logFailedJob('database', 'default');
        $this->assertSame(1, $this->provider->count());

        $this->logFailedJob('database', 'default');
        $this->logFailedJob('another-connection', 'another-queue');
        $this->assertSame(3, $this->provider->count());
    }

    public function testJobsCanBeCountedByConnection(): void
    {
        $this->logFailedJob('connection-1', 'default');
        $this->logFailedJob('connection-2', 'default');
        $this->assertSame(1, $this->provider->count('connection-1'));
        $this->assertSame(1, $this->provider->count('connection-2'));

        $this->logFailedJob('connection-1', 'default');
        $this->assertSame(2, $this->provider->count('connection-1'));
        $this->assertSame(1, $this->provider->count('connection-2'));
    }

    public function testJobsCanBeCountedByQueue(): void
    {
        $this->logFailedJob('database', 'queue-1');
        $this->logFailedJob('database', 'queue-2');
        $this->assertSame(1, $this->provider->count(queue: 'queue-1'));
        $this->assertSame(1, $this->provider->count(queue: 'queue-2'));

        $this->logFailedJob('database', 'queue-1');
        $this->assertSame(2, $this->provider->count(queue: 'queue-1'));
        $this->assertSame(1, $this->provider->count(queue: 'queue-2'));
    }

    public function testJobsCanBeCountedByQueueAndConnection(): void
    {
        $this->logFailedJob('connection-1', 'queue-99');
        $this->logFailedJob('connection-1', 'queue-99');
        $this->logFailedJob('connection-2', 'queue-99');
        $this->logFailedJob('connection-1', 'queue-1');
        $this->logFailedJob('connection-2', 'queue-1');
        $this->logFailedJob('connection-2', 'queue-1');
        $this->assertSame(2, $this->provider->count('connection-1', 'queue-99'));
        $this->assertSame(1, $this->provider->count('connection-2', 'queue-99'));
        $this->assertSame(1, $this->provider->count('connection-1', 'queue-1'));
        $this->assertSame(2, $this->provider->count('connection-2', 'queue-1'));
    }

    /**
     * Log a failed job.
     *
     * @return array{string, Exception}
     */
    public function logFailedJob(string $connection = 'connection', string $queue = 'queue'): array
    {
        $uuid = Str::uuid();

        $exception = new Exception("Something went wrong at job [{$uuid}].");

        $this->provider->log($connection, $queue, json_encode(['uuid' => (string) $uuid]), $exception);

        return [
            (string) $uuid,
            $exception,
        ];
    }
}

class ExposedFileFailedJobProvider extends FileFailedJobProvider
{
    /**
     * Publish the given failed jobs.
     */
    public function publish(array $jobs): void
    {
        $this->write($jobs);
    }
}
