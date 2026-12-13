<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules\Modules;

use Hypervel\PHPStan\Support\ModuleMap;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Support\Modules\Module;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\ClassNameUsageLocation;
use PHPStan\Rules\RestrictedUsage\RestrictedClassNameUsageExtension;
use PHPStan\Rules\RestrictedUsage\RestrictedUsage;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * Reports when code outside a module references a class that is not part of the module's public API.
 *
 * A module's classes are private by default unless marked @api or placed under one of the
 * configured public namespaces directly below the module's root namespace. @internal always
 * makes a class private. Test files are skipped.
 *
 * @internal
 */
#[Conditional(attribute: new AutowiredService, if: '%checkModuleInternals%')]
class ModuleInternalsExtension implements RestrictedClassNameUsageExtension
{
    /** @var list<string> */
    private array $publicNamespaces;

    /**
     * Create a new module internals extension instance.
     *
     * @param list<string> $modulePublicNamespaces
     */
    public function __construct(
        private ModuleMap $moduleMap,
        private RuntimeInputs $runtimeInputs,
        #[AutowiredParameter]
        array $modulePublicNamespaces,
    ) {
        $this->publicNamespaces = array_values(array_filter(
            array_map(static fn (string $namespace): string => trim($namespace, '\\'), $modulePublicNamespaces),
            static fn (string $namespace): bool => $namespace !== '',
        ));
    }

    /**
     * Check whether referencing the given class accesses an internal class of another module.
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

        if ($targetModule === null || $sourceModule?->name === $targetModule->name) {
            return null;
        }

        if ($this->moduleMap->isTestFile($file)) {
            return null;
        }

        if ($this->isPublic($classReflection, $targetModule)) {
            return null;
        }

        $type = strtolower($classReflection->getClassTypeDescription());

        $message = $sourceModule !== null
            ? sprintf(
                'Module [%s] accesses internal %s %s of module [%s].',
                $sourceModule->name,
                $type,
                $classReflection->getDisplayName(),
                $targetModule->name,
            )
            : sprintf(
                'Code outside module [%s] accesses its internal %s %s.',
                $targetModule->name,
                $type,
                $classReflection->getDisplayName(),
            );

        if ($classReflection->isInternal()) {
            $tip = sprintf(
                'Use a public class from module [%s], or remove @internal from %s.',
                $targetModule->name,
                $classReflection->getDisplayName(),
            );
        } elseif ($this->publicNamespaces !== []) {
            $tip = sprintf(
                'Mark %s with @api, move it into a public namespace (%s), or depend on a contract or event from module [%s] instead.',
                $classReflection->getDisplayName(),
                implode(', ', $this->publicNamespaces),
                $targetModule->name,
            );
        } else {
            $tip = sprintf(
                'Mark %s with @api or depend on a public class from module [%s] instead.',
                $classReflection->getDisplayName(),
                $targetModule->name,
            );
        }

        return RestrictedUsage::create($message, 'hypervel.module.internalAccess', $tip);
    }

    /**
     * Determine whether the class is part of its owning module's public API.
     */
    private function isPublic(ClassReflection $classReflection, Module $module): bool
    {
        if ($classReflection->isInternal()) {
            return false;
        }

        if ($this->hasApiTag($classReflection)) {
            return true;
        }

        $rootNamespace = $module->namespace();
        $className = $classReflection->getName();

        foreach ($this->publicNamespaces as $namespace) {
            if (str_starts_with($className, $rootNamespace . $namespace . '\\')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the class declares an @api PHPDoc tag.
     */
    private function hasApiTag(ClassReflection $classReflection): bool
    {
        $resolvedPhpDoc = $classReflection->getResolvedPhpDoc();

        if ($resolvedPhpDoc === null) {
            return false;
        }

        foreach ($resolvedPhpDoc->getPhpDocNodes() as $phpDocNode) {
            if ($phpDocNode->getTagsByName('@api') !== []) {
                return true;
            }
        }

        return false;
    }
}
