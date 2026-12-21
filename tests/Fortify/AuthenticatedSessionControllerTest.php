<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use App\Providers\FortifyServiceProvider as PublishedFortifyServiceProvider;
use Carbon\CarbonInterval;
use Exception;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Auth\Events\Logout;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\QueryException;
use Hypervel\Fortify\Fortify;
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Foundation\Http\FormRequest;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Hash;
use Hypervel\Support\Sleep;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Fortify\Fixtures\Admin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use SensitiveParameter;
use Workbench\App\Models\User;
use Workbench\Database\Factories\UserFactory;

use function array_filter;
use function array_key_exists;
use function dirname;
use function range;
use function str_repeat;
use function str_replace;

#[WithMigration]
class AuthenticatedSessionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function testTheLoginViewIsReturned(): void
    {
        Fortify::loginView(fn (): string => 'hello world');

        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSeeText('hello world');
    }

    #[TestWith([null])]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testUserCanAuthenticate(?bool $remember): void
    {
        $this->assertUserCanBeAuthenticated($remember);
    }

    #[TestWith([null])]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testUserCanAuthenticateUsingFailedOnUnknownFields(?bool $remember): void
    {
        FormRequest::failOnUnknownFields();

        $this->assertUserCanBeAuthenticated($remember);
    }

    protected function assertUserCanBeAuthenticated(?bool $remember = null): void
    {
        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', array_filter([
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
            'remember' => $remember,
        ], static fn (string|bool|null $value): bool => $value !== null));

        $response->assertRedirect('/home');
    }

    #[DefineEnvironment('withoutTwoFactorAuthentication')]
    public function testCustomAuthenticationCallbackIsTimeboxedUsingTheConfiguredDuration(): void
    {
        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        Fortify::authenticateUsing(static function (Request $request): ?User {
            $user = User::where('email', $request->email)->first();

            if ($user instanceof User && Hash::check((string) $request->password, $user->password)) {
                return $user;
            }

            return null;
        });

        // With sleep faked, the 10% margin can cover PHPUnit's full 60-second test limit.
        config()->set('auth.timebox_duration', 600_000_000);
        Sleep::fake();

        $this->post('/login', [
            'email' => 'nobody@laravel.com',
            'password' => 'secret',
        ])->assertSessionHasErrors('email');

        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(
            static fn (CarbonInterval $duration): bool => $duration->totalMicroseconds > 540_000_000
                && $duration->totalMicroseconds <= 600_000_000
        );

        Sleep::fake();

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ])->assertRedirect('/home');

        Sleep::assertNeverSlept();
    }

    public function testValidationExceptionReturnedOnFailure(): void
    {
        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'password',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['email']);
    }

    public function testLoginAttemptsAreThrottled(): void
    {
        // Skip the authentication timebox wait on each failed attempt.
        Sleep::fake();

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/login', [
                'email' => 'taylor@hypervel.org',
                'password' => 'secret',
            ])->assertStatus(422);
        }

        $response = $this->postJson('/login', [
            'email' => 'taylor@hypervel.org',
            'password' => 'secret',
        ]);

        $response->assertStatus(429);
        $response->assertJsonValidationErrors(['email']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLoginAttemptsAreThrottledPerUser(bool $twoFactor): void
    {
        $this->assertLoginAttemptsAreThrottledPerUser($twoFactor);
    }

    #[DefineEnvironment('withLoginLimiter')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testPublishedLoginLimiterThrottlesAttemptsPerUser(bool $twoFactor): void
    {
        require_once dirname(__DIR__, 2) . '/src/fortify/stubs/FortifyServiceProvider.stub';

        (new PublishedFortifyServiceProvider($this->app))->boot();

        $this->assertLoginAttemptsAreThrottledPerUser($twoFactor);
    }

    /**
     * Assert login attempts are throttled per resolved user across normalizing variations.
     */
    protected function assertLoginAttemptsAreThrottledPerUser(bool $twoFactor): void
    {
        Sleep::fake();

        if (! $twoFactor) {
            $this->withoutTwoFactorAuthentication($this->app);
        }

        Auth::provider('normalizing', fn ($app, array $config) => new class($app->make('hash'), $config['model']) extends EloquentUserProvider {
            /**
             * Retrieve a user by the given credentials.
             */
            public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
            {
                return parent::retrieveByCredentials(str_replace("\u{200B}", '', $credentials));
            }
        });

        config(['auth.providers.users.driver' => 'normalizing']);

        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/login', [
                'email' => 'tay' . str_repeat("\u{200B}", $attempt) . 'lor@laravel.com',
                'password' => 'wrong',
            ])->assertStatus(422);
        }

        foreach (['wrong', 'secret'] as $password) {
            $this->postJson('/login', [
                'email' => "taylor@\u{200B}laravel.com",
                'password' => $password,
            ])->assertStatus(429);
        }

        $this->assertGuest();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLoginAttemptsAreThrottledWhenAuthenticatingWithACustomCallback(bool $twoFactor): void
    {
        Sleep::fake();

        if (! $twoFactor) {
            $this->withoutTwoFactorAuthentication($this->app);
        }

        config(['fortify.username' => 'login']);

        Auth::provider('without-login-column', fn ($app, array $config) => new class($app->make('hash'), $config['model']) extends EloquentUserProvider {
            /**
             * Retrieve a user by the given credentials.
             */
            public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
            {
                if (array_key_exists('login', $credentials)) {
                    throw new QueryException('testing', 'select', [], new Exception('Unknown column [login].'));
                }

                return parent::retrieveByCredentials($credentials);
            }
        });

        config(['auth.providers.users.driver' => 'without-login-column']);

        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::where('email', $request->input('login'))
                ->orWhere('name', $request->input('login'))
                ->first();

            return $user && Hash::check((string) $request->input('password'), $user->password) ? $user : null;
        });

        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $this->postJson('/login', ['login' => 'taylor@laravel.com', 'password' => 'secret'])->assertSuccessful();

        Auth::guard()->logout();

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/login', ['login' => 'taylor', 'password' => 'wrong'])->assertStatus(422);
        }

        $this->postJson('/login', ['login' => 'taylor', 'password' => 'secret'])->assertStatus(429);

        $this->assertGuest();
    }

    /**
     * Enable the named login rate limiter in the test environment.
     */
    protected function withLoginLimiter(ApplicationContract $app): void
    {
        $app->make('config')->set('fortify.limiters.login', 'login');
    }

    #[DataProvider('usernameProvider')]
    public function testCantBypassThrottleWithSpecialCharacters(string $username, string $expectedResult): void
    {
        $loginRateLimiter = new LoginRateLimiter(
            $this->app->make(RateLimiter::class)
        );

        $reflection = new ReflectionClass($loginRateLimiter);
        $method = $reflection->getMethod('throttleKey');

        $request = Request::create('/login', 'POST', ['email' => $username], server: ['REMOTE_ADDR' => '192.168.0.1']);

        self::assertSame('web|username:' . $expectedResult . '|192.168.0.1', $method->invoke($loginRateLimiter, $request));
    }

    public static function usernameProvider(): array
    {
        return [
            'lowercase special characters' => ['ⓣⓔⓢⓣ@ⓛⓐⓡⓐⓥⓔⓛ.ⓒⓞⓜ', 'test@laravel.com'],
            'uppercase special characters' => ['ⓉⒺⓈⓉ@ⓁⒶⓇⒶⓋⒺⓁ.ⒸⓄⓂ', 'test@laravel.com'],
            'special character numbers' => ['test⑩⓸③@laravel.com', 'test1043@laravel.com'],
            'default email' => ['test@laravel.com', 'test@laravel.com'],
        ];
    }

    public function testLockoutIsScopedToGuard(): void
    {
        $this->createAdminsTable();

        $user = User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);
        $admin = Admin::forceCreate([
            'name' => 'Admin Taylor',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $loginRateLimiter = new LoginRateLimiter(
            $this->app->make(RateLimiter::class)
        );

        $request = Request::create('/login', 'POST', [
            'email' => 'taylor@laravel.com',
        ]);
        $request->server->set('REMOTE_ADDR', '192.168.0.1');
        $literalRequest = Request::create('/login', 'POST', [
            'email' => 'user:' . $user->getAuthIdentifier(),
        ], server: ['REMOTE_ADDR' => '192.168.0.1']);

        Auth::shouldUse('web');

        $this->assertSame('web|username:user:' . $user->getAuthIdentifier() . '|192.168.0.1', $loginRateLimiter->throttleKeyFor($literalRequest));
        $this->assertSame('web|user:' . $user->getAuthIdentifier() . '|192.168.0.1', $loginRateLimiter->throttleKeyFor($request));

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $loginRateLimiter->increment($literalRequest);
        }

        $this->assertTrue($loginRateLimiter->tooManyAttempts($literalRequest));
        $this->assertFalse($loginRateLimiter->tooManyAttempts($request));

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $loginRateLimiter->increment($request);
        }

        $this->assertTrue($loginRateLimiter->tooManyAttempts($request));

        Auth::shouldUse('admin');

        $this->assertSame('admin|user:' . $admin->getAuthIdentifier() . '|192.168.0.1', $loginRateLimiter->throttleKeyFor($request));
        $this->assertFalse($loginRateLimiter->tooManyAttempts($request));
    }

    public function testTheUserCanLogoutOfTheApplication(): void
    {
        $user = User::forceCreate(UserFactory::new()->raw());

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function testTheUserCanLogoutOfTheApplicationUsingJsonRequest(): void
    {
        $user = User::forceCreate(UserFactory::new()->raw());

        $response = $this->actingAs($user)->postJson('/logout');

        $response->assertStatus(204);
        $this->assertGuest();
    }

    public function testCaseInsensitiveUsernamesCanBeUsed(): void
    {
        app('config')->set('fortify.lowercase_usernames', true);

        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'TAYLOR@LARAVEL.COM',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/home');
    }

    public function testUsersCanLogout(): void
    {
        $user = User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'remember_token' => null,
        ]);
        Event::fake([Logout::class]);

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect();
        $this->assertGuest();
        Event::assertDispatched(fn (Logout $logout) => $logout->user->is($user));
    }

    public function testMustBeAuthenticatedToLogout(): void
    {
        Event::fake([Logout::class]);

        $response = $this->post('/logout');

        $response->assertRedirect();
        $this->assertGuest();
        Event::assertNotDispatched(Logout::class);
    }
}
