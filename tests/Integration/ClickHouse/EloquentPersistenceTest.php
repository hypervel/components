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

use function date_default_timezone_get;
use function date_default_timezone_set;
use function iterator_to_array;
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

    public function testDateTimeRoundTripPreservesExactInstantsAcrossNonUtcAppAndColumnTimezones(): void
    {
        $connection = ClickHouse::connection();
        $table = 'eloquent_tz_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
        $previousTimezone = date_default_timezone_get();

        try {
            $connection->statement("CREATE TABLE {$identifier} (id String, tokyo_moment DateTime64(6, 'Asia/Tokyo'), ny_whole DateTime('America/New_York')) ENGINE = MergeTree ORDER BY id");
            date_default_timezone_set('Australia/Sydney');

            $prototype = (new TimezoneClickHouseEvent)->setTable($table);
            $instant = new DateTimeImmutable('2026-09-08T16:02:03.123456+00:00');
            $prototype->newQuery()->create([
                'id' => 'event',
                'tokyo_moment' => $instant,
                'ny_whole' => $instant,
            ]);

            $expectedMoment = '2026-09-09T02:02:03.123456+10:00';
            $expectedWhole = '2026-09-09T02:02:03+10:00';

            $loaded = $prototype->newQuery()->findOrFail('event');
            $this->assertSame('Australia/Sydney', $loaded->tokyo_moment->format('e'));
            $this->assertSame($expectedMoment, $loaded->tokyo_moment->format('Y-m-d\TH:i:s.uP'));
            $this->assertSame($expectedWhole, $loaded->ny_whole->format('Y-m-d\TH:i:sP'));

            $plucked = $prototype->newQuery()->whereKey('event')->pluck('tokyo_moment')->first();
            $this->assertSame($expectedMoment, $plucked->format('Y-m-d\TH:i:s.uP'));

            $streamed = iterator_to_array($prototype->newQuery()->stream())[0];
            $this->assertSame($expectedMoment, $streamed->tokyo_moment->format('Y-m-d\TH:i:s.uP'));

            $cursored = $prototype->newQuery()->cursor()->first();
            $this->assertSame($expectedMoment, $cursored->tokyo_moment->format('Y-m-d\TH:i:s.uP'));

            $raw = $prototype->newQuery()->fromQuery("SELECT * FROM {$identifier} WHERE id = ?", ['event'])->first();
            $this->assertSame($expectedMoment, $raw->tokyo_moment->format('Y-m-d\TH:i:s.uP'));
        } finally {
            date_default_timezone_set($previousTimezone);
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testCursorPaginationPreservesDateTimeAndDateOrderUnderNonUtcAppTimezone(): void
    {
        $connection = ClickHouse::connection();
        $table = 'eloquent_cursor_tz_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
        $previousTimezone = date_default_timezone_get();

        try {
            $connection->statement("CREATE TABLE {$identifier} (id String, day Date, tokyo_moment DateTime64(6, 'Asia/Tokyo'), ny_whole DateTime('America/New_York')) ENGINE = MergeTree ORDER BY id");
            date_default_timezone_set('Australia/Sydney');

            $prototype = (new TimezoneClickHouseEvent)->setTable($table);
            $prototype->newQuery()->fillAndInsert([
                [
                    'id' => 'a',
                    'day' => '2026-09-09',
                    'tokyo_moment' => new DateTimeImmutable('2026-09-08T16:02:03.100000+00:00'),
                    'ny_whole' => new DateTimeImmutable('2026-09-08T16:02:03+00:00'),
                ],
                [
                    'id' => 'b',
                    'day' => '2026-09-10',
                    'tokyo_moment' => new DateTimeImmutable('2026-09-08T16:02:03.900000+00:00'),
                    'ny_whole' => new DateTimeImmutable('2026-09-08T16:02:04+00:00'),
                ],
                [
                    'id' => 'c',
                    'day' => '2026-09-11',
                    'tokyo_moment' => new DateTimeImmutable('2026-09-08T16:02:04.500000+00:00'),
                    'ny_whole' => new DateTimeImmutable('2026-09-08T16:02:05+00:00'),
                ],
            ]);

            $byMoment = fn () => $prototype->newQuery()->orderBy('tokyo_moment')->orderBy('id');
            $first = $byMoment()->cursorPaginate(1);
            $second = $byMoment()->cursorPaginate(1, cursor: $first->nextCursor());
            $third = $byMoment()->cursorPaginate(1, cursor: $second->nextCursor());
            $backToFirst = $byMoment()->cursorPaginate(1, cursor: $second->previousCursor());

            $this->assertSame(['a'], $first->getCollection()->modelKeys());
            $this->assertSame(['b'], $second->getCollection()->modelKeys());
            $this->assertSame(['c'], $third->getCollection()->modelKeys());
            $this->assertSame(['a'], $backToFirst->getCollection()->modelKeys());

            $byWhole = fn () => $prototype->newQuery()->orderBy('ny_whole')->orderBy('id');
            $wholeFirst = $byWhole()->cursorPaginate(1);
            $wholeSecond = $byWhole()->cursorPaginate(1, cursor: $wholeFirst->nextCursor());
            $this->assertSame(['a'], $wholeFirst->getCollection()->modelKeys());
            $this->assertSame(['b'], $wholeSecond->getCollection()->modelKeys());

            $byDay = fn () => $prototype->newQuery()->orderBy('day')->orderBy('id');
            $dayFirst = $byDay()->cursorPaginate(1);
            $daySecond = $byDay()->cursorPaginate(1, cursor: $dayFirst->nextCursor());
            $dayBack = $byDay()->cursorPaginate(1, cursor: $daySecond->previousCursor());

            $this->assertSame(['a'], $dayFirst->getCollection()->modelKeys());
            $this->assertSame(['b'], $daySecond->getCollection()->modelKeys());
            $this->assertSame(['a'], $dayBack->getCollection()->modelKeys());
        } finally {
            date_default_timezone_set($previousTimezone);
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}

class TimezoneClickHouseEvent extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    protected array $casts = [
        'day' => 'date',
        'tokyo_moment' => 'immutable_datetime',
        'ny_whole' => 'datetime',
    ];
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
