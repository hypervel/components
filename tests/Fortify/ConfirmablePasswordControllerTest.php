<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Fortify\Fortify;
use Hypervel\Foundation\Auth\User;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Notifications\Notifiable;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Notification;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Fortify\Fixtures\Admin;
use PHPUnit\Framework\Attributes\DataProvider;

#[WithMigration]
class ConfirmablePasswordControllerTest extends TestCase
{
    use RefreshDatabase;

    protected TestConfirmPasswordUser $user;

    /**
     * Create the table for the second guard.
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        $this->createAdminsTable();
    }

    /**
     * Create the user for the current test.
     */
    protected function afterRefreshingDatabase(): void
    {
        $this->user = TestConfirmPasswordUser::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'email_verified_at' => null,
            'password' => bcrypt('secret'),
        ]);
    }

    public function testTheConfirmPasswordViewIsReturned(): void
    {
        Fortify::confirmPasswordView(fn (): string => 'hello world');

        $response = $this->withoutExceptionHandling()->actingAs($this->user)->get(
            '/user/confirm-password'
        );

        $response->assertStatus(200);
        $response->assertSeeText('hello world');
    }

    public function testPasswordCanBeConfirmed(): void
    {
        $this->freezeSecond();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => 'secret']
            );

        $response->assertSessionHas('auth.password_confirmed_at_web', Date::now()->unix());
        $response->assertRedirect('http://foo.com/bar');
    }

    public function testPasswordConfirmationCanFailWithAnInvalidPassword(): void
    {
        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => 'invalid']
            );

        $response->assertSessionHasErrors(['password']);
        $response->assertSessionMissing('auth.password_confirmed_at_web');
        $response->assertRedirect();
        $this->assertNotEquals($response->getTargetUrl(), 'http://foo.com/bar');
    }

    public function testPasswordConfirmationCanFailWithoutAPassword(): void
    {
        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => null]
            );

        $response->assertSessionHasErrors(['password']);
        $response->assertSessionMissing('auth.password_confirmed_at_web');
        $response->assertRedirect();
        $this->assertNotEquals($response->getTargetUrl(), 'http://foo.com/bar');
    }

    #[DataProvider('invalidPasswordInputProvider')]
    public function testPasswordConfirmationCanFailWithInvalidInput(array $input): void
    {
        $response = $this->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post('/user/confirm-password', $input);

        $response->assertSessionHasErrors(['password']);
        $response->assertSessionMissing('auth.password_confirmed_at_web');
        $response->assertRedirect();
        $this->assertNotEquals($response->getTargetUrl(), 'http://foo.com/bar');
    }

    public function testPasswordConfirmationCanBeCustomized(): void
    {
        $this->freezeSecond();

        Fortify::confirmPasswordsUsing(function (): bool {
            return true;
        });

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => 'invalid']
            );

        $response->assertSessionHas('auth.password_confirmed_at_web', Date::now()->unix());
        $response->assertRedirect('http://foo.com/bar');

        Fortify::flushState();
    }

    public function testPasswordConfirmationCanBeCustomizedAndFailWithoutPassword(): void
    {
        $this->freezeSecond();

        Fortify::confirmPasswordsUsing(function (): bool {
            return true;
        });

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => null]
            );

        $response->assertSessionHas('auth.password_confirmed_at_web', Date::now()->unix());
        $response->assertRedirect('http://foo.com/bar');

        Fortify::flushState();
    }

    public function testPasswordCanBeConfirmedWithJson(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson(
                '/user/confirm-password',
                ['password' => 'secret']
            );

        $response->assertStatus(201);
    }

    #[DataProvider('invalidPasswordInputProvider')]
    public function testPasswordConfirmationCanFailWithJson(array $input): void
    {
        $response = $this->actingAs($this->user)
            ->postJson('/user/confirm-password', $input);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('password');
        $response->assertSessionMissing('auth.password_confirmed_at_web');
    }

    /**
     * Provide malformed or incorrect password confirmation input.
     */
    public static function invalidPasswordInputProvider(): array
    {
        return [
            'missing password' => [[]],
            'null password' => [['password' => null]],
            'empty password' => [['password' => '']],
            'incorrect password' => [['password' => 'invalid']],
            'empty array' => [['password' => []]],
            'array' => [['password' => ['secret']]],
            'associative array' => [['password' => ['password' => 'secret']]],
            'nested array' => [['password' => [['secret']]]],
            'boolean true' => [['password' => true]],
            'boolean false' => [['password' => false]],
            'integer' => [['password' => 123]],
            'float' => [['password' => 1.23]],
        ];
    }

    public function testPasswordConfirmationIsRateLimited(): void
    {
        Notification::fake();

        $admin = $this->createAdmin();
        $this->assertSame($this->user->getAuthIdentifier(), $admin->getAuthIdentifier());

        for ($i = 0; $i < 6; ++$i) {
            $this->actingAs($this->user)
                ->postJson('/user/confirm-password', ['password' => 'invalid'])
                ->assertStatus(422);
        }

        $this->actingAs($this->user)
            ->postJson('/user/confirm-password', ['password' => 'secret'])
            ->assertStatus(429);

        // Exhausting password confirmation must not share a counter with email verification.
        for ($i = 0; $i < 6; ++$i) {
            $this->actingAs($this->user)
                ->postJson('/email/verification-notification')
                ->assertStatus(202);
        }

        $this->actingAs($this->user)
            ->postJson('/email/verification-notification')
            ->assertStatus(429);

        // Matching user IDs on another guard keep separate buckets for both limiters.
        $this->actingAs($admin, 'admin')
            ->postJson('/user/confirm-password', ['password' => 'secret'])
            ->assertStatus(201);

        $this->actingAs($admin, 'admin')
            ->postJson('/email/verification-notification')
            ->assertStatus(202);
    }

    #[WithConfig('fortify.limiters.confirm-password', '2,1')]
    public function testPasswordConfirmationRateLimiterCanBeConfigured(): void
    {
        for ($i = 0; $i < 2; ++$i) {
            $this->actingAs($this->user)
                ->postJson('/user/confirm-password', ['password' => 'invalid'])
                ->assertStatus(422);
        }

        $this->actingAs($this->user)
            ->postJson('/user/confirm-password', ['password' => 'invalid'])
            ->assertStatus(429);
    }

    #[WithConfig('auth.password_timeout', 120)]
    public function testPasswordConfirmationStatusHasBeenConfirmed(): void
    {
        $this->freezeSecond();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['auth.password_confirmed_at_web' => now()->subMinute(1)->unix()])
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => true])
            ->assertHeader('X-Retry-After', '60');
    }

    #[WithConfig('auth.password_timeout', 120)]
    public function testPasswordConfirmationStatusHasExpired(): void
    {
        $this->freezeSecond();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['auth.password_confirmed_at_web' => now()->subMinutes(10)->unix()])
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => false])
            ->assertHeaderMissing('X-Retry-After');
    }

    #[WithConfig('auth.password_timeout', 120)]
    public function testPasswordConfirmationStatusHasNotConfirmed(): void
    {
        $this->freezeSecond();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => false])
            ->assertHeaderMissing('X-Retry-After');
    }

    #[WithConfig('fortify.guard', 'admin')]
    public function testConfirmationStampsCurrentGuardKey(): void
    {
        $this->freezeSecond();

        $admin = $this->createAdmin();
        Auth::guard('admin')->setUser($admin);

        $response = $this->withoutExceptionHandling()
            ->withSession(['url.intended' => 'http://foo.com/admin'])
            ->post(
                '/user/confirm-password',
                ['password' => 'secret']
            );

        $response->assertSessionHas('auth.password_confirmed_at_admin', Date::now()->unix());
        $response->assertSessionMissing('auth.password_confirmed_at_web');
        $response->assertRedirect('http://foo.com/admin');
    }

    #[WithConfig('fortify.guard', 'admin')]
    public function testStatusReadsCurrentGuardConfirmation(): void
    {
        $this->freezeSecond();

        $admin = $this->createAdmin();
        Auth::guard('admin')->setUser($admin);

        $response = $this->withoutExceptionHandling()
            ->withSession(['auth.password_confirmed_at_admin' => now()->subMinute(1)->unix()])
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => true])
            ->assertHeader('X-Retry-After', '60');
    }

    public function testStatusDoesNotReadAnotherGuardConfirmation(): void
    {
        $this->freezeSecond();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['auth.password_confirmed_at_admin' => now()->subMinute(1)->unix()])
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => false])
            ->assertHeaderMissing('X-Retry-After');
    }

    public function testStatusUsesPerGuardTimeout(): void
    {
        $this->freezeSecond();
        $this->app->make('config')->set('auth.guards.web.password_timeout', 10);

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['auth.password_confirmed_at_web' => now()->subSeconds(11)->unix()])
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => false])
            ->assertHeaderMissing('X-Retry-After');
    }

    public function testStatusNormalizesMalformedSecondsInput(): void
    {
        $this->freezeSecond();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['auth.password_confirmed_at_web' => now()->subSeconds(2)->unix()])
            ->get(
                '/user/confirmed-password-status?seconds[]=900',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => false])
            ->assertHeaderMissing('X-Retry-After');
    }

    private function createAdmin(): Admin
    {
        return Admin::forceCreate([
            'name' => 'Admin User',
            'email' => 'admin@example.test',
            'email_verified_at' => null,
            'password' => bcrypt('secret'),
        ]);
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'auth.providers.users.model' => TestConfirmPasswordUser::class,
        ]);
    }
}

class TestConfirmPasswordUser extends User
{
    use Notifiable;

    protected ?string $table = 'users';
}
