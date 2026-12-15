<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Hypervel\Auth\GenericUser;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Fortify\Actions\CanonicalizeUsername;
use Hypervel\Fortify\Fortify;
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Http\Request;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Auth;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Workbench\App\Models\User;

class LoginRateLimiterTest extends TestCase
{
    use VerifiesDoubles;

    public function testPublicMethodsUseOneFixedLoginPolicy(): void
    {
        CarbonImmutable::setTestNow('2000-01-01 00:00:00');
        $limiter = $this->app->make(LoginRateLimiter::class);
        $request = Request::create('/login', 'POST', [
            'email' => 'taylor@example.com',
        ], server: [
            'REMOTE_ADDR' => '192.0.2.1',
        ]);

        $this->assertSame(0, $limiter->attempts($request));
        $this->assertFalse($limiter->tooManyAttempts($request));
        $this->assertSame(0, $limiter->availableIn($request));

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $limiter->increment($request);

            $this->assertSame($attempt, $limiter->attempts($request));
        }

        $this->assertTrue($limiter->tooManyAttempts($request));
        $this->assertSame(60, $limiter->availableIn($request));

        CarbonImmutable::setTestNow('2000-01-01 00:00:30');

        $this->assertSame(30, $limiter->availableIn($request));

        $limiter->clear($request);

        $this->assertSame(0, $limiter->attempts($request));
        $this->assertFalse($limiter->tooManyAttempts($request));
        $this->assertSame(0, $limiter->availableIn($request));
    }

    public function testProviderlessGuardFallsBackToUsernameKeyBeforeAuthenticateUsing(): void
    {
        config()->set('fortify.lowercase_usernames', true);

        $user = (new User)->forceFill(['id' => 42]);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('check')->returns(false);
        $guard->expects('getProvider')->times(2)->returns(null);
        $guard->expects('login')->times(1)->with($user, false);

        Auth::extend('providerless', static fn (): StatefulGuard => $guard);
        config()->set('auth.guards.providerless', ['driver' => 'providerless']);
        Auth::shouldUse('providerless');

        Fortify::authenticateUsing(static fn (Request $request): ?User => $request->input('email') === 'taylor@example.com' ? $user : null);

        $limiter = $this->app->make(LoginRateLimiter::class);
        $request = Request::create('/login', 'POST', ['email' => 'Taylor@Example.com'], server: ['REMOTE_ADDR' => '192.0.2.1']);

        $this->assertSame('providerless|username:taylor@example.com|192.0.2.1', $limiter->throttleKeyFor($request));

        $this->post('/login', [
            'email' => 'Taylor@Example.com',
            'password' => 'secret',
        ])->assertRedirect('/home');
    }

    public function testThrottleKeyReusesLookupAcrossCanonicalizationAndInvalidatesWhenEffectiveInputChanges(): void
    {
        config()->set('fortify.lowercase_usernames', true);

        $emailUser = new GenericUser(['id' => 42]);
        $usernameUser = new GenericUser(['id' => 99]);
        $provider = Double::for(UserProvider::class)->strict();
        $provider->expects('retrieveByCredentials')->times(2)->with(['email' => 'taylor@example.com'])->returns($emailUser);
        $provider->expects('retrieveByCredentials')->times(1)->with(['email' => 'Taylor@Example.com'])->returns(null);
        $provider->expects('retrieveByCredentials')->times(1)->with(['username' => 'taylor@example.com'])->returns($usernameUser);

        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('getProvider')->times(4)->returns($provider);
        $this->app->instance(StatefulGuard::class, $guard);

        $limiter = $this->app->make(LoginRateLimiter::class);
        $request = Request::create('/login', 'POST', ['email' => 'Taylor@Example.com'], server: ['REMOTE_ADDR' => '192.0.2.1']);

        $beforeCanonicalization = $limiter->throttleKeyFor($request);
        $afterCanonicalization = (new CanonicalizeUsername)->handle(
            $request,
            static fn (Request $next): string => $limiter->throttleKeyFor($next),
        );

        $this->assertSame('web|user:42|192.0.2.1', $beforeCanonicalization);
        $this->assertSame('web|user:42|192.0.2.1', $afterCanonicalization);

        config()->set('fortify.lowercase_usernames', false);
        $caseSensitiveRequest = Request::create('/login', 'POST', [
            'email' => 'Taylor@Example.com',
            'username' => 'taylor@example.com',
        ], server: ['REMOTE_ADDR' => '192.0.2.1']);

        $this->assertSame('web|username:taylor@example.com|192.0.2.1', $limiter->throttleKeyFor($caseSensitiveRequest));

        $caseSensitiveRequest->merge(['email' => 'taylor@example.com']);

        $this->assertSame('web|user:42|192.0.2.1', $limiter->throttleKeyFor($caseSensitiveRequest));

        config()->set('fortify.username', 'username');

        $this->assertSame('web|user:99|192.0.2.1', $limiter->throttleKeyFor($caseSensitiveRequest));
    }
}
