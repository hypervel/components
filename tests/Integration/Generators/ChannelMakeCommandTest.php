<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use PHPUnit\Framework\Attributes\TestWith;

class ChannelMakeCommandTest extends TestCase
{
    protected $files = [
        'app/Broadcasting/FooChannel.php',
        'app/Broadcasting/User.php',
    ];

    public function testItCanGenerateChannelFile(): void
    {
        $this->artisan('make:channel', ['name' => 'FooChannel'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Broadcasting;',
            'use Hypervel\Foundation\Auth\User;',
            'class FooChannel',
            'return false;',
        ], 'app/Broadcasting/FooChannel.php');
    }

    public function testChannelNameCanMatchTheUserType(): void
    {
        $this->artisan('make:channel', ['name' => 'User'])->assertSuccessful();

        $this->assertFileContains(['public function join(\Hypervel\Foundation\Auth\User $user)'], 'app/Broadcasting/User.php');
    }

    #[TestWith([['auth.providers.users' => ['driver' => 'database', 'table' => 'users']]])]
    #[TestWith([['auth.defaults.guard' => 'api', 'auth.guards.api' => ['driver' => 'custom-token']]])]
    #[TestWith([['auth' => []]])]
    public function testUsesTheLocalUserWhenNoModelIsConfigured(array $settings): void
    {
        config($settings);

        $this->artisan('make:channel', ['name' => 'FooChannel'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'use App\Models\User;',
            'public function join(User $user): array|bool',
        ], 'app/Broadcasting/FooChannel.php');
    }
}
