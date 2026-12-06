<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Console;

use ErrorException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\Console\WorkloadPayload;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_map;
use function array_sum;
use function filesize;
use function hash;
use function implode;
use function iterator_to_array;
use function max;

class WorkloadPayloadTest extends TestCase
{
    protected Filesystem $filesystem;

    protected string $scratchPath;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->scratchPath = ParallelTesting::tempDir('WorkloadPayloadTest');
        $this->filesystem->deleteDirectory($this->scratchPath);
        $this->filesystem->ensureDirectoryExists($this->scratchPath);
        FilesystemFunctions::reset();
    }

    #[Override]
    protected function tearDown(): void
    {
        FilesystemFunctions::reset();
        $this->filesystem->deleteDirectory($this->scratchPath);

        parent::tearDown();
    }

    /**
     * Assert payload chunks have the exact requested size.
     *
     * @param list<int> $expectedChunkSizes
     */
    #[DataProvider('payloadSizeProvider')]
    public function testYieldsExactBoundedChunks(int $size, array $expectedChunkSizes): void
    {
        $payload = new WorkloadPayload($size);
        $chunks = iterator_to_array($payload->chunks(), false);

        $this->assertSame($size, $payload->size());
        $this->assertSame($expectedChunkSizes, array_map(strlen(...), $chunks));
        $this->assertSame($size, array_sum(array_map(strlen(...), $chunks)));
        $this->assertLessThanOrEqual(WorkloadPayload::CHUNK_SIZE, max(array_map(strlen(...), $chunks)));
    }

    /**
     * Provide payload boundary sizes.
     */
    public static function payloadSizeProvider(): array
    {
        return [
            'one byte' => [1, [1]],
            'one complete chunk' => [WorkloadPayload::CHUNK_SIZE, [WorkloadPayload::CHUNK_SIZE]],
            'partial final chunk' => [WorkloadPayload::CHUNK_SIZE + 123, [WorkloadPayload::CHUNK_SIZE, 123]],
            'multiple chunks' => [WorkloadPayload::CHUNK_SIZE * 2, [WorkloadPayload::CHUNK_SIZE, WorkloadPayload::CHUNK_SIZE]],
        ];
    }

    /**
     * Assert equal payloads have a stable SHA-256 hash.
     */
    public function testHashIsStableAndMatchesGeneratedBytes(): void
    {
        $payload = new WorkloadPayload(WorkloadPayload::CHUNK_SIZE + 17);
        $contents = implode('', iterator_to_array($payload->chunks(), false));

        $this->assertSame(hash('sha256', $contents), $payload->sha256());
        $this->assertSame($payload->sha256(), (new WorkloadPayload($payload->size()))->sha256());
    }

    /**
     * Assert the payload is exact-written to a local file.
     */
    public function testWritesExactPayloadFile(): void
    {
        $payload = new WorkloadPayload(WorkloadPayload::CHUNK_SIZE + 31);
        $path = $this->scratchPath . '/payload.bin';

        $this->assertSame($payload->size(), $payload->writeFile($path));
        $this->assertSame($payload->size(), filesize($path));
        $this->assertSame($payload->sha256(), hash_file('sha256', $path));
    }

    /**
     * Assert file-open warnings retain the workload exception contract.
     */
    public function testFileOpenWarningThrowsRuntimeException(): void
    {
        $path = $this->scratchPath . '/payload.bin';
        $failure = new ErrorException('fopen warning');
        FilesystemFunctions::failNext('fopen', $failure);

        try {
            (new WorkloadPayload(1))->writeFile($path);
            $this->fail('Expected the file-open warning to be normalized.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to open SSH workload file [{$path}] for writing.", $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    /**
     * Assert empty payloads are rejected.
     */
    public function testRejectsEmptyPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new WorkloadPayload(0);
    }
}
