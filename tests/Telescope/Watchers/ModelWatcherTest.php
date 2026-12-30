<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Str;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\EntryUpdate;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\ModelWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Telescope\FeatureTestCase;
use RuntimeException;

#[WithConfig('telescope.watchers', [
    ModelWatcher::class => [
        'enabled' => true,
        'events' => ['eloquent.created*', 'eloquent.updated*', 'eloquent.retrieved*'],
        'hydrations' => true,
    ],
])]
class ModelWatcherTest extends FeatureTestCase
{
    public function testModelWatcherRegistersEntry(): void
    {
        UserEloquent::query()
            ->create([
                'name' => 'Telescope',
                'email' => 'telescope@hypervel.org',
                'password' => 1,
            ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::MODEL, $entry->type);
        $this->assertSame('created', $entry->content['action']);
        $this->assertSame(UserEloquent::class . ':1', $entry->content['model']);
    }

    public function testChangesRespectVisibilityAndHiddenFields(): void
    {
        $user = $this->createUser();
        $user->setVisible(['name', 'email', 'password'])->setHidden(['email']);
        $user->update(['name' => 'Ada', 'email' => 'ada@example.org', 'password' => 'private', 'remember_token' => 'private']);

        $changes = $this->loadTelescopeEntries()->last()->content['changes'];
        $this->assertSame('Ada', $changes['name']);
        foreach (['email', 'password', 'remember_token'] as $key) {
            $this->assertSame(Telescope::REDACTED_VALUE, $changes[$key]);
        }
    }

    public function testModelWatcherCanRestrictEvents(): void
    {
        $user = UserEloquent::query()
            ->create([
                'name' => 'Telescope',
                'email' => 'telescope@hypervel.org',
                'password' => 1,
            ]);

        $user->delete();

        $entries = $this->loadTelescopeEntries();
        $entry = $entries->last();

        $this->assertCount(1, $entries);
        $this->assertSame(EntryType::MODEL, $entry->type);
        $this->assertSame('created', $entry->content['action']);
        $this->assertSame(UserEloquent::class . ':1', $entry->content['model']);
    }

    public function testModelWatcherRegistersHydrationEntry(): void
    {
        Telescope::stopRecording();
        $this->createUser();
        $this->createUser();
        $this->createUser();

        Telescope::startRecording($this->app->make('cache'));
        UserEloquent::all();
        Telescope::stopRecording();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::MODEL, $entry->type);
        $this->assertSame(3, $entry->content['count']);
        $this->assertSame(UserEloquent::class, $entry->content['model']);
        $this->assertCount(1, $this->loadTelescopeEntries());
    }

    public function testActionNamesInTheModelClassDoNotRecordUnrelatedEvents(): void
    {
        $watcher = $this->app->make(ModelWatcher::class);
        $watcher->recordAction('eloquent.saving: App\retrieved\Invoice', [new UserEloquent]);
        $watcher->recordAction('eloquent.saving: App\created\Invoice', [new UserEloquent]);

        $this->assertSame([], Telescope::getEntriesQueue());
    }

    public function testForkedHydrationsHaveSeparateCountsInTheSameBatch(): void
    {
        $watcher = $this->app->make(ModelWatcher::class);
        $watcher->recordHydrations(new UserEloquent);
        $parent = $watcher->getHydration(UserEloquent::class);
        $child = null;

        $id = Coroutine::fork(static function () use ($watcher, &$child): void {
            $watcher->recordHydrations(new UserEloquent);
            $child = Telescope::getEntriesQueue()[0] ?? null;
        });
        Coroutine::join([$id]);

        $this->assertSame(1, $parent->content['count']);
        $this->assertInstanceOf(IncomingEntry::class, $child);
        $this->assertNotSame($parent, $child);
        $this->assertNotNull($child->batchId);
        $this->terminateTelescope();
        $this->assertSame($parent->batchId, $child->batchId);
        $this->assertSame([], $watcher->getHydrations());
    }

    public function testStoppedAndRecursiveRecordingDoNotChangeHydrationCounts(): void
    {
        $watcher = $this->app->make(ModelWatcher::class);
        Telescope::stopRecording();
        $watcher->recordHydrations(new UserEloquent);
        $this->assertSame([], $watcher->getHydrations());
        Telescope::startRecording($this->app->make('cache'));

        Telescope::tag(static function (IncomingEntry $entry) use ($watcher): array {
            $watcher->recordHydrations(new UserEloquent);
            Telescope::recordUpdate(EntryUpdate::make($entry->uuid, EntryType::MODEL, []));

            return [];
        });
        $watcher->recordHydrations(new UserEloquent);
        $this->assertSame(1, Telescope::getEntriesQueue()[0]->content['count']);
        $this->assertSame([], Telescope::getUpdatesQueue());
    }

    public function testFailedHydrationsKeepOnlyEntriesThatReachedTheQueue(): void
    {
        $watcher = $this->app->make(ModelWatcher::class);
        $record = static fn () => $watcher->recordHydrations(new UserEloquent);
        Telescope::filter(static fn () => throw new RuntimeException('filter failed'));
        $this->assertThrows($record, RuntimeException::class, 'filter failed');
        $this->assertSame([], $watcher->getHydrations());

        Telescope::$filterUsing = [];
        Telescope::afterRecording(static fn () => throw new RuntimeException('hook failed'));
        $this->assertThrows($record, RuntimeException::class, 'hook failed');
        $record();
        $this->assertSame(2, Telescope::getEntriesQueue()[0]->content['count']);
    }

    public function testModelWatcherIncrementsHydrationEntryAfterItsContentWasStored(): void
    {
        $watcher = $this->app->make(ModelWatcher::class);
        $model = new UserEloquent;

        $watcher->recordHydrations($model);
        $entry = $watcher->getHydration(UserEloquent::class);
        $entry->batchId((string) Str::orderedUuid());
        $this->app->make(EntriesRepository::class)->store(collect([$entry]));

        $watcher->recordHydrations($model);

        $this->assertSame(2, $watcher->getHydration(UserEloquent::class)->content['count']);

        Telescope::flushEntries();
        $watcher->recordHydrations($model);
        $this->assertSame(1, Telescope::getEntriesQueue()[0]->content['count']);
    }

    protected function createUser(): UserEloquent
    {
        return UserEloquent::create([
            'name' => 'Telescope',
            'email' => Str::random(),
            'password' => 1,
        ]);
    }
}

class UserEloquent extends Model
{
    protected ?string $table = 'users';

    protected array $guarded = [];
}
