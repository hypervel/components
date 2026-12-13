<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use UnitEnum;

class EloquentPersistenceGuardTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('transactionalHelpers')]
    public function testTransactionalModelHelpersRejectBeforeOpening(string $method, bool $exists, array $arguments): void
    {
        $this->connection();
        $model = new GuardedPersistenceClickHouseModel(['id' => 'event']);
        $model->exists = $exists;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Database driver [clickhouse] does not support transactions.');
        $model->{$method}(...$arguments);
    }

    public static function transactionalHelpers(): iterable
    {
        yield 'new save' => ['saveOrFail', false, []];
        yield 'existing save' => ['saveOrFail', true, []];
        yield 'update' => ['updateOrFail', true, [['name' => 'updated']]];
        yield 'delete' => ['deleteOrFail', true, []];
    }

    public function testUnsavedTransactionalUpdateAndDeleteRetainTheirNoOpResults(): void
    {
        $this->connection();
        $model = new GuardedPersistenceClickHouseModel(['id' => 'event']);

        $this->assertFalse($model->updateOrFail(['name' => 'unused']));
        $this->assertFalse($model->deleteOrFail());
        $this->assertNull($model->name);
    }

    #[DataProvider('keyModes')]
    public function testSaveOrIgnoreRejectsUniquenessSemanticsForBothKeyModes(bool $incrementing): void
    {
        $this->connection();
        $model = (new GuardedPersistenceClickHouseModel(['id' => 'event', 'tags' => ['api']]))->setIncrementing($incrementing);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ClickHouse does not support INSERT IGNORE or RETURNING');
        $model->saveOrIgnore(uniqueBy: ['id']);
    }

    public static function keyModes(): iterable
    {
        yield [false];
        yield [true];
    }

    #[DataProvider('softDeleteCreationHelpers')]
    public function testSoftDeleteCreationHelpersReachTheSharedValidation(string $method): void
    {
        $this->connection();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ClickHouse does not enforce uniqueness');
        (new SoftDeleteGuardClickHouseModel)->newQuery()->{$method}(['id' => 'event']);
    }

    public static function softDeleteCreationHelpers(): iterable
    {
        yield ['restoreOrCreate'];
        yield ['createOrRestore'];
    }

    public function testExplicitTransactionalPivotWritesRejectBeforeOpening(): void
    {
        $this->connection();
        $model = new GuardedPersistenceClickHouseModel(['id' => 'event']);
        $relation = $model->belongsToMany(GuardedPersistenceClickHouseModel::class, 'event_links', 'parent_id', 'child_id', relation: 'links');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Database driver [clickhouse] does not support transactions.');
        $relation->attachOrFail('related');
    }

    /**
     * Exercise real execution guards with an unopened endpoint.
     */
    protected function connection(): Connection
    {
        $config = [
            'name' => 'analytics',
            'driver' => 'clickhouse',
            'database' => 'analytics',
            'host' => 'not-opened.invalid',
            'username' => 'default',
            'password' => '',
        ];
        $connection = new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        );
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->with('analytics')->returns($connection);
        Model::setConnectionResolver($resolver);

        return $connection;
    }
}

class GuardedPersistenceClickHouseModel extends Model
{
    public bool $timestamps = false;

    protected UnitEnum|string|null $connection = 'analytics';

    protected ?string $table = 'events';

    protected array $guarded = [];
}

class SoftDeleteGuardClickHouseModel extends GuardedPersistenceClickHouseModel
{
    use SoftDeletes;
}
