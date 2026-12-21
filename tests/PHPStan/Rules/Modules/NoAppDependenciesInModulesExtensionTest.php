<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Modules;

use App\Attributes\AppAttribute;
use App\Post;
use App\User;

class NoAppDependenciesInModulesExtensionTest extends ModuleBoundaryTestCase
{
    public function testApplicationNamespaceUsesAreReportedAcrossAllUsageForms(): void
    {
        $tipFor = static fn (string $class): string => "Depend on a contract or event instead, move shared code into a module, or allow [{$class}] in [moduleAllowedAppClasses].";

        $this->assertBoundaryErrors($this->fixturesPath() . '/alpha/src/AppDependencyUsage.php', 'hypervel.module.appDependency', [
            [11, 'Module [alpha] depends on application class ' . AppAttribute::class . '.', $tipFor(AppAttribute::class)],
            [12, 'Module [alpha] depends on application class ' . Post::class . '.', $tipFor(Post::class)],
            [18, 'Module [alpha] depends on application class ' . Post::class . '.', $tipFor(Post::class)],
            [18, 'Module [alpha] depends on application class ' . User::class . '.', $tipFor(User::class)],
            [18, 'Module [alpha] depends on application class ' . User::class . '.', $tipFor(User::class)],
            [20, 'Module [alpha] depends on application class ' . User::class . '.', $tipFor(User::class)],
            [21, 'Module [alpha] depends on application class ' . Post::class . '.', $tipFor(Post::class)],
            [23, 'Module [alpha] depends on application class ' . User::class . '.', $tipFor(User::class)],
        ]);
    }

    public function testAllowedAppClassesAreSkipped(): void
    {
        $tipFor = static fn (string $class): string => "Depend on a contract or event instead, move shared code into a module, or allow [{$class}] in [moduleAllowedAppClasses].";

        $this->assertBoundaryErrors(
            $this->fixturesPath() . '/alpha/src/AppDependencyUsage.php',
            'hypervel.module.appDependency',
            [
                [11, 'Module [alpha] depends on application class ' . AppAttribute::class . '.', $tipFor(AppAttribute::class)],
                [12, 'Module [alpha] depends on application class ' . Post::class . '.', $tipFor(Post::class)],
                [18, 'Module [alpha] depends on application class ' . Post::class . '.', $tipFor(Post::class)],
                [21, 'Module [alpha] depends on application class ' . Post::class . '.', $tipFor(Post::class)],
            ],
            "parameters:\n    moduleAllowedAppClasses:\n        - App\\User\n",
        );
    }

    public function testModuleSharingApplicationRootNamespaceIsNotFlaggedAsAppDependency(): void
    {
        $errors = $this->runAnalyser($this->fixturesPath() . '/alpha/src/AppNamespacedModuleUsage.php');

        $this->assertSame([], $errors);
    }

    public function testModuleTestFilesAreSkipped(): void
    {
        $errors = $this->runAnalyser($this->fixturesPath() . '/alpha/tests/AppDependencyInModule.php');

        $this->assertSame([], $errors);
    }

    public function testApplicationCodeUsingApplicationClassesIsAllowed(): void
    {
        $errors = $this->runAnalyser($this->fixturesPath() . '/app/AppUsesApp.php');

        $this->assertSame([], $errors);
    }

    public function testCheckCanBeDisabledByParameter(): void
    {
        $errors = $this->runAnalyser(
            $this->fixturesPath() . '/alpha/src/AppDependencyUsage.php',
            "parameters:\n    noAppDependenciesInModules: false\n",
        );

        $this->assertSame([], $errors);
    }
}
