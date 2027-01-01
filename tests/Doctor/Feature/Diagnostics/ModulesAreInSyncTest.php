<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Console\Command;
use Hypervel\Doctor\Diagnostics\ModulesAreInSync;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Modules\Module;
use Hypervel\Tests\Doctor\TestCase;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryManifest;

class ModulesAreInSyncTest extends TestCase
{
    use CreatesTemporaryManifest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTemporaryManifest();
    }

    public function testSkipsWhenNoModulesExist(): void
    {
        $this->bindManifest([]);

        $result = $this->app->makeTransient(ModulesAreInSync::class)->check();

        $this->assertSame('skip', $result->status->value);
        $this->assertSame('modules-are-in-sync.no-modules', $result->code);
    }

    public function testPassesWhenInstalledModulesAreInSync(): void
    {
        $blog = [
            'name' => 'modules/blog',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/']],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/blog/composer.json'), $blog);

        $this->bindManifest([
            [
                ...$blog,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                'dist' => ['type' => 'path'],
            ],
        ]);

        $result = $this->app->makeTransient(ModulesAreInSync::class)->check();

        $this->assertSame('pass', $result->status->value);
        $this->assertSame('modules-are-in-sync.in-sync', $result->code);
    }

    public function testFailsWhenModulesAreOutdatedOrUninstalledAndOffersLocalOnlyFix(): void
    {
        $blogInstalled = [
            'name' => 'modules/blog',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Blog\\' => 'src/']],
        ];
        $this->writeModuleComposer($this->app->basePath('modules/blog/composer.json'), [
            ...$blogInstalled,
            'require' => ['vendor/pkg' => '^1.0'],
        ]);

        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);

        $this->bindManifest([
            [
                ...$blogInstalled,
                'install-path' => $this->relativeInstallPath($this->app->basePath('modules/blog')),
                'dist' => ['type' => 'path'],
            ],
        ]);

        $result = $this->app->makeTransient(ModulesAreInSync::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('modules-are-in-sync.out-of-sync', $result->code);
        $this->assertTrue($result->fixable);
        $this->assertSame([EnvironmentMode::Local], $result->fixableEnvironments);
        $this->assertStringContainsString('php artisan module:sync', (string) $result->remediation);
        $this->assertStringContainsString('composer.json', (string) $result->remediation);
        $this->assertStringContainsString('composer.lock', (string) $result->remediation);
        $this->assertStringContainsString('modules/cart (not installed)', (string) $result->details);
        $this->assertStringContainsString('modules/blog (outdated)', (string) $result->details);
    }

    public function testFixCallsModuleSyncAndReportsSuccessOrFailure(): void
    {
        $diagnostic = $this->app->makeTransient(ModulesAreInSync::class);
        $this->writeModuleComposer($this->app->basePath('modules/cart/composer.json'), [
            'name' => 'modules/cart',
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\Cart\\' => 'src/']],
        ]);
        $this->bindManifest([]);

        $result = $diagnostic->check();

        $syncCalled = false;
        Artisan::command('module:sync', function () use (&$syncCalled): int {
            $syncCalled = true;

            return Command::SUCCESS;
        });

        $fixResult = $diagnostic->fix($result);

        $this->assertTrue($syncCalled);
        $this->assertSame('pass', $fixResult->status->value);
        $this->assertSame('modules-are-in-sync.fix.synced', $fixResult->code);

        Artisan::command('module:sync', function (): int {
            $this->error('Composer failed.');

            return Command::FAILURE;
        });

        $failedFix = $diagnostic->fix($result);

        $this->assertSame('fail', $failedFix->status->value);
        $this->assertSame('modules-are-in-sync.fix.sync-failed', $failedFix->code);
        $this->assertStringContainsString('Composer failed.', (string) $failedFix->details);
    }

    /**
     * Bind a PackageManifest backed by this test's temporary vendor directory.
     *
     * @param list<array<string, mixed>> $packages
     */
    private function bindManifest(array $packages): void
    {
        $this->app->instance(PackageManifest::class, $this->createTemporaryManifest($packages));
    }
}
