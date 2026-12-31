<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope;

use Hypervel\Contracts\Cache\Factory as CacheFactoryContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Queue\Queue;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\Http\Middleware\Authorize;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Storage\EntryModel;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionProperty;

use function dirname;
use function Hypervel\Testbench\load_migration_paths;

#[WithMigration]
abstract class FeatureTestCase extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /** @return list<string> */
    protected function entryTags(string $uuid): array
    {
        return DB::table('telescope_entries_tags')
            ->where('entry_uuid', $uuid)
            ->pluck('tag')
            ->all();
    }

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            TelescopeServiceProvider::class,
        ];
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'database.default' => 'testing',
            'telescope.storage.database.connection' => 'testing',
            'telescope.path' => 'telescope',
            'telescope.middleware' => [
                Authorize::class,
            ],
            // Tests read the DB right after store(), so Telescope must write immediately.
            'telescope.defer' => false,
            'cache.default' => 'array',
            'cache.stores.array' => [
                'driver' => 'array',
                'serialize' => false,
                'events' => true,
            ],
        ]);

        // Load Telescope's own migrations alongside the testbench defaults.
        load_migration_paths($app, dirname(__DIR__, 2) . '/src/telescope/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $cache = $this->app->make(CacheFactoryContract::class);
        $cache->store()->put('telescope:dump-watcher', true, ttl: null);
        $this->app->instance('env', 'production');

        // Clear any entries recorded during bootstrap (e.g. migrations).
        Telescope::flushEntries();
        Telescope::$afterStoringHooks = [];
        EntryModel::truncate();

        // Recording is coroutine-local. Tests start it here because they do not fire RequestReceived.
        Telescope::startRecording($cache);
    }

    protected function tearDown(): void
    {
        Telescope::flushEntries();
        Telescope::$afterStoringHooks = [];

        Queue::createPayloadUsing(null);

        parent::tearDown();
    }

    protected function loadTelescopeEntries(): EloquentCollection
    {
        $this->terminateTelescope();

        return EntryModel::all();
    }

    /**
     * Create a recording store that captures stored batches.
     *
     * @param list<list<array{message: string, batch_id: null|string}>> $storedBatches
     */
    protected function fakeRecordingStore(array &$storedBatches): EntriesRepository
    {
        $store = Double::for(EntriesRepository::class)->strict();
        $store->expects('store')
            ->times(2)
            ->resolves(function (Collection $entries) use (&$storedBatches): void {
                $storedBatches[] = $entries->map(fn (IncomingEntry $entry): array => [
                    'message' => $entry->content['message'],
                    'batch_id' => $entry->batchId,
                ])->all();
            });
        $store->expects('update')
            ->times(2)
            ->returns(Collection::make());

        (new ReflectionProperty(Telescope::class, 'store'))->setValue($store);

        return $store;
    }

    public function terminateTelescope(): void
    {
        Telescope::store(
            $this->app->make(EntriesRepository::class)
        );
    }
}
