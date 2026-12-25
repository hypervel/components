<?php

declare(strict_types=1);

namespace Hypervel\Session;

use FilesystemIterator;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\CarbonImmutable;
use RuntimeException;
use SessionHandlerInterface;
use SplFileInfo;

use function session_create_id;
use function str_starts_with;
use function strlen;

class FileSessionHandler implements SessionHandlerInterface
{
    /**
     * Create a new file driven handler instance.
     *
     * @param Filesystem $files the filesystem instance
     * @param string $path the path where sessions should be stored
     * @param int $minutes the number of minutes the session should be valid
     */
    public function __construct(
        protected Filesystem $files,
        protected string $path,
        protected int $minutes
    ) {
    }

    public function open(string $savePath, string $sessionName): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    /**
     * Create a new session ID.
     */
    public function create_sid(): string
    {
        return session_create_id() ?: throw new RuntimeException('Unable to create a session ID.');
    }

    /**
     * Determine if the session ID exists.
     */
    public function validateId(string $id): bool
    {
        return $this->files->isFile($this->path . '/' . $id);
    }

    public function read(string $sessionId): false|string
    {
        if ($this->files->isFile($path = $this->path . '/' . $sessionId)
            && $this->files->lastModified($path) >= CarbonImmutable::now()->subMinutes($this->minutes)->getTimestamp()
        ) {
            try {
                return $this->files->sharedGet($path);
            } catch (FileNotFoundException) {
                return '';
            }
        }

        return '';
    }

    public function write(string $sessionId, string $data): bool
    {
        return $this->files->put($this->path . '/' . $sessionId, $data, true) === strlen($data);
    }

    public function destroy(string $sessionId): bool
    {
        $this->files->delete($this->path . '/' . $sessionId);

        return true;
    }

    public function gc(int $lifetime): int
    {
        $expiration = CarbonImmutable::now()->subSeconds($lifetime)->getTimestamp();

        $deletedSessions = 0;

        /** @var SplFileInfo $file */
        foreach (new FilesystemIterator($this->path) as $file) {
            if (! str_starts_with($file->getFilename(), '.') && $file->isFile() && $file->getMTime() <= $expiration) {
                if ($this->files->delete($file->getPathname())) {
                    ++$deletedSessions;
                }
            }
        }

        return $deletedSessions;
    }
}
