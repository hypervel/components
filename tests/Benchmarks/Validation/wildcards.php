#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Validation\Rule;
use Hypervel\Validation\ValidationData;
use Hypervel\Validation\ValidationRuleParser;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$scenarios = [];
$rules = ['items.*' => [Rule::forEach(static fn () => ['array'])]];

foreach ([0, 1, 50, 250] as $count) {
    $data = $count === 0 ? [] : ['items' => array_fill(0, $count, [
        'name' => 'Bob',
        'phone' => null,
        'age' => 15,
        'tags' => ['a', 'b'],
    ])];

    $scenarios["gather-{$count}"] = static function (int $operations) use ($data): void {
        for ($index = 0; $index < $operations; ++$index) {
            ValidationData::initializeAndGatherData('items.*', $data);
        }
    };

    $scenarios["for-each-{$count}"] = static function (int $operations) use ($data, $rules): void {
        for ($index = 0; $index < $operations; ++$index) {
            (new ValidationRuleParser($data))->explode($rules);
        }
    };
}

MicroBenchmark::run($scenarios);
