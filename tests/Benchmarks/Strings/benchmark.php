#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Support\Str;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$scenarios = [];
$path = 'reports/annual.csv';

foreach (['single' => 'annual', 'list' => ['monthly', 'annual']] as $name => $needles) {
    $scenarios["contains-{$name}"] = static function (int $operations) use ($path, $needles): void {
        for ($index = 0; $index < $operations; ++$index) {
            Str::contains($path, $needles);
        }
    };
}

foreach (['single' => 'reports/', 'list' => ['images/', 'reports/']] as $name => $needles) {
    $scenarios["starts-{$name}"] = static function (int $operations) use ($path, $needles): void {
        for ($index = 0; $index < $operations; ++$index) {
            Str::startsWith($path, $needles);
        }
    };
}

foreach (['single' => '.csv', 'list' => ['.txt', '.csv']] as $name => $needles) {
    $scenarios["ends-{$name}"] = static function (int $operations) use ($path, $needles): void {
        for ($index = 0; $index < $operations; ++$index) {
            Str::endsWith($path, $needles);
        }
    };
}

foreach (['single' => '/\.csv$/', 'list' => ['/\.txt$/', '/\.csv$/']] as $name => $patterns) {
    $scenarios["match-{$name}"] = static function (int $operations) use ($path, $patterns): void {
        for ($index = 0; $index < $operations; ++$index) {
            Str::isMatch($patterns, $path);
        }
    };
}

$scenarios['contains-ignore-case'] = static function (int $operations): void {
    for ($index = 0; $index < $operations; ++$index) {
        Str::contains('École primaire', 'école', ignoreCase: true);
    }
};

$scenarios['parse-callback'] = static function (int $operations): void {
    for ($index = 0; $index < $operations; ++$index) {
        Str::parseCallback('App\Listeners\OrderListener@handle');
    }
};

MicroBenchmark::run($scenarios);
