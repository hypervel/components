<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Contracts\Events\ShouldHandleEventsAfterCommit;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\User;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Factories\UserFactory;
use Hypervel\Tests\Queue\Fixtures\EloquentTransactionWithAfterCommitTestsJob;
use RuntimeException;

use function sha1;

/**
 * Shared test methods for transaction afterCommit behavior.
 *
 * Tests that observer callbacks with $afterCommit = true are deferred
 * until after the database transaction commits.
 */
trait EloquentTransactionWithAfterCommitTests
{
    protected function setUpEloquentTransactionWithAfterCommitTests(): void
    {
        // Note: User::unguard() uses Context which is coroutine-local.
        // We wrap creates in User::unguarded() instead.
    }

    /**
     * Create the required database tables for these tests.
     *
     * Tables are created idempotently because setUp() runs outside the
     * DatabaseTransactions wrapper. The wrapper only rolls back row data,
     * not schema changes. Without this check, subsequent tests would fail
     * with "table already exists".
     *
     * This doesn't affect test correctness - we're testing afterCommit
     * callback behavior on transactions, not schema operations.
     */
    protected function createTransactionTestTables(): void
    {
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password');
                $table->string('remember_token', 100)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('password_reset_tokens')) {
            Schema::create('password_reset_tokens', function (Blueprint $table) {
                $table->string('email')->primary();
                $table->string('token');
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function testObserverIsCalledOnTestsWithAfterCommit(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsUserObserver::resetting());

        $user1 = User::unguarded(fn () => User::create(UserFactory::new()->raw()));

        $this->assertTrue($user1->exists);
        $this->assertEquals(1, $observer::$calledTimes, 'Failed to assert the observer was called once.');
    }

    public function testObserverCalledWithAfterCommitWhenInsideTransaction(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsUserObserver::resetting());

        $user1 = DB::transaction(fn () => User::unguarded(fn () => User::create(UserFactory::new()->raw())));

        $this->assertTrue($user1->exists);
        $this->assertEquals(1, $observer::$calledTimes, 'Failed to assert the observer was called once.');
    }

    public function testObserverCalledWithAfterCommitWhenInsideTransactionWithDispatchSync(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsUserObserverUsingDispatchSync::resetting());

        $user1 = DB::transaction(fn () => User::unguarded(fn () => User::create(UserFactory::new()->raw())));

        $this->assertTrue($user1->exists);
        $this->assertEquals(1, $observer::$calledTimes, 'Failed to assert the observer was called once.');

        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user1->email,
            'token' => sha1($user1->email),
        ]);
    }

    public function testObserverIsCalledOnTestsWithAfterCommitWhenUsingSavepoint(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsUserObserver::resetting());

        $user1 = User::unguarded(fn () => User::createOrFirst(UserFactory::new()->raw()));

        $this->assertTrue($user1->exists);
        $this->assertEquals(1, $observer::$calledTimes, 'Failed to assert the observer was called once.');
    }

    public function testObserverIsCalledOnTestsWithAfterCommitWhenUsingSavepointAndInsideTransaction(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsUserObserver::resetting());

        $user1 = DB::transaction(fn () => User::unguarded(fn () => User::createOrFirst(UserFactory::new()->raw())));

        $this->assertTrue($user1->exists);
        $this->assertEquals(1, $observer::$calledTimes, 'Failed to assert the observer was called once.');
    }

    public function testObserverIsCalledEvenWhenDeeplyNestingTransactions(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsUserObserver::resetting());

        $user1 = DB::transaction(function () use ($observer) {
            return tap(DB::transaction(function () use ($observer) {
                return tap(DB::transaction(function () use ($observer) {
                    return tap(User::unguarded(fn () => User::createOrFirst(UserFactory::new()->raw())), function () use ($observer) {
                        $this->assertEquals(0, $observer::$calledTimes, 'Should not have been called');
                    });
                }), function () use ($observer) {
                    $this->assertEquals(0, $observer::$calledTimes, 'Should not have been called');
                });
            }), function () use ($observer) {
                $this->assertEquals(0, $observer::$calledTimes, 'Should not have been called');
            });
        });

        $this->assertTrue($user1->exists);
        $this->assertEquals(1, $observer::$calledTimes, 'Failed to assert the observer was called once.');
    }

    public function testAfterCommitObserverCreatingEventFiresImmediately(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsCreatingObserver::resetting());

        DB::transaction(function () use ($observer): void {
            User::unguarded(fn () => User::create(UserFactory::new()->raw()));

            $this->assertTrue($observer::$creatingCalled, 'creating should fire immediately inside the transaction');
            $this->assertFalse($observer::$createdCalled, 'created should not fire until after commit');
        });

        $this->assertTrue($observer::$createdCalled, 'created should fire after commit');
    }

    public function testAfterCommitObserverUpdatingEventFiresImmediately(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsUpdatingObserver::resetting());

        $user = User::unguarded(fn () => User::create(UserFactory::new()->raw()));

        DB::transaction(function () use ($user, $observer): void {
            User::unguarded(fn () => $user->update(['name' => 'Updated Name']));

            $this->assertTrue($observer::$updatingCalled, 'updating should fire immediately inside the transaction');
            $this->assertFalse($observer::$updatedCalled, 'updated should not fire until after commit');
        });

        $this->assertTrue($observer::$updatedCalled, 'updated should fire after commit');
    }

    public function testAfterCommitObserverCreatingCanCancelOperation(): void
    {
        User::observe($observer = EloquentTransactionWithAfterCommitTestsCancellingObserver::resetting());

        $user = User::unguarded(fn () => new User(UserFactory::new()->raw()));
        $this->assertThrows(fn () => DB::transaction(fn () => $user->save()), RuntimeException::class, 'Creation rejected.');

        $this->assertFalse($user->exists);
        $this->assertTrue($observer::$creatingCalled, 'creating should have been called');
        $this->assertFalse($observer::$createdCalled, 'created should not fire when creating was cancelled');
    }

    public function testCreatingClassListenerRunsBeforeInsertEvenWhenEventsAreDeferred(): void
    {
        User::creating(RejectUserCreation::class);
        $user = User::unguarded(fn () => new User(UserFactory::new()->raw()));

        DB::transaction(function () use ($user): void {
            $this->assertThrows(fn () => Event::defer(fn () => $user->save()), RuntimeException::class, 'Creation rejected.');
            $this->assertFalse($user->exists);
            $this->assertFalse(User::where('email', $user->email)->exists());
        });
    }

    public function testTransactionCallbackExceptions(): void
    {
        [$firstObject, $secondObject] = [
            new EloquentTransactionWithAfterCommitTestsTestObjectForTransactions,
            new EloquentTransactionWithAfterCommitTestsTestObjectForTransactions,
        ];

        $rootTransactionLevel = DB::transactionLevel();

        // The transaction level is restored before callbacks run. A failed callback must not affect
        // that state or prevent the remaining work for the committed transaction from running.
        $this->expectException(RuntimeException::class);

        try {
            DB::transaction(function () use ($rootTransactionLevel, $firstObject, $secondObject) {
                DB::transaction(function () use ($rootTransactionLevel, $firstObject) {
                    $this->assertSame($rootTransactionLevel + 2, DB::transactionLevel());

                    DB::afterCommit(function () use ($rootTransactionLevel, $firstObject) {
                        $this->assertSame($rootTransactionLevel, DB::transactionLevel());

                        $firstObject->handle();
                    });
                });

                $this->assertSame($rootTransactionLevel + 1, DB::transactionLevel());

                DB::afterCommit(fn () => throw new RuntimeException);
                DB::afterCommit(fn () => $secondObject->handle());
            });
        } finally {
            $this->assertSame($rootTransactionLevel, DB::transactionLevel());
            $this->assertTrue($firstObject->ran);
            // Independent callbacks must still run for data that has already committed.
            $this->assertTrue($secondObject->ran);
            $this->assertEquals(1, $firstObject->runs);
        }
    }
}

