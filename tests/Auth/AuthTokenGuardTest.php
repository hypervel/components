<?php

declare(strict_types=1);

namespace Hypervel\Tests\Auth;

use Hypervel\Auth\TokenGuard;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Http\Request;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

use function hash;
use function Hypervel\Coroutine\parallel;
use function usleep;

class AuthTokenGuardTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Create a TokenGuard with a request seeded in coroutine context.
     */
    protected function createGuard(
        UserProvider $provider,
        Request $request,
        string $inputKey = 'api_token',
        string $storageKey = 'api_token',
        bool $hash = false,
    ): TokenGuard {
        RequestContext::set($request);

        return new TokenGuard('token', $provider, $this->app, $inputKey, $storageKey, $hash);
    }

    public function testUserCanBeRetrievedByQueryStringVariable(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', ['api_token' => 'foo']);

        $guard = $this->createGuard($provider, $request);

        $user = $guard->user();

        $this->assertSame(1, $user->id);
        $this->assertTrue($guard->check());
        $this->assertFalse($guard->guest());
        $this->assertSame(1, $guard->id());
    }

    public function testTokenCanBeHashed(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['api_token' => hash('sha256', 'foo')])->returns($user);
        $request = Request::create('/', 'GET', ['api_token' => 'foo']);

        $guard = $this->createGuard($provider, $request, 'api_token', 'api_token', hash: true);

        $user = $guard->user();

        $this->assertSame(1, $user->id);
        $this->assertTrue($guard->check());
        $this->assertFalse($guard->guest());
        $this->assertSame(1, $guard->id());
    }

    public function testUserCannotBeRetrievedWithNonStringToken(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->never();
        $request = Request::create('/', 'GET', ['api_token' => [0]]);

        $guard = $this->createGuard($provider, $request);

        $this->assertNull($guard->user());
    }

    public function testUserCanBeRetrievedByAuthHeaders(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', [], [], [], ['PHP_AUTH_USER' => 'foo', 'PHP_AUTH_PW' => 'foo']);

        $guard = $this->createGuard($provider, $request);

        $user = $guard->user();

        $this->assertSame(1, $user->id);
    }

    public function testUserCanBeRetrievedByBearerToken(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer foo']);

        $guard = $this->createGuard($provider, $request);

        $user = $guard->user();

        $this->assertSame(1, $user->id);
    }

    public function testValidateCanDetermineIfCredentialsAreValid(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', ['api_token' => 'foo']);

        $guard = $this->createGuard($provider, $request);

        $this->assertTrue($guard->validate(['api_token' => 'foo']));
    }

    #[TestWith(['api_token', 'api_token', 'foo'])]
    #[TestWith(['provided_token', 'stored_token', 'plain-token'])]
    public function testValidateHashesTokenWhenHashingIsEnabled(string $inputKey, string $storageKey, string $token): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')
            ->with([$storageKey => hash('sha256', $token)])
            ->returns($user);

        $guard = $this->createGuard(
            $provider,
            Request::create('/', 'GET', [$inputKey => $token]),
            inputKey: $inputKey,
            storageKey: $storageKey,
            hash: true,
        );

        $this->assertTrue($guard->validate([$inputKey => $token]));
    }

    public function testValidateCanDetermineIfCredentialsAreInvalid(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'foo'])->returns(null);
        $request = Request::create('/', 'GET', ['api_token' => 'foo']);

        $guard = $this->createGuard($provider, $request);

        $this->assertFalse($guard->validate(['api_token' => 'foo']));
    }

    public function testValidateRejectsMissingToken(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->never();

        $guard = $this->createGuard($provider, Request::create('/'));

        $this->assertFalse($guard->validate());
    }

    public function testValidatePreservesStringZero(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')
            ->with(['api_token' => '0'])
            ->returns(new AuthTokenGuardTestUser);

        $guard = $this->createGuard($provider, Request::create('/'));

        $this->assertTrue($guard->validate(['api_token' => '0']));
    }

    public function testValidateIfApiTokenIsEmpty(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->never();
        $request = Request::create('/', 'GET', ['api_token' => '']);

        $guard = $this->createGuard($provider, $request);

        $this->assertFalse($guard->validate(['api_token' => '']));
    }

    public function testValidateRejectsNonStringToken(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->never();
        $request = Request::create('/');

        $guard = $this->createGuard($provider, $request);

        $this->assertFalse($guard->validate(['api_token' => [0]]));
    }

    public function testItAllowsToPassCustomRequestViaContainerAndUseItForValidation(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'custom'])->returns($user);
        $request = Request::create('/', 'GET', ['api_token' => 'foo']);

        $guard = $this->createGuard($provider, $request);

        // Replace the request in coroutine context (Hypervel resolves request from RequestContext via the container's bind closure)
        RequestContext::set(Request::create('/', 'GET', ['api_token' => 'custom']));

        $user = $guard->user();

        $this->assertSame(1, $user->id);
    }

    public function testUserCanBeRetrievedByBearerTokenWithCustomKey(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['custom_token_field' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer foo']);

        $guard = $this->createGuard($provider, $request, 'custom_token_field', 'custom_token_field');

        $user = $guard->user();

        $this->assertSame(1, $user->id);
    }

    public function testUserCanBeRetrievedByQueryStringVariableWithCustomKey(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['custom_token_field' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', ['custom_token_field' => 'foo']);

        $guard = $this->createGuard($provider, $request, 'custom_token_field', 'custom_token_field');

        $user = $guard->user();

        $this->assertSame(1, $user->id);
        $this->assertTrue($guard->check());
        $this->assertFalse($guard->guest());
        $this->assertSame(1, $guard->id());
    }

    public function testUserCanBeRetrievedByAuthHeadersWithCustomField(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['custom_token_field' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', [], [], [], ['PHP_AUTH_USER' => 'foo', 'PHP_AUTH_PW' => 'foo']);

        $guard = $this->createGuard($provider, $request, 'custom_token_field', 'custom_token_field');

        $user = $guard->user();

        $this->assertSame(1, $user->id);
    }

    public function testValidateCanDetermineIfCredentialsAreValidWithCustomKey(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider->expects('retrieveByCredentials')->with(['custom_token_field' => 'foo'])->returns($user);
        $request = Request::create('/', 'GET', ['custom_token_field' => 'foo']);

        $guard = $this->createGuard($provider, $request, 'custom_token_field', 'custom_token_field');

        $this->assertTrue($guard->validate(['custom_token_field' => 'foo']));
    }

    public function testValidateCanDetermineIfCredentialsAreInvalidWithCustomKey(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->with(['custom_token_field' => 'foo'])->returns(null);
        $request = Request::create('/', 'GET', ['custom_token_field' => 'foo']);

        $guard = $this->createGuard($provider, $request, 'custom_token_field', 'custom_token_field');

        $this->assertFalse($guard->validate(['custom_token_field' => 'foo']));
    }

    public function testValidateIfApiTokenIsEmptyWithCustomKey(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $request = Request::create('/', 'GET', ['custom_token_field' => '']);

        $guard = $this->createGuard($provider, $request, 'custom_token_field', 'custom_token_field');

        $this->assertFalse($guard->validate(['custom_token_field' => '']));
        $provider->unused();
    }

    public function testTokenLookupStopsAfterTheFirstNonEmptyString(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $request = Double::for(new Request, override: true)->passthru();
        $request->expects('query')->with('api_token')->returns('query-token');
        $request->expects('input')->never();
        $request->expects('bearerToken')->never();
        $request->expects('getPassword')->never();

        $guard = $this->createGuard($provider, $request->instance());

        $this->assertSame('query-token', $guard->getTokenForRequest());
    }

    public function testTokenLookupFallsThroughInvalidAndEmptyValues(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $request = Double::for(new Request, override: true)->passthru();
        $request->expects('query')->with('api_token')->returns(['invalid']);
        $request->expects('input')->with('api_token')->returns('');
        $request->expects('bearerToken')->returns('bearer-token');
        $request->expects('getPassword')->never();

        $guard = $this->createGuard($provider, $request->instance());

        $this->assertSame('bearer-token', $guard->getTokenForRequest());
    }

    public function testTokenLookupPreservesStringZero(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $request = Double::for(new Request, override: true)->passthru();
        $request->expects('query')->with('api_token')->returns('0');
        $request->expects('input')->never();
        $request->expects('bearerToken')->never();
        $request->expects('getPassword')->never();

        $guard = $this->createGuard($provider, $request->instance());

        $this->assertSame('0', $guard->getTokenForRequest());
    }

    // =========================================================================
    // Context Isolation Tests (Hypervel-specific)
    // =========================================================================

    public function testDifferentTokensGetDifferentCachedUsers(): void
    {
        $user1 = new AuthTokenGuardTestUser;
        $user1->id = 1;
        $user2 = new AuthTokenGuardTestUser;
        $user2->id = 2;

        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')
            ->with(['api_token' => 'token-a'])
            ->returns($user1);
        $provider->expects('retrieveByCredentials')
            ->with(['api_token' => 'token-b'])
            ->returns($user2);

        // First request with token-a
        $request1 = Request::create('/', 'GET', ['api_token' => 'token-a']);
        RequestContext::set($request1);
        $guard = new TokenGuard('token', $provider, $this->app);

        $this->assertSame($user1, $guard->user());

        // Switch to token-b — different token should resolve different user
        $request2 = Request::create('/', 'GET', ['api_token' => 'token-b']);
        RequestContext::set($request2);

        $this->assertSame($user2, $guard->user());
    }

    public function testCopiedRequestRechecksTheSameTokenWithoutChangingItsParent(): void
    {
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'token'])
            ->times(2)->returns($user, null);
        $request = Request::create('/', 'GET', ['api_token' => 'token']);
        $guard = $this->createGuard($provider, $request);
        $this->assertSame($user, $guard->user());

        parallel([function () use ($request, $guard): void {
            RequestContext::set(clone $request);
            $this->assertFalse($guard->hasUser());
            $this->assertNull($guard->user());
        }], copyContext: true);

        $this->assertSame($user, $guard->user());
    }

    public function testEmptyTokenUsesDefaultKey(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $request = Request::create('/', 'GET');

        $guard = $this->createGuard($provider, $request);
        $guard->user(); // Resolves with empty token

        // hasUser should be false (no token means no user)
        $this->assertFalse($guard->hasUser());
        $provider->unused();
    }

    public function testSetUserOverridesAnUnrelatedRequestToken(): void
    {
        $user = new AuthTokenGuardTestUser;
        $user->id = 1;

        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->never();
        $request = Request::create('/', 'GET', ['api_token' => 'my-token']);

        $guard = $this->createGuard($provider, $request);
        $guard->setUser($user);
        RequestContext::set(Request::create('/', 'GET', ['api_token' => 'different-token']));

        $this->assertTrue($guard->hasUser());
        $this->assertSame($user, $guard->user());
    }

    public function testForgetUserRestoresNormalTokenAuthentication(): void
    {
        $explicitUser = new AuthTokenGuardTestUser;
        $explicitUser->id = 1;
        $tokenUser = new AuthTokenGuardTestUser;
        $tokenUser->id = 2;

        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')
            ->with(['api_token' => 'my-token'])
            ->returns($tokenUser);
        $request = Request::create('/', 'GET', ['api_token' => 'my-token']);

        $guard = $this->createGuard($provider, $request);
        $guard->setUser($explicitUser);

        $this->assertTrue($guard->hasUser());
        $this->assertSame($explicitUser, $guard->user());

        $guard->forgetUser();

        $this->assertFalse($guard->hasUser());
        $this->assertSame($tokenUser, $guard->user());

        RequestContext::set(Request::create('/'));
        $this->assertNull($guard->user());
    }

    public function testExplicitUsersAreIsolatedByGuard(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->never();
        $request = Request::create('/', 'GET', ['api_token' => 'request-token']);
        RequestContext::set($request);

        $firstUser = new AuthTokenGuardTestUser;
        $firstUser->id = 1;
        $secondUser = new AuthTokenGuardTestUser;
        $secondUser->id = 2;

        $firstGuard = new TokenGuard('first', $provider, $this->app);
        $secondGuard = new TokenGuard('second', $provider, $this->app);
        $firstGuard->setUser($firstUser);
        $secondGuard->setUser($secondUser);

        $this->assertSame($firstUser, $firstGuard->user());
        $this->assertSame($secondUser, $secondGuard->user());
    }

    public function testNewGuardWithTheSameNameStartsWithoutThePreviousGuardsUsers(): void
    {
        $tokenUser = new AuthTokenGuardTestUser;
        $tokenUser->id = 1;
        $explicitUser = new AuthTokenGuardTestUser;
        $explicitUser->id = 2;
        $previousProvider = Double::for(UserProvider::class)->strict();
        $previousProvider->expects('retrieveByCredentials')->with(['api_token' => 'request-token'])->returns($tokenUser);
        $previousGuard = $this->createGuard($previousProvider, Request::create('/', 'GET', ['api_token' => 'request-token']));
        $this->assertSame($tokenUser, $previousGuard->user());
        $previousGuard->setUser($explicitUser);
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->with(['api_token' => 'request-token'])->returns(null);

        $guard = new TokenGuard('token', $provider, $this->app);

        $this->assertFalse($guard->hasUser());
        $this->assertNull($guard->user());
    }

    public function testExplicitUsersAreIsolatedBetweenCoroutines(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->never();
        $guard = new TokenGuard('token', $provider, $this->app);

        [$first, $second] = parallel([
            function () use ($guard): int {
                $user = new AuthTokenGuardTestUser;
                $user->id = 1;
                $guard->setUser($user);
                usleep(5000);

                return $guard->user()->id;
            },
            function () use ($guard): int {
                $user = new AuthTokenGuardTestUser;
                $user->id = 2;
                $guard->setUser($user);
                usleep(5000);

                return $guard->user()->id;
            },
        ]);

        $this->assertSame([1, 2], [$first, $second]);
        $this->assertFalse($guard->hasUser());
    }

    public function testAuthContextKeysIncludeOnlyDurableExplicitState(): void
    {
        $provider = Double::for(UserProvider::class)->strict();
        $guard = $this->createGuard(
            $provider,
            Request::create('/', 'GET', ['api_token' => 'request-token']),
        );

        $this->assertSame([
            (fn (): string => $this->getExplicitUserContextKey())->call($guard),
        ], $guard->getAuthContextKeys());
    }

    public function testChangingRequestTokenChangesWhichCachedUserIsSeen(): void
    {
        $user1 = new AuthTokenGuardTestUser;
        $user1->id = 1;

        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')
            ->with(['api_token' => 'token-a'])
            ->returns($user1);

        $request1 = Request::create('/', 'GET', ['api_token' => 'token-a']);
        RequestContext::set($request1);

        $guard = new TokenGuard('token', $provider, $this->app);
        $this->assertSame($user1, $guard->user());

        // Change to a request with no token — guard should not see user1
        $request2 = Request::create('/', 'GET');
        RequestContext::set($request2);

        $this->assertNull($guard->user());
    }
}

class AuthTokenGuardTestUser implements Authenticatable
{
    public int $id;

    /**
     * Get the identifier name.
     */
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    /**
     * Get the identifier.
     */
    public function getAuthIdentifier(): int
    {
        return $this->id;
    }

    /**
     * Get the password attribute name.
     */
    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    /**
     * Get the password.
     */
    public function getAuthPassword(): ?string
    {
        return null;
    }

    /**
     * Get the remember token.
     */
    public function getRememberToken(): ?string
    {
        return null;
    }

    /**
     * Set the remember token.
     */
    public function setRememberToken(?string $value): void
    {
    }

    /**
     * Get the remember token attribute name.
     */
    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}
