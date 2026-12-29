<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithAlgolia;
use Hypervel\Foundation\Testing\SearchTestPrefix;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Testbench\TestCase;

abstract class AlgoliaIntegrationTestCase extends TestCase
{
    use InteractsWithAlgolia;

    protected string $basePrefix = 'int_test';

    protected string $testPrefix;

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [ScoutServiceProvider::class];
    }

    protected function computeAlgoliaTestPrefix(): void
    {
        $this->algoliaTestPrefix = $this->testPrefix;
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $this->testPrefix ??= SearchTestPrefix::generate(env('ALGOLIA_TEST_PREFIX', $this->basePrefix));
        $config = $app->make('config');

        $config->set('scout.driver', 'algolia');
        $config->set('scout.prefix', $this->testPrefix);
        $config->set('scout.algolia.id', env('ALGOLIA_APP_ID', ''));
        $config->set('scout.algolia.secret', env('ALGOLIA_SECRET', ''));
    }

    /**
     * Get a prefixed index name.
     */
    protected function prefixedIndexName(string $name): string
    {
        return $this->testPrefix . $name;
    }
}
