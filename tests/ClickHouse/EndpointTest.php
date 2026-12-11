<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_replace;
use function is_array;
use function is_string;

class EndpointTest extends TestCase
{
    public function testEndpointDefaultsDoNotOpenAConnection(): void
    {
        $endpoint = new Endpoint($this->configuration());

        $this->assertSame('unreachable.test', $endpoint->host);
        $this->assertSame(8123, $endpoint->port);
        $this->assertSame('analytics', $endpoint->database);
        $this->assertSame('default', $endpoint->username);
        $this->assertSame('', $endpoint->password);
        $this->assertFalse($endpoint->secure);
        $this->assertSame('UTC', $endpoint->timezone);
        $this->assertSame(5.0, $endpoint->connectTimeout);
        $this->assertNull($endpoint->timeout);
        $this->assertSame([], $endpoint->settings);
        $this->assertSame([
            'verify_peer' => true,
            'verify_host' => true,
            'ca_file' => null,
            'certificate' => null,
            'private_key' => null,
            'passphrase' => null,
        ], $endpoint->tls);
        $this->assertSame('http://unreachable.test:8123/', $endpoint->url());
    }

    public function testEndpointNormalizesRawOptionsOnce(): void
    {
        $endpoint = new Endpoint($this->configuration([
            'secure' => 'true',
            'port' => '9443',
            'connect_timeout' => '1.25',
            'timeout' => '10',
            'timezone' => 'America/New_York',
            'settings' => ['max_threads' => 4, 'log_queries' => true, 'max_execution_time' => 2.5, 'log_comment' => 'tenant request'],
            'tls' => [
                'verify_peer' => 'false',
                'verify_host' => 0,
                'ca_file' => '/unopened/ca.pem',
                'certificate' => '/unopened/client.pem',
                'private_key' => '/unopened/client.key',
                'passphrase' => 'secret',
            ],
        ]));

        $this->assertTrue($endpoint->secure);
        $this->assertSame(9443, $endpoint->port);
        $this->assertSame(1.25, $endpoint->connectTimeout);
        $this->assertSame(10.0, $endpoint->timeout);
        $this->assertSame('America/New_York', $endpoint->timezone);
        $this->assertSame(['max_threads' => 4, 'log_queries' => true, 'max_execution_time' => 2.5, 'log_comment' => 'tenant request'], $endpoint->settings);
        $this->assertSame([
            'verify_peer' => false,
            'verify_host' => false,
            'ca_file' => '/unopened/ca.pem',
            'certificate' => '/unopened/client.pem',
            'private_key' => '/unopened/client.key',
            'passphrase' => 'secret',
        ], $endpoint->tls);
        $this->assertSame('https://unreachable.test:9443/', $endpoint->url());
    }

    public function testSecureEndpointUsesTheHttpsPortWhenNoPortIsConfigured(): void
    {
        $endpoint = new Endpoint($this->configuration(['secure' => true]));

        $this->assertSame(8443, $endpoint->port);
    }

    public function testParsedUrlRetainsLiteralCredentialsAndAnEncodedDatabaseName(): void
    {
        $config = (new ConfigurationUrlParser)->parseConfiguration($this->configuration([
            'url' => 'clickhouse://null:0%40%252F@[2001:db8::1]:8443/tenant%2Fdata?secure=true&timeout=2.5',
        ]));
        $endpoint = new Endpoint($config);

        $this->assertSame('null', $endpoint->username);
        $this->assertSame('0@%2F', $endpoint->password);
        $this->assertSame('tenant/data', $endpoint->database);
        $this->assertSame('2001:db8::1', $endpoint->host);
        $this->assertSame(2.5, $endpoint->timeout);
        $this->assertSame('https://[2001:db8::1]:8443/', $endpoint->url());
    }

    #[DataProvider('hostProvider')]
    public function testHostNormalization(string $host, string $normalized, string $url): void
    {
        $endpoint = new Endpoint($this->configuration(['host' => $host]));

        $this->assertSame($normalized, $endpoint->host);
        $this->assertSame($url, $endpoint->url());
    }

    /**
     * Supply hostname and IPv6 forms accepted by connection configuration.
     */
    public static function hostProvider(): array
    {
        return [
            ['localhost', 'localhost', 'http://localhost:8123/'],
            ['127.0.0.1', '127.0.0.1', 'http://127.0.0.1:8123/'],
            ['clickhouse_server', 'clickhouse_server', 'http://clickhouse_server:8123/'],
            ['true', 'true', 'http://true:8123/'],
            ['::1', '::1', 'http://[::1]:8123/'],
            ['[::1]', '::1', 'http://[::1]:8123/'],
            ['fe80::1%eth0', 'fe80::1%eth0', 'http://[fe80::1%25eth0]:8123/'],
        ];
    }

