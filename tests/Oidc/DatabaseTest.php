<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\ClientSession;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;
use ReflectionClass;

use function dirname;

class DatabaseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Load Passport's credential services.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [PassportServiceProvider::class];
    }

    /**
     * Install the public credential schema followed by the identity additions.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom([
            dirname((new ReflectionClass(Passport::class))->getFileName(), 2) . '/database/migrations',
            __DIR__ . '/../../src/oidc/database/migrations',
        ]);
    }

    public function testIdentityColumnsPreserveOrdinaryClientDefaults(): void
    {
        foreach (['oauth_auth_codes', 'oauth_device_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_refresh_token_families'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'oidc'));
        }

        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://app.example/callback'], confidential: false);
        $restored = Client::findOrFail($client->id);
        $this->assertSame('public', $restored->subject_type);
        $this->assertSame('RS256', $restored->id_token_signed_response_alg);
        $this->assertFalse($restored->require_auth_time);
        $this->assertFalse($restored->backchannel_logout_session_required);
        $this->assertNull($restored->post_logout_redirect_uris);
    }

    public function testParticipationIsUniqueForASessionAndClient(): void
    {
        $session = ClientSession::factory()->create();
        $this->assertSame($session->client_id, $session->client->id);
        $this->assertTrue($session->fresh()->expires_at->isFuture());

        ClientSession::factory()->create(['sid' => $session->sid]);
        ClientSession::factory()->create(['client_id' => $session->client_id]);
        $this->assertSame(3, ClientSession::count());

        $this->expectException(UniqueConstraintViolationException::class);
        ClientSession::factory()->create(['sid' => $session->sid, 'client_id' => $session->client_id]);
    }
}
