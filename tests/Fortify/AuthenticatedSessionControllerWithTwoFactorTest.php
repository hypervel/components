<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Carbon\CarbonInterval;
use Carbon\FactoryImmutable;
use Hypervel\Auth\GenericUser;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Fortify\Events\RecoveryCodeReplaced;
use Hypervel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Hypervel\Fortify\Events\TwoFactorAuthenticationFailed;
use Hypervel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Hypervel\Fortify\Features;
use Hypervel\Fortify\Fortify;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Hashing\BcryptHasher;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Hash;
use Hypervel\Support\Sleep;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Fortify\Fixtures\UserWithTwoFactor;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\TestWith;
use SensitiveParameter;

use function json_decode;
use function json_encode;

#[WithMigration]
#[DefineEnvironment('withTwoFactorAuthentication')]
#[WithConfig('auth.providers.users.model', UserWithTwoFactor::class)]
class AuthenticatedSessionControllerWithTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function testMissingChallengeUsesTheSharedLoginWithoutSavingAnIntendedUrl(): void
    {
        Auth::redirectGuestsTo('/sign-in');
        $this->get('/two-factor-challenge')->assertRedirect('/sign-in')->assertSessionMissing('url.intended');

        Auth::redirectGuestsTo(null);
        $this->get('/two-factor-challenge')->assertUnauthorized();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedLoginIsTimeboxedUsingTheConfiguredDuration(bool $usingCallback): void
    {
        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        if ($usingCallback) {
            $this->authenticateUsingCallback();
        }

        // With sleep faked, the 10% margin can cover PHPUnit's full 60-second test limit.
        config()->set('auth.timebox_duration', 600_000_000);
        Sleep::fake();

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->post('/login', [
            'email' => 'nobody@laravel.com',
            'password' => 'secret',
        ])->assertSessionHasErrors('email');

        Sleep::assertSleptTimes(2);
        Sleep::assertSlept(
            static fn (CarbonInterval $duration): bool => $duration->totalMicroseconds > 540_000_000
                && $duration->totalMicroseconds <= 600_000_000,
            2
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSuccessfulLoginReturnsEarlyFromTheTimebox(bool $usingCallback): void
    {
        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
        ]);

        if ($usingCallback) {
            $this->authenticateUsingCallback();
        }

        Sleep::fake();

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ])->assertRedirect('/two-factor-challenge');

        Sleep::assertNeverSlept();
    }

    protected function authenticateUsingCallback(): void
    {
        Fortify::authenticateUsing(static function (Request $request): ?UserWithTwoFactor {
            $user = UserWithTwoFactor::where('email', $request->email)->first();

            if ($user instanceof UserWithTwoFactor && Hash::check((string) $request->password, $user->password)) {
                return $user;
            }

            return null;
        });
    }

    #[TestWith([null, '/home'])]
    #[TestWith(['test-secret', '/two-factor-challenge'])]
    public function testCustomAuthenticationRunsOncePerSignIn(?string $secret, string $redirect): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => $secret,
        ]);
        $calls = 0;

        Fortify::authenticateUsing(static function () use ($user, &$calls): UserWithTwoFactor {
            ++$calls;

            return $user;
        });

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ])->assertRedirect($redirect);

        $this->assertSame(1, $calls);
        $this->assertSame($secret === null, Auth::check());
    }

    public function testCustomAuthenticationAcceptsAUserThatIsNotAModel(): void
    {
        Fortify::authenticateUsing(static fn (): GenericUser => new GenericUser(['id' => 1]));

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ])->assertRedirect('/home');
    }

    public function testPasswordIsVerifiedOnceWhenTheUserHasNotEnabledTwoFactorAuthentication(): void
    {
        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $hasher = new CountingHasher;
        Hash::extend('counting', static fn (): CountingHasher => $hasher);
        config()->set('hashing.driver', 'counting');

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ])->assertRedirect('/home');

        $this->assertSame(1, $hasher->checks);
    }

    public function testTwoFactorUserWithAWrongPasswordIsNotChallenged(): void
    {
        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
        ]);

        Sleep::fake();

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email')->assertSessionMissing('login.id');

        Sleep::assertSleptTimes(1);
    }

    public function testUserIsRedirectedToChallengeWhenUsingTwoFactorAuthentication(): void
    {
        Event::fake();

        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/two-factor-challenge');

        Event::assertDispatched(TwoFactorAuthenticationChallenged::class);
    }

    public function testCustomAuthenticationCannotBypassTwoFactorWithAPartialUser(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
        ]);

        Fortify::authenticateUsing(
            fn () => UserWithTwoFactor::query()->select('id')->findOrFail($user->getKey()),
        );

        $this->expectException(MissingAttributeException::class);
        $this->expectExceptionMessageIsOrContains('two_factor_secret');

        $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);
    }

    #[DefineEnvironment('withConfirmedTwoFactorAuthentication')]
    public function testUserIsNotRedirectedToChallengeWhenUsingTwoFactorAuthenticationThatHasNotBeenConfirmedAndConfirmationIsEnabled(): void
    {
        Event::fake();

        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/home');
    }

    #[DefineEnvironment('withConfirmedTwoFactorAuthentication')]
    public function testUserIsRedirectedToChallengeWhenUsingTwoFactorAuthenticationThatHasBeenConfirmedAndConfirmationIsEnabled(): void
    {
        Event::fake();

        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
            'two_factor_confirmed_at' => now(),
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/two-factor-challenge');
    }

    #[DefineEnvironment('withoutTwoFactorAuthentication')]
    public function testUserCanAuthenticateWhenTwoFactorChallengeIsDisabled(): void
    {
        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/home');
    }

    public function testRehashUserPasswordWhenRedirectingToTwoFactorChallengeIfRehashingOnLoginIsEnabled(): void
    {
        $this->app->make('config')->set('hashing.rehash_on_login', true);

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => Hash::make('secret', ['rounds' => 6]),
            'two_factor_secret' => 'test-secret',
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/two-factor-challenge');

        $this->assertNotSame($user->password, $user->fresh()->password);
        $this->assertTrue(Hash::check('secret', $user->fresh()->password));
    }

    public function testDoesNotRehashUserPasswordWhenRedirectingToTwoFactorChallengeIfRehashingOnLoginIsDisabled(): void
    {
        $this->app->make('config')->set('hashing.rehash_on_login', false);

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => Hash::make('secret', ['rounds' => 6]),
            'two_factor_secret' => 'test-secret',
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/two-factor-challenge');

        $this->assertSame($user->password, $user->fresh()->password);
    }

    public function testTwoFactorChallengeCanBePassedViaCode(): void
    {
        Event::fake();

        $userSecret = TOTP::generate(new FactoryImmutable)->getSecret();
        $validOtp = TOTP::createFromSecret($userSecret, new FactoryImmutable)->now();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt($userSecret),
        ]);

        $response = $this->withSession([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => false,
        ])->withoutExceptionHandling()->post('/two-factor-challenge', [
            'one_time_password' => $validOtp,
        ]);

        Event::assertDispatched(ValidTwoFactorAuthenticationCodeProvided::class);

        $response->assertRedirect('/home')
            ->assertSessionMissing('login.id');
    }

    public function testTwoFactorChallengeEventsReachFakeAfterControllerWasCached(): void
    {
        $userSecret = TOTP::generate(new FactoryImmutable)->getSecret();
        $validOtp = TOTP::createFromSecret($userSecret, new FactoryImmutable)->now();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt($userSecret),
        ]);

        $route = $this->app->make('router')->getRoutes()->getRoutesByName()['two-factor.login.store'];
        $route->getController();

        Event::fake();

        $response = $this->withSession([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => false,
        ])->withoutExceptionHandling()->post('/two-factor-challenge', [
            'one_time_password' => $validOtp,
        ]);

        Event::assertDispatched(ValidTwoFactorAuthenticationCodeProvided::class);

        $response->assertRedirect('/home')
            ->assertSessionMissing('login.id');
    }

    public function testTwoFactorAuthenticationPreservesRememberMeSelection(): void
    {
        Event::fake();

        UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => 'test-secret',
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
            'remember' => false,
        ]);

        $response->assertRedirect('/two-factor-challenge')
            ->assertSessionHas('login.remember', false);
    }

    public function testTwoFactorChallengeFailsForOldOtpAndZeroWindow(): void
    {
        Event::fake();

        // Setting window to 0 should mean any old OTP is instantly invalid
        Features::twoFactorAuthentication(['window' => 0]);

        $clock = new FactoryImmutable;
        $userSecret = TOTP::generate($clock)->getSecret();
        $previousTimestamp = $clock->now()->getTimestamp() - TOTP::DEFAULT_PERIOD;
        $previousOtp = TOTP::createFromSecret($userSecret, $clock)->at($previousTimestamp);

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt($userSecret),
        ]);

        $response = $this->withSession([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => false,
        ])->post('/two-factor-challenge', [
            'one_time_password' => $previousOtp,
        ]);

        Event::assertDispatched(TwoFactorAuthenticationFailed::class);

        $response->assertRedirect('/two-factor-challenge')
            ->assertSessionHas('login.id')
            ->assertSessionHasErrors(['one_time_password'])
            ->assertSessionMissingInput('one_time_password');
    }

    public function testTwoFactorChallengeCanBePassedViaRecoveryCode(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['invalid-code', 'valid-code'])),
        ]);

        $response = $this->withSession([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => false,
        ])->withoutExceptionHandling()->post('/two-factor-challenge', [
            'recovery_code' => 'valid-code',
        ]);

        Event::assertDispatched(ValidTwoFactorAuthenticationCodeProvided::class);
        Event::assertDispatchedTimes(RecoveryCodeReplaced::class, 1);

        $response->assertRedirect('/home')
            ->assertSessionMissing('login.id');
        $this->assertNotNull(Auth::getUser());
        $this->assertNotContains('valid-code', json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true));
    }

    public function testTwoFactorChallengeFailsWhenRecoveryCodeWasAlreadyConsumed(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['valid-code'])),
        ]);

        $response = $this->withSession([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => false,
        ])->post('/two-factor-challenge', [
            'recovery_code' => 'valid-code',
        ]);

        $response->assertRedirect('/home')
            ->assertSessionMissing('login.id');

        Auth::guard()->logout();

        $response = $this->withSession([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => false,
        ])->post('/two-factor-challenge', [
            'recovery_code' => 'valid-code',
        ]);

        $response->assertRedirect('/two-factor-challenge')
            ->assertSessionHas('login.id')
            ->assertSessionHasErrors(['recovery_code']);
        $this->assertNull(Auth::getUser());
        Event::assertDispatchedTimes(ValidTwoFactorAuthenticationCodeProvided::class, 1);
        Event::assertDispatchedTimes(TwoFactorAuthenticationFailed::class, 1);
    }

    public function testTwoFactorChallengeCanFailViaRecoveryCode(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['invalid-code', 'valid-code'])),
        ]);

        $response = $this->withSession([
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.remember' => false,
        ])->post('/two-factor-challenge', [
            'recovery_code' => 'missing-code',
        ]);

        $response->assertRedirect('/two-factor-challenge')
            ->assertSessionHas('login.id')
            ->assertSessionHasErrors(['recovery_code'])
            ->assertSessionMissingInput('recovery_code');
        $this->assertNull(Auth::getUser());
    }

    #[TestWith([[], ['one_time_password', 'recovery_code']])]
    #[TestWith([['one_time_password' => '012345', 'recovery_code' => ['invalid']], ['recovery_code']])]
    public function testInvalidChallengeInputReturnsToTheChallengeWithoutCredentials(array $input, array $errors): void
    {
        $this->from('/login')->post('/two-factor-challenge', $input)
            ->assertRedirect('/two-factor-challenge')
            ->assertSessionHasErrors($errors)
            ->assertSessionMissingInput(['one_time_password', 'recovery_code']);
    }

    #[WithConfig('fortify.views', false)]
    public function testJsonChallengeFailureDoesNotRequireAViewRoute(): void
    {
        $this->postJson('/two-factor-challenge', ['one_time_password' => '012345'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('one_time_password');
    }

    public function testTwoFactorChallengeRequiresAChallengedUser(): void
    {
        $response = $this->withSession([])->withoutExceptionHandling()->get('/two-factor-challenge');

        $response->assertRedirect('/login');
        $this->assertNull(Auth::getUser());
    }
}

class CountingHasher extends BcryptHasher
{
    public int $checks = 0;

    /**
     * Check the given plain value against a hash, counting the call.
     */
    public function check(#[SensitiveParameter] string $value, ?string $hashedValue, array $options = []): bool
    {
        ++$this->checks;

        return parent::check($value, $hashedValue, $options);
    }
}
