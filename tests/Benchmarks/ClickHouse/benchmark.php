<?php

declare(strict_types=1);

use Hypervel\ClickHouse\ClickHouseServiceProvider;
use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Foundation\Application;
use Swoole\Coroutine\Channel;

use function Hypervel\Coroutine\parallel;
use function Hypervel\Coroutine\run;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// Standalone, opt-in workload; it creates and drops only its randomly named database.
if (count($argv) !== 6) {
    throw new InvalidArgumentException('Usage: php benchmark.php mode shape rows concurrency operations');
}
[$script, $mode, $shape, $rowCount, $concurrency, $operations] = $argv;
$rowCount = (int) $rowCount;
$concurrency = (int) $concurrency;
$operations = (int) $operations;
if (! in_array($mode, ['buffered', 'streamed', 'bound-buffered', 'bound-streamed', 'sync', 'async', 'raw-buffered', 'raw-streamed', 'raw-bound-buffered', 'raw-bound-streamed', 'raw-sync', 'raw-async', 'parquet', 'parquet-uncompressed'], true)
    || ! in_array($shape, ['scalar', 'complex', 'unicode', 'binary'], true) || min($rowCount, $concurrency, $operations) < 1) {
    throw new InvalidArgumentException('Use mode shape rows concurrency operations with positive sizes.');
}
if (str_starts_with($mode, 'raw-') && $shape === 'binary') {
    throw new InvalidArgumentException('The raw JSON baseline cannot preserve binary strings.');
}
if (str_starts_with($mode, 'parquet') && ! in_array($shape, ['scalar', 'complex'], true)) {
    throw new InvalidArgumentException('Parquet workloads use scalar or complex columns with a generated high-entropy payload.');
}
$database = 'driver_benchmark_' . bin2hex(random_bytes(6));
$container = getenv('CLICKHOUSE_BENCHMARK_CONTAINER');
if ($container === false || $container === '') {
    throw new InvalidArgumentException('Set CLICKHOUSE_BENCHMARK_CONTAINER to the dedicated local server container name or ID.');
}
$configuration = [
    'driver' => 'clickhouse', 'host' => getenv('CLICKHOUSE_HOSTS'), 'port' => (int) getenv('CLICKHOUSE_PORT'),
    'database' => $database, 'username' => getenv('CLICKHOUSE_USERNAME'), 'password' => getenv('CLICKHOUSE_PASSWORD'),
    // Fix the async buffering window for comparisons, not as a production default.
    'timeout' => 60, 'settings' => ['max_threads' => 2, 'async_insert_use_adaptive_busy_timeout' => 0, 'async_insert_busy_timeout_ms' => 100],
    'pool' => ['min_retained_connections' => 0, 'max_connections' => $concurrency + 1, 'heartbeat_interval' => null, 'max_idle_time' => 300.0],
];
$bootstrapStarted = hrtime(true);
$resolver = new class($configuration) extends Application {
    /**
     * Bootstrap the real pooled driver without PHPUnit's direct-connection override.
     */
    public function __construct(private readonly array $connection)
    {
        parent::__construct();
        $this->configure(['extra' => ['providers' => [ClickHouseServiceProvider::class], 'dont-discover' => ['*']]]);
    }

    /**
     * Configure production-like settings and the isolated database before providers boot.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('app.debug', false);
        $app->make('config')->set('database.default', 'benchmark');
        $app->make('config')->set('database.connections.benchmark', $this->connection);
        $app->make('config')->set('database.connections.bootstrap', array_replace($this->connection, ['database' => 'system']));
    }
};
$app = $resolver->createApplication();
$bootstrapMilliseconds = (hrtime(true) - $bootstrapStarted) / 1e6;

/**
 * Sample cumulative server CPU, container working memory, and process CPU.
 */
function snapshot(string $container): array
{
    $handle = curl_init('http://localhost/containers/' . rawurlencode($container) . '/stats?stream=false&one-shot=true');
    curl_setopt_array($handle, [CURLOPT_UNIX_SOCKET_PATH => '/var/run/docker.sock', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $body = curl_exec($handle);
    if ($body === false || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new RuntimeException('Docker statistics unavailable.');
    }
    $stats = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    $usage = getrusage();

    return [
        'server_cpu_ns' => $stats['cpu_stats']['cpu_usage']['total_usage'],
        'server_memory_mib' => ($stats['memory_stats']['usage'] - ($stats['memory_stats']['stats']['inactive_file'] ?? 0)) / 1048576,
        'client_cpu_us' => ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'],
    ];
}

run(function () use ($app, $configuration, $database, $container, $mode, $shape, $rowCount, $concurrency, $operations, $bootstrapMilliseconds): void {
    $bootstrap = DB::connection('bootstrap');
    $bootstrap->statement('CREATE DATABASE ' . $database);
    $parquetFile = null;
    try {
        $connection = DB::connection('benchmark');
        $complex = $shape === 'complex';
        $columns = 'tenant_id UInt64, id UInt64, payload String' . ($complex ? ', tags Array(String), labels Map(String, String), metric Decimal64(3)' : '');
        $connection->statement('CREATE TABLE events (' . $columns . ') ENGINE=MergeTree ORDER BY (tenant_id, id) SETTINGS non_replicated_deduplication_window=0');
        $parquet = str_starts_with($mode, 'parquet');
        $inserting = str_ends_with($mode, 'sync') || $parquet;
        $bound = str_contains($mode, 'bound-');
        $payload = match ($shape) {
            'unicode' => str_repeat('你好/é😀', 12),
            'binary' => str_repeat("x\xff\xfe\0", 32),
            default => str_repeat('x', 64),
        };
        if (! $inserting) {
            $connection->statement('INSERT INTO events SELECT number % 100, number, ' . $connection->escape($payload, binary: $shape === 'binary')
                . ($complex ? ", ['api', 'production'], map('region', 'eu', 'host', 'node'), toDecimal64(number % 1000, 3)" : '')
                . ' FROM numbers(' . ($rowCount * 100) . ') SETTINGS async_insert=0');
        }
        if ($parquet) {
            $parquetFile = tmpfile();
            $export = $connection->query()->fromRaw('numbers(' . $rowCount . ')')
                ->selectRaw('number % 100 AS tenant_id, number AS id, hex(MD5(toString(number))) AS payload'
                    . ($complex ? ", ['api', 'production'] AS tags, map('region', 'eu', 'host', 'node') AS labels, toDecimal64(number % 1000, 3) AS metric" : ''))
                ->streamFormat('Parquet');
            try {
                foreach ($export as $chunk) {
                    if (fwrite($parquetFile, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('Could not write the benchmark Parquet file.');
                    }
                }
            } finally {
                $export->close();
            }
            fflush($parquetFile);
        }
        $parquetPath = $parquet ? stream_get_meta_data($parquetFile)['uri'] : null;
        $raw = str_starts_with($mode, 'raw-');
        $buffered = str_ends_with($mode, 'buffered');
        $asynchronous = str_ends_with($mode, 'async');
        $endpoint = new Endpoint($configuration);
        $settings = (new Transport($endpoint))->prepareSettings(
            protectedSettings: $inserting ? [
                'async_insert' => (int) $asynchronous, 'wait_for_async_insert' => 1,
                'input_format_null_as_default' => 0, 'input_format_skip_unknown_fields' => 0,
                'input_format_json_named_tuples_as_objects' => 1, 'input_format_json_map_as_array_of_tuples' => 0,
                'date_time_input_format' => 'best_effort',
            ] : ['cancel_http_readonly_queries_on_client_close' => 1],
            inputFormat: $inserting ? 'JSONEachRow' : '',
        );
        $handles = [];
        $ready = new Channel($concurrency);
        $start = new Channel($concurrency);
        $latencies = [];
        $requests = 0;
        $newConnections = 0;
        $connectionIds = [];
        $baseline = null;
        $started = 0;
        $warmStarted = hrtime(true);
        $workers = [];
        for ($worker = 0; $worker < $concurrency; ++$worker) {
            $workers[] = function () use ($worker, $rowCount, $operations, $complex, $inserting, $raw, $buffered, $asynchronous, $endpoint, $settings, $ready, $start, $bound, $payload, $parquet, $parquetPath, $mode, &$handles, &$latencies, &$requests, &$newConnections, &$connectionIds): void {
                $connection = $raw ? null : DB::connection('benchmark');
                $insertRows = [];
                if ($inserting && ! $parquet) {
                    for ($row = 0; $row < $rowCount; ++$row) {
                        $insertRows[] = ['tenant_id' => $worker % 100, 'id' => $worker * $rowCount + $row, 'payload' => $payload]
                            + ($complex ? ['tags' => ['api', 'production'], 'labels' => ['region' => 'eu', 'host' => 'node'], 'metric' => '12.345'] : []);
                    }
                }
                $handle = null;
                if ($raw) {
                    $handle = curl_init();
                    curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_ACCEPT_ENCODING => '', CURLOPT_USERNAME => $endpoint->username, CURLOPT_PASSWORD => $endpoint->password, CURLOPT_TIMEOUT => 60]);
                    curl_setopt($handle, CURLOPT_URL, $endpoint->url() . '?database=' . rawurlencode($endpoint->database));
                    curl_setopt($handle, CURLOPT_POSTFIELDS, 'SELECT 1');
                    if (curl_exec($handle) === false || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                        throw new RuntimeException('Raw warmup failed.');
                    }
                    $handles[$worker] = $handle;
                } else {
                    $connection->scalar('SELECT 1');
                    $connectionIds[spl_object_id($connection)] = true;
                }
                $resource = $parquet ? fopen($parquetPath, 'rb') : null;
                try {
                    $ready->push(true);
                    if ($start->pop(65) !== true) {
                        throw new RuntimeException('Benchmark startup timed out.');
                    }
                    for ($operation = 0; $operation < $operations; ++$operation) {
                        $began = hrtime(true);
                        $tenant = ($worker + $operation) % 100;
                        if ($parquet) {
                            rewind($resource);
                            $connection->table('events')->compressUploads($mode !== 'parquet-uncompressed')
                                ->insertFormat($resource, 'Parquet', options: InsertOptions::make()->synchronous());
                        } elseif ($inserting) {
                            if (! $raw) {
                                $connection->table('events')->insertRows($insertRows, options: $asynchronous ? InsertOptions::make() : InsertOptions::make()->synchronous());
                            } else {
                                // This baseline omits validation and buffers the complete body.
                                // It measures the cost of the driver's guarantees, not a replacement client.
                                $body = "INSERT INTO events FORMAT JSONEachRow\n";
                                foreach ($insertRows as $row) {
                                    $body .= json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION) . "\n";
                                }
                            }
                        } elseif (! $raw) {
                            $query = $connection->table('events');
                            $query = ($bound ? $query->where('tenant_id', $tenant) : $query->whereRaw('tenant_id = ' . $tenant))->orderBy('id')->limit($rowCount);
                            $rows = $buffered ? $query->get() : $query->stream();
                            $seen = 0;
                            foreach ($rows as $row) {
                                if ($row->tenant_id !== (string) $tenant) {
                                    throw new RuntimeException('Wrong tenant.');
                                }
                                ++$seen;
                            }
                            if ($seen !== $rowCount) {
                                throw new RuntimeException('Wrong row count.');
                            }
                            unset($rows);
                        } else {
                            $sql = 'SELECT * FROM events WHERE tenant_id = ' . ($bound ? '{tenant:Int64}' : $tenant) . ' ORDER BY id LIMIT ' . $rowCount;
                            $body = $bound ? ['query' => $sql, 'param_tenant' => (string) $tenant] : $sql;
                        }
                        if ($raw) {
                            $compressed = $inserting && strlen($body) >= 65536;
                            curl_setopt_array($handle, [
                                CURLOPT_URL => $endpoint->url() . '?' . http_build_query($settings + ['query_id' => bin2hex(random_bytes(16))]),
                                CURLOPT_HTTPHEADER => $compressed ? ['Content-Encoding: gzip'] : [],
                                CURLOPT_POSTFIELDS => $compressed ? gzencode($body, 1) : $body,
                                CURLOPT_RETURNTRANSFER => false,
                            ]);
                            $pending = '';
                            $received = [];
                            $seen = 0;
                            $columns = [];
                            $decoder = new ValueDecoder;
                            $failure = null;
                            curl_setopt($handle, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$pending, &$received, &$seen, &$columns, &$failure, $decoder, $buffered, $tenant): int {
                                try {
                                    $offset = 0;
                                    while (($newline = strpos($chunk, "\n", $offset)) !== false) {
                                        $pending .= substr($chunk, $offset, $newline - $offset);
                                        $packet = json_decode($pending, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                                        $pending = '';
                                        $offset = $newline + 1;
                                        if (isset($packet->exception)) {
                                            throw new RuntimeException($packet->exception);
                                        }
                                        if (isset($packet->meta)) {
                                            $columns = array_map(static fn (stdClass $column): Column => new Column($column->name, Type::parse($column->type)), $packet->meta);
                                        }
                                        if (isset($packet->row)) {
                                            $row = $decoder->decodeRow($packet->row, $columns);
                                            if ($row->tenant_id !== (string) $tenant) {
                                                throw new RuntimeException('Wrong raw tenant.');
                                            }
                                            ++$seen;
                                            if ($buffered) {
                                                $received[] = $row;
                                            }
                                        }
                                    }
                                    $pending .= substr($chunk, $offset);
                                    return strlen($chunk);
                                } catch (Throwable $exception) {
                                    $failure = $exception;

                                    return 0;
                                }
                            });
                            $success = curl_exec($handle);
                            if ($failure !== null) {
                                throw $failure;
                            }
                            if ($success === false || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200 || $pending !== '' || (! $inserting && $seen !== $rowCount)) {
                                throw new RuntimeException('Raw operation failed.');
                            }
                            $newConnections += curl_getinfo($handle, CURLINFO_NUM_CONNECTS);
                            unset($received, $body, $rows);
                        }
                        ++$requests;
                        $latencies[] = (hrtime(true) - $began) / 1e6;
                    }
                } finally {
                    if ($resource !== null) {
                        fclose($resource);
                    }
                }
            };
        }
        $workers[] = function () use ($container, $concurrency, $ready, $start, &$baseline, &$started): void {
            for ($worker = 0; $worker < $concurrency; ++$worker) {
                if ($ready->pop(60) !== true) {
                    throw new RuntimeException('Benchmark connection warmup timed out.');
                }
            }
            $baseline = snapshot($container);
            memory_reset_peak_usage();
            $started = hrtime(true);
            for ($worker = 0; $worker < $concurrency; ++$worker) {
                $start->push(true);
            }
        };
        parallel($workers);
        $seconds = (hrtime(true) - $started) / 1e9;
        $peak = memory_get_peak_usage(true) / 1048576;
        $end = snapshot($container);
        if ($inserting && $connection->table('events')->count() !== $rowCount * $concurrency * $operations) {
            throw new RuntimeException('The acknowledged inserts did not retain every input row.');
        }
        sort($latencies);
        echo json_encode([
            'mode' => $mode, 'shape' => $shape, 'rows' => $rowCount, 'concurrency' => $concurrency, 'operations' => count($latencies),
            'upload_bytes' => $parquet ? fstat($parquetFile)['size'] : null,
            'bootstrap_ms' => $bootstrapMilliseconds, 'warmup_ms' => ($started - $warmStarted) / 1e6,
            'seconds' => $seconds, 'rows_per_second' => count($latencies) * $rowCount / $seconds,
            'p50_ms' => $latencies[(int) ceil(count($latencies) * .50) - 1], 'p95_ms' => $latencies[(int) ceil(count($latencies) * .95) - 1], 'p99_ms' => $latencies[(int) ceil(count($latencies) * .99) - 1],
            'client_cpu_seconds' => ($end['client_cpu_us'] - $baseline['client_cpu_us']) / 1e6,
            'client_peak_mib' => $peak, 'server_cpu_seconds' => ($end['server_cpu_ns'] - $baseline['server_cpu_ns']) / 1e9,
            'server_start_mib' => $baseline['server_memory_mib'], 'server_end_mib' => $end['server_memory_mib'],
            'logical_requests' => $requests, 'raw_new_connections_after_warmup' => $raw ? $newConnections : null,
            'package_connection_objects' => count($connectionIds), 'pool' => $raw ? null : $app->make(PoolManager::class)->pool('benchmark')->getStats(),
        ], JSON_THROW_ON_ERROR), "\n";
    } finally {
        try {
            $bootstrap->statement('DROP DATABASE ' . $database . ' SYNC');
        } finally {
            if ($parquetFile !== null) {
                fclose($parquetFile);
            }
            unset($handles);
            foreach ($app->make(PoolManager::class)->getPools() as $pool) {
                $pool->close();
            }
        }
    }
});
