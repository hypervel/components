<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Support\Facades\Event;

use function array_keys;
use function array_reverse;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function strtolower;
use function strtoupper;

class EloquentRelationshipTest extends TestCase
{
    public function testFactoriesRelationshipsAndEagerLoadingUseNativePersistence(): void
    {
        $connection = ClickHouse::connection();
        $tables = [
            'eloquent_relationship_services' => 'id String, name String',
            'eloquent_relationship_events' => 'id String, service_id String, name String, tags Array(String)',
            'eloquent_relationship_labels' => 'id String, name String',
            'eloquent_relationship_event_labels' => 'event_id String, label_id String, source String',
        ];
        $created = [];
        Event::listen('eloquent.created: ' . RelationshipClickHouseEvent::class, function (RelationshipClickHouseEvent $event) use (&$created): void {
            $created[] = $event->id;
        });

        try {
            foreach ($tables as $table => $columns) {
                $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
                $connection->statement("CREATE TABLE {$identifier} ({$columns}) ENGINE = MergeTree ORDER BY tuple()");
            }

            $service = RelationshipClickHouseService::create(['id' => 'api', 'name' => 'API']);
            $events = RelationshipClickHouseEvent::factory()->count(2)->for($service, 'service')
                ->sequence(['id' => 'first'], ['id' => 'second'])->create();

            $this->assertSame(['first', 'second'], $events->modelKeys());
            $this->assertSame(['first', 'second'], $created);
            $this->assertSame(['api', 'api'], $events->pluck('service_id')->all());
            $this->assertSame(['production'], $events->first()->tags);
            $this->assertSame('REQUEST', $events->first()->name);
            $this->assertSame('request', $connection->table('eloquent_relationship_events')->where('id', 'first')->value('name'));

            $third = $service->events()->create(['id' => 'third', 'name' => 'THIRD', 'tags' => ['worker']]);
            $this->assertSame('api', $third->service_id);
            $this->assertSame(['first', 'second', 'third'], $created);
            $this->assertSame('API', $third->service->name);
            $this->assertSame('clickhouse', $third->service->getConnectionName());

            $connection->enableQueryLog();
            $result = RelationshipClickHouseService::query()->with(['events' => fn ($query) => $query->orderBy('id')])->result();
            $this->assertCount(2, $connection->getQueryLog());
            $loaded = $result->rows()->sole();
            $this->assertTrue($loaded->relationLoaded('events'));
            $this->assertSame(['first', 'second', 'third'], $loaded->events->modelKeys());
            $this->assertInstanceOf(RelationshipClickHouseEvent::class, $loaded->events->first());
            $this->assertSame('api', $loaded->toArray()['events'][0]['service_id']);
            $this->assertNotEmpty($result->columns());
            $connection->disableQueryLog();
            $connection->flushQueryLog();

            $label = $third->labels()->create(['id' => 'error', 'name' => 'Error'], ['source' => 'manual']);
            $third->labels()->attach($label, ['source' => 'import']);
            $labels = $third->labels()->orderByPivot('source')->get();
            $this->assertSame(['error', 'error'], $labels->modelKeys());
            $this->assertSame(['import', 'manual'], $labels->pluck('pivot.source')->all());
            $this->assertSame('third', $labels->first()->pivot->event_id);
            $this->assertSame(0, $third->labels()->detach($label));
            $this->assertSame(0, $third->labels()->count());
            $this->assertSame(1, RelationshipClickHouseLabel::count());

            $connection->enableQueryLog();
            $stream = RelationshipClickHouseEvent::query()->with('service')->orderBy('id')->stream();
            foreach ($stream as $event) {
                $this->assertInstanceOf(RelationshipClickHouseEvent::class, $event);
                $this->assertFalse($event->relationLoaded('service'));
            }
            $this->assertTrue($stream->completed());
            $this->assertCount(1, $connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
            foreach (array_reverse(array_keys($tables)) as $table) {
                $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
                $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
            }
        }
    }

    public function testDateKeysTellTheTimesOfARepeatedHourApart(): void
    {
        $connection = ClickHouse::connection();
        $previousTimezone = date_default_timezone_get();

        try {
            // Both times are 01:30 in New York, before and after the clocks go back.
            date_default_timezone_set('America/New_York');
            $connection->statement("CREATE TABLE eloquent_relationship_hours (id String, at DateTime('UTC'), type String) ENGINE = MergeTree ORDER BY tuple()");
            $connection->table('eloquent_relationship_hours')->insert([
                ['id' => 'first', 'at' => '2026-11-01 05:30:00', 'type' => RelationshipClickHouseHour::class],
                ['id' => 'second', 'at' => '2026-11-01 06:30:00', 'type' => RelationshipClickHouseHour::class],
            ]);

            $hours = RelationshipClickHouseHour::with(['hour', 'readings', 'rollup'])->orderBy('id')->get();

            $this->assertSame(['first', 'second'], $hours->pluck('hour.id')->all());
            $this->assertSame(['first', 'second'], $hours->pluck('rollup.id')->all());
            $this->assertSame([['first'], ['second']], $hours->map(fn ($hour) => $hour->readings->modelKeys())->all());
            $this->assertTrue($hours[0]->hour()->is($hours[0]));
            $this->assertFalse($hours[0]->hour()->is($hours[1]));
        } finally {
            date_default_timezone_set($previousTimezone);
            $connection->statement('DROP TABLE IF EXISTS eloquent_relationship_hours SYNC');
        }
    }
}

class RelationshipClickHouseService extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'eloquent_relationship_services';

    protected array $guarded = [];

    public function events(): HasMany
    {
        return $this->hasMany(RelationshipClickHouseEvent::class, 'service_id');
    }
}

#[UseFactory(RelationshipClickHouseEventFactory::class)]
class RelationshipClickHouseEvent extends Model
{
    use HasFactory;

    public bool $timestamps = false;

    protected ?string $table = 'eloquent_relationship_events';

    protected array $guarded = [];

    public function service(): BelongsTo
    {
        return $this->belongsTo(RelationshipClickHouseService::class, 'service_id');
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(RelationshipClickHouseLabel::class, 'eloquent_relationship_event_labels', 'event_id', 'label_id')->withPivot('source');
    }

    protected function name(): Attribute
    {
        return Attribute::make(
            get: static fn (string $value): string => strtoupper($value),
            set: static fn (string $value): string => strtolower($value),
        );
    }
}

class RelationshipClickHouseLabel extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'eloquent_relationship_labels';

    protected array $guarded = [];
}

class RelationshipClickHouseHour extends Model
{
    protected ?string $table = 'eloquent_relationship_hours';

    protected array $casts = ['at' => 'datetime'];

    public function hour(): BelongsTo
    {
        return $this->belongsTo(self::class, 'at', 'at');
    }

    public function readings(): HasMany
    {
        return $this->hasMany(self::class, 'at', 'at');
    }

    public function rollup(): MorphTo
    {
        return $this->morphTo('rollup', 'type', 'at', 'at');
    }
}

class RelationshipClickHouseEventFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => 'REQUEST', 'tags' => ['production']];
    }
}
