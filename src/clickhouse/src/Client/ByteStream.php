<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Generator;
use Hypervel\Contracts\Container\Transient;
use InvalidArgumentException;
use IteratorAggregate;
use RuntimeException;

use function feof;
use function fread;
use function get_resource_type;
use function is_array;
use function is_iterable;
use function is_resource;
use function is_string;

/**
 * @implements IteratorAggregate<int, string>
 */
readonly class ByteStream implements IteratorAggregate, Transient
{
    /**
     * Validate materialized chunks without advancing caller-owned streams.
     *
     * @param iterable<array-key, string>|resource $source
     */
    public function __construct(protected mixed $source)
    {
        if (! is_iterable($source) && (! is_resource($source) || get_resource_type($source) !== 'stream')) {
            throw new InvalidArgumentException('An upload requires a stream resource or iterable byte chunks.');
        }

        if (is_array($source)) {
            foreach ($source as $chunk) {
                if (! is_string($chunk)) {
                    throw new InvalidArgumentException('Upload byte chunks must be strings.');
                }
            }
        }
    }

    /**
     * Read bounded chunks without closing or rewinding caller-owned resources.
     *
     * @return Generator<int, string>
     */
    public function getIterator(): Generator
    {
        if (is_iterable($this->source)) {
            foreach ($this->source as $chunk) {
                if (! is_array($this->source) && ! is_string($chunk)) {
                    throw new InvalidArgumentException('Upload byte chunks must be strings.');
                }

                yield $chunk;
            }

            return;
        }

        while (! feof($this->source)) {
            $chunk = fread($this->source, 65536);

            if ($chunk === false || ($chunk === '' && ! feof($this->source))) {
                throw new RuntimeException('Could not read the upload stream.');
            }

            if ($chunk !== '') {
                yield $chunk;
            }
        }
    }
}
