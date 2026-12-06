<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Carbon\CarbonInterval;
use Hypervel\Auth\Events\Logout;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use Workbench\App\Models\User;
use Workbench\Database\Factories\UserFactory;

use function array_filter;
use function range;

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

        config()->set('auth.timebox_duration', 1_000_000);
        Sleep::fake();

        $this->post('/login', [
            'email' => 'nobody@laravel.com',
            'password' => 'secret',
        ])->assertSessionHasErrors('email');

        Sleep::assertSlept(static fn (CarbonInterval $duration): bool => $duration->totalMicroseconds > 900_000);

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

    #[DataProvider('usernameProvider')]
    public function testCantBypassThrottleWithSpecialCharacters(string $username, string $expectedResult): void
    {
        $loginRateLimiter = new LoginRateLimiter(
            $this->app->make(RateLimiter::class)
        );

        $reflection = new ReflectionClass($loginRateLimiter);
        $method = $reflection->getMethod('throttleKey');

        $request = Request::create('/login', 'POST', ['email' => $username], server: ['REMOTE_ADDR' => '192.168.0.1']);

        self::assertSame('web|' . $expectedResult . '|192.168.0.1', $method->invoke($loginRateLimiter, $request));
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
        $loginRateLimiter = new LoginRateLimiter(
            $this->app->make(RateLimiter::class)
        );

        $request = Request::create('/login', 'POST', [
            'email' => 'taylor@laravel.com',
        ]);
        $request->server->set('REMOTE_ADDR', '192.168.0.1');

        Auth::shouldUse('web');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $loginRateLimiter->increment($request);
        }

        $this->assertTrue($loginRateLimiter->tooManyAttempts($request));

        Auth::shouldUse('admin');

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
