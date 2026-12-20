<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Pagination;

use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Saloon\Pagination\Fixtures\SuperheroApi;
use Hypervel\Tests\Saloon\TestCase;

abstract class PaginationTestCase extends TestCase
{
    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        SuperheroApi::fake();
    }
}
