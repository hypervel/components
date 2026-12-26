<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

class ChannelMakeCommandTest extends TestCase
{
    protected $files = [
        'app/Broadcasting/FooChannel.php',
    ];

    public function testItCanGenerateChannelFile(): void
    {
        $this->artisan('make:channel', ['name' => 'FooChannel'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Broadcasting;',
            'use Hypervel\Foundation\Auth\User;',
            'class FooChannel',
        ], 'app/Broadcasting/FooChannel.php');
    }

    public function testItCanGenerateChannelFileWhenTheUserProviderHasNoModel(): void
    {
        config(['auth.providers.users' => ['driver' => 'database', 'table' => 'users']]);

        $this->artisan('make:channel', ['name' => 'FooChannel'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'use App\Models\User;',
            'public function join(User $user): array|bool',
        ], 'app/Broadcasting/FooChannel.php');
    }
}
