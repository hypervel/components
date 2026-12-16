<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Oidc\Integrations\Tenancy\TenantUserResolver;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tests\Oidc\Tenancy\Fixtures\User;
use Hypervel\Tests\Passport\Tenancy\PassportTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

class OidcUserResolverTest extends PassportTestCase
{
    /**
     * Resolve identities through the recorded provider, without booting identity routes.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set('auth.providers.users.model', User::class);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCallbackRunsUnderTheCredentialOwnerAndRestoresContext(bool $fails): void
    {
        $tenant = $this->tenant('owner');
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $this->app->make(TenantAccessGrantManager::class)->grant($user, $tenant);
        $tenancy = $this->app->make(TenancyManager::class);
        $resolver = $this->app->make(TenantUserResolver::class);
        $token = new Token(['tenant_id' => $tenant->id, 'provider' => 'users', 'user_id' => $user->id]);
        $failure = new RuntimeException('Profile unavailable.');

        try {
            $result = $resolver->withUser($token, function (User $resolved) use ($tenant, $user, $tenancy, $fails, $failure): string {
                $this->assertSame($tenant->id, $tenancy->tenantKey());
                $this->assertSame($user->id, $resolved->id);

                if ($fails) {
                    throw $failure;
                }

                return 'profile';
            });
            $this->assertFalse($fails);
            $this->assertSame('profile', $result);
        } catch (RuntimeException $exception) {
            $this->assertTrue($fails);
            $this->assertSame($failure, $exception);
        }

        $this->assertNull($tenancy->tenant());
    }

    #[TestWith(['membership'])]
    #[TestWith(['suspended'])]
    #[TestWith(['mismatch'])]
    public function testUnavailableOwnershipCannotReachProfileResolution(string $reason): void
    {
        $owner = $this->tenant('owner');
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);

        if ($reason !== 'membership') {
            $this->app->make(TenantAccessGrantManager::class)->grant($user, $owner);
        }

        if ($reason === 'suspended') {
            $this->app->make(SuspendTenant::class)->handle($owner);
        }

        if ($reason === 'mismatch') {
            $this->app->make(TenancyManager::class)->setTenant($this->tenant('other'));
        }

        $this->expectException(IdentityUnavailableException::class);
        $this->app->make(TenantUserResolver::class)->withUser(
            new Token(['tenant_id' => $owner->id, 'provider' => 'users', 'user_id' => $user->id]),
            fn () => $this->fail('Unavailable ownership reached profile resolution.'),
        );
    }
}
