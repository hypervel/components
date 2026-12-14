<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Testing;

use ErrorException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;
use LogicException;

use function lstat;
use function sort;
use function stat;

class FakeSftp extends Sftp
{
    public function __construct(
        protected FakeSftpFilesystem $filesystem,
        protected string $targetRoot,
    ) {
        parent::__construct(true);
    }

    /**
     * Get the local path backing a fake remote path.
     */
    protected function wrapperPath(string $remotePath): string
    {
        $this->resource();

        return $this->filesystem->path($this->targetRoot, $remotePath);
    }

    /**
     * Scan a local directory using the fake filesystem contract.
     *
     * @return array<int, string>
     */
    protected function scanDirectory(string $remotePath): array
    {
        $path = $this->wrapperPath($remotePath);

        try {
            $entries = scandir($path);
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to list remote directory [{$remotePath}].", previous: $exception);
        }

        if ($entries === false) {
            throw new SftpException("Unable to list remote directory [{$remotePath}].");
        }

        sort($entries, SORT_LOCALE_STRING);

        return $entries;
    }

    /**
     * Call a local filesystem operation using the SFTP extension contract.
     */
    protected function callSftp(string $function, mixed ...$parameters): mixed
    {
        $this->resource();

        return match ($function) {
            'ssh2_sftp_realpath' => '/',
            'ssh2_sftp_unlink' => $this->callFilesystem(
                fn (): bool => unlink($this->wrapperPath((string) $parameters[1])),
            ),
            'ssh2_sftp_mkdir' => $this->callFilesystem(
                fn (): bool => mkdir(
                    $this->wrapperPath((string) $parameters[1]),
                    (int) $parameters[2],
                    (bool) $parameters[3],
                ),
            ),
            'ssh2_sftp_rmdir' => $this->callFilesystem(
                fn (): bool => rmdir($this->wrapperPath((string) $parameters[1])),
            ),
            'ssh2_sftp_rename' => $this->callFilesystem(
                fn (): bool => rename(
                    $this->wrapperPath((string) $parameters[1]),
                    $this->wrapperPath((string) $parameters[2]),
                ),
            ),
            'ssh2_sftp_chmod' => $this->callFilesystem(
                fn (): bool => chmod(
                    $this->wrapperPath((string) $parameters[1]),
                    (int) $parameters[2],
                ),
            ),
            'ssh2_sftp_lstat' => $this->callFilesystem(
                fn (): array|false => lstat($this->wrapperPath((string) $parameters[1])),
            ),
            'ssh2_sftp_stat' => $this->callFilesystem(
                fn (): array|false => stat($this->wrapperPath((string) $parameters[1])),
            ),
            default => throw new LogicException("Unsupported fake SFTP function [{$function}]."),
        };
    }

    /**
     * Convert local filesystem warnings to the SFTP extension's failure value.
     */
    protected function callFilesystem(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (ErrorException) {
            return false;
        }
    }
}
