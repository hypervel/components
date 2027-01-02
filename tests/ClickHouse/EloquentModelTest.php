<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use DateTimeImmutable;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Eloquent\Builder;
use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository as RepositoryContract;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;

use function array_keys;
use function date_default_timezone_get;
use function date_default_timezone_set;

class EloquentModelTest extends TestCase
{
    use VerifiesDoubles;

    public function testDefaultAndExplicitConnectionsAndBuilderSelection(): void
    {
        $this->connection();
        $model = new ClickHouseModelStub;

        $this->assertSame('analytics', $model->getConnectionName());
        $this->assertFalse($model->getIncrementing());
        $this->assertSame('string', $model->getKeyType());
        $this->assertInstanceOf(Builder::class, $model->newQuery());
        $this->assertInstanceOf(QueryBuilder::class, $model->newQuery()->getQuery());
        $this->assertInstanceOf(CustomClickHouseEloquentBuilder::class, (new CustomBuilderClickHouseModel)->newQuery());

        $model->setConnection('other');
        $this->assertSame('other', $model->getConnectionName());
        $model->setConnection(null);
        $this->assertSame('analytics', $model->getConnectionName());
    }

    public function testInsertTablePropagatesWithoutChangingTheReadTable(): void
    {
        $this->connection();
        $model = (new ClickHouseModelStub)->setInsertTable('events_ingest');
        $copy = $model->newInstance(['id' => 'event']);
        $hydrated = $model->newFromBuilder(['id' => 'event']);

        foreach ([$model, $copy, $hydrated] as $instance) {
            $this->assertSame('events', $instance->getTable());
            $this->assertSame('events_ingest', $instance->getInsertTable());
            $this->assertSame('events', $instance->newQuery()->getQuery()->from);
        }

        $copy->setInsertTable(null);
        $this->assertNull($copy->getInsertTable());
        $this->assertSame('events_ingest', $model->getInsertTable());
    }

    public function testStorageNormalizationPreservesDateFamiliesNullsExpressionsAndPublicCasts(): void
    {
        $this->connection();
        $instant = new DateTimeImmutable('2026-09-09T01:02:03.123456+09:00');
        $expression = new Expression('now64(6)');
        $model = (new ClickHouseModelStub)->mergeCasts([
            'day' => 'date',
            'immutable_day' => 'immutable_date',
            'moment' => 'datetime',
            'immutable_moment' => 'immutable_datetime',
            'display_day' => 'date:Y/m/d',
            'display_moment' => 'immutable_datetime:Y/m/d H:i',
            'other_day' => ' DATE ',
            'other_moment' => 'IMMUTABLE_DATETIME',
            'absent' => 'datetime',
            'blank_day' => 'date',
            'blank_moment' => 'datetime',
        ])->fill([
            'day' => $instant,
            'immutable_day' => $instant,
            'moment' => $instant,
            'immutable_moment' => $instant,
            'display_day' => $instant,
            'display_moment' => $instant,
            'other_day' => $instant,
            'other_moment' => $instant,
            'absent' => null,
            'labels' => ['region' => 'eu'],
        ]);
        $attributes = $model->getAttributes();
        $stored = $model->prepareAttributesForDatabase($attributes + [
            'computed' => $expression,
            'blank_day' => '',
            'blank_moment' => '',
        ]);

        foreach (['day', 'immutable_day', 'display_day', 'other_day'] as $key) {
            $this->assertSame('2026-09-09', $stored[$key]);
        }
        foreach (['moment', 'immutable_moment', 'display_moment', 'other_moment'] as $key) {
            $this->assertSame('2026-09-08T16:02:03.123456+00:00', $stored[$key]);
        }
        $this->assertNull($stored['absent']);
        $this->assertSame('', $stored['blank_day']);
        $this->assertSame('', $stored['blank_moment']);
        $this->assertSame(['region' => 'eu'], $stored['labels']);
        $this->assertSame($expression, $stored['computed']);
        $this->assertSame($attributes, $model->getAttributes());
        $this->assertSame('2026-09-09', $model->day->format('Y-m-d'));
        $this->assertSame('123456', $model->moment->format('u'));
        $this->assertSame('2026/09/09', $model->toArray()['display_day']);
        $this->assertSame('2026-09-09T01:02:03.123456+09:00', $instant->format('Y-m-d\TH:i:s.uP'));
    }

    public function testStorageUsesTheModelsCustomCastType(): void
    {
        $model = new class extends ClickHouseModelStub {
            protected array $casts = ['day' => 'string'];

            /**
             * Treat the day as a date.
             */
            protected function getCastType(string $key): string
            {
                return $key === 'day' ? 'date' : parent::getCastType($key);
            }
        };

        $stored = $model->prepareAttributesForDatabase(['day' => new DateTimeImmutable('2026-09-09T01:02:03+09:00')]);

        $this->assertSame('2026-09-09', $stored['day']);
    }

