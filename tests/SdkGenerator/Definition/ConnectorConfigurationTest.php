<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

class ConnectorConfigurationTest extends TestCase
{
    public function testDefaultsLeaveServerResolutionToTheSource(): void
    {
        $settings = (new ConnectorConfiguration)->freeze('/sdk/sdk.php', 'ApiConnector');

        $this->assertTrue($settings->useSourceServer);
        $this->assertNull($settings->serverIndex);
        $this->assertNull($settings->baseUrl);
        $this->assertNull($settings->connection);
        $this->assertFalse($settings->allowBaseUrlOverride);
    }

    public function testFreezeDetachesNestedReferencesAndKeepsFalsyDefaults(): void
    {
        $version = 'v1';
        $value = 1;
        $builder = (new ConnectorConfiguration)
            ->connection('provider')
            ->header('User-Agent', 'private-sdk')
            ->header('X-Feature', ['one', 'two'])
            ->query('count', 0)->query('enabled', false)->query('empty', '')->query('unset', null)
            ->option('timeout', 30)->option('nested', ['count' => &$value])
            ->server(1, ['version' => &$version])
            ->origin('https://api.example.test')
            ->allowBaseUrlOverride();
        $settings = $builder->freeze('/sdk/sdk.php', 'ApiConnector');
        $version = 'v2';
        $value = 2;
        $builder->option('timeout', 60)->connection('changed');

        $this->assertSame('provider', $settings->connection);
        $this->assertSame(['User-Agent' => 'private-sdk', 'X-Feature' => ['one', 'two']], $settings->headers);
        $this->assertSame(['count' => 0, 'enabled' => false, 'empty' => '', 'unset' => null], $settings->query);
        $this->assertSame(['timeout' => 30, 'nested' => ['count' => 1]], $settings->options);
        $this->assertSame(['version' => 'v1'], $settings->serverVariables);
        $this->assertSame(1, $settings->serverIndex);
        $this->assertSame('https://api.example.test', $settings->origin);
        $this->assertTrue($settings->allowBaseUrlOverride);
    }

    public function testBaseUrlModesReplaceThePreviousServerChoice(): void
    {
        $builder = (new ConnectorConfiguration)->server(2, ['region' => 'west'])->baseUrl('https://example.test/api');
        $fixed = $builder->freeze('/sdk/sdk.php', 'ApiConnector');

        $this->assertSame('https://example.test/api', $fixed->baseUrl);
        $this->assertFalse($fixed->useSourceServer);
        $this->assertSame([], $fixed->serverVariables);
        $this->assertNull($fixed->serverIndex);

        $selected = $builder->server(0)->freeze('/sdk/sdk.php', 'ApiConnector');
        $this->assertTrue($selected->useSourceServer);
        $this->assertNull($selected->baseUrl);
        $this->assertSame(0, $selected->serverIndex);

        $runtime = $builder->withoutDefaultBaseUrl()->freeze('/sdk/sdk.php', 'ApiConnector');
        $this->assertFalse($runtime->useSourceServer);
        $this->assertNull($runtime->baseUrl);
        $this->assertNull($runtime->serverIndex);
    }

    #[DataProvider('invalidConfiguration')]
    public function testInvalidConfigurationFailsWithDefinitionContext(ConnectorConfiguration $builder, string $name, string $message): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);
        $this->expectExceptionMessage('/sdk/sdk.php');

        $builder->freeze('/sdk/sdk.php', $name);
    }

    /**
     * Supply invalid names, origins and values that cannot become static defaults.
     */
    public static function invalidConfiguration(): iterable
    {
        yield 'invalid class' => [new ConnectorConfiguration, 'Api-Connector', 'class name'];
        yield 'reserved class' => [new ConnectorConfiguration, 'class', 'class name'];
        yield 'magic constant class' => [new ConnectorConfiguration, '__cLaSs__', 'class name'];
        yield 'empty connection' => [(new ConnectorConfiguration)->connection(' '), 'ApiConnector', 'connection name'];
        yield 'negative server index' => [(new ConnectorConfiguration)->server(-1), 'ApiConnector', 'server index'];
        yield 'relative base URL' => [(new ConnectorConfiguration)->baseUrl('/api'), 'ApiConnector', 'absolute HTTP'];
        yield 'relative origin' => [(new ConnectorConfiguration)->origin('/api'), 'ApiConnector', 'absolute HTTP'];
        yield 'non HTTP base' => [(new ConnectorConfiguration)->baseUrl('unix:///var/run/docker.sock'), 'ApiConnector', 'absolute HTTP'];
        yield 'non HTTP origin' => [(new ConnectorConfiguration)->origin('ftp://example.test'), 'ApiConnector', 'absolute HTTP'];
        yield 'invalid URI escaping' => [(new ConnectorConfiguration)->baseUrl('https://example.test/%xx'), 'ApiConnector', 'URI escaping'];
        yield 'server variable type' => [(new ConnectorConfiguration)->server(0, ['port' => 443]), 'ApiConnector', 'must be a string'];
        yield 'mutable object' => [(new ConnectorConfiguration)->option('custom', ['value' => new stdClass]), 'ApiConnector', 'static'];
    }
}
