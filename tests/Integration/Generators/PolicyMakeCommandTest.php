<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use PHPUnit\Framework\Attributes\TestWith;

use function trim;

class PolicyMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'app/Policies/FooPolicy.php',
        'app/Models/Post.php',
        'app/Models/Admin.php',
        'app/Models/User.php',
    ];

    public function testItCanGeneratePolicyFile(): void
    {
        $this->artisan('make:policy', ['name' => 'FooPolicy'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Policies;',
            'class FooPolicy',
        ], 'app/Policies/FooPolicy.php');
        $this->assertFileNotContains(['use Hypervel\Foundation\Auth\User;'], 'app/Policies/FooPolicy.php');
    }

    public function testItCanGeneratePolicyFileWithModelOption(): void
    {
        $this->artisan('make:model', ['name' => 'Post'])->assertSuccessful();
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

    public function testGuardRequiresAModel(): void
    {
        $this->artisan('make:policy', ['name' => 'FooPolicy', '--guard' => 'web'])
            ->assertFailed()
            ->assertOutputContains('--model');
        $this->assertFilenameNotExists('app/Policies/FooPolicy.php');
    }

    public function testGuardAndTargetCanUseTheSameModel(): void
    {
        config(['auth.providers.users.model' => 'App\Models\Admin']);
        $this->artisan('make:model', ['name' => 'Admin'])->assertSuccessful();
        $this->artisan('make:policy', ['name' => 'FooPolicy', '--model' => 'Admin'])->assertSuccessful();

        $this->assertFileContains(['public function view(Admin $user, Admin $admin)'], 'app/Policies/FooPolicy.php');
    }

    public function testGuardAndTargetCanHaveTheSameShortName(): void
    {
        $this->artisan('make:model', ['name' => 'User'])->assertSuccessful();
        $this->artisan('make:policy', ['name' => 'FooPolicy', '--model' => 'User'])->assertSuccessful();

        $this->assertFileContains(['public function view(User $user, \App\Models\User $model)'], 'app/Policies/FooPolicy.php');
    }

    public function testAnInvalidOrBlankModelIsRejectedBeforeThePolicyIsWritten(): void
    {
        foreach (['\Bar;Baz', '123Bar', 'Bar/', 'App//Bar', '   '] as $model) {
            $this->artisan('make:policy', ['name' => 'FooPolicy', '--model' => $model])
                ->assertOutputContains(trim($model) === '' ? 'The --model option requires a value.' : 'Invalid class name')
                ->assertExitCode(1);

            $this->assertFilenameNotExists('app/Policies/FooPolicy.php');
        }
    }

    #[TestWith(['0', 'zero-users'])]
    #[TestWith(['staff.api', 'staff.users'])]
    public function testItUsesLiteralGuardAndProviderNames(string $guard, string $provider): void
    {
        config([
            'auth.guards' => [$guard => ['provider' => $provider]],
            'auth.providers' => [$provider => ['model' => 'App\Models\Admin']],
        ]);

        $this->artisan('make:model', ['name' => 'Post'])->assertSuccessful();
        $this->artisan('make:policy', ['name' => 'FooPolicy', '--model' => 'Post', '--guard' => $guard])
            ->assertExitCode(0);

        $this->assertFileContains([
            'use App\Models\Admin;',
        ], 'app/Policies/FooPolicy.php');
    }

    #[TestWith(['', 'The --guard option requires a value.'])]
    #[TestWith(['missing', 'Auth guard [missing] is not defined.'])]
    public function testABlankOrUnknownGuardFailsWithoutWritingThePolicy(string $guard, string $message): void
    {
        $this->artisan('make:model', ['name' => 'Post'])->assertSuccessful();
        $this->artisan('make:policy', ['name' => 'FooPolicy', '--model' => 'Post', '--guard' => $guard])
            ->assertFailed()
            ->assertOutputContains($message);

        $this->assertFilenameNotExists('app/Policies/FooPolicy.php');
    }

    public function testItCanGeneratePolicyFileForAModule(): void
    {
        $module = $this->createTemporaryModule();
        (new Filesystem)->ensureDirectoryExists($module->sourcePath('Models'));
        $this->artisan('make:model', ['name' => 'Order', '--module' => $module->name])->assertSuccessful();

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
