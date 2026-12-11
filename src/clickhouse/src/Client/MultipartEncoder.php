<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Generator;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\Contracts\Container\Transient;
use InvalidArgumentException;
use IteratorAggregate;
use LogicException;

use function array_key_exists;
use function bin2hex;
use function random_bytes;
use function strtr;

/**
 * @implements IteratorAggregate<int, string>
 */
class MultipartEncoder implements IteratorAggregate, Transient
{
    public readonly string $boundary;

    public readonly bool $mapsAsPairs;

    public readonly bool $replayable;

    /**
     * @var array<string, string>
     */
    protected readonly array $fields;

    /**
     * @var null|array<array-key, iterable<array-key, string>>
     */
    protected ?array $files;

    /**
     * Prepare one attempt's form fields and sources before opening HTTP.
     *
     * @param list<ExternalTable> $tables
     */
    public function __construct(Request $request, array $tables = [])
    {
        $fields = ['query' => $request->sql];

        foreach ($request->parameters as $name => $value) {
            $fields['param_' . $name] = $value;
        }

        $names = [];

        foreach ($tables as $table) {
            if (isset($names[$table->name])) {
                throw new InvalidArgumentException('External table names must be unique within a request.');
            }

            $names[$table->name] = true;

            foreach (['_format' => $table->format, '_structure' => $table->getStructure()] as $suffix => $value) {
                $field = $table->name . $suffix;

                if (array_key_exists($field, $fields)) {
                    throw new InvalidArgumentException('External table metadata conflicts with a query parameter field.');
                }

                $fields[$field] = $value;
            }
        }

        $files = [];
        $mapsAsPairs = false;
        $replayable = true;

        foreach ($tables as $table) {
            $source = $table->prepare();
            $files[$table->name] = $source;
            $mapsAsPairs = $mapsAsPairs || $table->mapsAsPairs || ($source instanceof JsonEachRowEncoder && $source->mapsAsPairs);
            $replayable = $replayable && $table->replayable;
        }

        $this->fields = $fields;
        $this->files = $files;
        $this->mapsAsPairs = $mapsAsPairs;
        $this->replayable = $replayable;
        $this->boundary = '----------------' . bin2hex(random_bytes(24));
    }

    /**
     * Get the content type carrying this attempt's boundary.
     */
    public function getContentType(): string
    {
        return 'multipart/form-data; boundary=' . $this->boundary;
    }

    /**
     * Transfer prepared sources to the iterator so abandonment releases them.
     *
     * @return Generator<int, string>
     */
    public function getIterator(): Generator
    {
        if ($this->files === null) {
            throw new LogicException('The multipart upload has already been consumed.');
        }

        $files = $this->files;
        $this->files = null;

        return $this->encode($files);
    }

    /**
     * Emit natural units; the transport's upload reader coalesces their bytes.
     *
     * @param array<array-key, iterable<array-key, string>> $files
     * @return Generator<int, string>
     */
    protected function encode(array $files): Generator
    {
        foreach ($this->fields as $name => $value) {
            yield $this->header($name);
            yield $value;
            yield "\r\n";
        }

        // ClickHouse reads each file immediately, using metadata fields already seen.
        foreach ($files as $name => $source) {
            yield $this->header((string) $name, file: true);

            foreach ($source instanceof JsonEachRowEncoder ? $source->encodeRows($this->mapsAsPairs) : $source as $chunk) {
                yield $chunk;
            }

            yield "\r\n";
        }

        yield '--' . $this->boundary . "--\r\n";
    }

    /**
     * Escape a field name and build its part headers.
     */
    protected function header(string $name, bool $file = false): string
    {
        $name = strtr($name, ['\\' => '\\\\', '"' => '\"']);

        return '--' . $this->boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . '"'
            . ($file ? "; filename=\"data\"\r\nContent-Type: application/octet-stream" : '') . "\r\n\r\n";
    }
}
