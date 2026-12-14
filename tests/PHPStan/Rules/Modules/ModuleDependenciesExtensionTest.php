<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Modules;

use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\Contracts\DeltaAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Delta\Contracts\DeltaService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\Contracts\GammaAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Gamma\Contracts\GammaService;

class ModuleDependenciesExtensionTest extends ModuleBoundaryTestCase
{
    public function testDirectRequirementsAreAllowedAcrossAllUsageForms(): void
    {
        $errors = $this->runAnalyser($this->fixturesPath() . '/alpha/src/AllowedDependencies.php');

        $this->assertSame([], $errors);
    }

    public function testIndirectAndDevRequirementsInSourceAreReportedAcrossAllUsageForms(): void
    {
        $deltaTip = 'Add "modules/delta": "*" to [require] in module [alpha]\'s composer.json and run [php artisan module:sync].';
        $gammaTip = 'Add "modules/gamma": "*" to [require] in module [alpha]\'s composer.json and run [php artisan module:sync].';

        $this->assertBoundaryErrors($this->fixturesPath() . '/alpha/src/UndeclaredDependencies.php', 'hypervel.module.undeclaredDependency', [
            [12, 'Module [alpha] uses ' . DeltaAttribute::class . ' from module [delta], which it does not require.', $deltaTip],
            [13, 'Module [alpha] uses ' . DeltaService::class . ' from module [delta], which it does not require.', $deltaTip],
            [16, 'Module [alpha] uses ' . DeltaService::class . ' from module [delta], which it does not require.', $deltaTip],
            [16, 'Module [alpha] uses ' . DeltaService::class . ' from module [delta], which it does not require.', $deltaTip],
            [18, 'Module [alpha] uses ' . DeltaService::class . ' from module [delta], which it does not require.', $deltaTip],
            [20, 'Module [alpha] uses ' . DeltaService::class . ' from module [delta], which it does not require.', $deltaTip],
            [24, 'Module [alpha] uses ' . GammaAttribute::class . ' from module [gamma], which it does not require.', $gammaTip],
            [25, 'Module [alpha] uses ' . GammaService::class . ' from module [gamma], which it does not require.', $gammaTip],
            [25, 'Module [alpha] uses ' . GammaService::class . ' from module [gamma], which it does not require.', $gammaTip],
            [27, 'Module [alpha] uses ' . GammaService::class . ' from module [gamma], which it does not require.', $gammaTip],
            [29, 'Module [alpha] uses ' . GammaService::class . ' from module [gamma], which it does not require.', $gammaTip],
        ]);
    }

    public function testModuleTestsMayUseRequireDevButNotUndeclaredModules(): void
    {
        $tip = 'Add "modules/delta": "*" to [require] or [require-dev] in module [alpha]\'s composer.json and run [php artisan module:sync].';

        $this->assertBoundaryErrors($this->fixturesPath() . '/alpha/tests/DevDependencyUsage.php', 'hypervel.module.undeclaredDependency', [
            [17, 'Module [alpha] uses ' . DeltaService::class . ' from module [delta], which it does not require.', $tip],
            [19, 'Module [alpha] uses ' . DeltaService::class . ' from module [delta], which it does not require.', $tip],
        ]);
    }

    public function testTraitCodeIsCheckedAgainstItsOwningModule(): void
    {
        $tip = 'Add "modules/gamma": "*" to [require] in module [beta]\'s composer.json and run [php artisan module:sync].';

        $this->assertBoundaryErrors([
            $this->fixturesPath() . '/alpha/tests/UsesBetaTrait.php',
            $this->fixturesPath() . '/beta/src/UsesGammaTrait.php',
        ], 'hypervel.module.undeclaredDependency', [
            [14, 'Module [beta] uses ' . GammaService::class . ' from module [gamma], which it does not require.', $tip],
            [16, 'Module [beta] uses ' . GammaService::class . ' from module [gamma], which it does not require.', $tip],
        ]);
    }

    public function testApplicationCodeUsingAnyModuleIsNotReported(): void
    {
        $errors = $this->runAnalyser($this->fixturesPath() . '/app/AppInternalsUsage.php');

        foreach ($errors as $error) {
            $this->assertNotSame('hypervel.module.undeclaredDependency', $error->getIdentifier());
        }
    }

    public function testCheckCanBeDisabledByParameter(): void
    {
        $errors = $this->runAnalyser(
            $this->fixturesPath() . '/alpha/src/UndeclaredDependencies.php',
            "parameters:\n    checkModuleDependencies: false\n",
        );

        $this->assertSame([], $errors);
    }
}
