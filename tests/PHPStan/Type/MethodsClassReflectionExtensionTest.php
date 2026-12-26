<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Type;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Support\Facades\Schedule as ScheduleFacade;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Testing\TypeInferenceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function dirname;

class MethodsClassReflectionExtensionTest extends TypeInferenceTestCase
{
    public function testScheduleGroupMethodsAreStaticOnlyOnTheFacade(): void
    {
        $provider = $this->createReflectionProvider();
        $schedule = $provider->getClass(Schedule::class);
        $facade = $provider->getClass(ScheduleFacade::class);
        $scope = new OutOfClassScope;

        foreach (['daily', 'after', 'tagEvent'] as $method) {
            $this->assertFalse($schedule->getMethod($method, $scope)->isStatic(), $method);
            $this->assertTrue($facade->getMethod($method, $scope)->isStatic(), $method);
        }
    }

    #[DataProvider('dataFileAsserts')]
    public function testFileAsserts(
        string $assertType,
        string $file,
        mixed ...$args,
    ): void {
        $this->assertFileAsserts($assertType, $file, ...$args);
    }

    /** @return iterable<mixed> */
    public static function dataFileAsserts(): iterable
    {
        yield from self::gatherAssertTypes(__DIR__ . '/data/macros.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/dynamic-with-methods.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/fluent-methods.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/optional-methods.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/query-builder-methods.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/test-component.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/macroable-forwards-calls.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/macros-probe.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/bug-2657.php');
        yield from self::gatherAssertTypes(__DIR__ . '/data/macros-route-registrar.php');
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-tests.neon'];
    }
}
