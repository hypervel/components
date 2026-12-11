<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Connection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_keys;
use function array_replace;
use function ksort;

class EndpointSelectorTest extends TestCase
{
    public function testBaseHostsAreExpandedAndSharedWhenNoReadRoleExists(): void
    {
        $selector = new EndpointSelector($this->configuration(['host' => ['one.test', 'two.test']]), new ConfigurationUrlParser);
        $endpoints = $this->byHost($selector->write);

        $this->assertSame(['one.test', 'two.test'], array_keys($endpoints));
        $this->assertSame($selector->write, $selector->read);
        $this->assertFalse($selector->hasSeparateReadEndpoints);
        $this->assertSame('base-user', $endpoints['one.test']->username);
        $this->assertSame('base-user', $endpoints['two.test']->username);
    }

    public function testEveryCompleteRoleRecordKeepsItsOwnCredentialsAndOptions(): void
    {
        $selector = new EndpointSelector($this->configuration([
            'read' => [
                [
                    'host' => ['read-one.test', 'read-two.test'],
                    'username' => 'reader-one',
                    'password' => 'reader-one-password',
                    'tls' => ['ca_file' => '/reader-one.pem'],
                    'settings' => ['max_threads' => 2],
                ],
                [
                    'host' => 'read-three.test',
                    'username' => 'reader-two',
                    'password' => 'reader-two-password',
                    'secure' => true,
                    'port' => 8443,
                    'tls' => ['ca_file' => '/reader-two.pem'],
                    'settings' => ['max_threads' => 8],
                ],
            ],
            'write' => ['host' => 'write.test', 'username' => 'writer', 'password' => 'writer-password'],
        ]), new ConfigurationUrlParser);
        $read = $this->byHost($selector->read);

        $this->assertTrue($selector->hasSeparateReadEndpoints);
        $this->assertSame(['read-one.test', 'read-three.test', 'read-two.test'], array_keys($read));

        foreach (['read-one.test', 'read-two.test'] as $host) {
            $this->assertSame('reader-one', $read[$host]->username);
            $this->assertSame('reader-one-password', $read[$host]->password);
            $this->assertSame('/reader-one.pem', $read[$host]->tls['ca_file']);
            $this->assertSame(['max_threads' => 2], $read[$host]->settings);
        }

        $this->assertSame('reader-two', $read['read-three.test']->username);
        $this->assertSame('reader-two-password', $read['read-three.test']->password);
        $this->assertSame('/reader-two.pem', $read['read-three.test']->tls['ca_file']);
        $this->assertSame(['max_threads' => 8], $read['read-three.test']->settings);
        $this->assertSame('https://read-three.test:8443/', $read['read-three.test']->url());
        $this->assertCount(1, $selector->write);
        $this->assertSame('write.test', $selector->write[0]->host);
        $this->assertSame('writer', $selector->write[0]->username);
        $this->assertSame('writer-password', $selector->write[0]->password);
    }

    public function testRoleUrlsOverrideMergedValuesAndRetainOmittedBaseFields(): void
    {
        $selector = new EndpointSelector($this->configuration([
            'url' => 'clickhouse://base-url-user:base-url-password@base-url.test:8124/url_database?connect_timeout=2.5',
            'read' => [
                'host' => 'read-option.test',
                'database' => 'read_option_database',
                'url' => 'clickhouse://0:@read-url.test:8444/url_database?secure=true&host[]=first-read.test&host[]=second-read.test',
            ],
            'write' => [
                ['url' => 'clickhouse://null/url_database?timeout=4'],
                ['host' => 'second-write.test', 'username' => 'second-writer'],
            ],
        ]), new ConfigurationUrlParser);
        $read = $this->byHost($selector->read);
        $write = $this->byHost($selector->write);

        $this->assertSame('url_database', $selector->database);
        $this->assertSame(['first-read.test', 'second-read.test'], array_keys($read));

        foreach ($read as $endpoint) {
            $this->assertSame('0', $endpoint->username);
            $this->assertSame('', $endpoint->password);
            $this->assertSame('url_database', $endpoint->database);
            $this->assertSame(8444, $endpoint->port);
            $this->assertTrue($endpoint->secure);
            $this->assertSame(2.5, $endpoint->connectTimeout);
        }

        $this->assertSame(['base-url.test', 'second-write.test'], array_keys($write));
        $this->assertSame('base-url-user', $write['base-url.test']->username);
        $this->assertSame('base-url-password', $write['base-url.test']->password);
        $this->assertSame('url_database', $write['base-url.test']->database);
        $this->assertSame(8124, $write['base-url.test']->port);
        $this->assertSame(4.0, $write['base-url.test']->timeout);
        $this->assertSame('second-writer', $write['second-write.test']->username);
        $this->assertSame('base-url-password', $write['second-write.test']->password);
        $this->assertSame('url_database', $write['second-write.test']->database);
    }

