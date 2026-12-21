<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Exceptions\AmbiguousWriteException;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_intersect_key;
use function array_map;

class TransportTest extends TestCase
{
    public function testSettingsRetainConnectionOperationQueryAndProtectedPrecedence(): void
    {
        $transport = $this->transport(['max_threads' => 4, 'max_block_size' => 100, 'log_comment' => 'connection default']);
        $options = QueryOptions::make()->settings(['max_threads' => 8, 'log_queries' => false]);
        $settings = $transport->prepareSettings(
            $options->settings,
            operationDefaults: ['max_threads' => 2, 'max_block_size' => 50, 'max_execution_time' => 1.5, 'log_queries' => false],
            protectedSettings: ['log_queries' => true],
        );

        $this->assertSame(8, $settings['max_threads']);
        $this->assertSame(50, $settings['max_block_size']);
        $this->assertSame('connection default', $settings['log_comment']);
        $this->assertSame(1.5, $settings['max_execution_time']);
        $this->assertTrue($settings['log_queries']);
        $this->assertSame(['max_threads' => 8, 'log_queries' => false], $options->settings);
    }

    #[DataProvider('settingsSources')]
    public function testProfilesAreRejectedWithoutExposingTheirValues(bool $connection): void
    {
        $settings = ['profile' => 'private-tenant-profile'];

        try {
            $this->transport($connection ? $settings : []);
            QueryOptions::make()->settings($connection ? [] : $settings);
            $this->fail('Per-request profiles must not defeat protected request settings.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Per-request profiles can override protected settings. Assign the profile to the database user or pass settings explicitly.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('private-tenant-profile', $exception->getMessage());
        }
    }

    /**
     * Supply both sources of generic request settings.
     */
    public static function settingsSources(): iterable
    {
        yield 'connection' => [true];
        yield 'query' => [false];
    }

    #[DataProvider('reservedSettings')]
    public function testHttpControlsAndParameterFieldsCannotEnterGenericSettings(string $name, string $guidance, bool $connection): void
    {
        $settings = [$name => 'private-setting-value'];

        try {
            $this->transport($connection ? $settings : []);
            QueryOptions::make()->settings($connection ? [] : $settings);
            $this->fail('Transport-owned fields must not enter generic settings.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($guidance, $exception->getMessage());
            $this->assertStringNotContainsString('private-setting-value', $exception->getMessage());
        }
    }

    /**
     * Supply each owned HTTP field through connection and query settings.
     */
    public static function reservedSettings(): iterable
    {
        foreach ([
            'query' => 'connection query method',
            'user' => 'connection credentials',
            'password' => 'connection credentials',
            'query_id' => 'QueryOptions::queryId()',
            'session_id' => 'Connection::session()',
            'session_timeout' => 'Connection::session()',
            'session_check' => 'Connection::session()',
            'close_session' => 'Connection::session()',
            'compress' => 'Compression is managed',
            'decompress' => 'Compression is managed',
            'client_protocol_version' => 'protocol is managed',
            'param_' => 'query bindings',
            'param_p0' => 'query bindings',
            'param_named' => 'query bindings',
        ] as $name => $guidance) {
            yield $name . ' connection' => [$name, $guidance, true];
            yield $name . ' query' => [$name, $guidance, false];
        }
    }

    public function testNativeAndFutureSettingsRemainAvailableWithoutAnAllowlist(): void
    {
        $settings = [
            'filter' => 'number > 1',
            'select' => 'number',
            'order' => 'number DESC',
            'role' => 'analytics_reader',
            'quota_key' => 'tenant-42',
            'compatibility' => '26.11',
            'buffer_size' => 1024,
            'wait_end_of_query' => true,
            'stacktrace' => false,
            'max_execution_time' => 1.5,
            'future_native_setting' => 'native-value',
        ];
        $options = QueryOptions::make()->settings($settings);
        $result = $this->transport($settings)->prepareSettings($options->settings);

        $this->assertSame($settings, array_intersect_key($result, $settings));
    }

    public function testStandardSettingsProtectDecodingAgainstGenericOverrides(): void
    {
        $protected = [
            'http_write_exception_in_output_format' => 1,
            'output_format_json_quote_64bit_integers' => 1,
            'output_format_json_quote_decimals' => 1,
            'output_format_json_quote_64bit_floats' => 0,
            'output_format_json_quote_denormals' => 1,
            'output_format_json_named_tuples_as_objects' => 1,
            'output_format_json_map_as_array_of_tuples' => 1,
            'stream_like_engine_allow_direct_select' => 0,
        ];
        $conflicts = array_map(static fn (int $value): int => 1 - $value, $protected);
        $result = $this->transport($conflicts)->prepareSettings($conflicts);

        $this->assertSame($protected, array_intersect_key($result, $protected));
    }

    #[DataProvider('operationFormats')]
    public function testEveryOperationOwnsItsDatabaseCompressionCompletionAndFormats(string $inputFormat, ?string $outputFormat, bool $wait): void
    {
        $conflicts = [
            'database' => 'other_database',
            'session_timezone' => 'Europe/Paris',
            'enable_http_compression' => 0,
            'compression' => 'gzip',
            'run_query_in_background' => 1,
            'format' => 'CSV',
            'input_format' => 'CSV',
            'output_format' => 'CSV',
            'wait_for_async_insert' => ! $wait,
            'stream_like_engine_allow_direct_select' => 1,
        ];
        $result = $this->transport($conflicts)->prepareSettings(
            $conflicts,
            protectedSettings: ['wait_for_async_insert' => $wait],
            inputFormat: $inputFormat,
            outputFormat: $outputFormat,
        );

        $this->assertSame('analytics', $result['database']);
        $this->assertSame('UTC', $result['session_timezone']);
        $this->assertSame(1, $result['enable_http_compression']);
        $this->assertSame('none', $result['compression']);
        $this->assertSame(0, $result['run_query_in_background']);
        $this->assertSame('', $result['format']);
        $this->assertSame($inputFormat, $result['input_format']);
        $this->assertSame($outputFormat ?? 'JSONCompactEachRowWithProgress', $result['output_format']);
        $this->assertSame($outputFormat === null ? 1 : 0, $result['http_write_exception_in_output_format']);
        $this->assertSame($wait, $result['wait_for_async_insert']);
        $this->assertSame(0, $result['stream_like_engine_allow_direct_select']);

        $optedIn = $this->transport()->prepareSettings(
            protectedSettings: ['stream_like_engine_allow_direct_select' => 1],
            inputFormat: $inputFormat,
            outputFormat: $outputFormat,
        );

        $this->assertSame(1, $optedIn['stream_like_engine_allow_direct_select']);
    }

    /**
     * Supply standard reads, raw output, row input, raw input, and no-wait input.
     */
    public static function operationFormats(): iterable
    {
        yield 'standard' => ['', null, true];
        yield 'raw output' => ['', 'Parquet', true];
        yield 'row input' => ['JSONEachRow', null, true];
        yield 'raw input' => ['Parquet', null, true];
        yield 'no-wait input' => ['JSONEachRow', null, false];
        yield 'future native output' => ['', 'FutureNativeFormat', true];
    }

    public function testExplicitOperationOptionsOverrideTheirCorrespondingStandardDefaults(): void
    {
        $result = $this->transport()->prepareSettings(
            ['cancel_http_readonly_queries_on_client_close' => 0],
            protectedSettings: [
                'cancel_http_readonly_queries_on_client_close' => 1,
                'stream_like_engine_allow_direct_select' => 1,
            ],
        );

        $this->assertSame(1, $result['cancel_http_readonly_queries_on_client_close']);
        $this->assertSame(1, $result['stream_like_engine_allow_direct_select']);
    }

    #[DataProvider('invalidSettings')]
    public function testMalformedQuerySettingsFailBeforeIo(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('settings must be an array of named scalar values');

        QueryOptions::make()->settings($settings);
    }

    /**
     * Supply malformed query settings that configuration validation does not see.
     */
    public static function invalidSettings(): iterable
    {
        yield [[42]];
        yield [['max threads' => 1]];
        yield [['max_threads' => []]];
        yield [['max_threads' => null]];
    }

    public function testReceivedServerFailuresTakePrecedenceOverPartialTransferFailures(): void
    {
        $request = new Request('SELECT 1', 'SELECT 1');
        $response = new Response('partial-transfer');
        $response->status = 200;
        $response->exception = 'Code: 159. DB::Exception: Query timed out.';
        $response->curlError = CURLE_PARTIAL_FILE;
        $failure = new ConnectionException('Partial transfer.', 'http://localhost:8123/', code: CURLE_PARTIAL_FILE, request: $request);

        try {
            $this->transport()->throwIfFailed($request, $response, $failure);
            $this->fail('A received server failure must take precedence.');
        } catch (ClickHouseException $exception) {
            $this->assertSame(159, $exception->getCode());
            $this->assertSame($response->exception, $exception->getMessage());
            $this->assertSame($request, $exception->request);
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public function testExistingServerFailuresAreNotWrappedAgainAtCompletion(): void
    {
        $request = new Request('SELECT 1', 'SELECT 1');
        $response = new Response('server-failure');
        $response->exception = 'Code: 159. DB::Exception: Query timed out.';
        $response->curlError = CURLE_PARTIAL_FILE;
        $cause = new ConnectionException('Partial transfer.', 'http://localhost:8123/', code: CURLE_PARTIAL_FILE);
        $failure = new ClickHouseException($response->exception, 'http://localhost:8123/', code: 159, previous: $cause, request: $request);

        try {
            $this->transport()->throwIfFailed($request, $response, $failure);
            $this->fail('An existing server failure must be rethrown unchanged.');
        } catch (ClickHouseException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame($cause, $exception->getPrevious());
        }
    }

    #[DataProvider('classifiedTransportFailures')]
    public function testClassifiedTransportFailuresKeepTheirIdentityAndCode(string $exceptionClass, int $code): void
    {
        $request = new Request('SELECT 1', 'SELECT 1');
        $response = new Response('classified-failure');
        $response->curlError = CURLE_WRITE_ERROR;
        $failure = new $exceptionClass('Original failure.', 'http://localhost:8123/', code: $code, request: $request);

        try {
            $this->transport()->throwIfFailed($request, $response, $failure);
            $this->fail('A classified failure must propagate unchanged.');
        } catch (ConnectionException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame($code, $exception->getCode());
            $this->assertNull($exception->getPrevious());
        }
    }

    /**
     * Supply protocol, native curl, and already-ambiguous failure classifications.
     */
    public static function classifiedTransportFailures(): iterable
    {
        yield 'protocol' => [ConnectionException::class, 0];
        yield 'native transport' => [ConnectionException::class, CURLE_RECV_ERROR];
        yield 'ambiguous write' => [AmbiguousWriteException::class, CURLE_RECV_ERROR];
    }

    public function testUnclassifiedCurlFailuresStillReceiveTheirNativeCodeAndContext(): void
    {
        $request = new Request('SELECT 1', 'SELECT 1');
        $response = new Response('native-failure');
        $response->curlError = CURLE_RECV_ERROR;

        try {
            $this->transport()->throwIfFailed($request, $response);
            $this->fail('An unsuccessful transfer must report its native failure.');
        } catch (ConnectionException $exception) {
            $this->assertSame(CURLE_RECV_ERROR, $exception->getCode());
            $this->assertSame('native-failure', $exception->queryId);
            $this->assertSame($request, $exception->request);
            $this->assertNull($exception->getPrevious());
        }
    }

    /**
     * Create a transport whose endpoint cannot be opened during settings preparation.
     */
    protected function transport(array $settings = []): Transport
    {
        return new Transport(new Endpoint([
            'driver' => 'clickhouse',
            'host' => 'unreachable.test',
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
            'settings' => $settings,
        ]));
    }
}
