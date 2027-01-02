<?php

declare(strict_types=1);

namespace Hypervel\Tests\Di\Bootstrap;

use Composer\Autoload\ClassLoader;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Di\Aop\AbstractAspect;
use Hypervel\Di\Aop\AspectCollector;
use Hypervel\Di\Aop\AstVisitorRegistry;
use Hypervel\Di\Aop\ProceedingJoinPoint;
use Hypervel\Di\Aop\ProxyCallVisitor;
use Hypervel\Di\Aop\VisitorMetadata;
use Hypervel\Di\Bootstrap\GenerateProxies;
use Hypervel\Di\ClassMap\ClassMapManager;
use Hypervel\Di\Exceptions\InvalidDefinitionException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Support\Composer;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PhpParser\NodeVisitorAbstract;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Throwable;

use function array_keys;
use function basename;
use function bin2hex;
use function class_exists;
use function dirname;
use function file;
use function filemtime;
use function random_bytes;
use function realpath;
use function strrpos;
use function substr;
use function touch;

class GenerateProxiesTest extends TestCase
{
    use VerifiesDoubles;

    private ClassLoader $originalLoader;

    private ClassLoader $loader;

    private Filesystem $filesystem;

    private string $tempDirectory;

    /**
     * Prepare an isolated Composer loader and proxy directory.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDirectory = ParallelTesting::tempDir('GenerateProxiesTest');
        $this->filesystem->deleteDirectory($this->tempDirectory);
        $this->filesystem->ensureDirectoryExists($this->tempDirectory);

        $this->originalLoader = Composer::getLoader();
        $this->loader = new ClassLoader;
        $this->loader->register();
        Composer::setLoader($this->loader);
        IsolatedProxyGenerator::flushState();
    }

    /**
     * Unregister the fixture loaders and remove generated files.
     */
    protected function tearDown(): void
    {
        $this->loader->unregister();
        Composer::setLoader($this->originalLoader);
        IsolatedProxyGenerator::flushState();
        $this->filesystem->deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    #[DataProvider('bootstrapAspectCases')]
    public function testBootstrapClosesRegistration(string $aspects): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir) use ($aspects): void {
            $app = Double::for(ApplicationContract::class, override: true)->strict();

            if ($aspects === 'none') {
                $app->expects('bootstrapPath')->never();
            } else {
                AspectCollector::setAround(OverrideSourceAspect::class, [
                    $aspects === 'matching' ? $className . '::value' : 'Missing\Target',
                ]);
                $app->allows('bootstrapPath')->with('cache/aop')->returns($proxyDir);
            }

            (new IsolatedProxyGenerator)->bootstrap($app->instance());

            $this->assertSame($aspects !== 'none', AstVisitorRegistry::exists(ProxyCallVisitor::class));
            if ($aspects === 'matching') {
                $this->assertSame('intercepted:original-source', (new $className)->value());
            }

            try {
                AspectCollector::setAround('LateAspect', [$className . '::value']);
                $this->fail('Application bootstrap must close aspect registration.');
            } catch (InvalidDefinitionException $exception) {
                $this->assertStringContainsString('register()', $exception->getMessage());
            }

            try {
                ClassMapManager::add([$className => $overrideFile]);
                $this->fail('Application bootstrap must close class map registration.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('after proxy generation', $exception->getMessage());
            }
        });
    }

    /**
     * Provide application bootstraps with and without proxy targets.
     */
    public static function bootstrapAspectCases(): array
    {
        return [['none'], ['unmatched'], ['matching']];
    }

    public function testRegistersProxyCallVisitorWhenAspectsExist(): void
    {
        AspectCollector::setAround('SomeAspect', ['SomeNonExistentClass']);

        (new IsolatedProxyGenerator)->generate($this->tempDirectory . '/aop');

        $this->assertTrue(AstVisitorRegistry::exists(ProxyCallVisitor::class));
    }

    public function testBuildClassMapResolvesPsr4ClassesViaFindFile(): void
    {
        $testClass = Composer::class;
        $this->loader->addPsr4('Hypervel\Support\\', [__DIR__ . '/../../../src/support/src/']);

        $this->assertArrayNotHasKey($testClass, $this->loader->getClassMap());
        $this->assertNotFalse($this->loader->findFile($testClass));

        AspectCollector::setAround('TestAspect', [$testClass . '::getLoader']);

        $classMap = $this->buildClassMap();

        $this->assertArrayHasKey($testClass, $classMap);
        $this->assertStringContainsString('Composer.php', $classMap[$testClass]);
    }

    public function testBuildClassMapSkipsWildcardRules(): void
    {
        $this->loader->addClassMap(['Existing\ClassName' => '/tmp/existing.php']);
        AspectCollector::setAround('TestAspect', ['App\Services\*']);

        $this->assertSame($this->loader->getClassMap(), $this->buildClassMap());
    }

    public function testBuildClassMapDoesNotDuplicateExistingEntries(): void
    {
        $this->loader->addClassMap(['Existing\ClassName' => '/tmp/existing.php']);
        AspectCollector::setAround('TestAspect', ['Existing\ClassName::method']);

        $this->assertSame('/tmp/existing.php', $this->buildClassMap()['Existing\ClassName']);
    }

    public function testBuildClassMapExtractsClassNameFromMethodRule(): void
    {
        $this->loader->addClassMap([Composer::class => __DIR__ . '/../../../src/support/src/Composer.php']);
        AspectCollector::setAround('TestAspect', [Composer::class . '::getLoader']);

        $this->assertArrayHasKey(Composer::class, $this->buildClassMap());
    }

    public function testBuildClassMapHandlesClassRuleWithoutMethod(): void
    {
        $this->loader->addClassMap([Composer::class => __DIR__ . '/../../../src/support/src/Composer.php']);
        AspectCollector::setAround('TestAspect', [Composer::class]);

        $this->assertArrayHasKey(Composer::class, $this->buildClassMap());
    }

    public function testBuildClassMapSkipsUnresolvableClasses(): void
    {
        AspectCollector::setAround('TestAspect', ['Totally\NonExistent\Class123::method']);

        $this->assertArrayNotHasKey('Totally\NonExistent\Class123', $this->buildClassMap());
    }

    public function testDoesNotRegisterProxyCallVisitorTwice(): void
    {
        AspectCollector::setAround('SomeAspect', ['SomeNonExistentClass']);
        AstVisitorRegistry::insert(ProxyCallVisitor::class);

        (new IsolatedProxyGenerator)->generate($this->tempDirectory . '/aop');

        $queue = clone AstVisitorRegistry::getQueue();
        $count = 0;

        foreach ($queue as $item) {
            if ($item === ProxyCallVisitor::class) {
                ++$count;
            }
        }

        $this->assertSame(1, $count);
    }

    public function testRegeneratesDeletedProxyFilesFromTheApplicationSourceMap(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className . '::value']);

            (new IsolatedProxyGenerator)->generate($proxyDir);

            $proxyFile = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->assertFileExists($proxyFile);

            $this->filesystem->deleteDirectory($proxyDir);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertFileExists($proxyFile);
            $this->assertStringContainsString('original-source', $this->filesystem->get($proxyFile));
        });
    }

    public function testPublishesProxiesWithoutChangingTheApplicationClassMap(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            $this->loader->addClassMap(['Unrelated\ClassName' => '/unrelated/ClassName.php']);
            $originalMap = $this->loader->getClassMap();
            AspectCollector::setAround('TestAspect', [$className . '::value']);

            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertSame($originalMap, $this->loader->getClassMap());
            $this->assertSame([$className], array_keys(IsolatedProxyGenerator::getProxyMap()));
            $this->assertFileExists(IsolatedProxyGenerator::getProxyMap()[$className]);
        });
    }

    public function testReleasesSharingStorageKeepTheirOwnProxyFiles(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            $first = new Application($this->tempDirectory . '/release-first');
            $first->useStoragePath($this->tempDirectory . '/shared-storage');
            $second = new Application($this->tempDirectory . '/release-second');
            $second->useStoragePath($this->tempDirectory . '/shared-storage');
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::value']);

            (new IsolatedProxyGenerator)->bootstrap($first);
            $firstProxy = IsolatedProxyGenerator::getProxyMap()[$className];

            $this->writeProxySource($overrideFile, $className, 'second-release');
            $this->loader->addClassMap([$className => $overrideFile]);
            (new IsolatedProxyGenerator)->bootstrap($second);

            $secondProxy = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->assertSame($first->bootstrapPath('cache/aop'), dirname($firstProxy));
            $this->assertSame($second->bootstrapPath('cache/aop'), dirname($secondProxy));
            require $firstProxy;

            $this->assertSame('intercepted:original-source', (new $className)->value());
            $this->assertSame([
                realpath($firstProxy) => realpath($sourceFile),
                realpath($secondProxy) => realpath($overrideFile),
            ], IsolatedProxyGenerator::proxySources());
        });
    }

    public function testSelectsMixedExactAndWildcardRulesInOrderWithoutDuplicates(): void
    {
        $prefix = 'Hypervel\Tests\Di\Bootstrap\Fixtures\Mixed' . bin2hex(random_bytes(4));
        $classes = [$prefix . '\First', $prefix . '\Second', $prefix . '\Other'];
        $sources = [];
        foreach ($classes as $index => $className) {
            $source = $this->tempDirectory . '/Mixed' . $index . '.php';
            $this->writeProxySource($source, $className, (string) $index);
            $sources[$className] = $source;
        }
        $this->loader->addClassMap($sources);
        AspectCollector::setAround('TestAspect', [
            $classes[1] . '::val*',
            $prefix . '\F*::value',
            $classes[1],
            $prefix . '\Missing*',
        ]);

        (new IsolatedProxyGenerator)->generate($this->tempDirectory . '/aop');

        $this->assertSame(
            [$classes[1], $classes[0]],
            array_keys(IsolatedProxyGenerator::getProxyMap())
        );
        $this->assertSame($sources[$classes[2]], $this->loader->getClassMap()[$classes[2]]);
        $firstProxy = $this->filesystem->get(IsolatedProxyGenerator::getProxyMap()[$classes[0]]);
        $secondProxy = $this->filesystem->get(IsolatedProxyGenerator::getProxyMap()[$classes[1]]);
        $this->assertStringContainsString('ProxyDispatcher::dispatch', $firstProxy);
        $this->assertStringContainsString('ProxyDispatcher::dispatch', $secondProxy);
    }

    public function testRejectsTargetsLoadedBeforeProxyGeneration(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            $this->assertTrue(class_exists($className));
            AspectCollector::setAround('TestAspect', [$className . '::value']);

            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage($className);
            $this->expectExceptionMessage('register()');
            (new IsolatedProxyGenerator)->generate($proxyDir);
        });
    }

    public function testLoadedProxiesAllowRegenerationSubsetRulesAndUnrelatedAspects(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className]);
            (new IsolatedProxyGenerator)->generate($proxyDir);
            $this->assertTrue(class_exists($className));
            (new IsolatedProxyGenerator)->generate($proxyDir);

            AspectCollector::forgetAspect('TestAspect');
            AspectCollector::setAround('TestAspect', [$className . '::val*']);
            AspectCollector::setAround('UnrelatedAspect', ['Missing\UnrelatedTarget']);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertNotSame($sourceFile, (new ReflectionMethod($className, 'value'))->getFileName());
        });
    }

    public function testLoadedProxyRejectsAdditionalMethodRequirements(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className . '::value']);
            (new IsolatedProxyGenerator)->generate($proxyDir);
            $this->assertTrue(class_exists($className));

            AspectCollector::setAround('TestAspect', [$className]);
            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage($className . '::other');
            (new IsolatedProxyGenerator)->generate($proxyDir);
        });
    }

    public function testRegeneratesPsr4ProxiesWithoutChangingSourceResolution(): void
    {
        $this->withPsr4ProxyFixture(function (string $className, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className . '::value']);

            (new IsolatedProxyGenerator)->generate($proxyDir);

            $proxyFile = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->assertFileExists($proxyFile);

            $source = $this->loader->findFile($className);
            $this->assertSame($source, $this->buildClassMap()[$className]);
            $this->assertNotSame($source, $proxyFile);

            $this->filesystem->deleteDirectory($proxyDir);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertFileExists($proxyFile);
            $this->assertStringContainsString('psr4-source', $this->filesystem->get($proxyFile));
        });
    }

    public function testRegeneratesProxyWhenSourceChangesWithoutAnMtimeChange(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className . '::value']);

            (new IsolatedProxyGenerator)->generate($proxyDir);
            $originalProxy = IsolatedProxyGenerator::getProxyMap()[$className];
            $sourceMtime = filemtime($sourceFile);

            $this->writeProxySource($sourceFile, $className, 'same-mtime-source');
            touch($sourceFile, $sourceMtime);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $proxyFile = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->assertSame($originalProxy, $proxyFile);
            $this->assertStringContainsString('same-mtime-source', $this->filesystem->get($proxyFile));
        });
    }

    public function testRegeneratesProxyWhenSourcePathChanges(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className . '::value']);

            (new IsolatedProxyGenerator)->generate($proxyDir);
            $originalProxy = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->writeProxySource($overrideFile, $className, 'override-source');
            touch($overrideFile, (int) filemtime($sourceFile) - 100);
            $this->loader->addClassMap([$className => $overrideFile]);

            (new IsolatedProxyGenerator)->generate($proxyDir);

            $proxyFile = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->assertNotSame($originalProxy, $proxyFile);
            $this->assertStringContainsString('original-source', $this->filesystem->get($originalProxy));
            $this->assertStringContainsString('override-source', $this->filesystem->get($proxyFile));
        });
    }

    public function testReplacementProxyDoesNotOverwriteTheOrdinaryProxy(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::value']);

            (new IsolatedProxyGenerator)->generate($proxyDir);
            $ordinaryProxy = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->writeProxySource($overrideFile, $className, 'override-source');
            ClassMapManager::add([$className => $overrideFile]);

            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertSame('intercepted:override-source', (new $className)->value());
            $this->assertStringContainsString('original-source', $this->filesystem->get($ordinaryProxy));
            $this->assertSame([$className => $overrideFile], ClassMapManager::getEntries());
            $replacementProxy = (new ReflectionMethod($className, 'value'))->getFileName();
            $this->assertNotSame($ordinaryProxy, $replacementProxy);
            $this->assertSame([
                realpath($ordinaryProxy) => realpath($sourceFile),
                $replacementProxy => realpath($overrideFile),
            ], IsolatedProxyGenerator::proxySources());
        });
    }

    #[DataProvider('ordinaryProxyCases')]
    public function testUnloadedReplacementProxyDoesNotSurviveReset(bool $ordinaryProxyExists): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir) use ($ordinaryProxyExists): void {
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::value']);

            if ($ordinaryProxyExists) {
                (new IsolatedProxyGenerator)->generate($proxyDir);
            }

            $this->writeProxySource($overrideFile, $className, 'override-source');
            ClassMapManager::add([$className => $overrideFile]);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            ClassMapManager::flushState();
            AspectCollector::flushState();

            $this->assertSame('original-source', (new $className)->value());
        });
    }

    /**
     * Provide reset cases with and without a previously generated ordinary proxy.
     */
    public static function ordinaryProxyCases(): array
    {
        return [[false], [true]];
    }

    public function testLoadedOverrideProxyAcceptsOnlyItsOriginalSourceAfterReset(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            $this->writeProxySource($overrideFile, $className, 'override-source');
            ClassMapManager::add([$className => $overrideFile]);
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::value']);
            (new IsolatedProxyGenerator)->generate($proxyDir);
            $this->assertSame('intercepted:override-source', (new $className)->value());

            ClassMapManager::flushState();
            ClassMapManager::add([$className => $overrideFile]);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertSame('intercepted:override-source', (new $className)->value());

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains('Cannot override class map');

            ClassMapManager::add([$className => $sourceFile]);
        });
    }

    public function testProxyKeepsPriorityOverAnOverrideRegisteredAfterReset(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            $this->writeProxySource($overrideFile, $className, 'override-source');
            ClassMapManager::add([$className => $overrideFile]);
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::value']);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            ClassMapManager::flushState();
            ClassMapManager::add([$className => $overrideFile]);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertSame('intercepted:override-source', (new $className)->value());
        });
    }

    public function testDelayedAutoloadUsesTheRulesThatGeneratedItsProxy(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::value']);
            (new IsolatedProxyGenerator)->generate($proxyDir);
            $firstProxy = IsolatedProxyGenerator::getProxyMap()[$className];

            AspectCollector::forgetAspect(OverrideSourceAspect::class);
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::other']);
            (new IsolatedProxyGenerator)->generate($proxyDir);
            $secondProxy = IsolatedProxyGenerator::getProxyMap()[$className];

            AspectCollector::forgetAspect(OverrideSourceAspect::class);
            AspectCollector::setAround(OverrideSourceAspect::class, [$className . '::value']);
            require $firstProxy;

            $this->assertSame('intercepted:original-source', (new $className)->value());
            $this->assertNotSame($firstProxy, $secondProxy);
        });
    }

    public function testRegeneratesProxyWhenVisitorOrderChanges(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className . '::value']);
            AstVisitorRegistry::insert(FingerprintVisitorOne::class, 20);
            AstVisitorRegistry::insert(FingerprintVisitorTwo::class, 10);

            (new IsolatedProxyGenerator)->generate($proxyDir);
            $proxyFile = IsolatedProxyGenerator::getProxyMap()[$className];
            $first = $this->filesystem->get($proxyFile);

            AstVisitorRegistry::flushState();
            AstVisitorRegistry::insert(FingerprintVisitorOne::class, 10);
            AstVisitorRegistry::insert(FingerprintVisitorTwo::class, 20);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $secondProxy = IsolatedProxyGenerator::getProxyMap()[$className];
            $this->assertNotSame($proxyFile, $secondProxy);
            $this->assertFileExists($secondProxy);
            $this->assertSame($first, $this->filesystem->get($proxyFile));
        });
    }

    public function testSeparatesClassesWithTheSameShortName(): void
    {
        $proxyDir = $this->tempDirectory . '/aop';
        $firstClass = 'Hypervel\Tests\Di\Bootstrap\Fixtures\First\Example';
        $secondClass = 'Hypervel\Tests\Di\Bootstrap\Fixtures\Second\Example';
        $firstSource = $this->tempDirectory . '/First.php';
        $secondSource = $this->tempDirectory . '/Second.php';

        $this->writeProxySource($firstSource, $firstClass, 'first');
        $this->writeProxySource($secondSource, $secondClass, 'second');
        $this->loader->addClassMap([
            $firstClass => $firstSource,
            $secondClass => $secondSource,
        ]);
        AspectCollector::setAround('TestAspect', [$firstClass, $secondClass]);

        (new IsolatedProxyGenerator)->generate($proxyDir);

        $firstProxy = IsolatedProxyGenerator::getProxyMap()[$firstClass];
        $secondProxy = IsolatedProxyGenerator::getProxyMap()[$secondClass];
        $this->assertNotSame($firstProxy, $secondProxy);
        $this->assertStringStartsWith('Example.', basename($firstProxy));
        $this->assertStringStartsWith('Example.', basename($secondProxy));
        $this->assertStringContainsString("'first'", $this->filesystem->get($firstProxy));
        $this->assertStringContainsString("'second'", $this->filesystem->get($secondProxy));
    }

    public function testReusesAProxyFromItsFingerprintHeaderWithoutParsingItsBody(): void
    {
        $this->withProxyFixture(function (string $className, string $sourceFile, string $overrideFile, string $proxyDir): void {
            AspectCollector::setAround('TestAspect', [$className . '::value']);
            (new IsolatedProxyGenerator)->generate($proxyDir);

            $proxyFile = IsolatedProxyGenerator::getProxyMap()[$className];
            $lines = file($proxyFile);
            $this->assertIsArray($lines);
            $cachedBody = $lines[0] . $lines[1] . "cached-body-is-not-parsed\n";
            $this->filesystem->put($proxyFile, $cachedBody);

            (new IsolatedProxyGenerator)->generate($proxyDir);

            $this->assertSame($cachedBody, $this->filesystem->get($proxyFile));
        });
    }

    public function testGenerationFailureDoesNotPublishAnyProxyClassMapEntries(): void
    {
        $validClass = 'Hypervel\Tests\Di\Bootstrap\Fixtures\ValidProxySource';
        $invalidClass = 'Hypervel\Tests\Di\Bootstrap\Fixtures\InvalidProxySource';
        $validSource = $this->tempDirectory . '/ValidProxySource.php';
        $invalidSource = $this->tempDirectory . '/InvalidProxySource.php';
        $proxyDir = $this->tempDirectory . '/aop';
        $this->writeProxySource($validSource, $validClass, 'valid-source');
        $this->filesystem->put($invalidSource, <<<'PHP'
<?php

namespace Hypervel\Tests\Di\Bootstrap\Fixtures;

class InvalidProxySource {}
class ExtraClass {}
PHP);
        $this->loader->addClassMap([
            $validClass => $validSource,
            $invalidClass => $invalidSource,
        ]);
        AspectCollector::setAround('TestAspect', [$validClass, $invalidClass]);

        $exception = null;

        try {
            (new IsolatedProxyGenerator)->generate($proxyDir);
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        $this->assertInstanceOf(InvalidDefinitionException::class, $exception);
        $this->assertSame([], IsolatedProxyGenerator::getProxyMap());
        $this->assertSame([], IsolatedProxyGenerator::proxySources());
        $this->assertSame($validSource, $this->loader->getClassMap()[$validClass]);
        $this->assertSame($invalidSource, $this->loader->getClassMap()[$invalidClass]);
        $files = $this->filesystem->files($proxyDir);
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('ValidProxySource.', $files[0]->getFilename());
    }

    /**
     * Build the source class map through the bootstrapper's protected boundary.
     *
     * @return array<string, string>
     */
    private function buildClassMap(): array
    {
        return (new ReflectionMethod(GenerateProxies::class, 'buildClassMap'))->invoke(new IsolatedProxyGenerator);
    }

    /**
     * Run a callback with a controlled class-map proxy fixture.
     */
    private function withProxyFixture(callable $callback): void
    {
        $sourceDirectory = $this->tempDirectory . '/src';
        $proxyDir = $this->tempDirectory . '/aop';
        $className = 'Hypervel\Tests\Di\Bootstrap\Fixtures\AopProxySource' . bin2hex(random_bytes(4));
        $sourceFile = $sourceDirectory . '/AopProxySource.php';
        $overrideFile = $sourceDirectory . '/AopProxySourceOverride.php';

        $this->filesystem->ensureDirectoryExists($sourceDirectory);
        $this->writeProxySource($sourceFile, $className, 'original-source');
        $this->loader->addClassMap([$className => $sourceFile]);

        $callback($className, $sourceFile, $overrideFile, $proxyDir);
    }

    /**
     * Run a callback with a PSR-4-only proxy fixture.
     */
    private function withPsr4ProxyFixture(callable $callback): void
    {
        $sourceDirectory = $this->tempDirectory . '/src/';
        $proxyDir = $this->tempDirectory . '/aop';
        $shortName = 'AopProxyPsr4Source' . bin2hex(random_bytes(4));
        $className = 'Hypervel\Tests\Di\Bootstrap\Fixtures\\' . $shortName;
        $sourceFile = $sourceDirectory . $shortName . '.php';

        $this->filesystem->ensureDirectoryExists($sourceDirectory);
        $this->writeProxySource($sourceFile, $className, 'psr4-source');
        $this->loader->addPsr4('Hypervel\Tests\Di\Bootstrap\Fixtures\\', [$sourceDirectory]);

        $callback($className, $proxyDir);
    }

    /**
     * Write a source file used for proxy generation.
     */
    private function writeProxySource(string $file, string $className, string $marker): void
    {
        $lastSeparator = strrpos($className, '\\');
        $namespace = substr($className, 0, $lastSeparator);
        $shortName = substr($className, $lastSeparator + 1);

        $this->filesystem->put($file, <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

class {$shortName}
{
    public function value(): string
    {
        return '{$marker}';
    }

    public function other(): string
    {
        return 'other';
    }
}
PHP);
    }
}

class OverrideSourceAspect extends AbstractAspect
{
    /**
     * Distinguish intercepted calls from calls through the plain replacement loader.
     */
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return 'intercepted:' . $proceedingJoinPoint->process();
    }
}

class IsolatedProxyGenerator extends GenerateProxies
{
    protected static ?ClassLoader $proxyLoader = null;

    protected static array $proxySources = [];

    /**
     * Get the proxy entries published by this fixture's loader.
     *
     * @return array<string, string>
     */
    public static function getProxyMap(): array
    {
        return static::$proxyLoader?->getClassMap() ?? [];
    }
}

class FingerprintVisitorOne extends NodeVisitorAbstract
{
    public function __construct(VisitorMetadata $visitorMetadata)
    {
    }
}

class FingerprintVisitorTwo extends NodeVisitorAbstract
{
    public function __construct(VisitorMetadata $visitorMetadata)
    {
    }
}