    public function testRoleRecordsMayComeEntirelyFromTheBaseUrl(): void
    {
        $selector = new EndpointSelector($this->configuration([
            'url' => 'clickhouse://base.test/analytics?read[host][]=read-one.test&read[host][]=read-two.test&write[host]=write.test',
        ]), new ConfigurationUrlParser);

        $this->assertSame(['read-one.test', 'read-two.test'], array_keys($this->byHost($selector->read)));
        $this->assertSame('write.test', $selector->write[0]->host);
    }

    public function testPhysicalReadAliasUsesOnlyReadCandidatesForBothLogicalRoles(): void
    {
        $selector = new EndpointSelector($this->configuration([
            Connection::READ_WRITE_TYPE_CONFIG_KEY => 'read',
            'read' => [['host' => 'read-one.test'], ['host' => 'read-two.test']],
            'write' => ['host' => 'write.test'],
        ]), new ConfigurationUrlParser);

        $this->assertSame(['read-one.test', 'read-two.test'], array_keys($this->byHost($selector->read)));
        $this->assertSame($selector->read, $selector->write);
        $this->assertFalse($selector->hasSeparateReadEndpoints);
    }

    #[DataProvider('emptyRoleProvider')]
    public function testEmptyReadRoleFallsBackToWriteEvenOnADirectReadAlias(?array $read): void
    {
        $selector = new EndpointSelector($this->configuration([
            Connection::READ_WRITE_TYPE_CONFIG_KEY => 'read',
            'read' => $read,
            'write' => ['host' => 'write.test'],
        ]), new ConfigurationUrlParser);

        $this->assertCount(1, $selector->read);
        $this->assertSame('write.test', $selector->read[0]->host);
        $this->assertSame($selector->write, $selector->read);
        $this->assertFalse($selector->hasSeparateReadEndpoints);
    }

    /**
     * Supply empty role forms from ordinary configuration and URL options.
     */
    public static function emptyRoleProvider(): array
    {
        return [[null], [[]]];
    }

    public function testNestedRoleOptionsUseTheFrameworkShallowMergeContract(): void
    {
        $selector = new EndpointSelector($this->configuration([
            'tls' => ['ca_file' => '/base.pem'],
            'settings' => ['max_threads' => 4, 'log_queries' => true],
            'read' => ['host' => 'read.test', 'tls' => ['verify_peer' => false], 'settings' => ['max_threads' => 2]],
        ]), new ConfigurationUrlParser);

        $this->assertNull($selector->read[0]->tls['ca_file']);
        $this->assertFalse($selector->read[0]->tls['verify_peer']);
        $this->assertSame(['max_threads' => 2], $selector->read[0]->settings);
        $this->assertSame('/base.pem', $selector->write[0]->tls['ca_file']);
        $this->assertSame(['max_threads' => 4, 'log_queries' => true], $selector->write[0]->settings);
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testMalformedRoleConfigurationIsRejected(array $overrides, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new EndpointSelector($this->configuration($overrides), new ConfigurationUrlParser);
    }

    /**
     * Supply invalid role records without opening a connection.
     */
    public static function invalidConfigurationProvider(): array
    {
        return [
            [['read' => 'read.test'], 'read and write'],
            [['write' => false], 'read and write'],
            [['read' => ['read.test']], 'endpoint record'],
            [['write' => [null]], 'endpoint record'],
            [['host' => []], 'nonempty list'],
            [['host' => ['first' => 'one.test']], 'nonempty list'],
            [['read' => ['host' => []]], 'nonempty list'],
            [['write' => [['host' => 'one.test'], ['host' => null]]], 'nonempty list'],
            [['read' => ['url' => 'clickhouse://read.test:99999/analytics']], 'malformed'],
            [['read' => ['url' => 'mysql://read.test/analytics']], 'driver'],
            [['settings' => ['query_id' => 'private-query-id']], 'QueryOptions::queryId()'],
            [['read' => ['settings' => ['session_id' => 'private-session']]], 'Connection::session()'],
            [['write' => [['host' => 'one.test'], ['settings' => ['param_id' => 42]]]], 'query bindings'],
            [['read' => ['host' => 'read.test', 'database' => 'other']], 'same database'],
            [['write' => [['host' => 'one.test', 'database' => 'analytics'], ['host' => 'two.test', 'database' => 'other']]], 'same database'],
        ];
    }

    /**
     * Index endpoints by host without relying on randomized candidate order.
     *
     * @param list<Endpoint> $endpoints
     * @return array<string, Endpoint>
     */
    protected function byHost(array $endpoints): array
    {
        $indexed = array_column($endpoints, null, 'host');
        ksort($indexed);

        return $indexed;
    }

    /**
     * Create a complete base connection configuration.
     */
    protected function configuration(array $overrides = []): array
    {
        return array_replace([
            'driver' => 'clickhouse',
            'host' => 'base.test',
            'database' => 'analytics',
            'username' => 'base-user',
            'password' => 'base-password',
        ], $overrides);
    }
}
