<?php

declare(strict_types=1);

namespace Hypervel\Tests\FacadeDocumenter;

class GracefulDegradationTest extends FacadeDocumenterTestCase
{
    public function testPrototypeTypeResolutionErrorsAreNotTreatedAsMissingPrototypes(): void
    {
        $this->writeAppFile(
            'Degradation/PrototypeFailure/NeverLoads.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\PrototypeFailure;

                class NeverLoads extends NeverInstalledParent
                {
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/PrototypeFailure/ParentProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\PrototypeFailure;

                class ParentProxy
                {
                    /**
                     * @param NeverLoads $value
                     */
                    public function transform(string $value): string
                    {
                        return $value;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/PrototypeFailure/ChildProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\PrototypeFailure;

                class ChildProxy extends ParentProxy
                {
                    public function transform(string $value): string
                    {
                        return $value;
                    }
                }
                PHP
        );

        $facadeContents = <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Degradation\PrototypeFailure;

            /**
             * @see \App\Degradation\PrototypeFailure\ChildProxy
             */
            class Facade
            {
            }
            PHP;

        $facadePath = $this->writeAppFile(
            'Degradation/PrototypeFailure/Facade.php',
            $facadeContents,
        );

        $process = $this->runDocumenter(['App\Degradation\PrototypeFailure\Facade']);

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString(
            'Class "App\Degradation\PrototypeFailure\NeverInstalledParent" not found',
            $process->getErrorOutput(),
        );
        $this->assertStringNotContainsString('NeverInstalledParent', $process->getOutput());
        $this->assertSame($facadeContents, $this->filesystem->get($facadePath));
    }

    public function testPrototypeReturnTypeResolutionErrorsAreNotTreatedAsMissingPrototypes(): void
    {
        $this->writeAppFile(
            'Degradation/ReturnPrototypeFailure/NeverLoads.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\ReturnPrototypeFailure;

                class NeverLoads extends NeverInstalledParent
                {
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/ReturnPrototypeFailure/ParentProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\ReturnPrototypeFailure;

                class ParentProxy
                {
                    /**
                     * @return NeverLoads
                     */
                    public function resolve(): object
                    {
                        return new \stdClass;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/ReturnPrototypeFailure/ChildProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\ReturnPrototypeFailure;

                class ChildProxy extends ParentProxy
                {
                    /**
                     * Resolve the value.
                     */
                    public function resolve(): object
                    {
                        return new \stdClass;
                    }
                }
                PHP
        );

        $facadeContents = <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Degradation\ReturnPrototypeFailure;

            /**
             * @see \App\Degradation\ReturnPrototypeFailure\ChildProxy
             */
            class Facade
            {
            }
            PHP;

        $facadePath = $this->writeAppFile(
            'Degradation/ReturnPrototypeFailure/Facade.php',
            $facadeContents,
        );

        $process = $this->runDocumenter(['App\Degradation\ReturnPrototypeFailure\Facade']);

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString(
            'Class "App\Degradation\ReturnPrototypeFailure\NeverInstalledParent" not found',
            $process->getErrorOutput(),
        );
        $this->assertStringNotContainsString('NeverInstalledParent', $process->getOutput());
        $this->assertSame($facadeContents, $this->filesystem->get($facadePath));
    }

    public function testMethodInheritsPrototypeReturnTypeWhenDocblockOmitsReturn(): void
    {
        $this->writeAppFile(
            'Degradation/ReturnPrototypeInheritance/Contract.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\ReturnPrototypeInheritance;

                use Closure;

                interface Contract
                {
                    /**
                     * @return list<string>
                     */
                    public function names(): array;

                    /**
                     * @return array<string, mixed>
                     *
                     * @phpstan-return array<string, int>
                     */
                    public function counts(): array;

                    /**
                     * @template TReturn
                     *
                     * @param Closure(): TReturn $callback
                     * @return TReturn
                     */
                    public function wrap(Closure $callback): mixed;
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/ReturnPrototypeInheritance/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\ReturnPrototypeInheritance;

                use Closure;

                class Proxy implements Contract
                {
                    /**
                     * Get all names.
                     */
                    public function names(): array
                    {
                        return [];
                    }

                    /**
                     * Get all counts.
                     */
                    public function counts(): array
                    {
                        return [];
                    }

                    /**
                     * Run the callback.
                     */
                    public function wrap(Closure $callback): mixed
                    {
                        return $callback();
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/ReturnPrototypeInheritance/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\ReturnPrototypeInheritance;

                /**
                 * @see \App\Degradation\ReturnPrototypeInheritance\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\ReturnPrototypeInheritance\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Degradation\ReturnPrototypeInheritance\Facade');

        $this->assertStringContainsString('@method static array<int, string> names()', $contents);
        $this->assertStringContainsString('@method static array<string, int> counts()', $contents);
        $this->assertStringContainsString('@method static TReturn wrap<TReturn>((\Closure(): TReturn) $callback)', $contents);
    }

    public function testMethodWithNarrowedNativeReturnTypeDoesNotInheritBroaderPrototypeReturnDocblock(): void
    {
        $this->writeAppFile(
            'Degradation/NarrowedReturnPrototype/Contract.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NarrowedReturnPrototype;

                interface Contract
                {
                    /**
                     * @return mixed
                     */
                    public function value(): mixed;

                    /**
                     * @return null|string
                     */
                    public function label(): ?string;

                    /**
                     * @return mixed
                     */
                    public function untyped();
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NarrowedReturnPrototype/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NarrowedReturnPrototype;

                class Proxy implements Contract
                {
                    /**
                     * Return the concrete value.
                     */
                    public function value(): string
                    {
                        return 'ok';
                    }

                    /**
                     * Return the concrete label.
                     */
                    public function label(): string
                    {
                        return 'label';
                    }

                    /**
                     * Return a typed value for an untyped prototype.
                     */
                    public function untyped(): string
                    {
                        return 'untyped';
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NarrowedReturnPrototype/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NarrowedReturnPrototype;

                /**
                 * @see \App\Degradation\NarrowedReturnPrototype\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\NarrowedReturnPrototype\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Degradation\NarrowedReturnPrototype\Facade');

        $this->assertStringContainsString('@method static string value()', $contents);
        $this->assertStringContainsString('@method static string label()', $contents);
        $this->assertStringContainsString('@method static string untyped()', $contents);
    }

    public function testNearestParentDocblockWinsOverInterfacePrototypeForParamsAndReturn(): void
    {
        $this->writeAppFile(
            'Degradation/NearestParentPrototype/Contract.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NearestParentPrototype;

                interface Contract
                {
                    /**
                     * @return array<string, mixed>
                     */
                    public function names(): array;

                    /**
                     * @param array<string, mixed> $keys
                     */
                    public function load(array $keys): void;

                    /**
                     * @return list<string>
                     */
                    public function tags(): array;
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NearestParentPrototype/BaseProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NearestParentPrototype;

                abstract class BaseProxy implements Contract
                {
                    /**
                     * @return array<string, int>
                     */
                    public function names(): array
                    {
                        return [];
                    }

                    /**
                     * @param array<string, int> $keys
                     */
                    public function load(array $keys): void
                    {
                    }

                    /**
                     * Get all tags.
                     */
                    public function tags(): array
                    {
                        return [];
                    }

                    /**
                     * @return list<int>
                     */
                    private function secret(): array
                    {
                        return [];
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NearestParentPrototype/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NearestParentPrototype;

                class Proxy extends BaseProxy
                {
                    /**
                     * Get all names.
                     */
                    public function names(): array
                    {
                        return [];
                    }

                    /**
                     * Load the keys.
                     */
                    public function load(array $keys): void
                    {
                    }

                    /**
                     * Get all tags.
                     */
                    public function tags(): array
                    {
                        return [];
                    }

                    /**
                     * Unrelated public method matching a private parent method name.
                     */
                    public function secret(): array
                    {
                        return [];
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NearestParentPrototype/UncontractedBase.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NearestParentPrototype;

                class UncontractedBase
                {
                    /**
                     * Get all names.
                     */
                    public function names(): array
                    {
                        return [];
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NearestParentPrototype/ChildAddsContract.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NearestParentPrototype;

                class ChildAddsContract extends UncontractedBase implements Contract
                {
                    /**
                     * Get all names.
                     */
                    public function names(): array
                    {
                        return [];
                    }

                    public function load(array $keys): void
                    {
                    }

                    public function tags(): array
                    {
                        return [];
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NearestParentPrototype/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NearestParentPrototype;

                /**
                 * @see \App\Degradation\NearestParentPrototype\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NearestParentPrototype/ChildFacade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NearestParentPrototype;

                /**
                 * @see \App\Degradation\NearestParentPrototype\ChildAddsContract
                 */
                class ChildFacade
                {
                }
                PHP
        );

        $process = $this->runDocumenter([
            'App\Degradation\NearestParentPrototype\Facade',
            'App\Degradation\NearestParentPrototype\ChildFacade',
        ]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Degradation\NearestParentPrototype\Facade');

        $this->assertStringContainsString('@method static array<string, int> names()', $contents);
        $this->assertStringContainsString('@method static void load(array<string, int> $keys)', $contents);
        $this->assertStringContainsString('@method static array<int, string> tags()', $contents);
        $this->assertStringContainsString('@method static array secret()', $contents);

        $childContents = $this->appFileContents('App\Degradation\NearestParentPrototype\ChildFacade');

        $this->assertStringContainsString('@method static array<string, mixed> names()', $childContents);
    }

    public function testMethodWithWidenedNativeParameterTypeDoesNotInheritNarrowerPrototypeParamDocblock(): void
    {
        $this->writeAppFile(
            'Degradation/WidenedParamPrototype/Contract.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\WidenedParamPrototype;

                interface Contract
                {
                    /**
                     * @param array<string, int> $values
                     */
                    public function put(array $values): void;

                    /**
                     * @param array<int, string> $keys
                     */
                    public function get(array $keys): mixed;
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/WidenedParamPrototype/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\WidenedParamPrototype;

                class Proxy implements Contract
                {
                    /**
                     * Store values.
                     */
                    public function put(array|string $values): void
                    {
                    }

                    /**
                     * Retrieve a value.
                     */
                    public function get(?array $keys = null): mixed
                    {
                        return $keys;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/WidenedParamPrototype/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\WidenedParamPrototype;

                /**
                 * @see \App\Degradation\WidenedParamPrototype\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\WidenedParamPrototype\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Degradation\WidenedParamPrototype\Facade');

        $this->assertStringContainsString('@method static void put(array|string $values)', $contents);
        $this->assertStringContainsString('@method static mixed get(array|null $keys = null)', $contents);
    }

    public function testMethodWithoutPrototypeFallsBackToNativeParameterType(): void
    {
        $this->writeAppFile(
            'Degradation/MissingPrototype/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\MissingPrototype;

                class Proxy
                {
                    public function transform(string $value): string
                    {
                        return $value;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/MissingPrototype/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\MissingPrototype;

                /**
                 * @see \App\Degradation\MissingPrototype\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\MissingPrototype\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString(
            '@method static string transform(string $value)',
            $this->appFileContents('App\Degradation\MissingPrototype\Facade'),
        );
    }

    public function testFacadeWithUnresolvableSeeExitsNonZeroAndReportsMissingClass(): void
    {
        $this->writeAppFile(
            'Degradation/UnresolvableSee/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\UnresolvableSee;

                /**
                 * @see \App\Degradation\UnresolvableSee\DoesNotExist
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\UnresolvableSee\Facade']);

        $this->assertNotSame(0, $process->getExitCode(), 'Should fail when @see target does not exist');

        $combined = $process->getOutput() . $process->getErrorOutput();

        $this->assertStringContainsString(
            'ReflectionException: Class "App\Degradation\UnresolvableSee\DoesNotExist" does not exist',
            $combined,
        );
    }

    public function testUnresolvableTypeWarningsUseStderrWhileProgressUsesStdout(): void
    {
        $this->writeAppFile(
            'Degradation/UnresolvableType/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\UnresolvableType;

                class Proxy
                {
                    /**
                     * @return object{value: string}
                     */
                    public function value(): object
                    {
                        return new \stdClass;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/UnresolvableType/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\UnresolvableType;

                /**
                 * @see \App\Degradation\UnresolvableType\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\UnresolvableType\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString(
            'Unknown type node [PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode]',
            $process->getErrorOutput(),
        );
        $this->assertStringNotContainsString('Updating docblock', $process->getErrorOutput());
        $this->assertStringContainsString(
            'Updating docblock for [App\Degradation\UnresolvableType\Facade].',
            $process->getOutput(),
        );
        $this->assertStringContainsString('@method static object value()', $this->appFileContents(
            'App\Degradation\UnresolvableType\Facade'
        ));
    }

    public function testMissingConstantFetchFallsBackToMixed(): void
    {
        $this->writeAppFile(
            'Degradation/MissingConstant/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\MissingConstant;

                class Proxy
                {
                    public const int REAL_CONST = 42;

                    /**
                     * @return Proxy::DOES_NOT_EXIST
                     */
                    public function value(): mixed
                    {
                        return null;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/MissingConstant/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\MissingConstant;

                /**
                 * @see \App\Degradation\MissingConstant\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\MissingConstant\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Degradation\MissingConstant\Facade');

        $this->assertStringContainsString('@method static mixed value()', $contents);
    }

    public function testKeyOfAgainstNonArrayConstantFallsBackToMixed(): void
    {
        $this->writeAppFile(
            'Degradation/NonArrayKeyOf/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NonArrayKeyOf;

                class Proxy
                {
                    public const int SCALAR_CONST = 42;

                    /**
                     * @return key-of<Proxy::SCALAR_CONST>
                     */
                    public function label(): mixed
                    {
                        return null;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Degradation/NonArrayKeyOf/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Degradation\NonArrayKeyOf;

                /**
                 * @see \App\Degradation\NonArrayKeyOf\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Degradation\NonArrayKeyOf\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Degradation\NonArrayKeyOf\Facade');

        $this->assertStringContainsString('@method static mixed label()', $contents);
    }
}
