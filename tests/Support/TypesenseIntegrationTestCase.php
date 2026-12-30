<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithTypesense;
use Hypervel\Foundation\Testing\SearchTestPrefix;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Testbench\TestCase;

abstract class TypesenseIntegrationTestCase extends TestCase
{
    use InteractsWithTypesense;

    protected string $basePrefix = 'int_test';

    protected string $testPrefix;

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [ScoutServiceProvider::class];
    }

    protected function computeTypesenseTestPrefix(): void
    {
        $this->typesenseTestPrefix = $this->testPrefix;
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $this->testPrefix ??= SearchTestPrefix::generate($this->basePrefix);
        $config = $app->make('config');

        $host = env('TYPESENSE_HOST', '127.0.0.1');
        $port = env('TYPESENSE_PORT', '8108');
        $protocol = env('TYPESENSE_PROTOCOL', 'http');
        $apiKey = env('TYPESENSE_API_KEY', '');

        $config->set('scout.driver', 'typesense');
        $config->set('scout.prefix', $this->testPrefix);
        $config->set('scout.typesense.client-settings', [
            'api_key' => $apiKey,
            'nodes' => [
                [
                    'host' => $host,
                    'port' => $port,
                    'protocol' => $protocol,
                ],
            ],
            'connection_timeout_seconds' => 2,
        ]);
    }

    /**
     * Get a prefixed collection name.
     */
    protected function prefixedCollectionName(string $name): string
    {
        return $this->testPrefix . $name;
    }
}
