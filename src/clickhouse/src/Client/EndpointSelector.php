<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use InvalidArgumentException;
use SensitiveParameter;

use function array_is_list;
use function array_map;
use function array_merge;
use function array_replace;
use function hrtime;
use function is_array;
use function is_string;
use function max;
use function shuffle;

readonly class EndpointSelector
{
    /**
     * @var non-empty-list<Endpoint>
     */
    public array $read;

    /**
     * @var non-empty-list<Endpoint>
     */
    public array $write;

    public bool $hasSeparateReadEndpoints;

    public string $database;

    /**
     * Prepare each role's complete endpoint records without opening transports.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(#[SensitiveParameter] array $config, ConfigurationUrlParser $urlParser)
    {
        $config = $urlParser->parseConfiguration($config);
        $read = $config['read'] ?? [];
        $write = $config['write'] ?? [];
        unset($config['read'], $config['write']);

        if (! is_array($read) || ! is_array($write)) {
            throw new InvalidArgumentException('ClickHouse read and write configuration must be arrays of endpoint options.');
        }

        if (($config[Connection::READ_WRITE_TYPE_CONFIG_KEY] ?? null) === ConnectionName::READ && $read !== []) {
            // A physical read alias must keep statements and forced-write reads
            // on the read side, without opening or failing over to a writer.
            $this->read = $this->write = $this->endpoints($config, $read, $urlParser);
            $this->hasSeparateReadEndpoints = false;
        } else {
            $this->write = $this->endpoints($config, $write, $urlParser);
            $this->read = $read === [] ? $this->write : $this->endpoints($config, $read, $urlParser);
            $this->hasSeparateReadEndpoints = $read !== [];
        }

        $database = $this->write[0]->database;

        foreach ([...$this->write, ...$this->read] as $endpoint) {
            if ($endpoint->database !== $database) {
                throw new InvalidArgumentException('All ClickHouse endpoints on a connection must target the same database.');
            }
        }

        $this->database = $database;
    }

    /**
     * Open one role under a shared deadline, without hiding configuration failures.
     */
    public function connect(bool $read = false): Transport
    {
        $endpoints = $read ? $this->read : $this->write;
        $deadline = hrtime(true) / 1_000_000_000 + max(array_map(
            static fn (Endpoint $endpoint): float => $endpoint->connectTimeout,
            $endpoints,
        ));

        foreach ($endpoints as $endpoint) {
            $transport = new Transport($endpoint);

            try {
                $transport->open($deadline);

                return $transport;
            } catch (ConnectionException $exception) {
                // Code-zero protocol failures are terminal; positive codes come
                // from curl, including the shared establishment deadline.
                if ($exception->getCode() === 0) {
                    throw $exception;
                }
            }
        }

        throw $exception;
    }

    /**
     * Merge and expand role records, randomizing candidates once per connection.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed>|list<array<string, mixed>> $role
     * @return non-empty-list<Endpoint>
     */
    protected function endpoints(#[SensitiveParameter] array $base, #[SensitiveParameter] array $role, ConfigurationUrlParser $urlParser): array
    {
        $records = $role !== [] && array_is_list($role) ? $role : [$role];
        $endpoints = [];

        foreach ($records as $record) {
            if (! is_array($record)) {
                throw new InvalidArgumentException('Each ClickHouse read or write endpoint record must be an array.');
            }

            $config = $urlParser->parseConfiguration(array_merge($base, $record));
            $hosts = $config['host'] ?? null;
            $hosts = is_string($hosts) ? [$hosts] : $hosts;

            if (! is_array($hosts) || $hosts === [] || ! array_is_list($hosts)) {
                throw new InvalidArgumentException('ClickHouse host must be a hostname or a nonempty list of hostnames.');
            }

            foreach ($hosts as $host) {
                $endpoints[] = new Endpoint(array_replace($config, ['host' => $host]));
            }
        }

        shuffle($endpoints);

        return $endpoints;
    }
}
