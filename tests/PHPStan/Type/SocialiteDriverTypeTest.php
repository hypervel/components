<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Type;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\PHPStan\ReturnTypes\SocialiteDriverHelper;
use Hypervel\Socialite\Contracts\Factory;
use Hypervel\Socialite\SocialiteManager;
use LogicException;
use PHPStan\Testing\TypeInferenceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SocialiteDrivers\SamlProvider;

class SocialiteDriverTypeTest extends TypeInferenceTestCase
{
    #[DataProvider('dataFileAsserts')]
    public function testFileAsserts(
        string $assertType,
        string $file,
        mixed ...$args,
    ): void {
        $this->assertFileAsserts($assertType, $file, ...$args);
    }

    /**
     * Get the fixtures' type assertions, analyzed against this test's own Socialite setup.
     *
     * @return iterable<mixed>
     */
    public static function dataFileAsserts(): iterable
    {
        $app = new Container;
        $app->instance(ContainerContract::class, $app);
        $app->instance('config', new Repository);
        $app->alias(SocialiteManager::class, Factory::class);

        /** @var SocialiteManager $manager */
        $manager = $app->make(Factory::class);
        $manager->extend('saml', static fn (): SamlProvider => throw new LogicException('Analysis never creates providers.'));
        $manager->extend('untyped', static fn () => throw new LogicException('Analysis never creates providers.'));

        // This test's own config file gives it its own instance of the helper, so the swapped
        // container and its cached provider types never reach other tests.
        self::getContainer()->getByType(SocialiteDriverHelper::class)->setContainer($app);

        yield from self::gatherAssertTypes(__DIR__ . '/data/socialite-drivers.php');
    }

    /**
     * Get the analyzer configuration files for this test.
     *
     * @return string[]
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/phpstan-socialite-drivers.neon'];
    }
}