class RejectUserCreation implements ShouldHandleEventsAfterCommit
{
    public function handle(User $user): void
    {
        throw new RuntimeException('Creation rejected.');
    }
}

class EloquentTransactionWithAfterCommitTestsUserObserver
{
    public static int $calledTimes = 0;

    public bool $afterCommit = true;

    public static function resetting(): static
    {
        static::$calledTimes = 0;

        return new static;
    }

    public function created(User $user): void
    {
        ++static::$calledTimes;
    }
}

class EloquentTransactionWithAfterCommitTestsUserObserverUsingDispatchSync extends EloquentTransactionWithAfterCommitTestsUserObserver
{
    public function created(User $user): void
    {
        dispatch_sync(new EloquentTransactionWithAfterCommitTestsJob($user->email));

        parent::created($user);
    }
}

class EloquentTransactionWithAfterCommitTestsTestObjectForTransactions
{
    public bool $ran = false;

    public int $runs = 0;

    public function handle(): void
    {
        $this->ran = true;
        ++$this->runs;
    }
}

class EloquentTransactionWithAfterCommitTestsCreatingObserver
{
    public static bool $creatingCalled = false;

    public static bool $createdCalled = false;

    public bool $afterCommit = true;

    public static function resetting(): static
    {
        static::$creatingCalled = false;
        static::$createdCalled = false;

        return new static;
    }

    public function creating(User $user): void
    {
        static::$creatingCalled = true;
    }

    public function created(User $user): void
    {
        static::$createdCalled = true;
    }
}

class EloquentTransactionWithAfterCommitTestsUpdatingObserver
{
    public static bool $updatingCalled = false;

    public static bool $updatedCalled = false;

    public bool $afterCommit = true;

    public static function resetting(): static
    {
        static::$updatingCalled = false;
        static::$updatedCalled = false;

        return new static;
    }

    public function updating(User $user): void
    {
        static::$updatingCalled = true;
    }

    public function updated(User $user): void
    {
        static::$updatedCalled = true;
    }
}

class EloquentTransactionWithAfterCommitTestsCancellingObserver
{
    public static bool $creatingCalled = false;

    public static bool $createdCalled = false;

    public bool $afterCommit = true;

    public static function resetting(): static
    {
        static::$creatingCalled = false;
        static::$createdCalled = false;

        return new static;
    }

    public function creating(User $user): void
    {
        static::$creatingCalled = true;

        throw new RuntimeException('Creation rejected.');
    }

    public function created(User $user): void
    {
        static::$createdCalled = true;
    }
}
