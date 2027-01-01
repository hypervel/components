<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use PHPUnit\Framework\Attributes\TestWith;

class PolicyMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'app/Policies/FooPolicy.php',
    ];

    public function testItCanGeneratePolicyFile(): void
    {
        $this->artisan('make:policy', ['name' => 'FooPolicy'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Policies;',
            'use Hypervel\Foundation\Auth\User;',
            'class FooPolicy',
        ], 'app/Policies/FooPolicy.php');
    }

    public function testItCanGeneratePolicyFileWithModelOption(): void
    {
        $this->artisan('make:policy', ['name' => 'FooPolicy', '--model' => 'Post'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Policies;',
            'use App\Models\Post;',
            'use Hypervel\Foundation\Auth\User;',
            'class FooPolicy',
            'public function viewAny(User $user)',
            'public function view(User $user, Post $post)',
            'public function create(User $user)',
            'public function update(User $user, Post $post)',
            'public function delete(User $user, Post $post)',
            'public function restore(User $user, Post $post)',
            'public function forceDelete(User $user, Post $post)',
        ], 'app/Policies/FooPolicy.php');
    }

    public function testAnInvalidOrBlankModelIsRejectedBeforeThePolicyIsWritten(): void
    {
        foreach (['\Bar;Baz' => 'is not a valid class name', '   ' => 'The --model option requires a value.'] as $model => $message) {
            $this->artisan('make:policy', ['name' => 'FooPolicy', '--model' => $model])
                ->assertOutputContains($message)
                ->assertExitCode(1);

            $this->assertFilenameNotExists('app/Policies/FooPolicy.php');
        }
    }

    public function testItCanGeneratePolicyFileForZeroNamedGuard(): void
    {
        $this->app->make('config')->set([
            'auth.guards.0.provider' => 'zero-users',
            'auth.providers.zero-users.model' => 'App\Models\ZeroUser',
        ]);

        $this->artisan('make:policy', ['name' => 'FooPolicy', '--guard' => '0'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'use App\Models\ZeroUser;',
        ], 'app/Policies/FooPolicy.php');
    }

    #[TestWith(['', 'The --guard option requires a value.'])]
    #[TestWith(['missing', 'The [missing] guard is not defined in your "auth" configuration file.'])]
    public function testABlankOrUnknownGuardFailsWithoutWritingThePolicy(string $guard, string $message): void
    {
        $this->artisan('make:policy', ['name' => 'FooPolicy', '--guard' => $guard])
            ->assertFailed()
            ->assertOutputContains($message);

        $this->assertFilenameNotExists('app/Policies/FooPolicy.php');
    }

    public function testItCanGeneratePolicyFileForAModule(): void
    {
        $module = $this->createTemporaryModule();
        (new Filesystem)->ensureDirectoryExists($module->sourcePath('Models'));

        $this->artisan('make:policy', [
            'name' => 'OrderPolicy',
            '--model' => 'Order',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $path = $module->sourcePath('Policies/OrderPolicy.php');
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertStringContainsString('namespace Modules\Shop\Policies;', $contents);
        $this->assertStringContainsString('use Modules\Shop\Models\Order;', $contents);
        $this->assertStringContainsString('use Hypervel\Foundation\Auth\User;', $contents);
    }
}
