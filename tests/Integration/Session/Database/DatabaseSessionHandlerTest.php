<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Session\Database;

use Closure;
use Hypervel\Auth\AuthManager;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Session\DatabaseSessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_chunk;
use function array_find;
use function base64_decode;
use function base64_encode;
use function in_array;
use function json_decode;
use function json_encode;
use function serialize;
use function spl_object_id;
use function strtolower;
use function time;
use function unserialize;

#[WithMigration('session')]
class DatabaseSessionHandlerTest extends DatabaseTestCase
{
    use VerifiesDoubles;

    protected const string CURRENT_SESSION_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testBasicReadWriteFunctionality(): void
    {
        RequestContext::set(Request::create('/', 'GET', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'Test/1.0',
        ]));

        $resolver = $this->app->make('db');
        $connection = $this->app->make('db')->connection();
        $handler = new DatabaseSessionHandler($resolver, null, 'sessions', 1);
        $handler->setContainer($this->app);

        // read non-existing session id:
        $this->assertSame('', $handler->read('invalid_session_id'));

        // open and close:
        $this->assertTrue($handler->open('', ''));
        $this->assertTrue($handler->close());

        // write and read:
        $this->assertTrue($handler->write('valid_session_id_2425', json_encode(['foo' => 'bar'])));
        $this->assertSame(['foo' => 'bar'], json_decode($handler->read('valid_session_id_2425'), true));
        $this->assertSame(1, $connection->table('sessions')->count());

        $session = $connection->table('sessions')->first();
        $this->assertNotNull($session->user_agent);
        $this->assertNotNull($session->ip_address);

        // re-write and read:
        $this->assertTrue($handler->write('valid_session_id_2425', json_encode(['over' => 'ride'])));
        $this->assertSame(['over' => 'ride'], json_decode($handler->read('valid_session_id_2425'), true));
        $this->assertSame(1, $connection->table('sessions')->count());

        // handler object writes only one session id:
        $this->assertTrue($handler->write('other_id', 'data'));
        $this->assertSame(1, $connection->table('sessions')->count());

        $handler->setExists(false);
        $this->assertTrue($handler->write('other_id', 'data'));
        $this->assertSame(2, $connection->table('sessions')->count());

