<?php

declare(strict_types=1);

namespace Hypervel\Types\Database\Connection;

use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Support\Facades\DB;

use function PHPStan\Testing\assertType;

function testTransactionLevelIsImpure(ConnectionInterface $connection): void
{
    if ($connection->transactionLevel() === 0) {
        assertType('int', $connection->transactionLevel());
    }

    if (DB::transactionLevel() === 0) {
        assertType('int', DB::transactionLevel());
    }

    if ($connection->hasApplicableTransaction()) {
        assertType('bool', $connection->hasApplicableTransaction());
    }
}

function testWithoutTablePrefixPreservesCallbackReturn(ConnectionInterface $connection): void
{
    assertType("'preserved'", $connection->withoutTablePrefix(fn () => 'preserved'));
}

function testWithPinnedSessionPreservesCallbackReturn(ConnectionInterface $connection): void
{
    assertType("'pinned'", $connection->withPinnedSession(fn () => 'pinned'));
}

function testCallbackWrappersPreserveCallbackReturns(Connection $connection): void
{
    assertType("'foo'", $connection->withoutPretending(fn () => 'foo'));
    assertType("'foo'", $connection->withoutTablePrefix(fn () => 'foo'));
    assertType("'foo'", $connection->withPinnedSession(fn () => 'foo'));
}

function testTransactionPreservesCallbackReturn(ConnectionInterface $connection): void
{
    assertType("'foo'", $connection->transaction(fn () => 'foo'));
}

function testCursorRowsAreMixed(ConnectionInterface $connection): void
{
    foreach ($connection->cursor('select 1') as $key => $row) {
        assertType('int', $key);
        assertType('mixed', $row);
    }
}

function testConnectionInterfaceTypedReturns(
    ConnectionInterface $connection,
    Connection $concrete,
): void {
    assertType('array<string, mixed>', $connection->getConfig());
    assertType('mixed', $connection->getConfig('driver'));
    assertType(
        "list<array{query: string, bindings: array<mixed>, time: float|null, readWriteType: 'read'|'write'|null}>",
        $connection->pretend(function ($pretended): void {
            assertType(ConnectionInterface::class, $pretended);
        }),
    );
    assertType(
        "list<array{query: string, bindings: array<mixed>, time: float|null, readWriteType: 'read'|'write'|null}>",
        $concrete->pretend(function ($pretended): void {
            assertType(Connection::class, $pretended);
        }),
    );
    assertType('list<array{raw_query: string, time: float|null}>', $concrete->getRawQueryLog());
}
