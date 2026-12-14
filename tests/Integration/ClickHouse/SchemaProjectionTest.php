<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use DateTimeImmutable;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Str;

use function strtolower;

class SchemaProjectionTest extends TestCase
{
    public function testProjectionDefinitionsPersistTypedFiltersAndSupportAddAndDrop(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $table = 'projection_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('tenant_id');
                $table->dateTime64('occurred_at', 6, 'UTC');
                $table->orderBy('id');
                $table->projection('filtered', fn (Builder $query) => $query
                    ->select(['id', 'tenant_id', 'occurred_at'])
                    ->where('occurred_at', '>', Parameter::of(
                        Type::dateTime64(6, 'UTC'),
                        new DateTimeImmutable('2023-11-14 22:13:20.123456 UTC'),
                    ))
                    ->whereIn('tenant_id', [1, 2])
                    ->orderBy('tenant_id')->orderBy('id'));
            });
            $definition = $connection->scalar(
                'select query from system.projections where database = currentDatabase() and table = ? and name = ?',
                [$table, 'filtered'],
                false,
            );

            $this->assertStringStartsWith('SELECT id, tenant_id, occurred_at WHERE ', $definition);
            $this->assertStringContainsString("CAST('1700000000.123456', 'Decimal128(6)')", $definition);
            $this->assertStringContainsString('DateTime64(6, ', $definition);
            $this->assertStringContainsString("tenant_id IN (CAST('1', 'Int64'), CAST('2', 'Int64'))", $definition);
            $this->assertStringEndsWith('ORDER BY tenant_id, id', $definition);
            $this->assertStringNotContainsString('?', $definition);

            $connection->table($table)->insert([
                ['id' => 1, 'tenant_id' => 1, 'occurred_at' => '2023-11-14 22:13:20.123457'],
                ['id' => 2, 'tenant_id' => 1, 'occurred_at' => '2023-11-14 22:13:20.123455'],
                ['id' => 3, 'tenant_id' => 3, 'occurred_at' => '2023-11-14 22:13:20.123457'],
            ]);
            $this->assertSame('1', $connection->scalar(
                'select sum(rows) from system.projection_parts where database = currentDatabase() and table = ? and name = ? and active',
                [$table, 'filtered'],
                false,
            ));

            $schema->table($table, fn (Blueprint $table) => $table->projection(
                'counts',
                $connection->query()->select(['tenant_id', new Expression('count() AS total')])->groupBy('tenant_id'),
            ));
            $this->assertSame('SELECT tenant_id, count() AS total GROUP BY tenant_id', $connection->scalar(
                'select query from system.projections where database = currentDatabase() and table = ? and name = ?',
                [$table, 'counts'],
                false,
            ));
            $schema->materializeProjection($table, 'counts');
            $schema->table($table, function (Blueprint $table): void {
                $table->dropProjection('filtered');
                $table->dropProjection('counts');
            });

            $this->assertSame('0', $connection->scalar(
                'select count() from system.projections where database = currentDatabase() and table = ?',
                [$table],
                false,
            ));
            $this->assertSame(3, $connection->table($table)->count());
        } finally {
            $schema->dropIfExists($table);
        }
    }
}
