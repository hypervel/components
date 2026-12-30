<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithMeilisearch;
use Hypervel\Foundation\Testing\SearchTestPrefix;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Testbench\TestCase;

abstract class MeilisearchIntegrationTestCase extends TestCase
{
    use InteractsWithMeilisearch;

    protected string $basePrefix = 'int_test';

    protected string $testPrefix;

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [ScoutServiceProvider::class];
    }

    protected function computeMeilisearchTestPrefix(): void
    {
        $this->meilisearchTestPrefix = $this->testPrefix;
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $this->testPrefix ??= SearchTestPrefix::generate($this->basePrefix);
        $config = $app->make('config');

        $host = env('MEILISEARCH_HOST', '127.0.0.1');
        $port = env('MEILISEARCH_PORT', '7700');
        $key = env('MEILISEARCH_KEY', '');

        $config->set('scout.driver', 'meilisearch');
        $config->set('scout.prefix', $this->testPrefix);
        $config->set('scout.meilisearch.host', "http://{$host}:{$port}");
        $config->set('scout.meilisearch.key', $key);
    }

    /**
     * Get a prefixed index name.
     */
    protected function prefixedIndexName(string $name): string
    {
        return $this->testPrefix . $name;
    }
}
