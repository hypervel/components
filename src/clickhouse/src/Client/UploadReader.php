<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Generator;
use Hypervel\Contracts\Container\Transient;
use RuntimeException;
use Throwable;

use function deflate_add;
use function deflate_init;
use function min;
use function strlen;
use function substr;

class UploadReader implements Transient
{
    protected const int CHUNK_SIZE = 65536;

    protected int $offset = 0;

    protected bool $advance = false;

    /**
     * Serve upload chunks that are already bounded and, when flagged, compressed.
     *
     * @param null|Generator<int, string> $source
     */
    public function __construct(protected ?Generator $source, public readonly bool $compressed)
    {
    }

    /**
     * Prepare a bounded prefix to choose compression before sending headers.
     *
     * @param iterable<array-key, string> $chunks
     */
    public static function fromChunks(iterable $chunks, bool $compress = true): static
    {
        $source = self::coalesce($chunks);
        // Prefix failures must happen before sending, even when compression is disabled.
        $compressed = strlen($source->current() ?? '') === self::CHUNK_SIZE && $compress;

        return new static($compressed ? self::compress($source) : $source, $compressed);
    }

    /**
     * Supply at most curl's requested bytes, returning an empty string only at EOF.
     *
     * @param positive-int $length
     */
    public function read(int $length): string
    {
        if ($this->source === null) {
            return '';
        }

        try {
            if ($this->advance) {
                $this->source->next();
                $this->advance = false;
            }

            if (! $this->source->valid()) {
                $this->close();

                return '';
            }

            $chunk = $this->source->current();
            $bytes = substr($chunk, $this->offset, $length);
            $this->offset += strlen($bytes);

            if ($this->offset === strlen($chunk)) {
                $this->offset = 0;
                $this->advance = true;
            }

            return $bytes;
        } catch (Throwable $exception) {
            $this->close();

            throw $exception;
        }
    }

    /**
     * Release iteration-owned sources without closing caller-owned resources.
     */
    public function close(): void
    {
        $this->source = null;
        $this->offset = 0;
        $this->advance = false;
    }

    /**
     * Coalesce natural source units without copying the remainder of large chunks.
     *
     * @param iterable<array-key, string> $chunks
     * @return Generator<int, string>
     */
    protected static function coalesce(iterable $chunks): Generator
    {
        $buffer = '';

        foreach ($chunks as $chunk) {
            $offset = 0;
            $length = strlen($chunk);

            while ($offset < $length) {
                $take = min(self::CHUNK_SIZE - strlen($buffer), $length - $offset);
                $buffer .= substr($chunk, $offset, $take);
                $offset += $take;

                if (strlen($buffer) === self::CHUNK_SIZE) {
                    yield $buffer;
                    $buffer = '';
                }
            }
        }

        if ($buffer !== '') {
            yield $buffer;
        }
    }

    /**
     * Compress bounded blocks without confusing zlib buffering with source EOF.
     *
     * @param Generator<int, string> $chunks
     * @return Generator<int, string>
     */
    protected static function compress(Generator $chunks): Generator
    {
        $context = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 1]);

        if ($context === false) {
            throw new RuntimeException('Could not initialize ClickHouse upload compression.');
        }

        foreach ($chunks as $chunk) {
            $bytes = deflate_add($context, $chunk, ZLIB_NO_FLUSH);

            if ($bytes === false) {
                throw new RuntimeException('Could not compress the ClickHouse upload.');
            }

            if ($bytes !== '') {
                yield $bytes;
            }
        }

        $bytes = deflate_add($context, '', ZLIB_FINISH);

        if ($bytes === false) {
            throw new RuntimeException('Could not finish ClickHouse upload compression.');
        }

        if ($bytes !== '') {
            yield $bytes;
        }
    }
}
