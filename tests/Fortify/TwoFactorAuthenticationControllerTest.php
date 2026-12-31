<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Carbon\FactoryImmutable;
use Hypervel\Auth\Middleware\Authenticate;
use Hypervel\Auth\Middleware\RequirePassword;
use Hypervel\Auth\Middleware\UseGuard;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Encryption\Encrypter;
use Hypervel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Hypervel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Hypervel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Fortify\Fixtures\UserWithTwoFactor;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\TestWith;

use function array_filter;
use function base64_decode;
use function count;
use function json_decode;
use function json_encode;
use function str_contains;
use function str_starts_with;
use function strtolower;

#[WithMigration]
class TwoFactorAuthenticationControllerTest extends TestCase
{
    use RefreshDatabase;

    #[DefineEnvironment('withTwoFactorAuthenticationConfirmingPasswords')]
    #[WithConfig('fortify.guard', 'admin')]
    public function testGuardConfigRunsBeforeTwoFactorManagementMiddlewareAtRuntime(): void
    {
        $this->assertRouteMiddlewareRunsBefore(
            'two-factor.enable',
            UseGuard::class . ':admin',
            Authenticate::class,
        );

        $this->assertRouteMiddlewareRunsBefore(
            'two-factor.enable',
            UseGuard::class . ':admin',
            RequirePassword::class,
        );
    }

