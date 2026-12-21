<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Schema\SqlSecurity;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;

use function strtolower;

class DocumentationTest extends TestCase
{
    public function testDocumentedEventSchemaAndAggregateViewSupportTenantQueries(): void
    {
        $schema = Schema::connection('clickhouse');
        $events = 'documented_events_' . strtolower(Str::random(16));
        $minutes = $events . '_minutes';
        $view = $events . '_view';

        try {
            $schema->create($events, function (Blueprint $table): void {
                $table->uuid('id');
                $table->uint64('tenant_id');
                $table->dateTime64('occurred_at', precision: 6, timezone: 'UTC')->codec('Delta', 'ZSTD(3)');
                $table->lowCardinality('service', Type::string());
                $table->array('tags', Type::string());
                $table->map('labels', Type::string(), Type::string());
                $table->engine('MergeTree');
                $table->partitionBy('toYYYYMM(occurred_at)');
                $table->orderBy('tenant_id', 'occurred_at', 'id');
                $table->ttl('occurred_at + INTERVAL 90 DAY DELETE');
                $table->skipIndex('service_set', 'service', 'set(100)', granularity: 4);
                $table->projection('by_service', fn (Builder $query) => $query
                    ->select(['service', 'occurred_at', 'id'])->orderBy('service')->orderBy('occurred_at'));
            });
            $schema->create($minutes, function (Blueprint $table): void {
                $table->uint64('tenant_id');
                $table->dateTime('minute');
                $table->aggregateFunction('requests', 'count', []);
                $table->engine('AggregatingMergeTree');
                $table->orderBy('tenant_id', 'minute');
            });
            $schema->createMaterializedView($view, fn (MaterializedViewDefinition $view) => $view
                ->to($minutes)->sqlSecurity(SqlSecurity::Definer)
                ->as(fn (Builder $query) => $query->from($events)
                    ->selectRaw('tenant_id, toStartOfMinute(occurred_at) AS minute, countState() AS requests')
                    ->groupBy('tenant_id', 'minute')));

            $occurredAt = CarbonImmutable::now('UTC')->startOfMinute()->addSeconds(12);
            $rows = [];
            foreach ([7, 7, 8] as $tenantId) {
                $rows[] = [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'occurred_at' => $occurredAt,
                    'service' => 'api',
                    'tags' => ['production'],
                    'labels' => ['region' => 'eu'],
                ];
            }
            $this->assertTrue(ClickHouse::table($events)->insertRows($rows, options: InsertOptions::make()->synchronous())->waited());

            $selected = ClickHouse::table($events)->prewhere('tenant_id', 7)
                ->whereBetween('occurred_at', [$occurredAt->subSecond(), $occurredAt->addSecond()])
                ->whereArrayContains('tags', 'production')->orderByDesc('occurred_at')->limit(100)->get();
            $this->assertCount(2, $selected);
            $this->assertSame('eu', $selected->first()->labels->get('region'));
            $this->assertSame('2', ClickHouse::table($minutes)->where('tenant_id', 7)->selectRaw('countMerge(requests) AS total')->value('total'));

            $result = ClickHouse::table($events)->selectRaw('tenant_id, count() AS total')->groupBy('tenant_id')
                ->withTotals()->withExtremes()->result();
            $this->assertCount(2, $result->rows());
            $this->assertSame('3', $result->totals()->total);
            $this->assertNotNull($result->extremes());
        } finally {
            try {
                $schema->dropIfExists($view);
            } finally {
                try {
                    $schema->dropIfExists($minutes);
                } finally {
                    $schema->dropIfExists($events);
                }
            }
        }
    }
}
