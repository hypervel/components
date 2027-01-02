<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passkeys\Feature\PasskeyAuthenticatableTest;

use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\User as Authenticatable;
use Hypervel\Passkeys\Actions\VerifyPasskey;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\PasskeyAuthenticatable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Passkeys\Fixtures\User;
use Hypervel\Tests\Passkeys\TestCase;
use InvalidArgumentException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Webauthn\AuthenticatorResponse;
use Webauthn\PublicKeyCredential;

use function hash_hmac;
use function random_bytes;
use function strlen;

class PasskeyAuthenticatableTest extends TestCase
{
    public function testItUsesTheNameColumnForTheDisplayName(): void
    {
        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);

        $this->assertSame('Alex Müller', $user->getPasskeyDisplayName());
    }

    public function testItUsesTheEmailColumnForTheUsername(): void
    {
        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);

        $this->assertSame('alex@example.com', $user->getPasskeyUsername());
    }

    public function testItFallsBackToEmailForDisplayNameWhenNameIsAbsent(): void
    {
        Schema::create('minimal_users', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->timestamps();
        });

        $user = MinimalUser::create(['email' => 'only@example.com'])->fresh();

        $this->assertSame('only@example.com', $user->getPasskeyDisplayName());
        $this->assertSame('only@example.com', $user->getPasskeyUsername());
    }

    public function testItFallsBackToTheAuthIdentifierWhenEmailIsAbsent(): void
    {
        Schema::create('bare_users', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        $user = BareUser::create()->fresh();

        $this->assertSame((string) $user->id, $user->getPasskeyDisplayName());
        $this->assertSame((string) $user->id, $user->getPasskeyUsername());
    }

    public function testItReturnsTheSameHandleAcrossFreshModelInstances(): void
    {
        config(['passkeys.user_handle_secret' => 'test-secret']);

        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);
        $handle = $user->getPasskeyUserHandle();

        $this->assertSame(
            hash_hmac('sha256', User::class . '|users|' . $user->getKey(), 'test-secret'),
            $handle,
        );
        $this->assertNotSame((string) $user->getKey(), $handle);
        $this->assertSame($handle, User::find($user->id)->getPasskeyUserHandle());
        $this->assertSame(64, strlen($handle));
    }

    public function testItDerivesAnAsciiSafeUserHandle(): void
    {
        config(['passkeys.user_handle_secret' => 'test-secret']);

        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);

        // Some platforms treat the user handle as UTF-8 text, so raw binary
        // bytes get corrupted between registration and login. The handle must
        // stay ASCII while remaining within WebAuthn's 64 byte limit.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $user->getPasskeyUserHandle());
    }

    public function testItDoesNotChangeWhenNonIdentifyingAttributesChange(): void
    {
        config(['passkeys.user_handle_secret' => 'test-secret']);

        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);
        $before = $user->getPasskeyUserHandle();

        $user->update(['name' => 'Alexandra', 'email' => 'new@example.com']);

        $this->assertSame($before, $user->fresh()->getPasskeyUserHandle());
    }

    public function testItChangesWhenTheSecretRotates(): void
    {
        config(['passkeys.user_handle_secret' => 'secret-a']);

        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);
        $before = $user->getPasskeyUserHandle();

        config(['passkeys.user_handle_secret' => 'secret-b']);

        $this->assertNotSame($before, $user->getPasskeyUserHandle());
    }

    public function testItUsesDistinctUserHandlesForDifferentUsers(): void
    {
        config(['passkeys.user_handle_secret' => 'test-secret']);

        $one = User::create(['name' => 'One', 'email' => 'one@example.com']);
        $two = User::create(['name' => 'Two', 'email' => 'two@example.com']);

        $this->assertNotSame($one->getPasskeyUserHandle(), $two->getPasskeyUserHandle());
    }

    public function testItIncludesTheModelTableWhenDerivingUserHandles(): void
    {
        config(['passkeys.user_handle_secret' => 'test-secret']);

        Schema::create('admin_users', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);

        $admin = AdminUser::create();

        $this->assertNotSame($user->getPasskeyUserHandle(), $admin->getPasskeyUserHandle());
    }

    public function testItIncludesTheOwnerMorphClassWhenDerivingUserHandles(): void
    {
        config(['passkeys.user_handle_secret' => 'test-secret']);

        $user = User::create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);

        $sameRowOwner = SameTableUser::findOrFail($user->getKey());

        $this->assertNotSame($user->getPasskeyUserHandle(), $sameRowOwner->getPasskeyUserHandle());
    }

    public function testDeletingOwnerDeletesRelatedPasskeys(): void
    {
        $user = User::on('testing::write')->create([
            'name' => 'Alex Müller',
            'email' => 'alex@example.com',
        ]);

        $passkey = $this->createPasskeyForUser($user, 'credential-owner-delete');

        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
            'user_type' => $user->getMorphClass(),
            'user_id' => (string) $user->getKey(),
        ]);

        $user->getConnection()->transaction(function () use ($user): void {
            $user->delete();

            $this->assertSame(0, Passkey::query()->count());
        });
    }

    public function testRejectedOwnerDeletionPreservesPasskeys(): void
    {
        $user = User::create(['name' => 'Alex', 'email' => 'alex@example.com']);
        $passkey = $this->createPasskeyForUser($user, 'credential-rejected-delete');
        $failure = new RuntimeException('Cannot delete this user.');
        User::deleting(static fn () => throw $failure);

        try {
            $user->delete();
            $this->fail('Owner deletion was not rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNotNull($user->fresh());
        $this->assertNotNull($passkey->fresh());
    }

    public function testCanceledOwnerDeletionKeepsThePasskeys(): void
    {
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.com']);
        $passkey = $this->createPasskeyForUser($user, 'keep-me');
        User::deleting(static fn () => false);

        $this->assertFalse($user->delete());
        $this->assertTrue($passkey->is($passkey->fresh()));
    }

    public function testSoftDeletingOwnerPreservesRelatedPasskeys(): void
    {
        $this->createSoftDeletingUsersTable();

        $user = SoftDeletingPasskeyUser::create([
            'name' => 'Soft Delete',
            'email' => 'soft@example.com',
        ]);

        $passkey = $this->createPasskeyForUser($user, 'credential-soft-delete');

        $user->delete();

        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
        ]);
    }

    public function testForceDeletingOwnerDeletesRelatedPasskeys(): void
    {
        $this->createSoftDeletingUsersTable();

        $user = SoftDeletingPasskeyUser::create([
            'name' => 'Force Delete',
            'email' => 'force@example.com',
        ]);

        $this->createPasskeyForUser($user, 'credential-force-delete');

        $user->forceDelete();

        $this->assertSame(0, Passkey::query()->count());
    }

    #[WithConfig('database.connections.credentials', ['driver' => 'sqlite', 'database' => ':memory:'])]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOwnerUsesItsOwnDefaultConnection(bool $eager): void
    {
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.com']);
        Schema::connection('credentials')->create('passkeys', function (Blueprint $table): void {
            $table->id();
            $table->morphs('user');
        });
        $query = Passkey::on('credentials');
        $query->insert(['user_type' => $user->getMorphClass(), 'user_id' => $user->getKey()]);

        $passkey = ($eager ? $query->with('user') : $query)->firstOrFail();

        $this->assertSame($eager, $passkey->relationLoaded('user'));
        $this->assertTrue($user->is($passkey->user));
    }

    #[WithConfig('database.connections.passkey_users_testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'foreign_key_constraints' => false,
    ])]
    public function testPasskeyRelationUsesTheConfiguredPasskeyModelConnection(): void
    {
        Schema::connection('passkey_users_testing')->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->rememberToken();
            $table->timestamps();
        });

        $user = User::on('passkey_users_testing')->create([
            'name' => 'Connection User',
            'email' => 'connection-owner@example.com',
        ]);
        $credentialId = random_bytes(16);
        $encodedCredentialId = Base64UrlSafe::encodeUnpadded($credentialId);

        $passkey = $this->createPasskeyForUser($user, $encodedCredentialId);

        $this->assertSame(config()->string('database.default'), $passkey->getConnection()->getName());
        $this->assertFalse(Schema::connection('passkey_users_testing')->hasTable('passkeys'));

        $credential = PublicKeyCredential::create(
            'public-key',
            $credentialId,
            $this->createStub(AuthenticatorResponse::class),
        );

        $this->assertTrue($passkey->is(app(VerifyPasskey::class)->getPasskey($credential)));

        $owners = $user->getConnection();
        $owners->beginTransaction();
        try {
            $user->delete();
        } finally {
            $owners->rollBack();
        }

        $this->assertNotNull($passkey->fresh());

        $user = User::on('passkey_users_testing')->findOrFail($user->getKey());
        try {
            $owners->transaction(static fn () => DB::usingConnection('testing::read', $user->delete(...)));
            $this->fail('A read-only passkey store allowed the owner deletion to commit.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('[testing::read] cannot be used here', $exception->getMessage());
        }

        $user = User::on('passkey_users_testing')->findOrFail($user->getKey());
        DB::usingConnection('passkey_users_testing', static fn () => $owners->transaction(
            static fn () => DB::usingConnection('testing', $user->delete(...)),
        ));

        $this->assertNull($passkey->fresh());
    }

    /**
     * Create a passkey for the given user.
     */
    private function createPasskeyForUser(PasskeyUser $user, string $credentialId): Passkey
    {
        /** @var Passkey $passkey */
        return $user->passkeys()->create([
            'name' => 'Laptop',
            'credential_id' => $credentialId,
            'credential' => ['id' => $credentialId],
        ]);
    }

    /**
     * Create the soft-deleting users fixture table.
     */
    private function createSoftDeletingUsersTable(): void
    {
        Schema::create('soft_deleting_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->softDeletes();
            $table->timestamps();
        });
    }
}

class MinimalUser extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;

    protected ?string $table = 'minimal_users';

    protected array $guarded = [];
}

class BareUser extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;

    protected ?string $table = 'bare_users';

    protected array $guarded = [];
}

class AdminUser extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;

    protected ?string $table = 'admin_users';

    protected array $guarded = [];
}

class SameTableUser extends User
{
    protected ?string $table = 'users';
}

class SoftDeletingPasskeyUser extends Authenticatable implements PasskeyUser
{
    use PasskeyAuthenticatable;
    use SoftDeletes;

    protected ?string $table = 'soft_deleting_users';

    protected array $guarded = [];
}
