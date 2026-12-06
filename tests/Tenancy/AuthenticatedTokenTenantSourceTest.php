<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Sanctum\HasApiTokens;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\TransientToken;
use Hypervel\Tenancy\Resolution\AuthenticatedTokenTenantSource;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class AuthenticatedTokenTenantSourceTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert an Eloquent Sanctum token supplies its tenant key.
     */
    public function testReturnsTheCurrentEloquentTokenTenantKey(): void
    {
        $user = (new SanctumTokenSourceUser)->withAccessToken(
            (new PersonalAccessToken)->forceFill([
                'tenant_id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            ]),
        );
        $request = Request::create('/');

        $this->assertSame(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            $this->source($user)->tenantKeyFromRequest($request),
        );
    }

    /**
     * Assert unsupported identity and token shapes do not resolve tenancy.
     */
    public function testReturnsNullForUnsupportedIdentityAndTokenShapes(): void
    {
        $request = Request::create('/');
        $this->assertNull($this->source()->tenantKeyFromRequest($request));
        $this->assertNull(
            $this->source(new SanctumTokenSourceUserWithoutTokens)->tenantKeyFromRequest($request),
        );

        $user = (new SanctumTokenSourceUser)
            ->withAccessToken(new TransientToken);
        $this->assertNull($this->source($user)->tenantKeyFromRequest($request));
    }

    /**
     * Assert malformed token tenant attributes do not resolve tenancy.
     */
    public function testReturnsNullForMalformedTokenTenantKeys(): void
    {
        $request = Request::create('/');
        $user = new SanctumTokenSourceUser;
        $source = $this->source($user);

        foreach ([null, '', 123] as $tenantKey) {
            $user->withAccessToken(
                (new PersonalAccessToken)->forceFill([
                    'tenant_id' => $tenantKey,
                ]),
            );

            $this->assertNull(
                $source->tenantKeyFromRequest($request),
            );
        }
    }

    /**
     * Create a source using the guard selected by the auth factory.
     */
    protected function source(?AuthenticatableContract $user = null): AuthenticatedTokenTenantSource
    {
        $guard = Double::for(Guard::class)->strict();
        $guard->allows('user')->returns($user);
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('guard')->with()->returns($guard);

        return new AuthenticatedTokenTenantSource($auth);
    }
}

class SanctumTokenSourceUser extends Model implements AuthenticatableContract
{
    use Authenticatable;
    use HasApiTokens;
}

class SanctumTokenSourceUserWithoutTokens extends Model implements AuthenticatableContract
{
    use Authenticatable;
}
