<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules\Modules;

use Hypervel\PHPStan\Support\ModuleMap;
use Hypervel\PHPStan\Support\RuntimeInputs;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\ClassNameUsageLocation;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\RestrictedUsage\RestrictedUsage;

use function in_array;
use function sprintf;

/**
 * Reports when a module references a class from another module it does not require in composer.json.
 *
 * Only direct requirements count. Test files under a module's tests directory may also use
 * modules declared in require-dev.
 *
 * @internal
 */
#[Conditional(attribute: new AutowiredService, if: '%checkModuleDependencies%')]
class ModuleDependenciesExtension implements RestrictedClassNameUsageExtension
{
    /**
     * Create a new module dependencies extension instance.
     */
    public function __construct(
        private ModuleMap $moduleMap,
        private RuntimeInputs $runtimeInputs,
    ) {
    }

    /**
     * Check whether referencing the given class violates module dependency declarations.
     *
     * @param DependencyTracker&Scope $scope
     */
    public function isRestrictedClassNameUsage(
        ClassReflection $classReflection,
        Scope $scope,
        ClassNameUsageLocation $location,
    ): ?RestrictedUsage {
        if (! $this->moduleMap->hasModules()) {
            return null;
        }

        $file = $this->moduleMap->fileForScope($scope);
        $sourceModule = $this->moduleMap->forFile($file);
        $targetModule = $this->moduleMap->forClass($classReflection->getName());

        if ($sourceModule === null && $targetModule === null) {
            return null;
        }

        $this->runtimeInputs->track($scope);

        if ($sourceModule === null || $targetModule === null || $sourceModule->name === $targetModule->name) {
            return null;
        }

        if (in_array($targetModule->name, $sourceModule->requires, true)) {
            return null;
        }

        $isTestFile = $this->moduleMap->isTestFile($file);

        if ($isTestFile && in_array($targetModule->name, $sourceModule->devRequires, true)) {
            return null;
        }

        $section = $isTestFile ? '[require] or [require-dev]' : '[require]';

        return RestrictedUsage::create(
            sprintf(
                'Module [%s] uses %s from module [%s], which it does not require.',
                $sourceModule->name,
                $classReflection->getDisplayName(),
                $targetModule->name,
            ),
            'hypervel.module.undeclaredDependency',
            sprintf(
                'Add "%s": "*" to %s in module [%s]\'s composer.json and run [php artisan module:sync].',
                $targetModule->package,
                $section,
                $sourceModule->name,
            ),
        );
    }
}
