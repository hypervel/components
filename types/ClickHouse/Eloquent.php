<?php

declare(strict_types=1);

namespace Hypervel\Types\ClickHouse\Eloquent;

use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\JoinStrictness;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\Database\Eloquent\Relations\HasMany;

use function PHPStan\Testing\assertType;

/**
 * Keep model-bearing reads and raw query types distinct across fluent forwarding.
 */
function test(Event $event, Builder $query): void
{
    assertType('Hypervel\ClickHouse\Eloquent\Builder<Hypervel\Types\ClickHouse\Eloquent\Event>', Event::query());
    $builder = Event::query();
    $builder->setModel(new SpecialEvent);
    assertType('Hypervel\Types\ClickHouse\Eloquent\SpecialEvent', $builder->getModel());
    assertType('Hypervel\ClickHouse\Eloquent\Builder<Hypervel\Types\ClickHouse\Eloquent\SpecialEvent>', SpecialEvent::query()->prewhere('tenant_id', 'one'));
    assertType('Hypervel\ClickHouse\Eloquent\Builder<Hypervel\Types\ClickHouse\Eloquent\Event>', $event->prewhere('tenant_id', 'one'));
    assertType('Hypervel\ClickHouse\Query\Result<int, Hypervel\Types\ClickHouse\Eloquent\Event>', Event::prewhere('tenant_id', 'one')->withTotals()->result());
    assertType('Hypervel\ClickHouse\Query\ResultStream<int, Hypervel\Types\ClickHouse\Eloquent\Event>', Event::query()->settings(['max_threads' => 2])->stream());
    assertType('Hypervel\ClickHouse\Query\Result<int, Hypervel\Types\ClickHouse\Eloquent\SpecialEvent>', SpecialEvent::query()->prewhere('tenant_id', 'one')->result());
    assertType('Hypervel\ClickHouse\Query\RawStream', Event::query()->prewhere('tenant_id', 'one')->streamFormat('CSV'));
    assertType('Hypervel\ClickHouse\Query\Builder', Event::query()->getQuery());
    assertType('Hypervel\ClickHouse\Query\Builder', Event::query()->toBase());
    assertType('Hypervel\ClickHouse\Query\Result<int, stdClass>', Event::query()->toBase()->result());
    assertType('Hypervel\ClickHouse\Query\Builder', Event::query()->dump());

    assertType('Hypervel\ClickHouse\Eloquent\Builder<Hypervel\Types\ClickHouse\Eloquent\Event>', Event::query()->join('other', 'other.id', '=', 'events.id', strictness: JoinStrictness::Any, global: true));
    Event::query()->prewhere('tenant_id', 'one')->each(function ($model, $key): void {
        assertType('Hypervel\Types\ClickHouse\Eloquent\Event', $model);
        assertType('int', $key);
    });
    Event::query()->onProgress(function (Progress $progress): void {
        assertType('Hypervel\ClickHouse\Query\Progress', $progress);
    });

    assertType('Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\ClickHouse\Eloquent\Event, Hypervel\Types\ClickHouse\Eloquent\Event>', $event->children()->prewhere('tenant_id', 'one')->withTotals());
    assertType('Hypervel\ClickHouse\Query\Result<int, Hypervel\Types\ClickHouse\Eloquent\Event>', $event->children()->prewhere('tenant_id', 'one')->result());
    assertType('Hypervel\ClickHouse\Query\ResultStream<int, Hypervel\Types\ClickHouse\Eloquent\Event>', $event->children()->settings(['max_threads' => 2])->stream());
    assertType('Hypervel\ClickHouse\Mutations\MutationResult', $event->children()->deleteMutation());
    assertType('Hypervel\ClickHouse\Query\InsertResult', $event->children()->insertRows([['id' => 'one']]));
    assertType('string', $event->children()->insertRowsWithoutWaiting([['id' => 'one']]));

    assertType('Hypervel\ClickHouse\Query\Result<int, stdClass>', $query->prewhere('tenant_id', 'one')->result());
    assertType('Hypervel\ClickHouse\Query\ResultStream<int, stdClass>', $query->stream());
    assertType('Hypervel\Support\LazyCollection<int, stdClass>', $query->cursor());
    $query->setBindings([], 'prewhere')->setBindings([], 'unionInterpolate');
    Event::query()->cloneWithoutBindings(['prewhere', 'where']);
}

class Event extends Model
{
    /**
     * Build a relationship that retains the concrete related model.
     *
     * @return HasMany<static, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id');
    }
}

class SpecialEvent extends Event
{
}
