<?php

declare(strict_types=1);

namespace Hypervel\Tests\Wayfinder\BindingResolverTest;

use Hypervel\Container\Container;
use Hypervel\Database\Connection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Builder;
use Hypervel\Testbench\TestCase;
use Hypervel\Wayfinder\BindingResolver;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class BindingResolverTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('castTypes')]
    public function testPrimitiveCastEvidenceTakesPrecedence(string $cast, array $expected): void
    {
        $this->bindModel(['route_key' => $cast]);

        $this->assertSame(
            [$expected, 'route_key'],
            (new BindingResolver($this->app))->resolveTypesAndKey(BindingResolverModel::class, 'route_key'),
        );
        $this->assertSame(0, BindingResolverModel::$connectionResolutions);
    }

    public static function castTypes(): array
    {
        return [
            'decimal arguments remain strings' => ['decimal:2', ['string']],
            'real numbers' => ['real', ['number']],
            'booleans' => ['boolean', ['boolean']],
        ];
    }

    #[DataProvider('schemaTypes')]
    public function testSchemaEvidenceUsesTruthfulPrimitiveTypes(string $type, array $expected): void
    {
        $this->bindModel([], [['name' => 'route_key', 'type_name' => $type]]);

        $this->assertSame(
            [$expected, 'route_key'],
            (new BindingResolver($this->app))->resolveTypesAndKey(BindingResolverModel::class, 'route_key'),
        );
    }

    public static function schemaTypes(): array
    {
        return [
            'bare bigint remains numeric' => ['bigint', ['number']],
            'decimal columns remain strings' => ['decimal', ['string']],
        ];
    }

    public function testPhpDocEvidenceFillsFieldsMissingFromTheSchema(): void
    {
        $this->bindModel([], [['name' => 'other', 'type_name' => 'integer']]);
        $bindings = new BindingResolver($this->app);

        $this->assertSame([['boolean'], 'active'], $bindings->resolveTypesAndKey(BindingResolverModel::class, 'active'));
        $this->assertSame([['number', 'string'], 'reference'], $bindings->resolveTypesAndKey(BindingResolverModel::class, 'reference'));
    }

    public function testNonIncrementingStringKeyWithoutCastRemainsSchemaDriven(): void
    {
        NonIncrementingBindingResolverModel::$configuredConnection = $this->mockConnection(
            'external_binding_models',
            [['name' => 'external_id', 'type_name' => 'varchar']],
        );
        $this->app->instance(
            NonIncrementingBindingResolverModel::class,
            new NonIncrementingBindingResolverModel,
        );

        $this->assertSame(
            [['string'], 'external_id'],
            (new BindingResolver($this->app))->resolveTypesAndKey(NonIncrementingBindingResolverModel::class, null),
        );
    }

    public function testEachResolverBuildsModelsFromItsOwnContainerAndKeepsItsOwnResults(): void
    {
        $this->bindModel([], [['name' => 'route_key', 'type_name' => 'bigint']]);
        $first = new BindingResolver($this->app);

        $this->assertSame([['number'], 'route_key'], $first->resolveTypesAndKey(BindingResolverModel::class, 'route_key'));

        // A second application binds the same class to a model that carries its own cast.
        $other = new Container;
        $other->instance(BindingResolverModel::class, new class extends BindingResolverModel {
            public function getCasts(): array
            {
                return ['route_key' => 'boolean'];
            }
        });

        $this->assertSame(
            [['boolean'], 'route_key'],
            (new BindingResolver($other))->resolveTypesAndKey(BindingResolverModel::class, 'route_key'),
        );
        // The schema double allows one read, so this answer comes from the first resolver's own run.
        $this->assertSame([['number'], 'route_key'], $first->resolveTypesAndKey(BindingResolverModel::class, 'route_key'));
    }

    private function bindModel(array $casts, ?array $columns = null): void
    {
        BindingResolverModel::$configuredCasts = $casts;
        BindingResolverModel::$configuredConnection = null;
        BindingResolverModel::$connectionResolutions = 0;

        if ($columns !== null) {
            BindingResolverModel::$configuredConnection = $this->mockConnection(
                'binding_resolver_models',
                $columns,
            );
        }

        $this->app->instance(BindingResolverModel::class, new BindingResolverModel);
    }

    private function mockConnection(string $table, array $columns): Connection
    {
        $schema = Double::for(Builder::class)->strict();
        $schema->expects('getColumns')->with($table)->returns($columns);

        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getSchemaBuilder')->returns($schema);

        return $connection;
    }
}

/**
 * @property bool $active
 * @property null|int|string $reference
 */
class BindingResolverModel extends Model
{
    public static array $configuredCasts = [];

    public static ?Connection $configuredConnection = null;

    public static int $connectionResolutions = 0;

    protected ?string $table = 'binding_resolver_models';

    public function getCasts(): array
    {
        return self::$configuredCasts;
    }

    public function getConnection(): Connection
    {
        ++self::$connectionResolutions;

        return self::$configuredConnection ?? throw new LogicException('No test connection was configured.');
    }
}

class NonIncrementingBindingResolverModel extends Model
{
    public static ?Connection $configuredConnection = null;

    protected ?string $table = 'external_binding_models';

    protected ?string $primaryKey = 'external_id';

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public function getConnection(): Connection
    {
        return self::$configuredConnection ?? throw new LogicException('No test connection was configured.');
    }
}
