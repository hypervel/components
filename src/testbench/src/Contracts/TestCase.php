<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Contracts;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Seeder;
use Hypervel\Testing\PendingCommand;
use Hypervel\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

interface TestCase
{
    /**
     * Call the given URI and return the Response.
     *
     * @param array<array-key, mixed> $parameters
     * @param array<string, mixed> $cookies
     * @param array<array-key, mixed> $files
     * @param array<string, mixed> $server
     * @return TestResponse<SymfonyResponse>
     */
    public function call(
        string $method,
        string $uri,
        array $parameters = [],
        array $cookies = [],
        array $files = [],
        array $server = [],
        ?string $content = null,
    ): TestResponse;

    /**
     * Create the application.
     *
     * Needs to be implemented by subclasses.
     */
    public function createApplication(): ApplicationContract;

    /**
     * Set the currently logged in user for the application.
     *
     * @return $this
     */
    public function be(Authenticatable $user, ?string $guard = null): static;

    /**
     * Seed a given database connection.
     *
     * @param array<array-key, string>|class-string<Seeder>|string $class
     * @return $this
     */
    public function seed(array|string $class = 'Database\Seeders\DatabaseSeeder'): static;

    /**
     * Call artisan command and return code.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function artisan(string $command, array $parameters = []): int|PendingCommand;
}