        // read expired:
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));
        $this->assertSame('', $handler->read('valid_session_id_2425'));

        // rewriting an expired session-id, makes it live:
        $this->assertTrue($handler->write('valid_session_id_2425', json_encode(['come' => 'alive'])));
        $this->assertSame(['come' => 'alive'], json_decode($handler->read('valid_session_id_2425'), true));
    }

    public function testGarbageCollector(): void
    {
        $resolver = $this->app->make('db');
        $connection = $this->app->make('db')->connection();

        $handler = new DatabaseSessionHandler($resolver, null, 'sessions', 1, $this->app);
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());
        $handler->write('simple_id_1', 'abcd');
        $this->assertSame(0, $handler->gc(1));

        CarbonImmutable::setTestNow($now = $now->addSeconds(2));

        $handler = new DatabaseSessionHandler($resolver, null, 'sessions', 1, $this->app);
        $handler->write('simple_id_2', 'abcd');
        $expired = [];
        for ($i = 0; $i < 1000; ++$i) {
            $expired[] = ['id' => "expired-{$i}", 'payload' => '', 'last_activity' => $now->getTimestamp() - 10];
        }
        foreach (array_chunk($expired, 200) as $rows) {
            $connection->table('sessions')->insert($rows);
        }

        $this->assertSame(1001, $handler->gc(2));
        $this->assertSame(1, $connection->table('sessions')->count());

        CarbonImmutable::setTestNow($now->addSeconds(2));

        $this->assertSame(1, $handler->gc(1));
        $this->assertSame(0, $connection->table('sessions')->count());
    }

    #[RequiresDatabase('sqlite')]
    public function testGarbageCollectorUsesTheSessionIdOnATableWithoutRowid(): void
    {
        DB::statement('create table keyed_sessions (id text primary key, last_activity integer, payload text) without rowid');
        DB::statement("with recursive ids(i) as (values(1) union all select i + 1 from ids where i < 1001) insert into keyed_sessions select i, 0, 'old' from ids");
        DB::table('keyed_sessions')->insert(['id' => 'live', 'last_activity' => time(), 'payload' => 'current']);

        $handler = new DatabaseSessionHandler($this->app->make('db'), null, 'keyed_sessions', 1, $this->app);
        $this->assertSame(1001, $handler->gc(60));
        $this->assertSame(['live'], DB::table('keyed_sessions')->pluck('id')->all());
    }

    public function testDestroy(): void
    {
        $resolver = $this->app->make('db');
        $connection = $this->app->make('db')->connection();
        $handler1 = new DatabaseSessionHandler($resolver, null, 'sessions', 1, $this->app);
        $handler2 = clone $handler1;

        $handler1->write('id_1', 'some data');
        $handler2->write('id_2', 'some data');

        // destroy invalid session-id:
        $this->assertTrue($handler1->destroy('invalid_session_id'));
        // nothing deleted:
        $this->assertSame(2, $connection->table('sessions')->count());

        // destroy valid session-id:
        $this->assertTrue($handler2->destroy('id_1'));
        // only one row is deleted:
        $this->assertSame(1, $connection->table('sessions')->where('id', 'id_2')->count());
    }

    public function testItCanWorkWithoutContainer(): void
    {
        $resolver = $this->app->make('db');
        $connection = $this->app->make('db')->connection();
        $handler = new DatabaseSessionHandler($resolver, null, 'sessions', 1);

        // write and read:
        $this->assertTrue($handler->write('session_id', 'some data'));
        $this->assertSame('some data', $handler->read('session_id'));
        $this->assertSame(1, $connection->table('sessions')->count());

        $session = $connection->table('sessions')->first();
        $this->assertNull($session->user_agent);
        $this->assertNull($session->ip_address);
        $this->assertNull($session->user_id);
    }

    public function testKnownMissingWriteDoesNotRepeatTheExistenceQuery(): void
    {
        $resolver = $this->app->make('db');
        $handler = new TrackingDatabaseSessionHandler($resolver, null, 'sessions', 120);

        $this->assertSame('', $handler->read(self::CURRENT_SESSION_ID));

        $queries = $this->recordQueries(
            fn () => $this->assertTrue($handler->write(self::CURRENT_SESSION_ID, 'new data')),
        );

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('insert', strtolower($queries[0]->sql));
        $this->assertSame(1, $handler->readCount);
        $this->assertSame(1, $handler->insertCount);
        $this->assertSame(0, $handler->updateCount);
    }

    public function testConcurrentInsertFallbackStoresTheCurrentPayloadAndClearsItsOwner(): void
    {
        $resolver = $this->app->make('db');
        $connection = $resolver->connection();
        $handler = new TrackingDatabaseSessionHandler($resolver, null, 'sessions', 120);

        $this->assertSame('', $handler->read(self::CURRENT_SESSION_ID));

        $handler->beforeInsert = function () use ($connection): void {
            $connection->table('sessions')->insert([
                'id' => self::CURRENT_SESSION_ID,
                'user_id' => 'concurrent-owner',
                'payload' => base64_encode('concurrent payload'),
                'last_activity' => CarbonImmutable::now()->getTimestamp(),
            ]);
        };

        $this->assertTrue($handler->write(self::CURRENT_SESSION_ID, 'current payload'));

        $session = $connection->table('sessions')->where('id', self::CURRENT_SESSION_ID)->first();

        $this->assertNull($session->user_id);
        $this->assertSame('current payload', base64_decode($session->payload));
        $this->assertSame(1, $handler->readCount);
        $this->assertSame(1, $handler->insertCount);
        $this->assertSame(1, $handler->updateCount);
        $this->assertArrayNotHasKey('id', $handler->updatePayloads[0]);
    }

    public function testNonUniqueInsertFailurePropagates(): void
    {
        Schema::create('invalid_sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('user_id')->nullable();
            $table->string('required_value');
            $table->longText('payload');
            $table->integer('last_activity');
        });

        try {
            $handler = new TrackingDatabaseSessionHandler(
                $this->app->make('db'),
                null,
                'invalid_sessions',
                120,
            );
            $handler->setExists(false);

            try {
                $handler->write(self::CURRENT_SESSION_ID, 'data');

                $this->fail('Expected the invalid insert to fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('required_value', $exception->getMessage());
            }

            $this->assertSame(1, $handler->insertCount);
            $this->assertSame(0, $handler->updateCount);
            $this->assertSame(0, DB::table('invalid_sessions')->count());
        } finally {
            Schema::dropIfExists('invalid_sessions');
        }
    }

    #[DataProvider('userIdentifiers')]
    public function testSelectedGuardIdentifierIsStoredAsANullableString(int|string|null $userId, ?string $expected): void
    {
        $this->useGuardIdentity($userId);
        $handler = $this->handler();

        $this->assertTrue($handler->write(self::CURRENT_SESSION_ID, 'payload'));
        $this->assertSame(
            $expected,
            DB::table('sessions')->where('id', self::CURRENT_SESSION_ID)->soleValue('user_id'),
        );
    }

    /**
     * Provide supported user identifiers and their stored values.
     */
    public static function userIdentifiers(): array
    {
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $ulid = '01J5X7M8N9P0Q1R2S3T4V5W6X7';

        return [
            'guest' => [null, null],
            'integer' => [42, '42'],
            'numeric string' => ['42', '42'],
            'integer zero' => [0, '0'],
            'string zero' => ['0', '0'],
            'UUID' => [$uuid, $uuid],
            'ULID' => [$ulid, $ulid],
        ];
    }

    public function testEmptyUserIdentifierIsRejected(): void
    {
        $this->useGuardIdentity('');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The user identifier may not be empty.');

        $this->handler()->write(self::CURRENT_SESSION_ID, 'payload');
    }

    public function testUnresolvedLiveWritePreservesItsUserId(): void
    {
        $this->insertSession(
            self::CURRENT_SESSION_ID,
            'user-1',
            'authenticated payload',
            CarbonImmutable::now()->getTimestamp(),
        );
        $handler = $this->handler(withContainer: false);

        $this->assertSame('authenticated payload', $handler->read(self::CURRENT_SESSION_ID));
        $this->assertTrue($handler->write(self::CURRENT_SESSION_ID, 'updated payload'));

        $this->assertSame(
            'user-1',
            DB::table('sessions')->where('id', self::CURRENT_SESSION_ID)->value('user_id'),
        );
    }

    public function testUnresolvedExpiredWriteClearsItsOldOwnerAtTheExactBoundary(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(10_000));
        $this->insertSession(
            self::CURRENT_SESSION_ID,
            'user-1',
            'authenticated payload',
            10_000 - 120 * 60,
        );
        $handler = $this->handler(withContainer: false);

        $this->assertSame('', $handler->read(self::CURRENT_SESSION_ID));
        $this->assertTrue($handler->write(self::CURRENT_SESSION_ID, 'replacement payload'));

        $session = DB::table('sessions')->where('id', self::CURRENT_SESSION_ID)->first();

        $this->assertNull($session->user_id);
        $this->assertSame('replacement payload', base64_decode($session->payload));
    }

    public function testUnownedWriteClearsItsOwnerWithoutResolvingTheGuard(): void
    {
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('guard')->never();
        $this->app->instance('auth', $auth);

        $this->insertSession(
            self::CURRENT_SESSION_ID,
            'user-1',
            'authenticated payload',
            CarbonImmutable::now()->getTimestamp(),
        );
        $handler = $this->handler();
        $handler->read(self::CURRENT_SESSION_ID);

        CoroutineContext::set(Store::UNOWNED_CONTEXT_KEY_PREFIX . self::CURRENT_SESSION_ID, true);

        $this->assertTrue($handler->write(self::CURRENT_SESSION_ID, 'replacement payload'));
        $this->assertNull(
            DB::table('sessions')->where('id', self::CURRENT_SESSION_ID)->value('user_id'),
        );
    }

    public function testProviderlessAuthenticatedGuardReplacesThePreviousUserId(): void
    {
        $this->useGuardIdentity('custom-user', null);
        $this->insertSession(
            self::CURRENT_SESSION_ID,
            'user-1',
            'authenticated payload',
            CarbonImmutable::now()->getTimestamp(),
        );
        $handler = $this->handler();

        $this->assertSame('authenticated payload', $handler->read(self::CURRENT_SESSION_ID));
        $this->assertTrue($handler->write(self::CURRENT_SESSION_ID, 'providerless payload'));

        $session = DB::table('sessions')->where('id', self::CURRENT_SESSION_ID)->first();

        $this->assertSame('custom-user', $session->user_id);
        $this->assertSame('providerless payload', base64_decode($session->payload));
    }

    public function testStoreInvalidationCannotPersistAnOwnedReplacement(): void
    {
        $this->useGuardIdentity('user-1');

        $handler = $this->handler();
        $store = new Store('name', $handler, self::CURRENT_SESSION_ID);
        $store->start();
        $store->put('login_web', 'user-1');
        $store->save();

        $this->assertSame(
            'user-1',
            DB::table('sessions')->where('id', self::CURRENT_SESSION_ID)->value('user_id'),
        );

        $this->assertTrue($store->invalidate());
        $replacementSessionId = $store->getId();
        $store->save();
        $store->save();

        $this->assertFalse(DB::table('sessions')->where('id', self::CURRENT_SESSION_ID)->exists());
        $this->assertNull(DB::table('sessions')->where('id', $replacementSessionId)->value('user_id'));
        $payload = unserialize(base64_decode(
            DB::table('sessions')->where('id', $replacementSessionId)->value('payload'),
        ));

        $this->assertArrayNotHasKey('login_web', $payload);
    }

    public function testFailedReplacementWriteRetryRemainsUnowned(): void
    {
        $guard = Double::for(Guard::class)->strict();
        $guard->expects('id')->never();
        $this->useGuard($guard);

        $this->insertSession(
            self::CURRENT_SESSION_ID,
            'user-1',
            serialize(['login_web' => 'user-1']),
            CarbonImmutable::now()->getTimestamp(),
        );
        $handler = new FailingOnceDatabaseSessionHandler(
            $this->app->make('db'),
            null,
            'sessions',
            120,
            $this->app,
        );
        $store = new Store('name', $handler, self::CURRENT_SESSION_ID);
        $store->start();
        $store->invalidate();
        $replacementSessionId = $store->getId();
        $handler->failNextInsert = true;

        try {
            $store->save();

            $this->fail('Expected the first replacement write to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to persist replacement session.', $exception->getMessage());
        }

        $this->assertFalse(DB::table('sessions')->where('id', $replacementSessionId)->exists());

        $store->save();

        $session = DB::table('sessions')->where('id', $replacementSessionId)->first();

        $this->assertNull($session->user_id);
    }

    public function testSessionSchemaUsesStringUserIdentifiers(): void
    {
        $this->assertSame('varchar', Schema::getColumnType('sessions', 'user_id'));
    }

    #[RequiresDatabase('pgsql')]
    public function testSessionSchemaUsesTheNativeIpAddressType(): void
    {
        $this->assertSame('inet', Schema::getColumnType('sessions', 'ip_address'));
    }

    public function testUserIndexUsesAvailableSparseIndexSupport(): void
    {
        $index = array_find(
            Schema::getIndexes('sessions'),
            static fn (array $index): bool => $index['name'] === 'sessions_user_id_index',
        );

        $this->assertNotNull($index);
        $this->assertSame(['user_id'], $index['columns']);
        $this->assertSame(
            in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true),
            $index['partial'],
        );
    }

    public function testDirectWriteUpdatesAnExistingSessionWithoutAttemptingDuplicateInsert(): void
    {
        $resolver = $this->app->make('db');
        $connection = $resolver->connection();
        $connection->table('sessions')->insert([
            'id' => 'existing-session',
            'payload' => base64_encode('old data'),
            'last_activity' => time(),
        ]);
        $handler = new TrackingDatabaseSessionHandler($resolver, null, 'sessions', 120);

        $queries = $this->recordQueries(
            fn () => $this->assertTrue($handler->write('existing-session', 'new data')),
        );

        $this->assertCount(2, $queries);
        $this->assertStringContainsString('select', strtolower($queries[0]->sql));
        $this->assertStringContainsString('update', strtolower($queries[1]->sql));
        $this->assertSame(1, $handler->readCount);
        $this->assertSame(0, $handler->insertCount);
        $this->assertSame(1, $handler->updateCount);
        $this->assertSame('new data', $handler->read('existing-session'));
    }

    public function testConstructionClearsStaleObjectSpecificExistenceState(): void
    {
        $resolver = $this->app->make('db');
        $handler = new class($resolver) extends TrackingDatabaseSessionHandler {
            public function __construct(ConnectionResolverInterface $resolver)
            {
                CoroutineContext::set(
                    self::DATABASE_EXISTS_CONTEXT_KEY_PREFIX . spl_object_id($this),
                    true
                );
                CoroutineContext::set(
                    self::DATABASE_EXPIRED_CONTEXT_KEY_PREFIX . spl_object_id($this),
                    true
                );

                parent::__construct($resolver, null, 'sessions', 120);
            }
        };

        $this->assertFalse($handler->getExists());
        $this->assertFalse($handler->existenceIsKnown());
        $this->assertFalse($handler->expiredForTesting());
        $this->assertTrue($handler->write('new-session', 'new data'));
        $this->assertSame(1, $handler->readCount);
        $this->assertSame(1, $handler->insertCount);
        $this->assertSame(0, $handler->updateCount);
        $this->assertSame('new data', $handler->read('new-session'));
    }

    public function testCloningClearsStaleObjectSpecificExistenceStateWithoutChangingSource(): void
    {
        $resolver = $this->app->make('db');
        $source = new class($resolver) extends TrackingDatabaseSessionHandler {
            public function __construct(ConnectionResolverInterface $resolver)
            {
                parent::__construct($resolver, null, 'sessions', 120);
            }

            public function __clone(): void
            {
                CoroutineContext::set(
                    self::DATABASE_EXISTS_CONTEXT_KEY_PREFIX . spl_object_id($this),
                    true
                );
                CoroutineContext::set(
                    self::DATABASE_EXPIRED_CONTEXT_KEY_PREFIX . spl_object_id($this),
                    true
                );

                parent::__clone();
            }
        };
        $source->setExists(true);
        $source->setExpiredForTesting(true);

        $clone = clone $source;

        $this->assertTrue($source->getExists());
        $this->assertTrue($source->expiredForTesting());
        $this->assertFalse($clone->getExists());
        $this->assertFalse($clone->existenceIsKnown());
        $this->assertFalse($clone->expiredForTesting());
        $this->assertTrue($clone->write('cloned-session', 'cloned data'));
        $this->assertSame(1, $clone->readCount);
        $this->assertSame(1, $clone->insertCount);
        $this->assertSame(0, $clone->updateCount);
        $this->assertSame('cloned data', $clone->read('cloned-session'));
        $this->assertTrue($source->getExists());
        $this->assertTrue($source->expiredForTesting());
    }

    protected function handler(bool $withContainer = true): DatabaseSessionHandler
    {
        return new DatabaseSessionHandler(
            $this->app->make('db'),
            null,
            'sessions',
            120,
            $withContainer ? $this->app : null,
        );
    }

    protected function insertSession(
        string $sessionId,
        ?string $userId,
        string $payload,
        int $lastActivity,
    ): void {
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $userId,
            'payload' => base64_encode($payload),
            'last_activity' => $lastActivity,
        ]);
    }

    protected function useGuardIdentity(int|string|null $userId, ?string $authProvider = 'users'): void
    {
        $guard = Double::for(Guard::class)->strict();
        $guard->allows('id')->returns($userId);

        $this->useGuard($guard, $authProvider);
    }

    protected function useGuard(Guard $guard, ?string $authProvider = 'users'): void
    {
        $guardConfig = ['driver' => 'custom'];

        if ($authProvider !== null) {
            $guardConfig['provider'] = $authProvider;
        }

        config(['auth.guards.selected' => $guardConfig]);

        $auth = new AuthManager($this->app);
        $auth->extend('custom', static fn () => $guard);
        $auth->shouldUse('selected');
        $this->app->instance('auth', $auth);
    }

    /** @return list<QueryExecuted> */
    protected function recordQueries(Closure $callback): array
    {
        $queries = [];
        $recording = true;

        DB::listen(static function (QueryExecuted $event) use (&$queries, &$recording): void {
            if ($recording) {
                $queries[] = $event;
            }
        });

        try {
            $callback();
        } finally {
            $recording = false;
        }

        return $queries;
    }
}

