<?php

declare(strict_types=1);

namespace Hypervel\Tests\Permission;

use Hypervel\Contracts\Auth\Guard as GuardContract;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Passport\Passport;
use Hypervel\Permission\Guard;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Support\Facades\Auth;
use Hypervel\Tests\Permission\Fixtures\Models\Admin;
use Hypervel\Tests\Permission\Fixtures\Models\User;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

class GuardTest extends TestCase
{
    use VerifiesDoubles;

    public function testItReturnsNullForTheModelOfAGuardThatHasNoProviderConfigured(): void
    {
        config()->set('auth.guards.no-provider-guard', []);

        $this->assertNull(Guard::getModelForGuard('no-provider-guard'));

        config()->set('auth.guards.no-provider-guard.provider', 'users');
        $this->assertSame(User::class, Guard::getModelForGuard('no-provider-guard'));
    }

    public function testItResolvesTheModelForAGuardUsingAnLdapProvider(): void
    {
        config()->set('auth.guards.ldap-guard', ['provider' => 'ldap-provider']);
        config()->set('auth.providers.ldap-provider', [
            'driver' => 'ldap',
            'database' => ['model' => User::class],
        ]);

        $this->assertSame(User::class, Guard::getModelForGuard('ldap-guard'));
    }

    public function testItReturnsNullFromGetPassportClientWhenNoPassportGuardsAreConfigured(): void
    {
        config()->set('auth.guards', ['web' => config('auth.guards.web')]);

        $this->assertNull(Guard::getPassportClient('web'));
    }

    public function testItReturnsNullFromGetPassportClientWhenTheResolvedGuardDoesNotSupportClients(): void
    {
        config()->set('auth.guards', [
            'fake-passport' => ['driver' => 'passport', 'provider' => 'users'],
        ]);

        // The auth manager's guard() return type rejects upstream's stdClass, so use a guard without client().
        Auth::shouldReceive('guard')->once()->with('fake-passport')->andReturn(Double::for(GuardContract::class)->strict());

        $this->assertNull(Guard::getPassportClient('web'));
    }

    public function testDefaultGuardMustMatchTheModelGuardExactly(): void
    {
        $this->testUser->setAttribute('guard_name', '01');
        Auth::shouldUse('1');

        $this->assertSame('01', Guard::getDefaultName($this->testUser));
    }

    public function testGetNamesRequiresADeclaredGuardAttribute(): void
    {
        $user = $this->testUser->fresh();
        $this->assertSame(Guard::getNames(User::class)->all(), Guard::getNames($user)->all());

        $user->mergeCasts(['guard_name' => 'string']);
        $this->expectExceptionObject(new MissingAttributeException($user, 'guard_name'));
        Guard::getNames($user);
    }

    public function testZeroGuardNamesRemainStringIdentifiers(): void
    {
        $user = new User;
        $user->setAttribute('guard_name', '0');

        $this->assertSame(['0'], Guard::getNames($user)->all());
        $this->assertSame('0', Guard::getDefaultName($user));

        $this->app->make('config')->set('auth.guards', [
            '0' => [
                'driver' => 'session',
                'provider' => 'users',
            ],
        ]);
        Guard::flushState();

        $this->assertSame(['0'], Guard::getNames(User::class)->all());
        $this->assertSame('0', Guard::getDefaultName(User::class));
    }

    #[DataProvider('permissionModelClasses')]
    public function testGetNamesRejectsPersistedPermissionModelsMissingTheGuardColumn(string $modelClass): void
    {
        $storedModel = $modelClass === Role::class
            ? $this->testUserRole
            : $this->testUserPermission;
        $partialModel = $modelClass::query()
            ->select($storedModel->getKeyName(), 'name')
            ->findOrFail($storedModel->getKey());

        $this->expectException(MissingAttributeException::class);
        $this->expectExceptionMessageIsOrContains('The attribute [guard_name]');

        Guard::getNames($partialModel);
    }

    /**
     * Provide the role and permission model classes.
     */
    public static function permissionModelClasses(): array
    {
        return [
            'role' => [Role::class],
            'permission' => [Permission::class],
        ];
    }

    public function testZeroPassportGuardRunsTheClientCompatibilityCheck(): void
    {
        $this->setUpPassport();

        $this->app->make('config')->set([
            'auth.guards.passport' => [
                'driver' => 'session',
                'provider' => 'users',
            ],
            'auth.guards.0' => ['driver' => 'passport', 'provider' => 'users'],
        ]);

        $client = $this->testClient;

        Passport::actingAsClient($client, guard: '0');

        $this->assertSame($client, Guard::getPassportClient(null));
        $this->assertNull(Guard::getPassportClient('0'));

        $client->setAttribute('guard_name', '00');
        $this->assertSame($client, Guard::getPassportClient('00'));
        $this->assertNull(Guard::getPassportClient('0'));
    }

    public function testFlushStateClearsCachedGuardMetadata(): void
    {
        $this->assertSame(User::class, Guard::getModelForGuard('web'));

        $this->app->make('config')->set('auth.providers.users.model', Admin::class);

        $this->assertSame(User::class, Guard::getModelForGuard('web'));

        Guard::flushState();

        $this->assertSame(Admin::class, Guard::getModelForGuard('web'));
    }
}
