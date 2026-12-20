<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Attributes;

use Hypervel\Testbench\Attributes\RequiresHypervel;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use UnexpectedValueException;

class RequiresHypervelTest extends TestCase
{
    #[Test]
    #[DataProvider('compatibleVersionDataProvider')]
    public function itCanValidateMatchingHypervelVersions(string $version): void
    {
        $actions = [];
        $stub = new RequiresHypervel($version);

        $stub->handle($this->app, function (string $method, array $parameters) use (&$actions): void {
            $actions[] = [$method, $parameters];
        });

        $this->assertSame([], $actions);
    }

    /**
     * Supply constraints that include the current framework version.
     *
     * @return iterable<int, array{0: string}>
     */
    public static function compatibleVersionDataProvider(): iterable
    {
        yield ['0.3'];
        yield ['0.4'];
        yield ['0.4 - 0.5'];
        yield ['^0.4'];
        yield ['>=0.4.0'];
    }

    #[Test]
    #[TestWith(['<0.4.0'])]
    #[TestWith(['^0.3'])]
    #[TestWith(['0.3.*'])]
    public function itCanInvalidateUnmatchedHypervelVersions(string $version): void
    {
        $actions = [];
        $stub = new RequiresHypervel($version);

        $stub->handle($this->app, function (string $method, array $parameters) use (&$actions): void {
            $actions[] = [$method, $parameters];
        });

        $this->assertSame([['markTestSkipped', ["Requires Hypervel Framework:{$version}"]]], $actions);
    }

    public function testRejectsInvalidVersionConstraints(): void
    {
        $this->expectException(UnexpectedValueException::class);

        new RequiresHypervel('invalid');
    }
}
