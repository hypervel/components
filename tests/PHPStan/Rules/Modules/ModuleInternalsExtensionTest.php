<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Modules;

use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\Nested\SubService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\PublicAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Contracts\PublicService;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Database\Seeders\DatabaseSeeder;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Events\InternalEvent;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalAttribute;
use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalService;

use function file_put_contents;
use function is_dir;
use function mkdir;
use function unlink;

class ModuleInternalsExtensionTest extends ModuleBoundaryTestCase
{
    public function testPrivateAndInternalClassesAreReportedAcrossAllUsageForms(): void
    {
        $defaultNamespaces = 'Contracts, Data, Database\Seeders, Enums, Events, Exceptions, Facades';
        $attributeTip = 'Mark ' . InternalAttribute::class . " with @api, move it into a public namespace ({$defaultNamespaces}), or depend on a contract or event from module [beta] instead.";
        $serviceTip = 'Mark ' . InternalService::class . " with @api, move it into a public namespace ({$defaultNamespaces}), or depend on a contract or event from module [beta] instead.";
        $internalTip = 'Use a public class from module [beta], or remove @internal from ' . InternalEvent::class . '.';

        $this->assertBoundaryErrors($this->fixturesPath() . '/alpha/src/InternalsUsage.php', 'hypervel.module.internalAccess', [
            [19, 'Module [alpha] accesses internal class ' . InternalAttribute::class . ' of module [beta].', $attributeTip],
            [20, 'Module [alpha] accesses internal class ' . InternalService::class . ' of module [beta].', $serviceTip],
            [34, 'Module [alpha] accesses internal class ' . InternalEvent::class . ' of module [beta].', $internalTip],
            [34, 'Module [alpha] accesses internal class ' . InternalService::class . ' of module [beta].', $serviceTip],
            [34, 'Module [alpha] accesses internal class ' . InternalService::class . ' of module [beta].', $serviceTip],
            [36, 'Module [alpha] accesses internal class ' . InternalService::class . ' of module [beta].', $serviceTip],
            [37, 'Module [alpha] accesses internal class ' . InternalEvent::class . ' of module [beta].', $internalTip],
            [39, 'Module [alpha] accesses internal class ' . InternalService::class . ' of module [beta].', $serviceTip],
        ]);
    }

    public function testOwnModuleInternalClassesAreAllowed(): void
    {
        $errors = $this->runAnalyser($this->fixturesPath() . '/beta/src/OwnInternalUsage.php');

        $this->assertSame([], $errors);
    }

    public function testApplicationCodeAccessingModuleInternalsIsReported(): void
    {
        $defaultNamespaces = 'Contracts, Data, Database\Seeders, Enums, Events, Exceptions, Facades';
        $serviceTip = 'Mark ' . InternalService::class . " with @api, move it into a public namespace ({$defaultNamespaces}), or depend on a contract or event from module [beta] instead.";
        $internalTip = 'Use a public class from module [beta], or remove @internal from ' . InternalEvent::class . '.';

        $this->assertBoundaryErrors($this->fixturesPath() . '/app/AppInternalsUsage.php', 'hypervel.module.internalAccess', [
            [25, 'Code outside module [beta] accesses its internal class ' . InternalService::class . '.', $serviceTip],
            [27, 'Code outside module [beta] accesses its internal class ' . InternalEvent::class . '.', $internalTip],
            [29, 'Code outside module [beta] accesses its internal class ' . InternalService::class . '.', $serviceTip],
        ]);
    }

    public function testModuleAndApplicationTestFilesAreSkipped(): void
    {
        $this->assertSame([], $this->runAnalyser($this->fixturesPath() . '/alpha/tests/InternalAccessInModule.php'));

        $testsDir = Container::getInstance()->make(Application::class)->basePath('tests');

        if (! is_dir($testsDir)) {
            mkdir($testsDir, 0777, true);
        }

        $appTestFile = $testsDir . '/AppInternalAccessTestFixture.php';
        file_put_contents($appTestFile, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Tests\Feature;

            use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Events\InternalEvent;
            use Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Beta\Support\InternalService;

            class AppInternalAccessTestFixture
            {
                public function run(): InternalService
                {
                    InternalEvent::dispatch();

                    return new InternalService;
                }
            }
            PHP);

        try {
            $this->assertSame([], $this->runAnalyser($appTestFile));
        } finally {
            unlink($appTestFile);
        }
    }

    public function testCustomModulePublicNamespacesChangeVisibility(): void
    {
        $tipFor = static fn (string $class): string => "Mark {$class} with @api, move it into a public namespace (Support), or depend on a contract or event from module [beta] instead.";
        $internalTip = 'Use a public class from module [beta], or remove @internal from ' . InternalEvent::class . '.';

        $this->assertBoundaryErrors(
            $this->fixturesPath() . '/alpha/src/InternalsUsage.php',
            'hypervel.module.internalAccess',
            [
                [17, 'Module [alpha] accesses internal class ' . PublicAttribute::class . ' of module [beta].', $tipFor(PublicAttribute::class)],
                [22, 'Module [alpha] accesses internal class ' . SubService::class . ' of module [beta].', $tipFor(SubService::class)],
                [22, 'Module [alpha] accesses internal class ' . PublicService::class . ' of module [beta].', $tipFor(PublicService::class)],
                [24, 'Module [alpha] accesses internal class ' . PublicService::class . ' of module [beta].', $tipFor(PublicService::class)],
                [25, 'Module [alpha] accesses internal class ' . DatabaseSeeder::class . ' of module [beta].', $tipFor(DatabaseSeeder::class)],
                [34, 'Module [alpha] accesses internal class ' . InternalEvent::class . ' of module [beta].', $internalTip],
                [37, 'Module [alpha] accesses internal class ' . InternalEvent::class . ' of module [beta].', $internalTip],
            ],
            "parameters:\n    modulePublicNamespaces!:\n        - Support\n",
        );
    }

    public function testCheckCanBeDisabledByParameter(): void
    {
        $errors = $this->runAnalyser(
            $this->fixturesPath() . '/alpha/src/InternalsUsage.php',
            "parameters:\n    checkModuleInternals: false\n",
        );

        $this->assertSame([], $errors);
    }
}
