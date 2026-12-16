<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Passport\AccessToken;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Passport\Integrations\Tenancy\PassportTokenTenantSource;
use Hypervel\Passport\Token;
use Hypervel\Sanctum\HasApiTokens;
use Hypervel\Sanctum\Integrations\Tenancy\SanctumTokenTenantSource;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\SanctumGuard;
use Hypervel\Sanctum\TransientToken;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class TokenTenantSourcesTest extends TestCase
{
    use VerifiesDoubles;

    public function testSanctumSourceReturnsCurrentEloquentTokenTenantKeyForSanctumGuard(): void
    {
        $user = (new SanctumTokenSourceUser)->withAccessToken(
            (new PersonalAccessToken)->forceFill([
                'tenant_id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            ]),
        );

        $this->assertSame(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            $this->sanctumSource($user)->tenantKeyFromRequest(Request::create('/')),
        );
    }

    public function testSanctumSourceIgnoresNonSanctumGuardsEvenWhenUserUsesHasApiTokens(): void
    {
        $guard = Double::for(Guard::class)->strict();
        $guard->expects('user')->never();
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('guard')->with()->returns($guard);

        $this->assertNull(
            (new SanctumTokenTenantSource($auth))->tenantKeyFromRequest(Request::create('/')),
        );
    }

    public function testSanctumSourceReturnsNullForUnsupportedIdentityAndTokenShapes(): void
    {
        $request = Request::create('/');
        $this->assertNull($this->sanctumSource()->tenantKeyFromRequest($request));
        $this->assertNull(
            $this->sanctumSource(new SanctumTokenSourceUserWithoutTokens)->tenantKeyFromRequest($request),
        );

        $user = (new SanctumTokenSourceUser)
            ->withAccessToken(new TransientToken);
        $this->assertNull($this->sanctumSource($user)->tenantKeyFromRequest($request));
    }

    public function testSanctumSourceReturnsNullForMalformedTokenTenantKeys(): void
    {
        $request = Request::create('/');
        $user = new SanctumTokenSourceUser;
        $source = $this->sanctumSource($user);

        foreach ([null, '', 123] as $tenantKey) {
            $user->withAccessToken(
                (new PersonalAccessToken)->forceFill([
                    'tenant_id' => $tenantKey,
                ]),
            );

            $this->assertNull($source->tenantKeyFromRequest($request));
        }
    }

    public function testPassportSourceReturnsTokenTenantKeyForPassportGuard(): void
    {
        $accessToken = new StaticPassportAccessToken(
            (new Token)->forceFill([
                'tenant_id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            ]),
        );

        $this->assertSame(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            $this->passportSource($accessToken)->tenantKeyFromRequest(Request::create('/')),
        );
    }

    public function testPassportSourceIgnoresNonPassportGuards(): void
    {
        $guard = Double::for(SanctumGuard::class)->strict();
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('guard')->with()->returns($guard);

        $this->assertNull(
            (new PassportTokenTenantSource($auth))->tenantKeyFromRequest(Request::create('/')),
        );
    }

    public function testPassportSourceReturnsNullWithoutValidTokenTenantKey(): void
    {
        $request = Request::create('/');
        $this->assertNull($this->passportSource()->tenantKeyFromRequest($request));

        foreach ([null, '', 123] as $tenantKey) {
            $accessToken = new StaticPassportAccessToken(
                (new Token)->forceFill(['tenant_id' => $tenantKey]),
            );

            $this->assertNull($this->passportSource($accessToken)->tenantKeyFromRequest($request));
        }
    }

    /**
     * Create a Sanctum source backed by a Sanctum guard.
     */
    protected function sanctumSource(?AuthenticatableContract $user = null): SanctumTokenTenantSource
    {
        $guard = Double::for(SanctumGuard::class)->strict();
        $guard->allows('user')->returns($user);
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('guard')->with()->returns($guard);

        return new SanctumTokenTenantSource($auth);
    }

    /**
     * Create a Passport source backed by a Passport token guard.
     */
    protected function passportSource(?AccessToken $accessToken = null): PassportTokenTenantSource
    {
        $guard = Double::for(TokenGuard::class)->strict();
        $guard->allows('token')->returns($accessToken);
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('guard')->with()->returns($guard);

        return new PassportTokenTenantSource($auth);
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

class StaticPassportAccessToken extends AccessToken
{
    public function __construct(protected Token $resolvedToken)
    {
        parent::__construct();
    }

    protected function getToken(): ?Token
    {
        return $this->resolvedToken;
    }
}
