<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class DomainRoleRegistryTest extends TestCase
{
    /**
     * Assert tenant session binding follows the complete role and mode table.
     */
    #[DataProvider('tenantSessionPolicies')]
    public function testDeterminesWhetherRoleBindsTenantSession(
        ?string $session,
        string $mode,
        bool $expected,
    ): void {
        $registry = new DomainRoleRegistry(new Repository([
            'tenancy' => [
                'session' => ['mode' => $mode],
                'roles' => ['app' => [
                    'guard' => 'web',
                    'requires_tenant' => true,
                    'session' => $session,
                    'resolver' => 'domain',
                    'port' => null,
                    'on_unresolved' => 'abort',
                    'canonical_default' => 'serve',
                ]],
            ],
        ]));

        $this->assertSame(
            $expected,
            $registry->bindsTenantSession($registry->get('app')),
        );
    }

    /**
     * Provide tenant session binding policies.
     *
     * @return iterable<string, array{?string, string, bool}>
     */
    public static function tenantSessionPolicies(): iterable
    {
        yield 'isolated under strict mode' => ['isolated', 'strict', true];
        yield 'isolated under shared mode' => ['isolated', 'shared', true];
        yield 'platform under strict mode' => ['platform', 'strict', true];
        yield 'platform under shared mode' => ['platform', 'shared', false];
        yield 'session disabled' => [null, 'strict', false];
    }

    /**
     * Assert each registry caches roles within its own configuration lifetime.
     */
    public function testRoleCacheBelongsToTheRegistryInstance(): void
    {
        $role = [
            'requires_tenant' => true,
            'session' => 'platform',
            'resolver' => 'domain',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'redirect',
        ];
        $first = new DomainRoleRegistry(new Repository([
            'tenancy' => ['roles' => [
                'app' => ['guard' => 'web', ...$role],
            ]],
        ]));
        $second = new DomainRoleRegistry(new Repository([
            'tenancy' => ['roles' => [
                'app' => ['guard' => 'api', ...$role],
            ]],
        ]));

        $this->assertSame('web', $first->get('app')->guard);
        $this->assertSame('api', $second->get('app')->guard);
    }

    /**
     * Assert an unknown runtime role names the stale-row remediation.
     */
    public function testUnknownRoleHasActionableDiagnostic(): void
    {
        $registry = new DomainRoleRegistry(new Repository([
            'tenancy' => ['roles' => []],
        ]));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('tenant role [removed]');
        $this->expectExceptionMessage('[tenancy.roles]');
        $this->expectExceptionMessage('[tenancy:schema:check]');

        $registry->get('removed');
    }

    /**
     * Assert a malformed runtime role stays inside the package exception contract.
     */
    public function testMalformedRoleHasActionableDiagnostic(): void
    {
        $registry = new DomainRoleRegistry(new Repository([
            'tenancy' => ['roles' => ['app' => 'invalid']],
        ]));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('tenant role [app]');
        $this->expectExceptionMessage('[tenancy.roles]');
        $this->expectExceptionMessage('must be an array');

        $registry->get('app');
    }

    public function testRejectsInvalidCanonicalDefault(): void
    {
        $registry = new DomainRoleRegistry(new Repository([
            'tenancy' => ['roles' => [
                'app' => [
                    'guard' => 'web',
                    'requires_tenant' => true,
                    'session' => 'platform',
                    'resolver' => 'domain',
                    'port' => null,
                    'on_unresolved' => 'abort',
                    'canonical_default' => 'invalid',
                ],
            ]],
        ]));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('role [app] canonical_default must be [serve, redirect].');

        $registry->all();
    }

    public function testRejectsEmptyRoleName(): void
    {
        $registry = new DomainRoleRegistry(new Repository([
            'tenancy' => ['roles' => [
                '' => [
                    'guard' => 'web',
                    'requires_tenant' => true,
                    'session' => 'platform',
                    'resolver' => 'domain',
                    'port' => null,
                    'on_unresolved' => 'abort',
                    'canonical_default' => 'serve',
                ],
            ]],
        ]));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('roles must map non-empty role names to option arrays.');

        $registry->all();
    }
}