    public function testNullableOptionalConfigurationUsesItsDocumentedDefaults(): void
    {
        $endpoint = new Endpoint($this->configuration([
            'timeout' => null,
            'tls' => ['ca_file' => null, 'certificate' => null, 'private_key' => null, 'passphrase' => null],
        ]));

        $this->assertNull($endpoint->timeout);
        $this->assertTrue($endpoint->tls['verify_peer']);
        $this->assertTrue($endpoint->tls['verify_host']);
        $this->assertNull($endpoint->tls['ca_file']);
        $this->assertNull($endpoint->tls['certificate']);
        $this->assertNull($endpoint->tls['private_key']);
        $this->assertNull($endpoint->tls['passphrase']);
    }

    #[DataProvider('requiredKeyProvider')]
    public function testRequiredConfigurationIsNotSilentlyDefaulted(string $key): void
    {
        $config = $this->configuration();
        unset($config[$key]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);

        new Endpoint($config);
    }

    /**
     * Supply the required members of each merged endpoint record.
     */
    public static function requiredKeyProvider(): array
    {
        return [['driver'], ['host'], ['database'], ['username'], ['password']];
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testInvalidConfigurationFailsWithoutPrintingValues(array $overrides, string $key): void
    {
        try {
            new Endpoint($this->configuration($overrides));
            $this->fail('Invalid endpoint configuration must throw.');
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            $this->assertStringContainsString($key, $message);

            foreach ($overrides as $value) {
                foreach (is_array($value) ? $value : [$value] as $item) {
                    if (is_string($item) && $item !== '') {
                        $this->assertStringNotContainsString($item, $message);
                    }
                }
            }
        }
    }

    /**
     * Supply malformed endpoint fields and the setting named by the error.
     */
    public static function invalidConfigurationProvider(): array
    {
        return [
            [['driver' => 'https'], 'driver'],
            [['host' => ''], 'host'],
            [['host' => ['one.test', 'two.test']], 'host'],
            [['host' => 'https://example.test'], 'host'],
            [['host' => 'example.test:8123'], 'host'],
            [['host' => 'user:secret@example.test'], 'host'],
            [['host' => "example.test\r\nheader: value"], 'host'],
            [['host' => 'example.test/path'], 'host'],
            [['host' => 'example.test?database=other'], 'host'],
            [['host' => 'example.test#fragment'], 'host'],
            [['host' => 'example.test\path'], 'host'],
            [['host' => '[example.test]'], 'host'],
            [['host' => '2001:invalid::1'], 'host'],
            [['port' => 0], 'port'],
            [['port' => 65536], 'port'],
            [['port' => 'not-a-port'], 'port'],
            [['port' => true], 'port'],
            [['port' => 8123.5], 'port'],
            [['database' => ''], 'database'],
            [['username' => false], 'username'],
            [['password' => 123], 'password'],
            [['password' => "secret\0tail"], 'password'],
            [['secure' => 'perhaps'], 'secure'],
            [['timezone' => []], 'timezone'],
            [['connect_timeout' => 0], 'connect_timeout'],
            [['connect_timeout' => -1], 'connect_timeout'],
            [['connect_timeout' => INF], 'connect_timeout'],
            [['timeout' => NAN], 'timeout'],
            [['timeout' => 'forever'], 'timeout'],
            [['timeout' => true], 'timeout'],
            [['settings' => false], 'settings'],
            [['settings' => ['not a setting' => 1]], 'settings'],
            [['settings' => [4]], 'settings'],
            [['settings' => ['max_threads' => []]], 'settings'],
            [['tls' => false], 'tls'],
            [['tls' => ['verify_host' => 'perhaps']], 'tls.verify_host'],
            [['tls' => ['ca_file' => '']], 'tls.ca_file'],
            [['tls' => ['certificate' => '/client.pem']], 'tls.certificate'],
            [['tls' => ['private_key' => '/client.key']], 'tls.private_key'],
            [['tls' => ['passphrase' => 'secret']], 'tls.passphrase'],
        ];
    }

    public function testCredentialValidationDoesNotExposeTheSecret(): void
    {
        try {
            new Endpoint($this->configuration(['password' => "private-secret\0tail"]));
            $this->fail('Invalid credentials were accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('private-secret', $exception->getMessage());
            $this->assertStringContainsString('password', $exception->getMessage());
        }
    }

    /**
     * Create a complete endpoint configuration without a reachable server.
     */
    protected function configuration(array $overrides = []): array
    {
        return array_replace([
            'driver' => 'clickhouse',
            'host' => 'unreachable.test',
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
        ], $overrides);
    }
}
