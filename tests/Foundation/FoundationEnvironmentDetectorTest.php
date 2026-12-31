<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation;

use Hypervel\Foundation\EnvironmentDetector;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

class FoundationEnvironmentDetectorTest extends TestCase
{
    public function testClosureCanBeUsedForCustomEnvironmentDetection(): void
    {
        $env = new EnvironmentDetector;

        $result = $env->detect(function () {
            return 'foobar';
        });
        $this->assertSame('foobar', $result);
    }

    public function testConsoleEnvironmentDetection(): void
    {
        $env = new EnvironmentDetector;

        $result = $env->detect(function () {
            return 'foobar';
        }, ['--env=local']);
        $this->assertSame('local', $result);
    }

    public function testConsoleEnvironmentDetectionSeparatedWithSpace(): void
    {
        $env = new EnvironmentDetector;

        $result = $env->detect(function () {
            return 'foobar';
        }, ['--env', 'local']);
        $this->assertSame('local', $result);
    }

    #[TestWith([['--env']])]
    #[TestWith([['--env=']])]
    #[TestWith([['--env', '  ']])]
    #[TestWith([['--env', '--force']])]
    public function testConsoleEnvironmentRequiresAValue(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('--env');

        (new EnvironmentDetector)->detect(fn () => 'fallback', $arguments);
    }

    public function testEnvironmentSelectionStopsAtTheArgumentSeparator(): void
    {
        $this->assertSame('fallback', (new EnvironmentDetector)->detect(fn () => 'fallback', ['--', '--env=other']));
    }

    public function testConsoleEnvironmentDetectionDoesNotUseArgumentThatStartsWithEnv(): void
    {
        $env = new EnvironmentDetector;

        $result = $env->detect(function () {
            return 'foobar';
        }, ['--envelope=mail']);
        $this->assertSame('foobar', $result);
    }

    public function testConsoleEnvironmentDetectionDoesNotUseArgumentThatStartsWithEnvSeparatedWithSpace(): void
    {
        $env = new EnvironmentDetector;

        $result = $env->detect(function () {
            return 'foobar';
        }, ['--envelope', 'mail']);
        $this->assertSame('foobar', $result);
    }

    public function testConsoleEnvironmentDetectionDoesNotUseArgumentThatStartsWithEnvWithNoValue(): void
    {
        $env = new EnvironmentDetector;

        $result = $env->detect(function () {
            return 'foobar';
        }, ['--envelope']);
        $this->assertSame('foobar', $result);
    }
}
