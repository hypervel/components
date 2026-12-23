<?php

declare(strict_types=1);

use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;

use function PHPStan\Testing\assertType;

/** @var RedisConnection $connection */
$connection = resolve(RedisConnection::class);

assertType("'foo'", $connection->withoutSerializationOrCompression(fn () => 'foo'));
assertType('list<string>', $connection->pack(['first', 'second']));
assertType("array<'field', string>", $connection->pack(['field' => 1]));

/** @var RedisProxy $proxy */
$proxy = resolve(RedisProxy::class);

assertType("'foo'", $proxy->withoutSerializationOrCompression(fn () => 'foo'));
assertType('array<int, mixed>|false', $proxy->transaction(function (Redis $transaction): void {
    $transaction->set('foo', 'bar');
}));
assertType('array<int, mixed>|false', $proxy->transaction(fn (RedisCluster $transaction) => $transaction->incr('foo')));
assertType('Redis|RedisCluster|false', $proxy->transaction());
