<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passkeys\Feature\Actions;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Passkeys\Actions\PruneOrphanedPasskeys;
use Hypervel\Passkeys\Passkey;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Passkeys\Fixtures\User;
use Hypervel\Tests\Passkeys\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use UnitEnum;

use function hash;

class PruneOrphanedPasskeysTest extends TestCase
{
    public function testItRemovesOrphansCreatedByMassDeletingAnOwner(): void
    {
        $user = User::create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $passkey = $this->createPasskeyForUser($user, 'credential-mass-delete');

        User::query()->whereKey($user->getKey())->delete();

        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
        ]);

        $this->assertSame([
            $user->getMorphClass() => 1,
        ], (new PruneOrphanedPasskeys)());

        $this->assertSame(0, Passkey::query()->count());
    }

    public function testItKeepsPasskeysForDistinctNumericStringOwnerIds(): void
    {
        Schema::table('passkeys', static function (Blueprint $table): void {
            $table->string('user_id')->change();
        });

        foreach (['7', '007'] as $identifier) {
            $user = StringKeyPasskeyUser::create(['name' => 'User', 'email' => $identifier]);
            $this->createPasskeyForUser($user, 'credential-' . $identifier);
        }

        $this->assertSame([], (new PruneOrphanedPasskeys)());
        $this->assertSame(2, Passkey::query()->count());
    }

    public function testDryRunCommandDoesNotDeleteOrphans(): void
    {
        $user = User::create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $passkey = $this->createPasskeyForUser($user, 'credential-dry-run');

        User::query()->whereKey($user->getKey())->delete();

        $this->artisan('passkeys:prune-orphans', ['--dry-run' => true])
            ->assertOutputContains($user->getMorphClass() . ': 1')
            ->assertOutputContains('Found 1 orphaned passkeys.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
        ]);
    }

    public function testItSkipsUnresolvedMorphAliasesWithoutDeletingPasskeys(): void
    {
        Relation::morphMap([
            'passkey-users' => User::class,
        ], false);

        $user = User::create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $passkey = $this->createPasskeyForUser($user, 'credential-mapped-user');

        Relation::morphMap([], false);

        $warnings = [];
        $result = (new PruneOrphanedPasskeys)(
            warn: static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            }
        );

        $this->assertSame([], $result);
        $this->assertSame([
            'Skipping passkeys for unresolved owner type [passkey-users]. Register the morph map before pruning.',
        ], $warnings);
        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
            'user_type' => 'passkey-users',
        ]);
    }

    public function testItDeletesOrphansForMappedOwnerAliases(): void
    {
        Relation::morphMap([
            'passkey-users' => User::class,
        ], false);

        $user = User::create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);
        $passkey = $this->createPasskeyForUser($user, 'credential-mapped-orphan');

        // Builder deletion bypasses the model hook so the passkey remains orphaned for pruning.
        User::query()->whereKey($user->getKey())->delete();

        $this->assertSame(['passkey-users' => 1], (new PruneOrphanedPasskeys)());
        $this->assertDatabaseMissing('passkeys', ['id' => $passkey->getKey()]);
    }

    #[DataProvider('unloadableOwnerClasses')]
    public function testItWarnsAndRetainsPasskeysForMissingOwnerClasses(string $missingOwnerClass): void
    {
        $passkey = $this->createPasskeyForOwnerType(
            $missingOwnerClass,
            'credential-missing-owner-class-' . hash('xxh128', $missingOwnerClass),
        );
        $warnings = [];

        $this->assertSame([], (new PruneOrphanedPasskeys)(
            warn: static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        ));

        $this->assertSame([
            "Skipping passkeys for unresolved owner type [{$missingOwnerClass}]. Register the morph map before pruning.",
        ], $warnings);
        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
        ]);
    }

    /**
     * Get missing or renamed owner classes.
     *
     * @return array<string, array{string}>
     */
    public static function unloadableOwnerClasses(): array
    {
        return [
            'missing class' => ['Hypervel\Tests\Passkeys\Fixtures\MissingPasskeyOwner'],
            'renamed class' => ['App\Models\LegacyPasskeyOwner'],
        ];
    }

    public function testItWarnsAndRetainsPasskeysForLoadableNonModelOwnerTypes(): void
    {
        $ownerType = NonModelPasskeyOwner::class;
        $passkey = $this->createPasskeyForOwnerType($ownerType, 'credential-non-model-owner');
        $warnings = [];

        $this->assertSame([], (new PruneOrphanedPasskeys)(
            warn: static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        ));

        $this->assertSame([
            "Skipping passkeys for owner type [{$ownerType}] because it does not resolve to an Eloquent model.",
        ], $warnings);
        $this->assertDatabaseHas('passkeys', ['id' => $passkey->getKey()]);
    }

    public function testCommandWarnsAndSkipsUnresolvedMorphAliases(): void
    {
        Relation::morphMap([
            'passkey-users' => User::class,
        ], false);

        $user = User::create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $passkey = $this->createPasskeyForUser($user, 'credential-mapped-command-user');

        Relation::morphMap([], false);

        $this->artisan('passkeys:prune-orphans')
            ->assertOutputContains('Skipping passkeys for unresolved owner type [passkey-users]. Register the morph map before pruning.')
            ->assertOutputContains('Pruned 0 orphaned passkeys.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
        ]);
    }

    public function testItIgnoresChunksWithNoScalarOwnerIds(): void
    {
        $passkey = new Passkey;
        $passkey->forceFill([
            'id' => 1,
            'user_id' => ['not-scalar'],
        ]);

        $action = new PruneOrphanedPasskeys;
        $method = new ReflectionMethod($action, 'orphanedPasskeyIds');

        $this->assertSame([], $method->invoke($action, new Collection([$passkey]), User::class));
    }

    public function testItIgnoresOwnerGlobalScopesWhenCheckingForOrphans(): void
    {
        $user = ScopedPasskeyUser::create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $passkey = $this->createPasskeyForUser($user, 'credential-scoped-owner');

        $this->assertSame([], (new PruneOrphanedPasskeys)());

        $this->assertDatabaseHas('passkeys', [
            'id' => $passkey->getKey(),
            'user_type' => $user->getMorphClass(),
            'user_id' => (string) $user->getKey(),
        ]);
    }

    public function testItReadsOwnersFromTheWriterToAvoidPruningLiveUsersOnLaggingReplicas(): void
    {
        config([
            'database.connections.passkeys_replica_owner' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'sticky' => false,
            ],
        ]);

        try {
            $ownerConnection = DB::connection('passkeys_replica_owner');
            $ownerConnection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, password TEXT, created_at TEXT, updated_at TEXT)');

            $liveUser = ReplicaPasskeyUser::create([
                'name' => 'Live User',
                'email' => 'live@example.com',
            ]);
            $orphanUser = ReplicaPasskeyUser::create([
                'name' => 'Deleted User',
                'email' => 'deleted@example.com',
            ]);

            $livePasskey = $this->createPasskeyForOwnerType($liveUser->getMorphClass(), 'credential-live-writer', $liveUser->getKey());
            $orphanPasskey = $this->createPasskeyForOwnerType($orphanUser->getMorphClass(), 'credential-orphan-writer', $orphanUser->getKey());
            ReplicaPasskeyUser::query()->whereKey($orphanUser->getKey())->delete();

            $staleReadPdo = new PDO('sqlite::memory:');
            $staleReadPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
            $ownerConnection->setReadPdo($staleReadPdo);

            // Prove an ordinary reader query actually hits the stale replica on this non-transacted connection.
            $this->assertFalse(ReplicaPasskeyUser::query()->whereKey($liveUser->getKey())->exists());

            $this->assertSame([$liveUser->getMorphClass() => 1], (new PruneOrphanedPasskeys)(dryRun: true));
            $this->assertSame([$liveUser->getMorphClass() => 1], (new PruneOrphanedPasskeys)());

            $this->assertDatabaseHas('passkeys', ['id' => $livePasskey->getKey()]);
            $this->assertDatabaseMissing('passkeys', ['id' => $orphanPasskey->getKey()]);
        } finally {
            DB::purge('passkeys_replica_owner');
        }
    }

    /**
     * Create a passkey for the given user.
     */
    private function createPasskeyForUser(User $user, string $credentialId): Passkey
    {
        /** @var Passkey $passkey */
        return $user->passkeys()->create([
            'name' => 'Laptop',
            'credential_id' => $credentialId,
            'credential' => ['id' => $credentialId],
        ]);
    }

    /**
     * Create a passkey for a raw owner type.
     */
    private function createPasskeyForOwnerType(string $ownerType, string $credentialId, int|string $ownerId = 1): Passkey
    {
        $passkey = new Passkey;
        $passkey->forceFill([
            'user_type' => $ownerType,
            'user_id' => $ownerId,
            'name' => 'Laptop',
            'credential_id' => $credentialId,
            'credential' => ['id' => $credentialId],
        ])->save();

        return $passkey;
    }
}

class NonModelPasskeyOwner
{
}

class StringKeyPasskeyUser extends User
{
    protected ?string $table = 'users';

    protected ?string $primaryKey = 'email';

    protected string $keyType = 'string';

    public bool $incrementing = false;
}

class ScopedPasskeyUser extends User
{
    protected ?string $table = 'users';

    /**
     * Boot the model.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('hidden', static function (Builder $query): void {
            $query->whereRaw('1 = 0');
        });
    }
}

class ReplicaPasskeyUser extends User
{
    protected UnitEnum|string|null $connection = 'passkeys_replica_owner';

    protected ?string $table = 'users';
}
