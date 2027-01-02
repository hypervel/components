<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

class ClassMakeCommandTest extends TestCase
{
    protected array $files = [
        'app/Reverb.php',
        'app/Notification.php',
    ];

    public function testItCanGenerateClassFile(): void
    {
        $this->artisan('make:class', ['name' => 'Reverb'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App;',
            'final class Reverb',
        ], 'app/Reverb.php');
    }

    public function testItCanGenerateInvokableClassFile(): void
    {
        $this->artisan('make:class', ['name' => 'Notification', '--invokable' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App;',
            'final class Notification',
            'public function __invoke()',
        ], 'app/Notification.php');
    }
}
