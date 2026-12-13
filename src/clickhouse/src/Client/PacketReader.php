<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Generator;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\Extremes;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Container\Transient;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_is_list;
use function array_key_first;
use function count;
use function get_object_vars;
use function is_array;
use function is_string;
use function strlen;
use function strpos;
use function strspn;
use function substr;

class PacketReader implements Transient
{
    protected ?stdClass $minimum = null;

    protected ?stdClass $maximum = null;

    /**
     * Create a packet reader for one execution attempt.
     */
    public function __construct(
        protected readonly Response $response,
        protected readonly BinaryJsonDecoder $json,
        protected readonly ValueDecoder $values,
        protected readonly Request $request,
    ) {
    }

    /**
     * Read rows and progress without retaining earlier packets or marking HTTP completion.
     *
     * @param iterable<string> $chunks
     * @return Generator<int, Progress|stdClass>
     */
    public function read(iterable $chunks): Generator
    {
        $buffer = '';

        foreach ($chunks as $chunk) {
            $offset = 0;

            // Scan only the new chunk: rescanning the accumulated prefix makes a
            // large packet arriving in small chunks quadratic.
            while (($end = strpos($chunk, "\n", $offset)) !== false) {
                $buffer .= substr($chunk, $offset, $end - $offset);
                $value = $this->readPacket($buffer);
                $buffer = '';
                $offset = $end + 1;

                if ($value !== null) {
                    yield $value;
                }
            }

            $buffer .= substr($chunk, $offset);
        }

        if ($buffer !== '') {
            $value = $this->readPacket($buffer);

            if ($value !== null) {
                yield $value;
            }
        }

        if (($this->minimum === null) !== ($this->maximum === null)) {
            throw $this->invalidResponse('The ClickHouse response ended without both extremes rows.');
        }
    }

    /**
     * Decode one envelope record and update this attempt's metadata.
     */
    protected function readPacket(string $line): Progress|stdClass|null
    {
        if (strspn($line, " \t\r") === strlen($line)) {
            return null;
        }

        // Only decoding failures belong to the protocol; the chunk source can
        // throw these same PHP exceptions from application upload code.
        try {
            $packet = $this->json->decode($line);
        } catch (JsonException $exception) {
            throw $this->invalidResponse('The ClickHouse response contains an invalid JSON packet.', $exception);
        }

        if (! $packet instanceof stdClass || count($fields = get_object_vars($packet)) !== 1) {
            throw $this->invalidResponse('A ClickHouse response packet must contain exactly one envelope field.');
        }

        if ($this->response->exception !== null) {
            throw $this->invalidResponse('The ClickHouse response contains a packet after its exception.');
        }

        $name = array_key_first($fields);
        $value = $fields[$name];

        switch ($name) {
            case 'meta':
                $this->readColumns($value);
                break;
            case 'row':
                return $this->readRow($value);
            case 'progress':
                if (! $value instanceof stdClass) {
                    throw $this->invalidResponse('ClickHouse progress must be an object of cumulative counters.');
                }

                $this->response->recordProgress($value);

                return $this->response->progress();
            case 'totals':
                if ($this->response->totals !== null) {
                    throw $this->invalidResponse('The ClickHouse response contains duplicate totals.');
                }

                $this->response->totals = $this->readRow($value);
                break;
            case 'min':
            case 'max':
                $this->readExtremes($name, $value);
                break;
            case 'rows_before_limit_at_least':
                if ($this->response->rowsBeforeLimitAtLeast !== null) {
                    throw $this->invalidResponse('The ClickHouse response contains a duplicate pre-limit row estimate.');
                }

                $this->response->rowsBeforeLimitAtLeast = (int) $value;
                break;
            case 'exception':
                if (! is_string($value)) {
                    throw $this->invalidResponse('The ClickHouse exception packet must contain a message.');
                }

                // Keep the server failure available if the transfer subsequently
                // fails too; HTTP completion owns exception precedence.
                $this->response->exception = $value;
                break;
            default:
                throw $this->invalidResponse('Unknown ClickHouse response packet.');
        }

        return null;
    }

    /**
     * Parse column declarations once and reject names that would overwrite row values.
     */
    protected function readColumns(mixed $metadata): void
    {
        if ($this->response->columns !== null) {
            throw $this->invalidResponse('The ClickHouse response contains duplicate column metadata.');
        }

        if (! is_array($metadata) || ! array_is_list($metadata)) {
            throw $this->invalidResponse('ClickHouse column metadata must be a list.');
        }

        $columns = [];
        $names = [];

        foreach ($metadata as $column) {
            if (! $column instanceof stdClass || ! is_string($column->name ?? null) || ! is_string($column->type ?? null)) {
                throw $this->invalidResponse('Each ClickHouse column must declare a name and type.');
            }

            if (isset($names[$column->name])) {
                throw $this->invalidResponse("Duplicate ClickHouse output column [{$column->name}]. Alias duplicate columns or use a raw-format stream.");
            }

            $names[$column->name] = true;

            try {
                $type = Type::parse($column->type);
            } catch (InvalidArgumentException $exception) {
                throw $this->invalidResponse('The ClickHouse response contains an invalid column type declaration.', $exception);
            }

            $columns[] = new Column($column->name, $type);
        }

        $this->response->columns = $columns;
    }

    /**
     * Decode a row only after its column metadata is available.
     */
    protected function readRow(mixed $value): stdClass
    {
        if ($this->response->columns === null) {
            throw $this->invalidResponse('The ClickHouse response contains a row before column metadata.');
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->invalidResponse('A ClickHouse compact row must be a positional list.');
        }

        try {
            return $this->values->decodeRow($value, $this->response->columns);
        } catch (UnexpectedValueException $exception) {
            throw $this->invalidResponse($exception->getMessage(), $exception);
        }
    }

    /**
     * Retain each extremes row once and expose the pair when both have arrived.
     */
    protected function readExtremes(string $name, mixed $value): void
    {
        if ($name === 'min') {
            if ($this->minimum !== null) {
                throw $this->invalidResponse('The ClickHouse response contains duplicate minimum values.');
            }

            $this->minimum = $this->readRow($value);
        } else {
            if ($this->maximum !== null) {
                throw $this->invalidResponse('The ClickHouse response contains duplicate maximum values.');
            }

            $this->maximum = $this->readRow($value);
        }

        if ($this->minimum !== null && $this->maximum !== null) {
            $this->response->extremes = new Extremes($this->minimum, $this->maximum);
        }
    }

    /**
     * Capture a protocol failure without retaining the reader or response buffers.
     */
    protected function invalidResponse(string $message, ?Throwable $previous = null): ConnectionException
    {
        return new ConnectionException($message, $this->response->endpoint, $this->response->queryId, previous: $previous, request: $this->request);
    }
}
