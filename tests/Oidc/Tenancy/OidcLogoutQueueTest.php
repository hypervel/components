<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Oidc\Integrations\Tenancy\Models\TenantClientSession;
use Hypervel\Passport\ClientRepository;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\TenancyManager;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use PHPUnit\Framework\Attributes\TestWith;

use function Hypervel\Testbench\default_migration_path;
use function json_decode;
use function serialize;

class OidcLogoutQueueTest extends OidcTestCase
{
    /**
     * Load queue tables without replacing the application's UUID user schema.
     */
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom([
            default_migration_path() . '/0001_01_01_000006_testbench_create_jobs_table.php',
            default_migration_path() . '/0001_01_01_000007_testbench_create_failed_jobs_table.php',
        ]);
    }

    /**
     * Exercise actual queue serialization and worker lifecycle with isolated database jobs.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set([
            'queue.default' => 'database',
            'queue.connections.database' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['sync'], 'after_commit' => true],
            'queue.failed.driver' => 'database-uuids',
            'queue.failed.database' => 'testing',
        ]);
    }

    #[TestWith([false, 'database'])]
    #[TestWith([true, 'database'])]
    #[TestWith([false, 'sync'])]
    #[TestWith([false, 'failover'])]
    public function testLogoutDeliveryRestoresItsSavedTenantAndRejectsSuspendedOwners(bool $suspended, string $connection): void
    {
        config(['oidc.logout_connection' => $connection]);
        $owner = $this->tenant('owner');
        $caller = $connection === 'database' ? $this->tenant('caller') : null;
        $tenancy = $this->app->make(TenancyManager::class);
        $audience = 'https://rp.example/client.json';
        Http::fake(['https://rp.example/logout' => function (Request $request) use ($owner, $tenancy, $audience) {
            $this->assertSame($owner->id, $tenancy->tenantKey());
            $token = (new Parser(new JoseEncoder))->parse($request['logout_token']);
            $this->assertSame([$audience], $token->claims()->get('aud'));

            return Http::response();
        }]);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('Shared', ['https://rp.example/callback']);
        $client->forceFill(['backchannel_logout_uri' => 'https://rp.example/logout'])->save();
        $session = $tenancy->forTenant($owner, fn (): TenantClientSession => TenantClientSession::factory()->create([
            'client_id' => $client->id, 'audience' => $audience, 'user_id' => (string) Str::uuid(),
        ]));
        $caller === null ? $tenancy->forgetTenant() : $tenancy->setTenant($caller);
        $this->app->make(ClientSessionRepository::class)->endBrowser($session->browser_id, 'web');
        $this->assertSame($caller?->id, $tenancy->tenantKey());

        if ($connection !== 'database') {
            Http::assertSentCount(1);

            return;
        }

        $payload = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(serialize($owner->id), $payload['illuminate:log:context']['data'][TenancyManager::LOG_CONTEXT_KEY]);

        if ($suspended) {
            $this->app->make(SuspendTenant::class)->handle($owner);
        }

        $this->artisan('queue:work', [
            'connection' => 'database', '--once' => true, '--tries' => 1, '--memory' => 1024,
        ])->assertSuccessful();
        $this->assertSame($caller->id, $tenancy->tenantKey());
        $this->assertSame($suspended ? 1 : 0, DB::table('failed_jobs')->count());
        Http::assertSentCount($suspended ? 0 : 1);
    }
}
