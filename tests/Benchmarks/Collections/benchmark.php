#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

// Each case: how an id is written, the key unique() is given, and whether it compares strictly.
// Without a key the items are the ids themselves; with one they are rows that hold the id.
$cases = [
    'unique-strict' => [static fn (int $id): int => $id, null, true],
    'unique-strict-key-uuid' => [static fn (int $id): string => substr_replace(md5((string) $id), '-', 8, 0), 'id', true],
    'unique-key' => [static fn (int $id): int => $id, 'id', false],
    'unique-key-string' => [static fn (int $id): string => "user-{$id}@example.com", 'id', false],
    'unique-key-integer-string' => [static fn (int $id): string => (string) $id, 'id', false],
    'unique-key-decimal' => [static fn (int $id): string => "{$id}.50", 'id', false],
];

$scenarios = [];

foreach ($cases as $name => [$write, $key, $strict]) {
    foreach ($name === 'unique-key-decimal' ? [15, 100, 1000] : [15, 100, 1000, 10000] as $count) {
        // The ids repeat after half the items, so about half of the items are duplicates.
        $items = array_map(static function (int $index) use ($write, $key, $count): array|int|string {
            $id = $write(($index - 1) % intdiv($count, 2) + 1);

            return $key === null ? $id : ['id' => $id, 'name' => "Row {$index}"];
        }, range(1, $count));

        $collection = new Collection($items);

        $scenarios["{$name}-{$count}"] = static function (int $operations) use ($collection, $key, $strict): void {
            for ($index = 0; $index < $operations; ++$index) {
                $collection->unique($key, $strict);
            }
        };

        if ($count === 15 || $count === 1000) {
            $lazy = new LazyCollection($items);

            $scenarios["lazy-{$name}-{$count}"] = static function (int $operations) use ($lazy, $key, $strict): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $lazy->unique($key, $strict)->all();
                }
            };
        }
    }
}

// Each case: how an item is written, the key duplicates() is given, and whether it compares strictly.
// One item in ten repeats an earlier one, except in the few-distinct case, which holds ten values.
$repeating = static fn (int $index): int => $index % 10 === 0 ? $index - 5 : $index;

$cases = [
    'duplicates' => [$repeating, null, false],
    'duplicates-strict' => [$repeating, null, true],
    'duplicates-key' => [static fn (int $index): array => ['email' => "user-{$repeating($index)}@example.com"], 'email', false],
    'duplicates-few-distinct' => [static fn (int $index): int => $index % 10, null, false],
];

foreach ($cases as $name => [$write, $key, $strict]) {
    foreach ([100, 1000, 10000] as $count) {
        $items = array_map($write, range(1, $count));

        $collection = new Collection($items);

        $scenarios["{$name}-{$count}"] = static function (int $operations) use ($collection, $key, $strict): void {
            for ($index = 0; $index < $operations; ++$index) {
                $collection->duplicates($key, $strict);
            }
        };

        if ($count === 1000) {
            $lazy = new LazyCollection($items);

            $scenarios["lazy-{$name}-{$count}"] = static function (int $operations) use ($lazy, $key, $strict): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $lazy->duplicates($key, $strict)->all();
                }
            };
        }
    }
}

foreach ([100, 1000, 10000] as $count) {
    $collection = new Collection(range(1, $count));
    $half = intdiv($count, 2);

    // shift() removes the items from the collection it is called on, so each call gets a copy.
    $scenarios["shift-half-{$count}"] = static function (int $operations) use ($collection, $half): void {
        for ($index = 0; $index < $operations; ++$index) {
            (clone $collection)->shift($half);
        }
    };
}

$rows = array_map(static fn (int $id): array => [
    'id' => $id,
    'active' => $id % 2 === 0,
    'profile' => ['name' => "User {$id}"],
], range(1, 100));

foreach ([
    'array-1' => [$rows[0], 'id'],
    'object-1' => [(object) $rows[0], 'id'],
    'array-access-1' => [new ArrayObject($rows[0]), 'id'],
    'nested-1' => [$rows[0], 'profile.name'],
    'wildcard-100' => [$rows, '*.profile.name'],
] as $name => [$target, $path]) {
    $scenarios["data-get-{$name}"] = static function (int $operations) use ($target, $path): void {
        for ($index = 0; $index < $operations; ++$index) {
            data_get($target, $path);
        }
    };
}

foreach (['one-level' => 1, 'all' => INF] as $name => $depth) {
    $scenarios["flatten-{$name}-100"] = static function (int $operations) use ($rows, $depth): void {
        for ($index = 0; $index < $operations; ++$index) {
            Arr::flatten($rows, $depth);
        }
    };
}

$collection = new Collection($rows);
$scenarios['pluck-100'] = static function (int $operations) use ($collection): void {
    for ($index = 0; $index < $operations; ++$index) {
        $collection->pluck('id');
    }
};
$scenarios['where-100'] = static function (int $operations) use ($collection): void {
    for ($index = 0; $index < $operations; ++$index) {
        $collection->where('active', true);
    }
};

MicroBenchmark::run($scenarios);
