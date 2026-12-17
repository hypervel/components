#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Di\Aop\AspectCollector;
use Hypervel\Di\Bootstrap\GenerateProxies;
use Hypervel\Tests\Benchmarks\Aop\Fixtures\NativeTarget;
use Hypervel\Tests\Benchmarks\Aop\Fixtures\PassThroughAspect;
use Hypervel\Tests\Benchmarks\Aop\Fixtures\SecondPassThroughAspect;
use Hypervel\Tests\Benchmarks\Aop\Fixtures\Target;
use Hypervel\Tests\Benchmarks\Aop\Fixtures\ThirdPassThroughAspect;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

AspectCollector::register(PassThroughAspect::class);
AspectCollector::register(SecondPassThroughAspect::class);
AspectCollector::register(ThirdPassThroughAspect::class);

// One directory per worktree, so two revisions compared side by side never share a proxy.
(new GenerateProxies)->generate(sys_get_temp_dir() . '/hypervel-aop-benchmark-' . hash('xxh128', __DIR__));

$targets = ['' => new Target, 'native-' => new NativeTarget];

// OPcache does not cache a file written within opcache.file_update_protection seconds, and the
// proxy would then run without its optimizations while the native class runs with them.
$proxyFile = (new ReflectionClass(Target::class))->getFileName();
$opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;

if (is_array($opcache) && $opcache['opcache_enabled'] && ! opcache_is_script_cached($proxyFile)) {
    throw new RuntimeException(
        "OPcache did not cache the generated proxy [{$proxyFile}]. Pass -d opcache.file_update_protection=0."
    );
}

$calls = [
    'no-arguments' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->noArguments();
        }
    },
    'three-arguments' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->threeArguments(1, 'x', null);
        }
    },
    'object-and-array' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->objectAndArray($target, []);
        }
    },
    'variadic' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->variadic(1, 'a', 'b');
        }
    },
    'variadic-references' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $value = 1;
            $target->variadicReferences($value);
        }
    },
    'variadic-arguments' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->variadicArguments(1, 2, 3, 4, 5, 6, 7, 8);
        }
    },
    'by-reference' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $output = [];
            $target->byReference(1, $output);
        }
    },
    'static' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target::staticCall(1, 2);
        }
    },
    'argument-count' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->argumentCount(1, 2);
        }
    },
    'argument-value' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->argumentValue(1, 2);
        }
    },
    'void' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->returnsNothing(1);
        }
    },
    'three-aspects' => static function (object $target, int $operations): void {
        for ($i = 0; $i < $operations; ++$i) {
            $target->threeAspects(1);
        }
    },
];

$scenarios = [];

foreach ($calls as $name => $call) {
    foreach ($targets as $prefix => $target) {
        $scenarios[$prefix . $name] = static fn (int $operations) => $call($target, $operations);
    }
}

MicroBenchmark::run($scenarios);
