<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Algolia\AlgoliaSearch\Algolia;
use Algolia\AlgoliaSearch\Api\SearchClient as AlgoliaSearchClient;
use Algolia\AlgoliaSearch\Http\GuzzleHttpClient;
use Algolia\AlgoliaSearch\Http\HttpClientInterface;
use GuzzleHttp\Client as GuzzleClient;
use Hypervel\Foundation\Testing\AlgoliaIndexCleanup;
use Hypervel\Foundation\Testing\SearchTestPrefix;
use Hypervel\Support\Env;
use Throwable;

use function str_starts_with;

/**
 * Add Algolia support to an integration test.
 *
 * Use this trait on a test case and set ALGOLIA_APP_ID and ALGOLIA_SECRET.
 */
trait InteractsWithAlgolia
{
    /**
     * The test prefix for index isolation.
     */
    protected string $algoliaTestPrefix = '';

    /**
     * The Algolia client instance.
     */
    protected ?AlgoliaSearchClient $algolia = null;

    /**
     * The HTTP client installed before this test.
     */
    protected ?HttpClientInterface $previousAlgoliaHttpClient = null;

    /**
     * Set up Algolia for testing (auto-called by setUpTraits).
     *
     * Algolia integration tests are opt-in via ALGOLIA_APP_ID and
     * ALGOLIA_SECRET. If credentials are set but the probe fails, the
     * exception propagates so the test fails loudly.
     */
    protected function setUpInteractsWithAlgolia(): void
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        $appId = Env::get('ALGOLIA_APP_ID');
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        $secret = Env::get('ALGOLIA_SECRET');

        if ($appId === null || $secret === null || $appId === '' || $secret === '') {
            $this->markTestSkipped(
                'Algolia credentials unavailable. Set ALGOLIA_APP_ID & ALGOLIA_SECRET to enable ' . static::class
            );
        }

        $explicitPrefix = $this->algoliaTestPrefix !== '';
        if (! $explicitPrefix) {
            $this->computeAlgoliaTestPrefix();
        }

        // Credentials are explicit. Any failure from here on is a real
        // misconfiguration — let it propagate so the test fails loudly.
        $previousHttpClient = $this->previousAlgoliaHttpClient = Algolia::getHttpClient();

        try {
            Algolia::setHttpClient($this->createAlgoliaHttpClient());
            // @phpstan-ignore argument.type (the variable holds the application ID), argument.type (the variable holds the API key)
            $algolia = $this->algolia = AlgoliaSearchClient::create($appId, $secret);
            if ($explicitPrefix) {
                $this->cleanupAlgoliaIndices();
            } else {
                $algolia->listIndices(0, 1);
            }
        } catch (Throwable $throwable) {
            Algolia::setHttpClient($previousHttpClient);
            $this->previousAlgoliaHttpClient = null;
            $this->algolia = null;

            throw $throwable;
        }
    }

    /**
     * Tear down Algolia (auto-called via beforeApplicationDestroyed).
     */
    protected function tearDownInteractsWithAlgolia(): void
    {
        try {
            if ($this->algolia !== null) {
                $this->cleanupAlgoliaIndices();
            }
        } finally {
            $this->algolia = null;

            if ($this->previousAlgoliaHttpClient !== null) {
                Algolia::setHttpClient($this->previousAlgoliaHttpClient);
                $this->previousAlgoliaHttpClient = null;
            }
        }
    }

    /**
     * Create the Algolia HTTP client.
     */
    protected function createAlgoliaHttpClient(): HttpClientInterface
    {
        return new GuzzleHttpClient(new GuzzleClient);
    }

    /**
     * Compute the test prefix for parallel-safe index names.
     */
    protected function computeAlgoliaTestPrefix(): void
    {
        $this->algoliaTestPrefix = SearchTestPrefix::generate();
    }

    protected function cleanupAlgoliaIndices(): void
    {
        if ($this->algolia !== null) {
            AlgoliaIndexCleanup::delete($this->algolia, fn (string $name): bool => str_starts_with($name, $this->algoliaTestPrefix));
        }
    }
}