    public function testNumericTimestampColumnIsNormalizedForStorage(): void
    {
        $model = new class extends Model {
            public const ?string CREATED_AT = '7';
        };
        $instant = new DateTimeImmutable('2026-09-09T01:02:03.123456+09:00');

        $stored = $model->prepareAttributesForDatabase(['7' => $instant, '07' => $instant]);

        $this->assertSame('2026-09-08T16:02:03.123456+00:00', $stored['7']);
        $this->assertSame($instant, $stored['07']);
    }

    public function testIsoUtcDatetimesPreserveUtcZoneNameAndConvertToNonUtcApplicationTimezones(): void
    {
        $this->connection();
        $previous = date_default_timezone_get();

        try {
            date_default_timezone_set('UTC');
            $utcModel = (new ClickHouseModelStub)->mergeCasts(['moment' => 'immutable_datetime', 'whole' => 'datetime'])
                ->newFromBuilder([
                    'moment' => '2026-09-08T16:02:03.123456Z',
                    'whole' => '2026-09-08T16:02:03Z',
                ]);
            $this->assertSame('UTC', $utcModel->moment->format('e'));
            $this->assertSame('2026-09-08 16:02:03.123456', $utcModel->moment->format('Y-m-d H:i:s.u'));
            $this->assertSame('UTC', $utcModel->whole->format('e'));
            $this->assertSame('2026-09-08 16:02:03', $utcModel->whole->format('Y-m-d H:i:s'));

            date_default_timezone_set('Australia/Sydney');
            $sydneyModel = (new ClickHouseModelStub)->mergeCasts(['moment' => 'immutable_datetime'])
                ->newFromBuilder(['moment' => '2026-09-08T16:02:03.123456Z']);
            $this->assertSame('Australia/Sydney', $sydneyModel->moment->format('e'));
            $this->assertSame('2026-09-09 02:02:03.123456', $sydneyModel->moment->format('Y-m-d H:i:s.u'));
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testCreateUsesTheInsertTableAndKeepsCompositeAndDateAttributes(): void
    {
        $connection = $this->connection();
        $connection->expects('insertBatch')->with(
            'insert into `events_ingest` (`day`, `id`, `tags`) format JSONEachRow',
            ['day', 'id', 'tags'],
            [['day' => '2026-09-09', 'id' => 'event', 'tags' => ['api']]],
            Argument::any(),
        )->returns(true);
        $model = (new ClickHouseModelStub)->setInsertTable('events_ingest')->mergeCasts(['day' => 'date']);

        $created = $model->newQuery()->create([
            'tags' => ['api'],
            'id' => 'event',
            'day' => new DateTimeImmutable('2026-09-09T01:00:00+09:00'),
        ]);

        $this->assertTrue($created->exists);
        $this->assertTrue($created->wasRecentlyCreated);
        $this->assertFalse($created->isDirty());
        $this->assertSame('events', $created->getTable());
        $this->assertSame('events_ingest', $created->getInsertTable());
        $this->assertSame(['api'], $created->tags);
    }

    public function testExistingModelUpdatesNormalizeOnlyDirtyStorageValues(): void
    {
        $connection = $this->connection();
        $connection->expects('statementResult')->with(
            'update `events` set `day` = ? where `id` = ?',
            ['2026-09-10', 'event'],
            Argument::any(),
        )->returns(new Result(new Collection, [], 'updated'));
        $model = (new ClickHouseModelStub)->setInsertTable('events_ingest')->mergeCasts(['day' => 'date'])
            ->newFromBuilder(['id' => 'event', 'day' => '2026-09-09', 'tags' => ['api']]);
        $model->day = new DateTimeImmutable('2026-09-10T01:00:00+09:00');

        $this->assertTrue($model->save());
        $this->assertFalse($model->isDirty());
        $this->assertSame(['day'], array_keys($model->getChanges()));
        $this->assertSame('2026-09-10', $model->day->format('Y-m-d'));
    }

    public function testIncrementingModelsRejectBeforeInsert(): void
    {
        $connection = $this->connection();
        $connection->expects('insertBatch')->never();
        $model = (new ClickHouseModelStub(['name' => 'event']))->setIncrementing(true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not generate insert IDs');
        $model->save();
    }

    protected function connection(): Connection
    {
        Container::getInstance()->instance(RepositoryContract::class, new Repository(['clickhouse' => ['default' => 'analytics']]));
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');
        $connection->allows('getName')->returns('analytics');
        $connection->allows('getNameWithReadWriteType')->returns('analytics');
        $connection->allows('getWritableName')->returns('analytics');
        $grammar = new Grammar($connection);
        $connection->allows('getQueryGrammar')->returns($grammar);
        $connection->allows('query')->resolves(fn () => new QueryBuilder($connection, $grammar, new Processor));
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->returns($connection);
        Model::setConnectionResolver($resolver);

        return $connection;
    }
}

class ClickHouseModelStub extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'events';

    protected array $guarded = [];
}

#[UseEloquentBuilder(CustomClickHouseEloquentBuilder::class)]
class CustomBuilderClickHouseModel extends ClickHouseModelStub
{
}

class CustomClickHouseEloquentBuilder extends Builder
{
}
