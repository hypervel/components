<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use Hypervel\Testbench\Attributes\DefineEnvironment;

class TenantOriginGeneratorTest extends TestCase
{
    /**
     * Assert the generator normalizes a hostname and omits an absent port.
     */
    #[DefineEnvironment('forceHttps')]
    public function testGeneratesCanonicalOriginWithoutPort(): void
    {
        $this->assertSame(
            'https://app.example.com',
            $this->app->make(TenantOriginGenerator::class)->generate(
                'APP.EXAMPLE.COM.',
                $this->role(),
            ),
        );
    }

    /**
     * Assert the generator includes an explicit non-default role port.
     */
    public function testGeneratesCanonicalOriginWithRolePort(): void
    {
        $this->app->instance(
            'request',
            Request::create('http://platform.example.com'),
        );

        $this->assertSame(
            'http://app.example.com:8443',
            $this->app->make(TenantOriginGenerator::class)->generate(
                'app.example.com',
                $this->role(port: 8443),
            ),
        );
    }

    /**
     * Assert canonical IPv6 surface spelling remains a valid authority.
     */
    #[DefineEnvironment('forceHttps')]
    public function testGeneratesCanonicalIpv6Origins(): void
    {
        $generator = $this->app->make(TenantOriginGenerator::class);

        $this->assertSame(
            'https://[2001:db8::1]',
            $generator->generate('[2001:db8::1]', $this->role()),
        );
        $this->assertSame(
            'https://[2001:db8::1]:8443',
            $generator->generate(
                '[2001:db8::1]',
                $this->role(port: 8443),
            ),
        );
    }

    /**
     * Force HTTPS before providers consume application configuration.
     */
    protected function forceHttps(Application $app): void
    {
        $app->make('config')->set('app.force_https', true);
    }

    /**
     * Create a domain role.
     */
    protected function role(?int $port = null): DomainRole
    {
        return new DomainRole(
            name: 'app',
            guard: 'web',
            requiresTenant: true,
            session: 'platform',
            resolver: 'domain',
            port: $port,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Redirect,
        );
    }
}
