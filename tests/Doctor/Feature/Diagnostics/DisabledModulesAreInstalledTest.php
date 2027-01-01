<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Doctor\Diagnostics\DisabledModulesAreInstalled;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tests\Doctor\TestCase;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;

class DisabledModulesAreInstalledTest extends TestCase
{
    public function testSkipsWhenNoModuleIsDisabled(): void
    {
        config()->set('modules.disabled', []);
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog']));

        $result = $this->app->makeTransient(DisabledModulesAreInstalled::class)->check();

        $this->assertSame('skip', $result->status->value);
        $this->assertSame('disabled-modules-are-installed.none-disabled', $result->code);
    }

    public function testPassesWhenEveryDisabledModuleIsInstalled(): void
    {
        config()->set('modules.disabled', ['reports']);
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog', 'reports'], disabled: ['reports']));

        $result = $this->app->makeTransient(DisabledModulesAreInstalled::class)->check();

        $this->assertSame('pass', $result->status->value);
        $this->assertSame('disabled-modules-are-installed.all-installed', $result->code);
    }

    public function testWarnsWhenUnknownDisabledModuleNamesExist(): void
    {
        config()->set('modules.disabled', ['reports', 'ghost', 'Blog']);
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog', 'reports'], disabled: ['reports', 'ghost', 'Blog']));

        $result = $this->app->makeTransient(DisabledModulesAreInstalled::class)->check();

        $this->assertSame('warn', $result->status->value);
        $this->assertSame('disabled-modules-are-installed.unknown', $result->code);
        $this->assertStringContainsString('ghost', (string) $result->details);
        $this->assertStringContainsString('Blog', (string) $result->details);
        $this->assertStringNotContainsString('reports', (string) $result->details);
    }
}
