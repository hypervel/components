<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Closure;
use Generator;
use Hypervel\ClickHouse\Client\ByteStream;
use Hypervel\ClickHouse\Client\JsonEachRowEncoder;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Container\Transient;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

use function array_keys;
use function array_map;
use function implode;
use function is_array;
use function is_string;
use function preg_match;
use function str_contains;
use function strtr;

class ExternalTable implements Transient
{
    /**
     * @var array<array-key, Type>
     */
    public readonly array $structure;

    protected bool $prepared = false;

    /**
     * Describe an upload without opening files or advancing streaming sources.
     *
     * @param array<array-key, string|Type> $structure
     * @param Closure(): iterable<array-key, string> $source
     */
    protected function __construct(
        public readonly string $name,
        array $structure,
        public readonly string $format,
        protected readonly Closure $source,
        public readonly bool $replayable,
        public readonly bool $mapsAsPairs = false,
    ) {
        if ($name === '' || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new InvalidArgumentException('External table names must be nonempty and contain no control characters.');
        }

        if (! preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $format)) {
            throw new InvalidArgumentException('External table formats must be format names, such as JSONEachRow or Parquet.');
        }

        if ($structure === []) {
            throw new InvalidArgumentException('External tables require a named column structure.');
        }

        foreach ($structure as $column => $type) {
            if ((string) $column === '' || (! is_string($type) && ! $type instanceof Type)) {
                throw new InvalidArgumentException('External table columns require nonempty names and Type values or type strings.');
            }

            $structure[$column] = is_string($type) ? Type::parse($type) : $type;
        }

        $this->structure = $structure;
    }

    /**
     * Snapshot row arrays, or retain an explicitly streaming row source.
     *
     * @param array<array-key, string|Type> $structure
     * @param Closure(): iterable<array-key, array<array-key, mixed>>|iterable<array-key, array<array-key, mixed>> $rows
     */
    public static function fromRows(string $name, array $structure, iterable|Closure $rows, bool $mapsAsPairs = false): self
    {
        $columns = array_map(strval(...), array_keys($structure));

        if ($rows instanceof Closure) {
            $source = static fn (): JsonEachRowEncoder => new JsonEachRowEncoder($rows(), $columns, $mapsAsPairs);
        } else {
            $encoder = new JsonEachRowEncoder($rows, $columns, $mapsAsPairs);
            $mapsAsPairs = $encoder->mapsAsPairs;
            $source = static fn (): JsonEachRowEncoder => $encoder;
        }

        return new self($name, $structure, 'JSONEachRow', $source, is_array($rows) || $rows instanceof Closure, $mapsAsPairs);
    }

    /**
     * Use raw bytes without taking ownership of a caller-provided resource.
     *
     * @param array<array-key, string|Type> $structure
     * @param Closure(): iterable<array-key, string>|iterable<array-key, string>|resource $source
     */
    public static function fromStream(string $name, array $structure, mixed $source, string $format, bool $mapsAsPairs = false): self
    {
        if ($source instanceof Closure) {
            $prepare = static fn (): ByteStream => new ByteStream($source());
        } else {
            $stream = new ByteStream($source);
            $prepare = static fn (): ByteStream => $stream;
        }

        return new self($name, $structure, $format, $prepare, is_array($source) || $source instanceof Closure, $mapsAsPairs);
    }

    /**
     * Open and close the file for each attempt; callers keep its contents unchanged.
     *
     * @param array<array-key, string|Type> $structure
     */
    public static function fromFile(string $name, array $structure, string $path, string $format, bool $mapsAsPairs = false): self
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new InvalidArgumentException('External table file paths must be nonempty and contain no NUL bytes.');
        }

        $source = static function () use ($path): Generator {
            $stream = fopen($path, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Could not open the external table file.');
            }

            try {
                yield from new ByteStream($stream);
            } finally {
                fclose($stream);
            }
        };

        return new self($name, $structure, $format, $source, true, $mapsAsPairs);
    }

    /**
     * Render named columns without confusing punctuation with structure syntax.
     */
    public function getStructure(): string
    {
        $columns = [];

        foreach ($this->structure as $name => $type) {
            $name = (string) $name;

            if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name)) {
                $name = '`' . strtr($name, [
                    '\\' => '\\\\', '`' => '\`', "\0" => '\0', "\n" => '\n',
                    "\r" => '\r', "\t" => '\t', "\x08" => '\b', "\x0c" => '\f',
                ]) . '`';
            }

            $columns[] = $name . ' ' . $type;
        }

        return implode(', ', $columns);
    }

    /**
     * Prepare this attempt without advancing a streaming source.
     *
     * Row sources return their encoder so the transport can resolve the shared
     * Map mode before encoding any source. Raw sources always return byte streams.
     *
     * @internal
     * @return iterable<array-key, string>
     */
    public function prepare(): iterable
    {
        if (! $this->replayable) {
            if ($this->prepared) {
                throw new LogicException('This external table source has already been prepared. Use an array, closure factory, or file for repeated queries.');
            }

            // Preparation claims the source even if this attempt never consumes it.
            $this->prepared = true;
        }

        return ($this->source)();
    }
}
