<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Fortify\Database\Postgres;

use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Events\TransactionBeginning;
use Hypervel\Fortify\FortifyServiceProvider;
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Workbench\App\Models\User;

#[RequiresDatabase('pgsql')]
#[WithMigration]
class LoginRateLimiterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            FortifyServiceProvider::class,
        ];
    }

    /**
     * Configure auth guards without overriding the PostgreSQL connection.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make(Config::class);
        $userModel = $config->string('auth.providers.users.model');

        $config->set([
            'auth.defaults.guard' => 'web',
            'auth.guards.web' => ['driver' => 'session', 'provider' => 'users', 'passwords' => 'users'],
            'auth.providers.users' => ['driver' => 'eloquent', 'model' => $userModel],
            'fortify.features' => [],
        ]);
    }

    #[TestWith(['eloquent'])]
    #[TestWith(['database'])]
    public function testVirtualUsernameProbeDoesNotAbortPostgresTransactionAndCleansUpIsolationScope(string $driver): void
    {
        $this->assertGreaterThan(0, DB::transactionLevel());

        config([
            'fortify.username' => 'login',
            'auth.providers.users' => $driver === 'database'
                ? ['driver' => 'database', 'table' => 'users']
                : ['driver' => 'eloquent', 'model' => User::class],
        ]);
        Auth::forgetGuards();

        $seeded = User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $nestedTransactions = 0;
        Event::listen(TransactionBeginning::class, function () use (&$nestedTransactions): void {
            ++$nestedTransactions;
        });

        $request = Request::create('/login', 'POST', [
            'login' => 'taylor@laravel.com',
        ], server: [
            'REMOTE_ADDR' => '192.0.2.1',
        ]);

        $this->assertSame(
            'web|username:taylor@laravel.com|192.0.2.1',
            $this->app->make(LoginRateLimiter::class)->throttleKeyFor($request),
        );

        $resolved = Auth::guard('web')->getProvider()?->retrieveByCredentials([
            'email' => 'taylor@laravel.com',
        ]);

        $this->assertNotNull($resolved);
        $this->assertSame($seeded->getKey(), $resolved->getAuthIdentifier());
        $this->assertSame(1, $nestedTransactions);
    }
}
