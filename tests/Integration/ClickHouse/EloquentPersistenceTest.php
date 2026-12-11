<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use DateTimeImmutable;
use Hypervel\ClickHouse\Eloquent\Casts\AsMap;
use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Str;

use function strtolower;

class EloquentPersistenceTest extends TestCase
{
    public function testTimestampedModelsPreserveNativeAttributesAcrossCreateSaveAndDelete(): void
    {
        $connection = ClickHouse::connection();
        $table = 'eloquent_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id String, day Date, moment DateTime64(6, 'UTC'), tags Array(String), labels Map(String, String), created_at DateTime64(6, 'UTC'), updated_at DateTime64(6, 'UTC')) ENGINE = MergeTree ORDER BY id SETTINGS enable_block_number_column = 1, enable_block_offset_column = 1");
            $prototype = (new PersistentClickHouseEvent)->setTable($table);
            $event = $prototype->newQuery()->create([
                'id' => 'event',
                'day' => new DateTimeImmutable('2026-09-09T01:02:03.123456+09:00'),
                'moment' => new DateTimeImmutable('2026-09-09T01:02:03.123456+09:00'),
                'tags' => ['api'],
                'labels' => ['region' => 'eu'],
            ]);

            $this->assertTrue($event->exists);
            $this->assertTrue($event->wasRecentlyCreated);
            $this->assertFalse($event->isDirty());
            $this->assertNotNull($event->created_at);
            $this->assertNotNull($event->updated_at);

            $loaded = $prototype->newQuery()->findOrFail('event');
            $this->assertSame('2026-09-09', $loaded->day->format('Y-m-d'));
            $this->assertSame('2026-09-08T16:02:03.123456+00:00', $loaded->moment->format('Y-m-d\TH:i:s.uP'));
            $this->assertSame(['api'], $loaded->tags);
            $this->assertInstanceOf(MapValue::class, $loaded->labels);
            $this->assertSame('eu', $loaded->labels['region']);

            $loaded->day = '2026-09-10';
            $loaded->labels = ['region' => 'us'];
            $loaded->tags = ['worker'];
            $this->assertTrue($loaded->save());
            $this->assertFalse($loaded->isDirty());

            $updated = $prototype->newQuery()->findOrFail('event');
            $this->assertSame('2026-09-10', $updated->day->format('Y-m-d'));
            $this->assertSame('us', $updated->labels['region']);
            $this->assertSame(['worker'], $updated->tags);
            $this->assertTrue($updated->delete());
            $this->assertSame(0, $prototype->newQuery()->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testTimestampedBuilderWritesTouchesMutationsAndSoftDeletes(): void
    {
        $connection = ClickHouse::connection();
        $table = 'eloquent_writes_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
        Date::setTestNow('2026-09-09 12:00:00.123456');

        try {
            $connection->statement("CREATE TABLE {$identifier} (id String, counter Int64, `metrics.value` Array(UInt64), created_at DateTime64(6, 'UTC'), updated_at DateTime64(6, 'UTC'), deleted_at Nullable(DateTime64(6, 'UTC'))) ENGINE = MergeTree ORDER BY id SETTINGS enable_block_number_column = 1, enable_block_offset_column = 1");
            $prototype = (new SoftDeletingClickHouseEvent)->setTable($table);
            $event = $prototype->newQuery()->create(['id' => 'event', 'counter' => 0]);
            $query = $prototype->newQuery()->whereKey('event');
            Date::setTestNow('2026-09-09 13:00:00.654321');

            $this->assertSame(0, $query->update(['counter' => 2]));
            $this->assertSame(2, $event->fresh()->counter);
            $this->assertSame('13:00:00.654321', $event->fresh()->updated_at->format('H:i:s.u'));
            $this->assertSame(0, $query->increment('counter', 3));
            $this->assertSame(5, $event->fresh()->counter);
            $this->assertSame(0, $query->decrement('counter', 1));
            $this->assertSame(4, $event->fresh()->counter);
            $this->assertSame(0, $query->incrementEach(['counter' => 2]));
            $this->assertSame(6, $event->fresh()->counter);
            $this->assertSame(0, $query->decrementEach(['counter' => 1]));
            $this->assertSame(5, $event->fresh()->counter);

            Date::setTestNow('2026-09-09 14:00:00.111111');
            $mutation = $query->updateMutation(['counter' => 8, $table . '.metrics.value' => [42]]);
            $this->assertTrue($mutation->acknowledged());
            $this->assertTrue($mutation->waited());
            $this->assertSame(8, $event->fresh()->counter);
            $this->assertSame('14:00:00.111111', $event->fresh()->updated_at->format('H:i:s.u'));
            $this->assertSame(['42'], $event->fresh()->getAttribute('metrics.value'));

            Date::setTestNow('2026-09-09 15:00:00.222222');
            $this->assertSame(0, $query->touch());
            $this->assertSame('15:00:00.222222', $event->fresh()->updated_at->format('H:i:s.u'));
            Date::setTestNow('2026-09-09 16:00:00.333333');
            $this->assertTrue($event->touch());
            $this->assertSame('16:00:00.333333', $event->fresh()->updated_at->format('H:i:s.u'));

            Date::setTestNow('2026-09-09 17:00:00.444444');
            $this->assertTrue($event->delete());
            $this->assertTrue($event->trashed());
            $this->assertSame(0, $prototype->newQuery()->count());
            $trashed = $prototype->newQuery()->withTrashed()->findOrFail('event');
            $this->assertSame('17:00:00.444444', $trashed->deleted_at->format('H:i:s.u'));
            $this->assertSame('17:00:00.444444', $trashed->updated_at->format('H:i:s.u'));
            $this->assertTrue($trashed->restore());
            $this->assertSame(1, $prototype->newQuery()->count());
            $this->assertTrue($trashed->forceDelete());
            $this->assertSame(0, $prototype->newQuery()->withTrashed()->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}

class PersistentClickHouseEvent extends Model
{
    protected array $guarded = [];

    protected array $casts = [
        'day' => 'date',
        'moment' => 'immutable_datetime',
        'labels' => AsMap::class,
    ];
}

class SoftDeletingClickHouseEvent extends Model
{
    use SoftDeletes;

    protected array $guarded = [];
}
