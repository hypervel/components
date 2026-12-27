<?php

namespace ArrayableTypes;

use App\User;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Pagination\Paginator;
use Hypervel\Support\Collection;

use function PHPStan\Testing\assertType;

/** @implements Arrayable<array{score: int, label?: string}> */
final class Scores implements Arrayable
{
    public function toArray(): array
    {
        return ['score' => 42];
    }
}

/**
 * @param Arrayable<array<string, int>> $keyed
 * @param Arrayable<array{score: int, label?: string}> $shaped
 * @param Arrayable<list<string>> $list
 */
function types(Arrayable $keyed, Arrayable $shaped, Arrayable $list): void
{
    assertType('array<string, int>', $keyed->toArray());
    assertType('array{score: int, label?: string}', $shaped->toArray());
    assertType('list<string>', $list->toArray());
    assertType('array{score: int, label?: string}', (new Scores())->toArray());
    assertType('Hypervel\Support\Collection<string, int>', collect($keyed));
    assertType('Hypervel\Support\Collection<string, int|string>', collect($shaped));
    assertType('Hypervel\Support\Collection<int, string>', collect($list));
    assertType('Hypervel\Support\Collection<string, int>', new Collection($keyed));
    assertType('Hypervel\Support\Collection<string, int|string>', new Collection($shaped));
    assertType('Hypervel\Support\Collection<string, int>', collect(['score'])->combine($keyed));
}

/**
 * @param Arrayable $untyped
 * @param Arrayable<array{score: int}>|null $nullable
 */
function boundaries(Arrayable $untyped, ?Arrayable $nullable): void
{
    assertType('array<mixed>', $untyped->toArray());
    assertType('array{score: int}|null', $nullable?->toArray());
    assertType('array<int, mixed>', collect([new Scores()])->toArray());
    assertType('array<string, mixed>', (new Paginator([new Scores()], 10))->toArray());
    $objects = collect([new Scores()]);
    assertType('Hypervel\Support\Collection<int, ArrayableTypes\Scores>', collect($objects));
    assertType('Hypervel\Support\Collection<int, ArrayableTypes\Scores>', new Collection($objects));
    assertType('Hypervel\Support\Collection<int, ArrayableTypes\Scores>', Collection::make($objects));
}

/** @implements Arrayable<array<string, int>> */
final class Counts implements Arrayable
{
    public function toArray(): array
    {
        return ['total' => 1];
    }
}

/** @implements Arrayable<array<string, int>> */
final class Totals implements Arrayable
{
    /** @return array{total: int} */
    public function toArray(): array
    {
        return ['total' => 1];
    }
}

/**
 * @param Arrayable<array<int, string>> $arrayable
 * @param Collection<int, User> $users
 */
function implementations(Counts $counts, Totals $totals, Arrayable $arrayable, Collection $users): void
{
    assertType('array<string, int>', $counts->toArray());
    assertType('array{total: int}', $totals->toArray());
    assertType('array<int, string>', $arrayable->toArray());
    assertType('array<int, mixed>', $users->toArray());
}
