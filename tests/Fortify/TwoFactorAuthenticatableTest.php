<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Carbon\FactoryImmutable;
use Hypervel\Auth\Events\PasswordReset;
use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Fortify\Actions\CompletePasswordReset;
use Hypervel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Hypervel\Fortify\Actions\DisableTwoFactorAuthentication;
use Hypervel\Fortify\Actions\EnableTwoFactorAuthentication;
use Hypervel\Fortify\Actions\GenerateNewRecoveryCodes;
use Hypervel\Fortify\Events\RecoveryCodeReplaced;
use Hypervel\Fortify\Events\RecoveryCodesGenerated;
use Hypervel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Hypervel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Hypervel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Hypervel\Fortify\Features;
use Hypervel\Fortify\Fortify;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Fortify\Fixtures\UserWithTwoFactor;
use LogicException;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnexpectedValueException;

use function json_encode;

class TwoFactorAuthenticatableTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create fixture tables after refreshing the database.
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('password')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function testReplaceRecoveryCodeOnlyReplacesExactDecodedEntry(): void
    {
        $codes = ['abc123', 'prefix-abc123-suffix'];

        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR)),
        ]);

        $user->replaceRecoveryCode('abc123');

        $freshCodes = $user->fresh()->recoveryCodes();

        $this->assertCount(2, $freshCodes);
        $this->assertNotContains('abc123', $freshCodes);
        $this->assertContains('prefix-abc123-suffix', $freshCodes);
    }

    public function testConsumeRecoveryCodeOnlyConsumesAValidCodeOnce(): void
    {
        Event::fake();

        $codes = ['abc123', 'def456'];

        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR)),
        ]);

        $this->assertTrue($user->consumeRecoveryCode('abc123'));
        $this->assertFalse($user->fresh()->consumeRecoveryCode('abc123'));

        $freshCodes = $user->fresh()->recoveryCodes();

        $this->assertCount(2, $freshCodes);
        $this->assertNotContains('abc123', $freshCodes);
        $this->assertContains('def456', $freshCodes);
        Event::assertDispatchedTimes(RecoveryCodeReplaced::class, 1);
    }

    public function testRecoveryCodeCannotBeConsumedInsideAnOuterTransaction(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('recovery code');

        DB::transaction(fn () => (new UserWithTwoFactor)->consumeRecoveryCode('abc123'));
    }

    public function testVetoedRecoveryCodeReplacementCannotAuthenticate(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt('["abc123"]'),
        ]);
        UserWithTwoFactor::saving(static fn () => false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('recovery code');
        $user->consumeRecoveryCode('abc123');
    }

    #[TestWith([PasswordReset::class])]
    #[TestWith([TwoFactorAuthenticationEnabled::class])]
    #[TestWith([TwoFactorAuthenticationConfirmed::class])]
    #[TestWith([TwoFactorAuthenticationDisabled::class])]
    #[TestWith([RecoveryCodesGenerated::class])]
    public function testVetoedCredentialChangesCannotReportSuccess(string $event): void
    {
        Event::fake([$event]);
        $totp = TOTP::generate(new FactoryImmutable);
        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($totp->getSecret()),
        ]);
        UserWithTwoFactor::saving(static fn () => false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not');

        try {
            match ($event) {
                PasswordReset::class => app(CompletePasswordReset::class)(Fortify::guard(), $user),
                TwoFactorAuthenticationEnabled::class => app(EnableTwoFactorAuthentication::class)($user, force: true),
                TwoFactorAuthenticationConfirmed::class => app(ConfirmTwoFactorAuthentication::class)($user, $totp->now()),
                TwoFactorAuthenticationDisabled::class => app(DisableTwoFactorAuthentication::class)($user),
                RecoveryCodesGenerated::class => app(GenerateNewRecoveryCodes::class)($user),
            };
        } finally {
            Event::assertNotDispatched($event);
        }
    }

    public function testRecoveryCodesReturnEmptyArrayWhenStateIsAbsent(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_recovery_codes' => null,
        ]);

        $this->assertFalse($user->fresh()->hasRecoveryCodes());
        $this->assertSame([], $user->fresh()->recoveryCodes());

        $user->forceFill(['two_factor_recovery_codes' => ''])->save();

        $this->assertFalse($user->fresh()->hasRecoveryCodes());
        $this->assertSame([], $user->fresh()->recoveryCodes());
    }

    public function testRecoveryCodesReturnEncryptedEmptyArray(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(
                json_encode([], JSON_THROW_ON_ERROR),
            ),
        ]);

        $this->assertSame([], $user->fresh()->recoveryCodes());
    }

    public function testRecoveryCodesRejectMalformedCiphertext(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_recovery_codes' => 'invalid-ciphertext',
        ]);

        $this->expectException(DecryptException::class);

        $user->recoveryCodes();
    }

    public function testRecoveryCodesRejectDecodedNonArrayJson(): void
    {
        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(
                json_encode('not-an-array', JSON_THROW_ON_ERROR),
            ),
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs('Two-factor recovery codes must decode to an array.');

        $user->recoveryCodes();
    }

    public function testPersistedUserMissingTwoFactorSecretCannotReportAuthenticationState(): void
    {
        $user = UserWithTwoFactor::forceCreate(['email' => 'taylor@example.test']);
        $partialUser = UserWithTwoFactor::query()->select('id')->findOrFail($user->getKey());

        $this->expectException(MissingAttributeException::class);
        $this->expectExceptionMessageIsOrContains('two_factor_secret');

        $partialUser->hasEnabledTwoFactorAuthentication();
    }

    public function testASecretAccessorCannotHideAnOmittedSecret(): void
    {
        $user = new class extends UserWithTwoFactor {
            /**
             * Return the secret when available.
             */
            protected function getTwoFactorSecretAttribute(?string $value): ?string
            {
                return $value;
            }
        };
        $user->exists = true;

        $this->expectExceptionObject(new MissingAttributeException($user, 'two_factor_secret'));
        $user->hasEnabledTwoFactorAuthentication();
    }

    public function testConfirmedTwoFactorAuthenticationRequiresLoadedConfirmationState(): void
    {
        config()->set('fortify.features', [Features::twoFactorAuthentication(['confirm' => true])]);

        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_secret' => 'secret',
        ]);
        $partialUser = UserWithTwoFactor::query()
            ->select(['id', 'two_factor_secret'])
            ->findOrFail($user->getKey());

        $this->expectException(MissingAttributeException::class);
        $this->expectExceptionMessageIsOrContains('two_factor_confirmed_at');

        $partialUser->hasEnabledTwoFactorAuthentication();
    }

    public function testUnconfirmedTwoFactorAuthenticationDoesNotRequireConfirmationState(): void
    {
        config()->set('fortify.features', [Features::twoFactorAuthentication()]);

        $user = UserWithTwoFactor::forceCreate([
            'email' => 'taylor@example.test',
            'two_factor_secret' => 'secret',
        ]);
        $partialUser = UserWithTwoFactor::query()
            ->select(['id', 'two_factor_secret'])
            ->findOrFail($user->getKey());

        $this->assertTrue($partialUser->hasEnabledTwoFactorAuthentication());
    }

    public function testFreshAndJustCreatedUsersRetainNullableTwoFactorDefaults(): void
    {
        config()->set('fortify.features', [Features::twoFactorAuthentication(['confirm' => true])]);

        $this->assertFalse((new UserWithTwoFactor)->hasEnabledTwoFactorAuthentication());

        $user = UserWithTwoFactor::forceCreate(['email' => 'taylor@example.test']);

        $this->assertTrue($user->wasRecentlyCreated);
        $this->assertFalse($user->hasEnabledTwoFactorAuthentication());
        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());
    }
}
