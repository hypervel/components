<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Support;

use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;

class EnvironmentModeTest extends TestCase
{
    public function testResolvesConfiguredEnvironmentModes(): void
    {
        $environments = [
            'local' => ['dev'],
            'production' => ['staging'],
        ];

        $this->assertSame(EnvironmentMode::Local, EnvironmentMode::forEnvironment('dev', $environments));
        $this->assertSame(EnvironmentMode::Production, EnvironmentMode::forEnvironment('staging', $environments));
    }

    public function testTreatsUnmappedEnvironmentsAsProduction(): void
    {
        $this->assertSame(EnvironmentMode::Production, EnvironmentMode::forEnvironment('preview', ['local' => ['local']]));
    }

    public function testRejectsInvalidConfiguredEnvironmentModes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid Doctor environment mode [lcoal] configured.');

        EnvironmentMode::forEnvironment('local', ['lcoal' => ['local']]);
    }

    public function testRejectsEnvironmentNamesThatAreNotConfiguredAsArrays(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Hypervel environment names for Doctor mode [local] must be an array, [string] given.');

        EnvironmentMode::forEnvironment('local', ['local' => 'local']);
    }

    public function testRejectsEnvironmentNamesAssignedToMultipleModes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Hypervel environment [shared] is configured for multiple Doctor modes.');

        EnvironmentMode::forEnvironment('shared', [
            'local' => ['shared'],
            'production' => ['shared'],
        ]);
    }
}
