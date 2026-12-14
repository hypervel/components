#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

date_default_timezone_set('UTC');

$utc = CarbonImmutable::parse('2026-01-02 12:34:56.123456', 'UTC');
$toronto = CarbonImmutable::parse('2026-01-02 12:34:56.123456', 'America/Toronto');
$mutable = Carbon::parse('2026-01-02 12:34:56.123456', 'UTC');

MicroBenchmark::run([
    'json-utc' => static function (int $operations) use ($utc): void {
        for ($index = 0; $index < $operations; ++$index) {
            $utc->toJSON();
        }
    },
    'json-offset' => static function (int $operations) use ($toronto): void {
        for ($index = 0; $index < $operations; ++$index) {
            $toronto->toJSON();
        }
    },
    'json-mutable-utc' => static function (int $operations) use ($mutable): void {
        for ($index = 0; $index < $operations; ++$index) {
            $mutable->toJSON();
        }
    },
    'json-keep-offset' => static function (int $operations) use ($toronto): void {
        for ($index = 0; $index < $operations; ++$index) {
            $toronto->toISOString(true);
        }
    },
    'iso-format' => static function (int $operations) use ($utc): void {
        for ($index = 0; $index < $operations; ++$index) {
            $utc->isoFormat('dddd, MMMM Do YYYY, h:mm:ss a');
        }
    },
    'to-string' => static function (int $operations) use ($utc): void {
        for ($index = 0; $index < $operations; ++$index) {
            $utc->toString();
        }
    },
    'parse-sql' => static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            CarbonImmutable::createFromFormat('Y-m-d H:i:s', '2026-01-02 12:34:56');
        }
    },
    'parse-sql-microseconds' => static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            CarbonImmutable::createFromFormat('Y-m-d H:i:s.u', '2026-01-02 12:34:56.123456');
        }
    },
    'parse-sql-mutable' => static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            Carbon::createFromFormat('Y-m-d H:i:s', '2026-01-02 12:34:56');
        }
    },
    'parse-sql-timezone' => static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            CarbonImmutable::createFromFormat('Y-m-d H:i:s', '2026-01-02 12:34:56', 'America/Toronto');
        }
    },
    'parse-date' => static function (int $operations): void {
        for ($index = 0; $index < $operations; ++$index) {
            CarbonImmutable::createFromFormat('Y-m-d', '2026-01-02');
        }
    },
]);
