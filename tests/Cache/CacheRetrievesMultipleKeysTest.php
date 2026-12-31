<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Cache\RetrievesMultipleKeys;
use Hypervel\Tests\TestCase;

use function in_array;

class CacheRetrievesMultipleKeysTest extends TestCase
{
    public function testManyReadsEachKeyOnceIncludingMisses(): void
    {
        $store = new RetrievesMultipleKeysProbe;

        $this->assertSame([0 => 'stored', 'missing' => null], $store->many(['0', 'missing', '0', 'missing']));
        $this->assertSame(['0', 'missing'], $store->calls);
    }

    public function testPutManyReturnsTrueForEmptyInput(): void
    {
        $store = new RetrievesMultipleKeysProbe;

        $this->assertTrue($store->putMany([], 60));
        $this->assertSame([], $store->calls);
    }

    public function testPutManyReturnsFalseWhenAnyWriteFailsAndAttemptsEveryValue(): void
    {
        $store = new RetrievesMultipleKeysProbe(['fail']);

        $this->assertFalse($store->putMany([
            'first' => 'one',
            'fail' => 'two',
            'after' => 'three',
        ], 60));
        $this->assertSame(['first', 'fail', 'after'], $store->calls);
    }

    public function testPutManyReturnsTrueWhenEveryWriteSucceeds(): void
    {
        $store = new RetrievesMultipleKeysProbe;

        $this->assertTrue($store->putMany([
            'first' => 'one',
            'second' => 'two',
        ], 60));
        $this->assertSame(['first', 'second'], $store->calls);
    }
}

class RetrievesMultipleKeysProbe
{
    use RetrievesMultipleKeys;

    /**
     * @var list<string>
     */
    public array $calls = [];

    public function __construct(private array $failures = [])
    {
    }

    public function get(string $key): ?string
    {
        $this->calls[] = $key;

        return $key === '0' ? 'stored' : null;
    }

    public function put(string $key, mixed $value, int $seconds): bool
    {
        $this->calls[] = $key;

        return ! in_array($key, $this->failures, true);
    }
}
