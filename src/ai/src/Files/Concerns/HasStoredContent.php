<?php

declare(strict_types=1);

namespace Hypervel\Ai\Files\Concerns;

use Hypervel\Support\Facades\Storage;
use RuntimeException;

use function basename;

trait HasStoredContent
{
    /**
     * Get the raw representation of the file.
     *
     * @throws RuntimeException if the file does not exist on the configured disk
     */
    public function content(): string
    {
        return Storage::disk($this->disk)->get($this->path)
            ?? throw new RuntimeException('File [' . $this->path . '] does not exist on disk [' . $this->disk . '].');
    }

    /**
     * Get the displayable name of the file.
     */
    public function name(): ?string
    {
        return $this->name ?? basename($this->path);
    }

    /**
     * Get the file's MIME type.
     */
    public function mimeType(): ?string
    {
        $disk = Storage::disk($this->disk);

        // @phpstan-ignore method.notFound (the contract omits adapter metadata methods, which every shipped disk provides)
        return $this->mime ?? ($disk->mimeType($this->path) ?: null);
    }

    /**
     * Get the JSON serializable representation of the instance.
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Get the file content as a string.
     */
    public function __toString(): string
    {
        return $this->content();
    }
}
