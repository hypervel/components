<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Attributes;

use Hypervel\Database\ConnectionInterface;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

#[WithConfig('database.default', 'testing')]
class RequiresDatabaseTest extends TestCase
{
    #[Test]
    public function itCanValidateMatchingDatabase(): void
    {
        $actions = [];
        foreach (['sqlite', ['pgsql', 'sqlite'], ['mysql' => '>=99', 'sqlite'], ['pgsql', 'sqlite' => '3.0']] as $driver) {
            (new RequiresDatabase($driver))->handle($this->app, function (string $method) use (&$actions): void {
                $actions[] = $method;
            });
        }

        $this->assertSame([], $actions);
    }

    #[Test]
    public function itCanInvalidateUnmatchedDatabase(): void
    {
        $actions = [];
        foreach (['mysql', ['mysql', 'mariadb'], ['mysql' => '>=8.0', 'pgsql']] as $driver) {
            (new RequiresDatabase($driver))->handle($this->app, function (string $method, array $parameters) use (&$actions): void {
                $actions[] = [$method, $parameters];
            });
        }

        $this->assertSame([
            ['markTestSkipped', ['Requires mysql to be configured for "testing" database connection']],
            ['markTestSkipped', ['Requires [mysql/mariadb] to be configured for "testing" database connection']],
            ['markTestSkipped', ['Requires [mysql:>=8.0/pgsql] to be configured for "testing" database connection']],
        ], $actions);
    }

    #[Test]
    #[TestWith(['sqlite', '<2.0.0'])]
    #[TestWith([['mysql', 'sqlite' => '<2.0.0'], null])]
    public function itCanInvalidateUnmatchedDatabaseVersion(array|string $driver, ?string $version): void
    {
        $actions = [];
        $stub = new RequiresDatabase($driver, $version);

        $stub->handle($this->app, function (string $method, array $parameters) use (&$actions): void {
            $actions[] = [$method, $parameters];
        });

        $this->assertSame([['markTestSkipped', ['Requires sqlite:<2.0.0 to be configured for "testing" database connection']]], $actions);
    }

    #[TestWith([['mysql', 'pgsql'], '>=8'])]
    #[TestWith([['mysql' => null]])]
    #[TestWith([['mysql', 'mysql' => '>=8']])]
    #[TestWith([[]])]
    #[TestWith([['']])]
    #[TestWith([['mysql' => '']])]
    #[TestWith(['mysql', '=>8.0'])]
    #[TestWith(['mysql', '8..0'])]
    #[TestWith(['mysql', '>=8.0 <9.0'])]
    public function testRejectsInvalidRequirements(array|string $driver, ?string $version = null): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RequiresDatabase($driver, $version);
    }

    #[TestWith(['sqlite', 'sqlite', 'sqlite'])]
    #[TestWith(['pgsql', 'sqlite', null])]
    #[TestWith(['sqlite', 'reporting', 'reporting'])]
    public function testPreparationReceivesTheMatchingConnection(string $driver, string $connection, ?string $expected): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.reporting' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $prepared = null;
        (new RequiresDatabase($driver, connection: $connection))->handle(
            $this->app,
            static function (): void {},
            static function (ConnectionInterface $connection) use (&$prepared): void {
                $prepared = $connection->getName();
            },
        );

        $this->assertSame($expected, $prepared);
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
