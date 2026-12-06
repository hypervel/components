<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Console;

use Generator;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function ceil;
use function fwrite;
use function hash_final;
use function hash_init;
use function hash_update;
use function min;
use function str_repeat;
use function strlen;
use function substr;

class WorkloadPayload
{
    public const int CHUNK_SIZE = 65_536;

    protected string $pattern;

    protected string $sha256;

    public function __construct(protected int $size)
    {
        if ($size <= 0) {
            throw new InvalidArgumentException('SSH workload payload sizes must be positive.');
        }

        $seed = 'hypervel-ssh-workload-';
        $this->pattern = substr(str_repeat($seed, (int) ceil(self::CHUNK_SIZE / strlen($seed))), 0, self::CHUNK_SIZE);
        $this->sha256 = $this->hashChunks();
    }

    /**
     * Get the payload size in bytes.
     */
    public function size(): int
    {
        return $this->size;
    }

    /**
     * Get the payload SHA-256 hash.
     */
    public function sha256(): string
    {
        return $this->sha256;
    }

    /**
     * Yield deterministic payload chunks.
     *
     * @return Generator<int, string>
     */
    public function chunks(): Generator
    {
        $remaining = $this->size;

        while ($remaining > 0) {
            $length = min($remaining, self::CHUNK_SIZE);

            yield $length === self::CHUNK_SIZE
                ? $this->pattern
                : substr($this->pattern, 0, $length);

            $remaining -= $length;
        }
    }

    /**
     * Write the exact payload to a local file.
     */
    public function writeFile(string $path): int
    {
        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $stream = fopen($path, 'wb');
        } catch (Throwable $exception) {
            throw new RuntimeException("Unable to open SSH workload file [{$path}] for writing.", previous: $exception);
        }

        if ($stream === false) {
            throw new RuntimeException("Unable to open SSH workload file [{$path}] for writing.");
        }

        $written = 0;

        try {
            foreach ($this->chunks() as $chunk) {
                $offset = 0;
                $length = strlen($chunk);

                while ($offset < $length) {
                    $bytes = fwrite($stream, substr($chunk, $offset));

                    if ($bytes === false || $bytes === 0) {
                        throw new RuntimeException("Unable to write the complete SSH workload file [{$path}].");
                    }

                    $offset += $bytes;
                    $written += $bytes;
                }
            }
        } finally {
            fclose($stream);
        }

        return $written;
    }

    /**
     * Hash the generated payload without materializing it as one string.
     */
    protected function hashChunks(): string
    {
        $hash = hash_init('sha256');

        foreach ($this->chunks() as $chunk) {
            hash_update($hash, $chunk);
        }

        return hash_final($hash);
    }
}
