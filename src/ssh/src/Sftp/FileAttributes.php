<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Sftp;

class FileAttributes
{
    /**
     * @param array<int|string, mixed> $attributes
     */
    public function __construct(
        protected array $attributes,
    ) {
    }

    /**
     * Get the file size in bytes.
     */
    public function size(): ?int
    {
        return isset($this->attributes['size']) && is_int($this->attributes['size'])
            ? $this->attributes['size']
            : null;
    }

    /**
     * Get the last modified timestamp.
     */
    public function lastModified(): ?int
    {
        return isset($this->attributes['mtime']) && is_int($this->attributes['mtime'])
            ? $this->attributes['mtime']
            : null;
    }

    /**
     * Get the Unix mode.
     */
    public function mode(): ?int
    {
        return isset($this->attributes['mode']) && is_int($this->attributes['mode'])
            ? $this->attributes['mode']
            : null;
    }

    /**
     * Convert the attributes to an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }
}
