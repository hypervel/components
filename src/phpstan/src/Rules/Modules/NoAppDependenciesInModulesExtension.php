<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules\Modules;

use Hypervel\PHPStan\Support\ModuleMap;
use Hypervel\PHPStan\Support\RuntimeInputs;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\ClassNameUsageLocation;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\RestrictedUsage\RestrictedUsage;

use function array_map;
use function in_array;
use function ltrim;
use function sprintf;
use function str_starts_with;
use function strtolower;

/**
 * Reports when module source code references classes in the application namespace.
 *
 * Modules that depend on the application cannot be extracted cleanly and create cycles with
 * application code. Specific application classes (such as App\Models\User) can be allowed
 * through moduleAllowedAppClasses. Test files are skipped.
 *
 * @internal
 */
#[Conditional(attribute: new AutowiredService, if: '%noAppDependenciesInModules%')]
class NoAppDependenciesInModulesExtension implements RestrictedClassNameUsageExtension
{
    /** @var list<string> */
    private array $allowedAppClasses;

    /**
     * Create a new no-app-dependencies-in-modules extension instance.
     *
     * @param list<string> $moduleAllowedAppClasses
     */
    public function __construct(
        private ModuleMap $moduleMap,
        private RuntimeInputs $runtimeInputs,
        #[AutowiredParameter]
        array $moduleAllowedAppClasses,
    ) {
        $this->allowedAppClasses = array_map(
            static fn (string $class): string => ltrim($class, '\\'),
            $moduleAllowedAppClasses,
        );
    }

    /**
     * Check whether referencing the given class creates a dependency from a module on the application.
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

        if ($sourceModule === null) {
            return null;
        }

        $this->runtimeInputs->track($scope);

        if ($this->moduleMap->isTestFile($file)) {
            return null;
        }

        $applicationNamespace = $this->moduleMap->applicationNamespace();

        if ($applicationNamespace === null) {
            return null;
        }

        $className = $classReflection->getName();

        if (! str_starts_with($className, $applicationNamespace)) {
            return null;
        }

        // Modules configured under the application root namespace (e.g. App\Modules\Blog) are
        // checked by the module dependency and internals rules, not treated as application code.
        if ($this->moduleMap->forClass($className) !== null) {
            return null;
        }

        if (in_array($className, $this->allowedAppClasses, true)) {
            return null;
        }

        return RestrictedUsage::create(
            sprintf(
                'Module [%s] depends on application %s %s.',
                $sourceModule->name,
                strtolower($classReflection->getClassTypeDescription()),
                $classReflection->getDisplayName(),
            ),
            'hypervel.module.appDependency',
            sprintf(
                'Depend on a contract or event instead, move shared code into a module, or allow [%s] in [moduleAllowedAppClasses].',
                $classReflection->getDisplayName(),
            ),
        );
    }
}
