<?php

declare(strict_types=1);

use Hypervel\Concurrency\ConcurrencyManager;
use Hypervel\Contracts\Concurrency\Driver;
use Hypervel\Support\Facades\Concurrency;

use function PHPStan\Testing\assertType;

/**
 * @param array<string, Closure(): int>|(Closure(): int) $unionTasks
 */
function assertConcurrencyContractTypes(
    Driver $driver,
    ConcurrencyManager $manager,
    array|Closure $unionTasks,
): void {
    // Generic key/value and conditional single-closure inference through the contract.
    assertType('array{1}', $driver->run(static fn (): int => 1));
    assertType("array<'orders'|'users', 1|2>", $driver->run([
        'users' => static fn (): int => 1,
        'orders' => static fn (): int => 2,
    ]));
    assertType('array<*NEVER*, mixed>', $driver->run([]));
    assertType('array<0|string, int>', $driver->run($unionTasks));

    // Forwarding through ConcurrencyManager and the Concurrency facade preserves full typing.
    assertType('array{1}', $manager->run(static fn (): int => 1));
    assertType("array<'users', 1>", $manager->run(['users' => static fn (): int => 1]));
    assertType('array<*NEVER*, mixed>', $manager->run([]));

    assertType('array{1}', Concurrency::run(static fn (): int => 1));
    assertType("array<'users', 1>", Concurrency::run(['users' => static fn (): int => 1]));
    assertType('array<*NEVER*, mixed>', Concurrency::run([]));

    // defer() accepts void and value-returning closures as either a single closure or an array.
    $driver->defer(static function (): void {
    });
    $driver->defer(['a' => static fn (): int => 1, static function (): void {
    }]);
    Concurrency::defer([static fn (): bool => false]);
}
