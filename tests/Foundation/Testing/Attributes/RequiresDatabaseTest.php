<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Attributes;

use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

class RequiresDatabaseTest extends TestCase
{
    public function testSkipsWhenDriverDoesNotMatch(): void
    {
        $attribute = new RequiresDatabase('pgsql');

        $skipped = false;
        $skipMessage = null;

        $action = function (string $method, array $params) use (&$skipped, &$skipMessage): void {
            if ($method === 'markTestSkipped') {
                $skipped = true;
                $skipMessage = $params[0] ?? '';
            }
        };

        $attribute->handle($this->app, $action);

        // Default connection is sqlite, so pgsql requirement should skip
        $this->assertTrue($skipped);
        $this->assertStringContainsString('pgsql', $skipMessage);
    }

    public function testDoesNotSkipWhenDriverMatches(): void
    {
        $attribute = new RequiresDatabase('sqlite');

        $skipped = false;

        $action = function (string $method, array $params) use (&$skipped): void {
            if ($method === 'markTestSkipped') {
                $skipped = true;
            }
        };

        $attribute->handle($this->app, $action);

        // Default connection is sqlite, so it should not skip
        $this->assertFalse($skipped);
    }

    #[TestWith(['sqlite', 'sqlite', 1])]
    #[TestWith(['pgsql', 'sqlite', 0])]
    #[TestWith(['sqlite', 'reporting', 0])]
    public function testOnlyAMatchingDefaultConnectionIsPrepared(string $driver, string $connection, int $expectedCalls): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.reporting' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $calls = 0;
        (new RequiresDatabase($driver, connection: $connection))->handle(
            $this->app,
            static function (): void {},
            static function () use (&$calls): void {
                ++$calls;
            },
        );

        $this->assertSame($expectedCalls, $calls);
    }

    public function testAcceptsArrayOfDrivers(): void
    {
        $attribute = new RequiresDatabase(['sqlite', 'mysql'], connection: null);

        $skipped = false;

        $action = function (string $method, array $params) use (&$skipped): void {
            if ($method === 'markTestSkipped') {
                $skipped = true;
            }
        };

        $attribute->handle($this->app, $action);

        // sqlite is in the array, should not skip
        $this->assertFalse($skipped);
    }

    public function testSkipsWhenDriverNotInArray(): void
    {
        $attribute = new RequiresDatabase(['pgsql', 'mysql'], connection: null);

        $skipped = false;
        $skipMessage = null;

        $action = function (string $method, array $params) use (&$skipped, &$skipMessage): void {
            if ($method === 'markTestSkipped') {
                $skipped = true;
                $skipMessage = $params[0] ?? '';
            }
        };

        $attribute->handle($this->app, $action);

        // sqlite is not in [pgsql, mysql], should skip
        $this->assertTrue($skipped);
        $this->assertStringContainsString('pgsql/mysql', $skipMessage);
    }

    public function testThrowsWhenArrayWithDefaultTrue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Unable to validate default connection when given an array of database drivers');

        new RequiresDatabase(['sqlite', 'pgsql'], default: true);
    }

    public function testDefaultIsTrueWhenNoConnectionSpecified(): void
    {
        $attribute = new RequiresDatabase('sqlite');

        $this->assertTrue($attribute->default);
    }

    public function testDefaultIsNullWhenConnectionSpecified(): void
    {
        $attribute = new RequiresDatabase('sqlite', connection: 'testing');

        $this->assertNull($attribute->default);
    }
}
