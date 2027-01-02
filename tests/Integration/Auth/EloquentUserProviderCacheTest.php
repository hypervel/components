<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Auth\EloquentUserProviderCacheTest;

use __PHP_Incomplete_Class;
use Closure;
use Error;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\FileStore;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\User;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_filter;
use function count;
use function is_array;
use function str_contains;
use function str_starts_with;
use function strtolower;

#[WithMigration]
class EloquentUserProviderCacheTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    protected const string DEFAULT_KEY_PREFIX = EloquentUserProvider::DEFAULT_CACHE_PREFIX;

    protected CacheManager&DoubleInterface $cacheManager;

    protected ModelCacheCoordinator&DoubleInterface $cacheCoordinator;

    protected function tearDown(): void
    {
        try {
            $this->app->make('files')->deleteDirectory($this->app->storagePath('framework/cache/data/auth'));
        } finally {
            parent::tearDown();
        }
    }

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            AuthCacheTestServiceProvider::class,
        ];
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $configuredClasses = $config->get('cache.testing_serializable_classes');

        $config->set([
            'cache.default' => 'auth-file',
            'cache.serializable_classes' => is_array($configuredClasses)
                ? $configuredClasses
                : false,
            'cache.stores.auth-file' => [
                'driver' => 'file',
                'path' => $app->storagePath('framework/cache/data/auth'),
            ],
            'database.connections.auth_secondary' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
        ]);
    }

    protected function enableConfiguredProviders(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'auth.providers.users' => [
                'driver' => 'eloquent',
                'model' => User::class,
                'cache' => [
                    'enabled' => true,
                    'store' => 'auth-file',
                ],
            ],
            'auth.providers.admins' => [
                'driver' => 'eloquent',
                'model' => User::class,
                'cache' => ['enabled' => true, 'store' => 'auth-file', 'prefix' => 'admins'],
            ],
            'auth.providers.relationship_users' => [
                'driver' => 'eloquent',
                'model' => AuthCacheUser::class,
                'cache' => [
                    'enabled' => true,
                    'store' => 'auth-file',
                ],
            ],
        ]);
    }

    protected function allowConfiguredSerializableClass(ApplicationContract $app): void
    {
        $app->make('config')->set(
            'cache.testing_serializable_classes',
            [AuthConfiguredSerializableClass::class],
        );
    }

    protected function allowApplicationRelationClasses(ApplicationContract $app): void
    {
        $app->make('config')->set('cache.testing_allow_relation_classes', true);
    }

    protected function afterRefreshingDatabase(): void
    {
        User::forceCreate([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => bcrypt('secret'),
        ]);
    }

    // ------------------------------------------------------------------
    // Cache invalidation — model events
    // ------------------------------------------------------------------

    #[DefineEnvironment('enableConfiguredProviders')]
    public function testCounterWriteInvalidatesCachedUserBeforeUpdatedListenersRun(): void
    {
        DB::statement('ALTER TABLE users ADD COLUMN points INTEGER NOT NULL DEFAULT 0');
        $user = User::query()->firstOrFail();
        $provider = $this->app->make('auth')->createUserProvider('users');
        $this->assertSame(0, $provider->retrieveById($user->id)->points);
        $observedName = null;
        User::updated(static function (User $updated) use ($provider, &$observedName): void {
            $observedName = $provider->retrieveById($updated->id)->name;
        });

        $user->increment('points', 1, ['name' => 'Updated']);

        $this->assertSame('Updated', $observedName);
    }

    #[DefineEnvironment('enableConfiguredProviders')]
    public function testConfiguredProvidersInvalidateBeforeTheFirstGuardLookup(): void
    {
        $cache = $this->app->make(CacheManager::class)->store('auth-file');
        $user = User::query()->firstOrFail();
        $key = $this->buildKey($user->getKey());
        $adminKey = 'admins:' . User::class . ':' . $user->getKey();
        $cache->put($key, $user, 300);
        $cache->put($adminKey, $user, 300);

        DB::beginTransaction();
        $user->name = 'Rolled back';
        $user->save();
        DB::rollBack();
        $this->assertTrue($cache->has($key));
        $this->assertTrue($cache->has($adminKey));

        DB::transaction(function () use ($cache, $user, $key): void {
            $user->name = 'Committed';
            $user->save();
            $this->assertTrue($cache->has($key));
        });
        $this->assertFalse($cache->has($key));
        $this->assertFalse($cache->has($adminKey));

        $cache->put($key, $user, 300);
        $user->delete();
        $this->assertFalse($cache->has($key));

        $this->app->make(ModelCacheCoordinator::class)->fill($cache, fn () => new User, $key, 300, fn () => null);
        $this->assertTrue($cache->has($key));
        User::forceCreate($user->getAttributes());
        $this->assertFalse($cache->has($key));
    }

    #[DefineEnvironment('enableConfiguredProviders')]
    #[TestWith(['id', false])]
    #[TestWith(['email', false])]
    #[TestWith(['email', true])]
    public function testCachedUserIdentityMustBeLoadedAndStable(string $field, bool $missing): void
    {
        EloquentUserProvider::resolveUserCacheKeyUsing(
            static fn (mixed $id): string => (string) $id,
            scopeFields: [User::class => ['email']],
        );
        $stale = User::query()->firstOrFail();
        $user = $missing ? User::query()->select('id')->firstOrFail() : User::query()->firstOrFail();
        if (! $missing) {
            $user->setAttribute($field, $field === 'id' ? 42 : 'changed@example.test');
        }
        $user->name = 'Changed';

        foreach (['save', 'delete'] as $operation) {
            try {
                $user->{$operation}();
                $this->fail('Expected an invalid cache identity to stop the write.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString("[{$field}]", $exception->getMessage());
            }
        }

        $this->assertSame($stale->getAttributes(), $stale->fresh()->getAttributes());
    }

    public function testCacheIsClearedOnUserSave(): void
    {
        $user = User::query()->first();
        $expectedKey = $this->buildKey($user->getAuthIdentifier());

        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repo), $expectedKey);

        $this->makeCachedProvider();

        $user->name = 'Updated';
        $user->save();
    }

    public function testCacheIsClearedOnUserDelete(): void
    {
        $user = User::query()->first();
        $expectedKey = $this->buildKey($user->getAuthIdentifier());

        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repo), $expectedKey);

        $this->makeCachedProvider();

        $user->delete();
    }

    public function testCacheIsClearedOnlyAfterUserSaveCommits(): void
    {
        $user = User::query()->firstOrFail();
        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')
            ->with(Argument::same($repo), $this->buildKey($user->getAuthIdentifier()));

        $this->makeCachedProvider();

        DB::transaction(function () use ($user): void {
            $user->name = 'Updated';
            $user->save();

            $this->cacheCoordinator->unused();
        });
    }

    public function testCacheIsClearedOnlyAfterUserDeleteCommits(): void
    {
        $user = User::query()->firstOrFail();
        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')
            ->with(Argument::same($repo), $this->buildKey($user->getAuthIdentifier()));

        $this->makeCachedProvider();

        DB::transaction(function () use ($user): void {
            $user->delete();

            $this->cacheCoordinator->unused();
        });
    }

    public function testCacheInvalidationIsDiscardedWhenUserSaveRollsBack(): void
    {
        $user = User::query()->firstOrFail();
        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')->never();

        $this->makeCachedProvider();

        try {
            DB::transaction(function () use ($user): void {
                $user->name = 'Updated';
                $user->save();

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // Ignore the expected rollback exception.
        }
    }

    public function testCacheInvalidationFollowsTheUserConnectionTransaction(): void
    {
        $user = User::query()->firstOrFail();
        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')
            ->with(Argument::same($repo), $this->buildKey($user->getAuthIdentifier()));
        $default = DB::connection();
        $secondary = DB::connection('auth_secondary');

        $this->makeCachedProvider();

        $default->beginTransaction();
        $secondary->beginTransaction();

        try {
            $this->fireUserEvent('saved', $user);

            $secondary->commit();
            $this->cacheCoordinator->unused();

            $default->commit();
        } finally {
            if ($secondary->transactionLevel() > 0) {
                $secondary->rollBack();
            }

            if ($default->transactionLevel() > 1) {
                $default->rollBack(1);
            }
        }
    }

    public function testCacheInvalidationRunsImmediatelyWithoutManagerOrTransaction(): void
    {
        $user = (new User)->setConnection('auth_secondary');
        $user->setRawAttributes(['id' => 1], true);
        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repo), $this->buildKey(1));
        $connection = DB::connection('auth_secondary');
        $manager = $connection->getTransactionManager();

        $this->makeCachedProvider();
        $connection->unsetTransactionManager();

        try {
            $this->fireUserEvent('saved', $user);
        } finally {
            $connection->setTransactionManager($manager);
        }
    }

    public function testCacheInvalidationFailsClosedWithoutManagerDuringTransaction(): void
    {
        $user = (new User)->setConnection('auth_secondary');
        $user->setRawAttributes(['id' => 1], true);
        $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')->never();
        $connection = DB::connection('auth_secondary');
        $manager = $connection->getTransactionManager();

        $this->makeCachedProvider();
        $connection->unsetTransactionManager();
        $connection->beginTransaction();

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIs('Transactions Manager has not been set.');

            $this->fireUserEvent('saved', $user);
        } finally {
            $connection->rollBack();
            $connection->setTransactionManager($manager);
        }
    }

    public function testCacheInvalidationCapturesTheEventKeyAndReadsDescriptorsAtCommit(): void
    {
        $user = User::query()->firstOrFail();
        $scope = 'before';
        $resolverCalls = 0;

        EloquentUserProvider::resolveUserCacheKeyUsing(function (mixed $identifier) use (&$resolverCalls, &$scope): string {
            ++$resolverCalls;

            return "{$scope}:{$identifier}";
        });

        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')
            ->with(Argument::same($repo), self::DEFAULT_KEY_PREFIX . ':' . User::class . ':before:' . $user->getAuthIdentifier());
        $this->cacheCoordinator->expects('invalidate')
            ->with(Argument::same($repo), 'admin_users:' . User::class . ':before:' . $user->getAuthIdentifier());

        $this->makeCachedProvider();

        DB::transaction(function () use (&$scope, $user): void {
            $this->fireUserEvent('saved', $user);
            $scope = 'after';

            $provider = new EloquentUserProvider($this->app->make('hash'), User::class);
            $provider->enableCache(null, prefix: 'admin_users');
        });

        $this->assertSame(1, $resolverCalls);
    }

    public function testModelEventInvalidationProvidesOnlyDeclaredScopeFields(): void
    {
        $user = User::query()->firstOrFail();
        $received = [];

        EloquentUserProvider::resolveUserCacheKeyUsing(function (
            mixed $identifier,
            string $model,
            ?array $scope,
        ) use (&$received): string {
            $received[] = [$identifier, $model, $scope];

            return 'owner:' . $scope['id'];
        }, scopeFields: [User::class => ['id']]);

        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')
            ->times(2)
            ->with(Argument::same($repo), self::DEFAULT_KEY_PREFIX . ':' . User::class . ':owner:' . $user->getKey());

        $this->makeCachedProvider();

        $user->name = 'Updated';
        $user->save();
        $user->delete();

        $this->assertCount(2, $received);

        foreach ($received as [$identifier, $model, $scope]) {
            $this->assertSame($user->getAuthIdentifier(), $identifier);
            $this->assertSame(User::class, $model);
            $this->assertSame(['id' => $user->getKey()], $scope);
        }
    }

    public function testDescriptorsDedupeOnIdenticalConfig(): void
    {
        $this->stubCache();

        $this->makeCachedProvider();
        $this->makeCachedProvider();

        $reflection = new ReflectionClass(EloquentUserProvider::class);
        $descriptors = $reflection->getStaticPropertyValue('cachedProviders');

        $this->assertArrayHasKey(User::class, $descriptors);
        $this->assertCount(1, $descriptors[User::class]);
    }

    public function testModelEventInvalidatesAllDescriptorsForSameModel(): void
    {
        // Two distinct provider configurations for the same model should
        // produce two descriptors; saving the user should clear both keys.
        $repoA = $this->stubCache('redis-a');
        $repoB = $this->stubCache('redis-b');

        $user = User::query()->first();
        $keyA = self::DEFAULT_KEY_PREFIX . ':' . User::class . ':' . $user->getAuthIdentifier();
        $keyB = 'admin_users:' . User::class . ':' . $user->getAuthIdentifier();

        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repoA), $keyA);
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repoB), $keyB);

        $providerA = new EloquentUserProvider($this->app->make('hash'), User::class);
        $providerA->enableCache('redis-a');

        $providerB = new EloquentUserProvider($this->app->make('hash'), User::class);
        $providerB->enableCache('redis-b', 300, 'admin_users');

        $user->name = 'Updated';
        $user->save();
    }

    public function testModelEventInvalidationExhaustsDescriptorsAndPreservesTheEarliestFailure(): void
    {
        $repoA = $this->stubCache('redis-a');
        $repoB = $this->stubCache('redis-b');

        $user = User::query()->firstOrFail();
        $keyA = self::DEFAULT_KEY_PREFIX . ':' . User::class . ':' . $user->getAuthIdentifier();
        $keyB = 'admin_users:' . User::class . ':' . $user->getAuthIdentifier();
        $exceptions = Exceptions::fake();
        $earliest = new RuntimeException('first store failed');
        $later = new RuntimeException('second store failed');

        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repoA), $keyA)->throws($earliest);
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repoB), $keyB)->throws($later);

        $providerA = new EloquentUserProvider($this->app->make('hash'), User::class);
        $providerA->enableCache('redis-a');

        $providerB = new EloquentUserProvider($this->app->make('hash'), User::class);
        $providerB->enableCache('redis-b', 300, 'admin_users');

        $caught = null;

        try {
            $user->name = 'Updated';
            $user->save();
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($earliest, $caught);
        $exceptions->assertReported(fn (RuntimeException $reported) => $reported === $later);
        $exceptions->assertReportedCount(1);
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup wraps cancellation')]
    public function testModelEventInvalidationStopsOnCancellationAfterAnOrdinaryFailure(bool $wrapped): void
    {
        $user = User::query()->firstOrFail();
        $exceptions = Exceptions::fake();
        $firstFailure = new RuntimeException('Store unavailable.');
        $failure = new CanceledException('Invalidation canceled.');

        if ($wrapped) {
            $failure = new RuntimeException('Invalidation cleanup failed.', previous: $failure);
        }

        foreach (['first', 'second', 'third'] as $name) {
            $repository = $this->stubCache($name);
            $expectation = $this->cacheCoordinator->expects('invalidate')
                ->with(Argument::same($repository), $this->buildKey($user->getAuthIdentifier()));

            if ($name === 'third') {
                $expectation->never();
            } else {
                $expectation->throws($name === 'first' ? $firstFailure : $failure);
            }

            (new EloquentUserProvider($this->app->make('hash'), User::class))->enableCache($name);
        }

        $caught = null;

        try {
            $user->name = 'Updated';
            $user->save();
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $exceptions->assertReported(fn (RuntimeException $reported) => $reported === $firstFailure);
    }

    public function testProvidersSharingAStoreInvalidateBothModelKeyspaces(): void
    {
        $user = User::query()->firstOrFail();
        $alternateUser = AuthCacheAlternateUser::query()->firstOrFail();
        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')
            ->with(Argument::same($repo), $this->buildKey($user->getAuthIdentifier()));
        $this->cacheCoordinator->expects('invalidate')
            ->with(Argument::same($repo), self::DEFAULT_KEY_PREFIX . ':' . AuthCacheAlternateUser::class . ':' . $alternateUser->getAuthIdentifier());

        $this->makeCachedProvider();
        (new EloquentUserProvider($this->app->make('hash'), AuthCacheAlternateUser::class))->enableCache(null);

        $user->name = 'Updated through the original model';
        $user->save();

        $alternateUser->name = 'Updated through the alternate model';
        $alternateUser->save();
    }

    public function testModelEventListenersRegisteredOnlyOnce(): void
    {
        // Two distinct providers with different configs. If the save/deleted
        // listeners were attached per-enableCache, the single save below would
        // invoke invalidate 4 times (2 listeners × 2 descriptors). We expect
        // exactly 2 invalidate calls — one listener, iterating 2 descriptors.
        $repoA = $this->stubCache('redis-a');
        $repoB = $this->stubCache('redis-b');

        $user = User::query()->first();
        $keyA = self::DEFAULT_KEY_PREFIX . ':' . User::class . ':' . $user->getAuthIdentifier();
        $keyB = 'admin_users:' . User::class . ':' . $user->getAuthIdentifier();

        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repoA), $keyA);
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repoB), $keyB);

        $providerA = new EloquentUserProvider($this->app->make('hash'), User::class);
        $providerA->enableCache('redis-a');

        $providerB = new EloquentUserProvider($this->app->make('hash'), User::class);
        $providerB->enableCache('redis-b', 300, 'admin_users');

        $user->name = 'Updated';
        $user->save();
    }

    // ------------------------------------------------------------------
    // Cache invalidation — provider writes
    // ------------------------------------------------------------------

    public function testUpdateRememberTokenClearsCache(): void
    {
        $user = User::query()->first();
        $expectedKey = $this->buildKey($user->getAuthIdentifier());

        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repo), $expectedKey);

        $provider = $this->makeCachedProvider();

        $provider->updateRememberToken($user, 'new-remember-token');
    }

    public function testRehashPasswordClearsCache(): void
    {
        $user = User::query()->first();
        $expectedKey = $this->buildKey($user->getAuthIdentifier());

        $repo = $this->stubCache();
        $this->cacheCoordinator->expects('invalidate')->with(Argument::same($repo), $expectedKey);

        $provider = $this->makeCachedProvider();

        $provider->rehashPasswordIfRequired($user, ['password' => 'newpassword'], force: true);
    }

    // ------------------------------------------------------------------
    // Dispatcher ordering
    // ------------------------------------------------------------------

    public function testEnableCacheRequiresModelEventsBeforeEnablingCaching(): void
    {
        $this->stubCache();
        Model::unsetEventDispatcher();
        $provider = new EloquentUserProvider($this->app->make('hash'), User::class);

        try {
            $provider->enableCache(null);
            $this->fail('Caching without invalidation must fail.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('database provider', $exception->getMessage());
        }

        $this->assertFalse($provider->isCacheEnabled());
        $this->assertSame([], (new ReflectionClass(EloquentUserProvider::class))->getStaticPropertyValue('cachedProviders'));
    }

    // ------------------------------------------------------------------
    // withQuery() compatibility
    // ------------------------------------------------------------------

    public function testRetrieveByIdCachesResultWithEagerLoadedRelations(): void
    {
        // A withQuery callback that runs during the DB fetch should affect
        // the first (cache-miss) retrieval. Subsequent calls hit the cache
        // and return the cached User instance without re-running the query.
        $user = User::query()->first();
        $expectedKey = $this->buildKey($user->getAuthIdentifier());

        $repo = $this->stubCache();
        $fills = 0;
        $this->cacheCoordinator->expects('fill')
            ->times(2)
            ->with(
                Argument::same($repo),
                Argument::type(Closure::class),
                $expectedKey,
                300,
                Argument::type(Closure::class),
                true,
                null,
            )
            ->resolves(function (CacheRepository $cache, Closure $source, string $key, int $ttl, Closure $read) use (&$fills, $user): Authenticatable {
                return ++$fills === 1 ? $read() : $user;
            });

        $withQueryInvocations = 0;
        $provider = new EloquentUserProvider($this->app->make('hash'), User::class);
        $provider->enableCache(null);
        $provider->withQuery(function ($builder) use (&$withQueryInvocations): void {
            ++$withQueryInvocations;
        });

        $first = $provider->retrieveById($user->getAuthIdentifier());
        $second = $provider->retrieveById($user->getAuthIdentifier());

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame(1, $withQueryInvocations, 'withQuery callback should run only on the cache-miss fetch');
    }

    #[DefineEnvironment('enableConfiguredProviders')]
    public function testAutomaticProviderClassCachesRootUserWithoutASecondQuery(): void
    {
        $provider = $this->makeRealCachedProvider();
        $user = User::query()->firstOrFail();

        DB::enableQueryLog();

        $first = $provider->retrieveById($user->getAuthIdentifier());

        $this->assertInstanceOf(User::class, $first);
        $this->assertSame(1, $this->countQueriesForTable('users'));

        DB::flushQueryLog();

        $second = $provider->retrieveById($user->getAuthIdentifier());

        $this->assertInstanceOf(User::class, $second);
        $this->assertNotSame($first, $second);
        $this->assertSame(0, $this->countQueriesForTable('users'));
    }

    #[DataProvider('cacheWarmth')]
    #[DefineEnvironment('enableConfiguredProviders')]
    public function testUserCacheFollowsTransactionWritesAndRollback(bool $warm): void
    {
        $provider = $this->makeRealCachedProvider();
        $user = User::query()->firstOrFail();
        $identifier = $user->getAuthIdentifier();
        $originalName = $user->name;
        $connection = $user->getConnection();
        $originalLevel = $connection->transactionLevel();

        if ($warm) {
            $this->assertSame($originalName, $provider->retrieveById($identifier)->name);
        }

        $connection->beginTransaction();

        try {
            $user->forceFill(['name' => 'Outer'])->save();
            $this->assertSame('Outer', $provider->retrieveById($identifier)->name);
            $connection->beginTransaction();
            $user->forceFill(['name' => 'Inner'])->save();
            $this->assertSame('Inner', $provider->retrieveById($identifier)->name);
            $connection->rollBack();
            $this->assertSame('Outer', $provider->retrieveById($identifier)->name);
        } finally {
            $connection->rollBack($originalLevel);
        }

        $this->assertSame($originalName, $provider->retrieveById($identifier)->name);
        $connection->transaction(fn (): bool => $user->forceFill(['name' => 'Committed'])->save());
        $this->assertSame('Committed', $provider->retrieveById($identifier)->name);
    }

    /**
     * Cover both an existing cache entry and an unfilled lookup.
     */
    public static function cacheWarmth(): iterable
    {
        yield 'warm' => [true];
        yield 'cold' => [false];
    }

    #[DefineEnvironment('allowConfiguredSerializableClass')]
    #[DefineEnvironment('enableConfiguredProviders')]
    public function testConfiguredClassesUnionWithAutomaticProviderClasses(): void
    {
        $store = $this->app->make(CacheManager::class)->build([
            'driver' => 'array',
            'serialize' => true,
        ]);
        $store->put('objects', [
            new User,
            new AuthConfiguredSerializableClass,
        ], 60);

        $objects = $store->get('objects');

        $this->assertInstanceOf(User::class, $objects[0]);
        $this->assertInstanceOf(AuthConfiguredSerializableClass::class, $objects[1]);
    }

    #[DefineEnvironment('enableConfiguredProviders')]
    public function testUndeclaredToOneRelationIsIncompleteAndOmittedFromArrayOutput(): void
    {
        $this->createRelationTables();
        $user = AuthCacheUser::query()->firstOrFail();
        AuthCacheProfile::forceCreate([
            'user_id' => $user->getKey(),
            'name' => 'Profile',
        ]);
        $provider = $this->makeRealCachedProvider(AuthCacheUser::class);
        $provider->withQuery(
            static fn (Builder $query): Builder => $query->with('profile'),
        );

        $first = $provider->retrieveById($user->getAuthIdentifier());
        $second = $provider->retrieveById($user->getAuthIdentifier());

        $this->assertInstanceOf(AuthCacheProfile::class, $first?->getRelation('profile'));
        $this->assertInstanceOf(AuthCacheUser::class, $second);
        $this->assertTrue($second->relationLoaded('profile'));
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $second->getRelation('profile'));

        try {
            $second->getRelation('profile')->getKey();
            $this->fail('Expected incomplete relation access to fail.');
        } catch (Error $exception) {
            $this->assertStringContainsString(AuthCacheProfile::class, $exception->getMessage());
        }

        $this->assertArrayNotHasKey('profile', $second->toArray());
    }

    #[DefineEnvironment('enableConfiguredProviders')]
    public function testUndeclaredToManyModelsRemainIncompleteInsideAutomaticCollection(): void
    {
        $this->createRelationTables();
        $user = AuthCacheUser::query()->firstOrFail();
        AuthCachePost::forceCreate([
            'user_id' => $user->getKey(),
            'title' => 'First',
        ]);
        AuthCachePost::forceCreate([
            'user_id' => $user->getKey(),
            'title' => 'Second',
        ]);
        $provider = $this->makeRealCachedProvider(AuthCacheUser::class);
        $provider->withQuery(
            static fn (Builder $query): Builder => $query->with('posts'),
        );

        $first = $provider->retrieveById($user->getAuthIdentifier());
        $second = $provider->retrieveById($user->getAuthIdentifier());

        $this->assertInstanceOf(EloquentCollection::class, $first?->getRelation('posts'));
        $this->assertInstanceOf(AuthCachePost::class, $first->getRelation('posts')->first());
        $this->assertInstanceOf(AuthCacheUser::class, $second);
        $this->assertInstanceOf(EloquentCollection::class, $second->getRelation('posts'));
        $this->assertContainsOnlyInstancesOf(
            __PHP_Incomplete_Class::class,
            $second->getRelation('posts')->all(),
        );
    }

    #[DefineEnvironment('allowApplicationRelationClasses')]
    #[DefineEnvironment('enableConfiguredProviders')]
    public function testDeclaredApplicationRelationsRoundTripCompletely(): void
    {
        $this->createRelationTables();
        $user = AuthCacheUser::query()->firstOrFail();
        AuthCacheProfile::forceCreate([
            'user_id' => $user->getKey(),
            'name' => 'Profile',
        ]);
        AuthCachePost::forceCreate([
            'user_id' => $user->getKey(),
            'title' => 'Post',
        ]);
        $provider = $this->makeRealCachedProvider(AuthCacheUser::class);
        $provider->withQuery(
            static fn (Builder $query): Builder => $query->with(['profile', 'posts']),
        );

        $provider->retrieveById($user->getAuthIdentifier());
        $cached = $provider->retrieveById($user->getAuthIdentifier());

        $this->assertInstanceOf(AuthCacheUser::class, $cached);
        $this->assertInstanceOf(AuthCacheProfile::class, $cached->getRelation('profile'));
        $this->assertInstanceOf(EloquentCollection::class, $cached->getRelation('posts'));
        $this->assertInstanceOf(AuthCachePost::class, $cached->getRelation('posts')->first());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    protected function makeCachedProvider(): EloquentUserProvider
    {
        $provider = new EloquentUserProvider($this->app->make('hash'), User::class);
        $provider->enableCache(null);

        return $provider;
    }

    protected function fireUserEvent(string $event, User $user): void
    {
        $this->app->make('events')->dispatch("eloquent.{$event}: " . User::class, $user);
    }

    /**
     * Create a provider backed by the real serializing cache manager.
     *
     * @param class-string<Authenticatable&Model> $model
     */
    protected function makeRealCachedProvider(string $model = User::class): EloquentUserProvider
    {
        $provider = new EloquentUserProvider($this->app->make('hash'), $model);
        $provider->enableCache('auth-file');

        return $provider;
    }

    /**
     * Create the relation tables used by serialization tests.
     */
    protected function createRelationTables(): void
    {
        $schema = $this->app->make('db')->connection()->getSchemaBuilder();

        $schema->create('auth_cache_profiles', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('name');
        });

        $schema->create('auth_cache_posts', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('title');
        });
    }

    /**
     * Count logged select queries for a table.
     */
    protected function countQueriesForTable(string $table): int
    {
        return count(array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_starts_with(strtolower($query['query'] ?? ''), 'select')
                && str_contains($query['query'] ?? '', $table)
        ));
    }

    protected function stubCache(?string $name = null): CacheRepository&DoubleInterface
    {
        if (! isset($this->cacheManager)) {
            $this->cacheManager = Double::for(CacheManager::class)->strict();
            $this->cacheCoordinator = Double::for(ModelCacheCoordinator::class)->strict();
            $this->app->instance('cache', $this->cacheManager);
            $this->app->instance(ModelCacheCoordinator::class, $this->cacheCoordinator);
        }

        $repo = Double::for(CacheRepository::class)->strict();
        $repo->allows('getStore')->returns(Double::for(FileStore::class)->strict());
        $this->cacheManager->allows('store')->with($name)->returns($repo);

        return $repo;
    }

    protected function buildKey(mixed $identifier): string
    {
        return self::DEFAULT_KEY_PREFIX . ':' . User::class . ':' . $identifier;
    }
}

class AuthCacheTestServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the test service provider.
     */
    public function boot(): void
    {
        $config = $this->app->make('config');

        $this->app->make(CacheManager::class)->allowSerializableClassesUsing(
            static fn (): array => $config->get('cache.testing_allow_relation_classes') === true
                ? [AuthCacheProfile::class, AuthCachePost::class]
                : [],
        );
    }
}

class AuthCacheUser extends User
{
    protected ?string $table = 'users';

    /**
     * Get the user's profile.
     */
    public function profile(): HasOne
    {
        return $this->hasOne(AuthCacheProfile::class, 'user_id');
    }

    /**
     * Get the user's posts.
     */
    public function posts(): HasMany
    {
        return $this->hasMany(AuthCachePost::class, 'user_id');
    }
}

class AuthCacheAlternateUser extends User
{
    protected ?string $table = 'users';
}

class AuthCacheProfile extends Model
{
    protected ?string $table = 'auth_cache_profiles';

    protected array $guarded = [];

    public bool $timestamps = false;
}

class AuthCachePost extends Model
{
    protected ?string $table = 'auth_cache_posts';

    protected array $guarded = [];

    public bool $timestamps = false;
}

class AuthConfiguredSerializableClass
{
}
