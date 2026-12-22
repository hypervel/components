<?php

declare(strict_types=1);

namespace Hypervel\Ai\Concerns;

use Closure;
use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Gateway\FakeFileGateway;
use Hypervel\Ai\Responses\FileResponse;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;

use function is_string;

trait InteractsWithFakeFiles
{
    /**
     * The fake file gateway instance.
     */
    protected ?FakeFileGateway $fakeFileGateway = null;

    /**
     * All of the recorded file uploads.
     *
     * @var list<array{file: StorableFile}>
     */
    protected array $recordedFileUploads = [];

    /**
     * All of the recorded file deletions.
     *
     * @var list<string>
     */
    protected array $recordedFileDeletions = [];

    /**
     * Fake file operations.
     *
     * On the shared manager, the fake gateway affects every request.
     *
     * @param array<int, null|Closure|FileResponse|string>|Closure $responses
     */
    #[TestsOnly(whenShared: true)]
    public function fakeFiles(Closure|array $responses = []): FakeFileGateway
    {
        return $this->fakeFileGateway = new FakeFileGateway($responses);
    }

    /**
     * Record a file upload.
     *
     * Recorded uploads remain on the worker-shared manager.
     */
    #[TestsOnly(whenShared: true)]
    public function recordFileUpload(StorableFile $file): self
    {
        $this->recordedFileUploads[] = [
            'file' => $file,
        ];

        return $this;
    }

    /**
     * Record a file deletion.
     *
     * Recorded deletions remain on the worker-shared manager.
     */
    #[TestsOnly(whenShared: true)]
    public function recordFileDeletion(string $fileId): self
    {
        $this->recordedFileDeletions[] = $fileId;

        return $this;
    }

    /**
     * Assert that a file was uploaded matching a given truth test.
     */
    public function assertFileUploaded(Closure $callback): self
    {
        PHPUnit::assertTrue(
            (new Collection($this->recordedFileUploads))->contains(fn (array $upload): mixed => $callback($upload['file'])),
            'An expected file upload was not recorded.'
        );

        return $this;
    }

    /**
     * Assert that a file was not uploaded matching a given truth test.
     */
    public function assertFileNotUploaded(Closure $callback): self
    {
        PHPUnit::assertTrue(
            (new Collection($this->recordedFileUploads))->doesntContain(fn (array $upload): mixed => $callback($upload['file'])),
            'An unexpected file upload was recorded.'
        );

        return $this;
    }

    /**
     * Assert that no files were uploaded.
     */
    public function assertNoFilesUploaded(): self
    {
        PHPUnit::assertEmpty(
            $this->recordedFileUploads,
            'Unexpected file uploads were recorded.'
        );

        return $this;
    }

    /**
     * Assert that a file was deleted matching a given truth test.
     */
    public function assertFileDeleted(Closure|string $callback): self
    {
        if (is_string($callback)) {
            $fileId = $callback;
            $callback = fn (string $id): bool => $id === $fileId;
        }

        PHPUnit::assertTrue(
            (new Collection($this->recordedFileDeletions))->contains(fn (string $id): mixed => $callback($id)),
            'An expected file deletion was not recorded.'
        );

        return $this;
    }

    /**
     * Assert that a file was not deleted matching a given truth test.
     */
    public function assertFileNotDeleted(Closure|string $callback): self
    {
        if (is_string($callback)) {
            $fileId = $callback;
            $callback = fn (string $id): bool => $id === $fileId;
        }

        PHPUnit::assertTrue(
            (new Collection($this->recordedFileDeletions))->doesntContain(fn (string $id): mixed => $callback($id)),
            'An unexpected file deletion was recorded.'
        );

        return $this;
    }

    /**
     * Assert that no files were deleted.
     */
    public function assertNoFilesDeleted(): self
    {
        PHPUnit::assertEmpty(
            $this->recordedFileDeletions,
            'Unexpected file deletions were recorded.'
        );

        return $this;
    }

    /**
     * Determine if file operations are faked.
     *
     * @phpstan-assert-if-true FakeFileGateway $this->fakeFileGateway()
     */
    public function filesAreFaked(): bool
    {
        return $this->fakeFileGateway !== null;
    }

    /**
     * Get the fake file gateway.
     */
    public function fakeFileGateway(): ?FakeFileGateway
    {
        return $this->fakeFileGateway;
    }
}
