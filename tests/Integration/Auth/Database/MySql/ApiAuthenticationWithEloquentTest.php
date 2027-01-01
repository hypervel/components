<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Auth\Database\MySql;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\QueryException;
use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;

#[RequiresDatabase('mysql')]
class ApiAuthenticationWithEloquentTest extends TestCase
{
    /**
     * Define the test environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');

        $config->set('auth.defaults.guard', 'api');

        $config->set('auth.guards.api', [
            'driver' => 'token',
            'provider' => 'users',
            'hash' => false,
        ]);
    }

    public function testAuthenticationViaApiWithEloquentUsingWrongDatabaseCredentialsShouldNotCauseInfiniteLoop(): void
    {
        $database = $this->app->make(DatabaseManager::class);

        // The configured server with a password it rejects. The resolved settings
        // carry the connection's own name, which a second connection must not reuse.
        $settings = $database->connection()->getConfig();
        unset($settings['name']);
        $settings['password'] = 'invalid-credentials';
        $this->app->make('config')->set('database.connections.rejected_login', $settings);

        Route::get('/auth', function () {
            return 'success';
        })->middleware('auth:api');

        $this->expectException(QueryException::class);

        $this->expectExceptionMessage("Access denied for user '{$settings['username']}'@");

        $database->usingConnection('rejected_login', function (): void {
            $this->withoutExceptionHandling()->get('/auth', ['Authorization' => 'Bearer whatever']);
        });
    }
}
