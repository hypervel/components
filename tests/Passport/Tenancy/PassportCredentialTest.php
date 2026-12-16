<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Passport\Bridge\ClientRepository as BridgeClientRepository;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Exceptions\ClientAuthorizationException;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantConsent;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantDeviceCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshToken;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshTokenFamily;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken;
use Hypervel\Passport\Passport;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class PassportCredentialTest extends PassportTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRegistrationLookupsFollowTenantSwitchesOnASharedServer(bool $cached): void
    {
        config(['passport.cache.enabled' => $cached]);
        $tenancy = $this->app->make(TenancyManager::class);
        $clients = $this->app->make(ClientRepository::class);
        $bridge = $this->app->make(BridgeClientRepository::class);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $identifier = 'reports.example.com';

        $unowned = $clients->createStatelessAuthorizationCodeGrantClient('Reports', ['https://reports.example.com/callback']);
        $this->assertNull($tenancy->forTenant($first, fn () => $clients->findActive($unowned)));

        $seen = [];
        Passport::resolveClientsUsing(static function (string $id, ?TenantClient $stored) use ($tenancy, &$seen): TenantClient {
            $seen[] = [$tenancy->tenantKey(), $stored?->getKey()];

            return $stored ?? new TenantClient(['tenant_id' => $tenancy->tenantKey(), 'redirect_uris' => ['https://reports.example.com/callback']]);
        });
        $key = $tenancy->forTenant($first, fn () => $bridge->persistClientEntity($bridge->getClientEntity($identifier))->getIdentifier());
        $this->assertSame($key, $tenancy->forTenant($first, fn () => $clients->findActive($identifier)?->getKey()));
        $tenancy->forTenant($second, function () use ($clients, $bridge, $key, $identifier): void {
            $this->assertNull($clients->find($key));
            $registration = $bridge->getClientEntity($identifier);
            $this->assertNotNull($registration);
            $this->assertThrows(fn () => $bridge->persistClientEntity($registration), ClientAuthorizationException::class);
        });

        $this->assertSame($key, $tenancy->forTenant($first, fn () => $clients->find($key)?->getKey()));
        $this->assertSame([[$first->id, null], [$second->id, null]], $seen);
    }

    public function testTenantlessMachineIssuanceUsesTheClientsOwnerAndScopesRelations(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $clients = $this->app->make(ClientRepository::class);
        $firstClient = $tenancy->forTenant($first, fn () => $clients->createClientCredentialsGrantClient('First'));
        $secondClient = $tenancy->forTenant($second, fn () => $clients->createClientCredentialsGrantClient('Second'));
        $firstToken = $this->token($firstClient);
        $secondToken = $this->token($secondClient);
        $this->assertSame($first->id, $firstToken->tenant_id);
        $this->assertSame($second->id, $secondToken->tenant_id);
        $this->assertSame(2, TenantToken::count());

        $tenancy->forTenant($first, function () use ($firstToken, $secondToken, $firstClient): void {
            $this->assertSame([$firstToken->id], TenantToken::pluck('id')->all());
            $this->assertSame(1, TenantClient::count());
            $this->assertNotNull(TenantToken::findToken($secondToken->id));
            $this->assertSame(1, $firstClient->tokens()->delete());
        });

        $this->assertNull(TenantToken::findToken($firstToken->id));
        $this->assertNotNull(TenantToken::findToken($secondToken->id));

        $partial = TenantToken::select('id')->findOrFail($secondToken->id);
        $partial->revoke();
        $this->assertTrue(TenantToken::findToken($secondToken->id)->revoked);
        $partial->delete();
        $this->assertNull(TenantToken::findToken($secondToken->id));
    }

    public function testUserIssuanceRequiresCurrentMembershipAndRestoresTenantContext(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $client = $tenancy->forTenant($tenant, fn () => $this->app->make(ClientRepository::class)
            ->createAuthorizationCodeGrantClient('App', ['https://app.example/callback']));
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $grants = $this->app->make(TenantAccessGrantManager::class);
        $grants->grant($user, $tenant);
        $attributes = ['tenant_id' => $tenant->id, 'user_id' => $user->id, 'provider' => 'users'];

        $token = $this->token($client, $attributes);
        $this->assertSame($tenant->id, $token->tenant_id);
        $this->assertNull($tenancy->tenantKey());
        $grants->revoke($user, $tenant);

        try {
            $this->token($client, $attributes);
            $this->fail('Removed membership must prevent token issuance.');
        } catch (OAuthServerException $exception) {
            $this->assertSame('invalid_grant', $exception->getErrorType());
        }

        $this->assertNull($tenancy->tenantKey());
        $this->assertSame(1, TenantToken::count());
    }

    #[DataProvider('tokenWrites')]
    public function testAuthenticationLookupCannotAuthorizeCrossTenantWrites(string $operation, bool $changeOwner): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $client = $tenancy->forTenant($owner, fn () => $this->app->make(ClientRepository::class)
            ->createClientCredentialsGrantClient('App'));
        $token = $this->token($client);
        $tenancy->setTenant($other);
        $loaded = TenantToken::findToken($token->id);
        $this->assertNotNull($loaded);

        if ($changeOwner) {
            $loaded->tenant_id = $other->id;
        }

        try {
            $loaded->{$operation}();
            $this->fail('A token from another tenant must not be mutated.');
        } catch (TenantMismatchException) {
            $this->assertDatabaseHas('oauth_access_tokens', [
                'id' => $token->id,
                'tenant_id' => $owner->id,
                'revoked' => false,
            ]);
        }
    }

    /**
     * Provide eventful token mutations with and without altered ownership.
     */
    public static function tokenWrites(): array
    {
        return [['delete', false], ['revoke', false], ['delete', true], ['revoke', true]];
    }

    public function testDeviceApprovalAcceptsOnlyTheCurrentUnchangedOwner(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $client = $this->app->make(ClientRepository::class)->createDeviceAuthorizationGrantClient('Device');
        $code = TenantDeviceCode::create([
            'id' => Str::random(80),
            'client_id' => $client->id,
            'user_code' => 'ABCDEFGH',
            'scopes' => [],
            'revoked' => false,
        ]);
        $userId = (string) Str::uuid7();
        $this->assertSame(1, TenantDeviceCode::whereKey($code->id)->update([
            'tenant_id' => $tenant->id,
            'user_id' => $userId,
        ]));
        $this->assertSame($tenant->id, $code->fresh()->tenant_id);

        $this->expectException(TenantMismatchException::class);
        $tenancy->withoutTenantScope(fn () => TenantDeviceCode::whereKey($code->id)->update([
            'tenant_id' => $tenant->id,
            'user_id' => $userId,
        ]));
    }

    public function testRefreshEvidenceSurvivesDeletionOfItsAccessToken(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('App');
        $token = $this->token($client);
        $family = TenantRefreshTokenFamily::create([]);
        $refresh = TenantRefreshToken::create([
            'id' => Str::random(80),
            'access_token_id' => $token->id,
            'family_id' => $family->id,
            'revoked' => true,
        ]);
        $token->delete();

        $this->assertSame($tenant->id, $refresh->fresh()->tenant_id);
        $this->assertTrue($refresh->fresh()->revoked);
    }

    public function testInactiveOwnerPreventsCentralIssuance(): void
    {
        $tenant = $this->tenant('owner');
        $client = $this->app->make(TenancyManager::class)->forTenant($tenant, fn () => $this->app
            ->make(ClientRepository::class)->createClientCredentialsGrantClient('App'));
        $this->app->make(SuspendTenant::class)->handle($tenant);

        $this->expectException(OAuthServerException::class);
        $this->token($client);
    }

    public function testConsentCreationRequiresAnActiveOwner(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://app.example/callback']);
        $attributes = ['client_id' => $client->id, 'provider' => 'users', 'user_id' => (string) Str::uuid7(), 'scopes' => [], 'permissions' => []];
        $consent = TenantConsent::create($attributes);
        $this->assertSame($tenant->id, $consent->tenant_id);
        $this->app->make(SuspendTenant::class)->handle($tenant);
        $tenancy->setTenant($tenant->fresh());

        $this->expectException(OAuthServerException::class);
        TenantConsent::create([...$attributes, 'user_id' => (string) Str::uuid7()]);
    }

    /**
     * Save an access token through the real model issuance policy.
     */
    protected function token(TenantClient $client, array $attributes = []): TenantToken
    {
        return TenantToken::create([
            'id' => Str::random(80),
            'client_id' => $client->id,
            'user_id' => null,
            'scopes' => [],
            'revoked' => false,
            ...$attributes,
        ]);
    }
}