class TrackingDatabaseSessionHandler extends DatabaseSessionHandler
{
    public int $readCount = 0;

    public int $insertCount = 0;

    public int $updateCount = 0;

    public ?Closure $beforeInsert = null;

    /** @var list<array<string, mixed>> */
    public array $updatePayloads = [];

    public function read(string $sessionId): false|string
    {
        ++$this->readCount;

        return parent::read($sessionId);
    }

    protected function performInsert(string $sessionId, array $payload): bool
    {
        if ($this->beforeInsert !== null) {
            $beforeInsert = $this->beforeInsert;
            $this->beforeInsert = null;
            $beforeInsert();
        }

        ++$this->insertCount;

        return parent::performInsert($sessionId, $payload);
    }

    protected function performUpdate(string $sessionId, array $payload): int
    {
        ++$this->updateCount;
        $this->updatePayloads[] = $payload;

        return parent::performUpdate($sessionId, $payload);
    }

    public function existenceIsKnown(): bool
    {
        return $this->existenceState() !== null;
    }

    public function expiredForTesting(): bool
    {
        return $this->getExpired();
    }

    public function setExpiredForTesting(bool $expired): void
    {
        $this->setExpired($expired);
    }
}

class FailingOnceDatabaseSessionHandler extends DatabaseSessionHandler
{
    public bool $failNextInsert = false;

    protected function performInsert(string $sessionId, array $payload): bool
    {
        if ($this->failNextInsert) {
            $this->failNextInsert = false;

            throw new RuntimeException('Unable to persist replacement session.');
        }

        return parent::performInsert($sessionId, $payload);
    }
}
