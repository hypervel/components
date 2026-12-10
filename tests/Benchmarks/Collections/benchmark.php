#!/usr/bin/env php
<?php

declare(strict_types=1);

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

MicroBenchmark::run($scenarios);
