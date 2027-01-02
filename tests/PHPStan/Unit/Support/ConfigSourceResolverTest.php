<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Unit\Support;

use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Bootstrap\LoadConfiguration;
use Hypervel\Foundation\Configuration\ConfigMutationTracker;
use Hypervel\PHPStan\Support\ConfigSourceResolver;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\CallableCreationProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\CallbackCallableProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\DynamicCallbackWriteProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\DynamicDirectWriteProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\DynamicMergeKeyProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\EscapingCallbackProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\MergeCallableProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\ReadCallableCallbackProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\ReorderedArgumentsProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\UnpackedCallbackWriteProvider;
use Hypervel\Tests\PHPStan\Fixtures\Config\Writes\UnrecognizedFlowProvider;
use Hypervel\Tests\PHPStan\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPStan\File\FileHelper;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function dirname;
use function ksort;

class ConfigSourceResolverTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Writes that would leave a key unbounded make every lookup unknown; flows the
     * static pass leaves to the tracker do not.
     *
     * @param class-string<ServiceProvider> $providerClass
     */
    #[DataProvider('providerWrites')]
    public function testUnknownWrites(string $providerClass, bool $unknownWrites): void
    {
        $this->assertSame($unknownWrites, $this->createResolver($providerClass)->hasUnknownWrites());
    }

    /**
     * @return array<string, array{class-string<ServiceProvider>, bool}>
     */
    public static function providerWrites(): array
    {
        return [
            'dynamic key in a callback' => [DynamicCallbackWriteProvider::class, true],
            'dynamic key written directly' => [DynamicDirectWriteProvider::class, true],
            'callback repository passed on' => [EscapingCallbackProvider::class, true],
            'unpacked arguments in a callback' => [UnpackedCallbackWriteProvider::class, true],
            'callable created in a callback' => [CallbackCallableProvider::class, true],
            'callable created from a merge method' => [MergeCallableProvider::class, true],
            'dynamic merge key' => [DynamicMergeKeyProvider::class, true],
            'unrelated container use and a local repository' => [UnrecognizedFlowProvider::class, false],
        ];
    }

    /**
     * An anonymous provider cannot be reflected by name, so what it writes is unknown.
     */
    public function testAnonymousProviderWritesAreUnknown(): void
    {
        $provider = new class(Double::for(Application::class, override: true)->strict()->instance()) extends ServiceProvider {};

        $this->assertTrue($this->createResolver($provider::class)->hasUnknownWrites());
    }

    /**
     * Named arguments bind by name, creating a callable outside a callback writes nothing,
     * and a callable created from a read method only reads.
     *
     * @param class-string<ServiceProvider> $providerClass
     * @param list<string> $writtenKeys
     */
    #[DataProvider('providerWrittenKeys')]
    public function testWrittenKeys(string $providerClass, array $writtenKeys): void
    {
        $resolver = $this->createResolver($providerClass);

        $this->assertFalse($resolver->hasUnknownWrites());
        $this->assertSame($writtenKeys, $resolver->getWrittenKeys());
    }

    /**
     * @return array<string, array{class-string<ServiceProvider>, list<string>}>
     */
    public static function providerWrittenKeys(): array
    {
        return [
            'reordered arguments' => [ReorderedArgumentsProvider::class, ['package.callback', 'package.offset', 'package.helper', 'package.resolved', 'package.made']],
            'created callables' => [CallableCreationProvider::class, []],
            'read callable in a callback' => [ReadCallableCallbackProvider::class, ['package.copy']],
            'tenancy service provider' => [TenancyServiceProvider::class, ['queue.connections.tenancy-data', 'cache.stores.tenant']],
        ];
    }

    public function testCreatingCallableFromHelperDoesNotMakeItsMergeDefinite(): void
    {
        $merges = $this->createResolver(MergeCallableProvider::class)->getMerges();

        $this->assertCount(1, $merges);
        $this->assertSame('partial', $merges[0]['key']);
        $this->assertFalse($merges[0]['definite']);
    }

    public function testDynamicMergeKeyKeepsItsPackageConfigFile(): void
    {
        $resolver = $this->createResolver(DynamicMergeKeyProvider::class);

        $this->assertSame([], $resolver->getMerges());
        $this->assertTrue($resolver->isPackageConfigFile(dirname(__DIR__, 2) . '/Fixtures/Config/config/package.php'));
    }

    /**
     * A key's value can come from a file for any prefix of it, files below it, the framework's
     * file and a package file merged into an overlapping key.
     */
    public function testKeySources(): void
    {
        $resolver = $this->createResolver(MergeCallableProvider::class);
        $fileHelper = PHPStanTestCase::getContainer()->getByType(FileHelper::class);

        $expected = [
            '/app/config/partial.php' => false,
            '/app/config/partial/option.php' => false,
            '/app/config/partial/option' => true,
            $fileHelper->normalizePath(LoadConfiguration::frameworkConfigPath() . '/partial.php') => false,
            $fileHelper->normalizePath(dirname(__DIR__, 2) . '/Fixtures/Config/config/partial.php') => false,
        ];
        $sources = $resolver->getKeySources('partial.option', ['/app/config']);
        ksort($expected);
        ksort($sources);

        $this->assertSame($expected, $sources);
        $this->assertArrayNotHasKey(
            $fileHelper->normalizePath(dirname(__DIR__, 2) . '/Fixtures/Config/config/partial.php'),
            $resolver->getKeySources('other', ['/app/config']),
        );
    }

    /**
     * Create a resolver whose application has loaded only the given provider.
     *
     * @param class-string<ServiceProvider> $providerClass
     */
    private function createResolver(string $providerClass): ConfigSourceResolver
    {
        $app = Double::for(Application::class, override: true)->strict();
        $provider = new $providerClass($app->instance());

        $app->allows('getProviders')->with(ServiceProvider::class)->returns([$providerClass => $provider]);
        $app->allows('make')->with(ConfigMutationTracker::class)->returns(new ConfigMutationTracker);
        $app->allows('make')->with(ProviderRegistrations::class)->returns(new ProviderRegistrations);
        $app->allows('configPath')->returns(__DIR__ . '/missing-config');
        $app->allows('shouldMergeFrameworkConfiguration')->returns(true);

        $container = new Container;
        $container->instance(Application::class, $app->instance());

        $phpstan = PHPStanTestCase::getContainer();
        $resolver = new ConfigSourceResolver(
            $phpstan->getByType(FileHelper::class),
            $phpstan->getService('currentPhpVersionSimpleDirectParser'),
            PHPStanTestCase::createReflectionProvider(),
            [],
        );
        $resolver->setContainer($container);

        return $resolver;
    }
}