    public function testTwoFactorAuthenticationCanBeEnabled(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => null,
        ]);

        $response = $this->withoutExceptionHandling()->actingAs($user)->postJson(
            '/user/two-factor-authentication'
        );

        $response->assertStatus(200);

        Event::assertDispatched(TwoFactorAuthenticationEnabled::class);

        $user = $user->fresh();

        $this->assertNotNull($user->two_factor_secret);
        $this->assertNotNull($user->two_factor_recovery_codes);
        $this->assertIsArray(json_decode(decrypt($user->two_factor_recovery_codes), true));
        $this->assertTrue($user->hasRecoveryCodes());
        $this->assertNotEmpty($user->recoveryCodes());
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNotNull($user->twoFactorQrCodeSvg());
    }

    public function testCallingTwoFactorAuthenticationEndpointWillNotOverwriteWithoutForceParameter(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => null,
        ]);

        $response = $this->withoutExceptionHandling()->actingAs($user)->postJson(
            '/user/two-factor-authentication'
        );

        $response->assertStatus(200);

        Event::assertDispatched(TwoFactorAuthenticationEnabled::class);

        $user = $user->fresh();

        $oldValue = $user->two_factor_secret;

        $response = $this->withoutExceptionHandling()->actingAs($user)->postJson(
            '/user/two-factor-authentication'
        );

        $response->assertStatus(200);

        $this->assertNotNull($user->two_factor_secret);
        $this->assertNotNull($user->two_factor_recovery_codes);
        $this->assertIsArray(json_decode(decrypt($user->two_factor_recovery_codes), true));
        $this->assertTrue($user->hasRecoveryCodes());
        $this->assertNotEmpty($user->recoveryCodes());
        $this->assertEquals($oldValue, $user->fresh()->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNotNull($user->twoFactorQrCodeSvg());
    }

    public function testCallingTwoFactorAuthenticationEndpointWillOverwriteWithForceParameter(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
        ]);

        $response = $this->withoutExceptionHandling()->actingAs($user)->postJson(
            '/user/two-factor-authentication',
            [
                'force' => true,
            ]
        );

        $response->assertStatus(200);

        Event::assertDispatched(TwoFactorAuthenticationEnabled::class);

        $user = $user->fresh();

        $oldValue = $user->two_factor_secret;
        $confirmedAt = now()->startOfSecond();

        $user->forceFill(['two_factor_confirmed_at' => $confirmedAt])->save();

        $response = $this->withoutExceptionHandling()->actingAs($user)->postJson(
            '/user/two-factor-authentication',
            [
                'force' => true,
            ]
        );

        $response->assertStatus(200);

        $user = $user->fresh();

        $this->assertNotNull($user->two_factor_secret);
        $this->assertNotNull($user->two_factor_recovery_codes);
        $this->assertIsArray(json_decode(decrypt($user->two_factor_recovery_codes), true));
        $this->assertTrue($user->hasRecoveryCodes());
        $this->assertNotEmpty($user->recoveryCodes());
        $this->assertNotEquals($oldValue, $user->fresh()->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNotNull($user->twoFactorQrCodeSvg());
    }

    #[DefineEnvironment('withConfirmedTwoFactorAuthentication')]
    public function testForcedTwoFactorAuthenticationRotationClearsConfirmationInTheSameSave(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt('old-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['old-recovery-code'], JSON_THROW_ON_ERROR)),
            'two_factor_confirmed_at' => now(),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->withoutExceptionHandling()->actingAs($user)->postJson(
            '/user/two-factor-authentication',
            ['force' => true],
        );

        $response->assertOk();
        Event::assertDispatched(TwoFactorAuthenticationEnabled::class);

        $user = $user->fresh();

        $this->assertNotSame('old-secret', decrypt($user->two_factor_secret));
        $this->assertNotSame(['old-recovery-code'], json_decode(decrypt($user->two_factor_recovery_codes), true));
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertSame(1, count(array_filter(
            DB::getQueryLog(),
            static fn (array $query): bool => str_starts_with(strtolower($query['query'] ?? ''), 'update')
                && str_contains($query['query'] ?? '', 'users'),
        )));
    }

    public function testTwoFactorAuthenticationSecretKeyCanBeRetrieved(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt('foo'),
        ]);

        $response = $this->withoutExceptionHandling()->actingAs($user)->getJson(
            '/user/two-factor-secret-key'
        );

        $response->assertStatus(200);

        $this->assertEquals('foo', $response->original['secretKey']);
    }

    public function testResponsesHoldingSecretsAreNotStoredByTheBrowser(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt('foo'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code'])),
        ]);

        foreach (['secret-key', 'qr-code', 'recovery-codes'] as $endpoint) {
            $this->actingAs($user)->getJson("/user/two-factor-{$endpoint}")
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
        }

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null])->save();

        $this->actingAs($user)->getJson('/user/two-factor-recovery-codes')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-cache, private');
    }

    #[DefineEnvironment('withConfirmedTwoFactorAuthentication')]
    public function testTwoFactorAuthenticationCanBeConfirmed(): void
    {
        Event::fake();

        $userSecret = TOTP::generate(new FactoryImmutable)->getSecret();
        $validOtp = TOTP::createFromSecret($userSecret, new FactoryImmutable)->now();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt($userSecret),
            'two_factor_confirmed_at' => null,
        ]);

        $response = $this->withoutExceptionHandling()->actingAs($user)->postJson(
            '/user/confirmed-two-factor-authentication',
            ['one_time_password' => $validOtp],
        );

        $response->assertStatus(200);

        Event::assertDispatched(TwoFactorAuthenticationConfirmed::class);

        $user = $user->fresh();

        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());

        // Ensure two factor authentication not considered enabled if not confirmed...
        $user->forceFill(['two_factor_confirmed_at' => null])->save();

        $this->assertFalse($user->hasEnabledTwoFactorAuthentication());
    }

    #[DefineEnvironment('withConfirmedTwoFactorAuthentication')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTwoFactorAuthenticationCanNotBeConfirmedWithInvalidCode(bool $json): void
    {
        Event::fake();

        $userSecret = TOTP::generate(new FactoryImmutable)->getSecret();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt($userSecret),
            'two_factor_confirmed_at' => null,
        ]);

        if (! $json) {
            Exceptions::shouldRenderJsonWhen(static fn (): bool => true);
        }

        $this->actingAs($user);
        $url = '/user/confirmed-two-factor-authentication';
        $input = ['one_time_password' => 'invalid-otp'];
        $response = $json ? $this->postJson($url, $input) : $this->post($url, $input);

        $response->assertStatus(422)->assertJsonValidationErrors('one_time_password');

        Event::assertNotDispatched(TwoFactorAuthenticationConfirmed::class);

        $user = $user->fresh();

        $this->assertNull($user->two_factor_confirmed_at);
    }

    #[DefineEnvironment('withConfirmedTwoFactorAuthentication')]
    #[TestWith([['one_time_password' => 'invalid-otp'], 'confirmTwoFactorAuthentication'])]
    #[TestWith([[], 'confirmTwoFactorAuthentication'])]
    #[TestWith([['_error_bag' => 'settings', 'one_time_password' => 123456], 'settings'])]
    public function testFailedConfirmationNeverFlashesTheCode(array $input, string $bag): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt(TOTP::generate(new FactoryImmutable)->getSecret()),
        ]);

        $this->actingAs($user)->post('/user/confirmed-two-factor-authentication', $input)
            ->assertRedirect()
            ->assertSessionHasErrors('one_time_password', errorBag: $bag)
            ->assertSessionHas('two_factor_confirmation_failed', true)
            ->assertSessionMissingInput('one_time_password');
    }

    public function testTwoFactorAuthenticationCanBeDisabled(): void
    {
        Event::fake();

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => encrypt('foo'),
            'two_factor_recovery_codes' => encrypt(json_encode([])),
            'two_factor_confirmed_at' => null,
        ]);

        $response = $this->withoutExceptionHandling()->actingAs($user)->deleteJson(
            '/user/two-factor-authentication'
        );

        $response->assertStatus(200);

        Event::assertDispatched(TwoFactorAuthenticationDisabled::class);

        $user = $user->fresh();

        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertFalse($user->hasRecoveryCodes());
        $this->assertEmpty($user->recoveryCodes());
    }

    public function testTwoFactorAuthenticationSecretKeyCanBeRetrievedWithModelEncrypter(): void
    {
        Event::fake();

        Model::encryptUsing(new Encrypter(
            base64_decode(Str::after('base64:FXvqP4Rg3XycgbIND25bhmjYiiFn1Z+AuAC98GU3Cew=', 'base64:')),
            'aes-256-gcm',
        ));

        $user = UserWithTwoFactor::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
            'two_factor_secret' => Model::$encrypter->encrypt('foo'),
        ]);

        $response = $this->withoutExceptionHandling()->actingAs($user)->getJson(
            '/user/two-factor-secret-key'
        );

        $response->assertStatus(200);

        $this->assertEquals('foo', $response->original['secretKey']);
    }
}
