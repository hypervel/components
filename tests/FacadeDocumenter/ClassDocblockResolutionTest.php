<?php

declare(strict_types=1);

namespace Hypervel\Tests\FacadeDocumenter;

class ClassDocblockResolutionTest extends FacadeDocumenterTestCase
{
    /**
     * Render magic method unions without redundant parentheses.
     */
    public function testMagicMethodUnionsAreNotWrapped(): void
    {
        $this->writeAppFile(
            'ClassDocblock/Unions/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Unions;

                /**
                 * @method static bool|int transform(null|string $value)
                 */
                class Proxy
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/Unions/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Unions;

                /**
                 * @see \App\ClassDocblock\Unions\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\ClassDocblock\Unions\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString(
            '@method static bool|int transform(null|string $value)',
            $this->appFileContents('App\ClassDocblock\Unions\Facade')
        );
    }

    /**
     * Resolve magic method types for a class with a constructor.
     */
    public function testResolvesMagicMethodTypesForClassWithConstructor(): void
    {
        $this->writeAppFile(
            'AstFallback/AstPath/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\AstFallback\AstPath;

                /**
                 * @method static string fetch(class-string<\stdClass> $class)
                 */
                class Proxy
                {
                    public function __construct()
                    {
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'AstFallback/AstPath/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\AstFallback\AstPath;

                /**
                 * @see \App\AstFallback\AstPath\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\AstFallback\AstPath\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\AstFallback\AstPath\Facade');

        $this->assertStringContainsString('@method static string fetch(string $class)', $contents);
        $this->assertStringNotContainsString('class-string<', $contents);
    }

    /**
     * Resolve magic method types against a constructor-less owner.
     */
    public function testResolvesMagicMethodTypesForClassWithoutConstructor(): void
    {
        $this->writeAppFile(
            'AstFallback/FallbackPath/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\AstFallback\FallbackPath;

                use DateTimeImmutable as Payload;

                /**
                 * @method static Payload fetch(class-string<Payload> $class)
                 */
                class Proxy
                {
                    // Intentionally no __construct defined.
                }
                PHP
        );

        $this->writeAppFile(
            'AstFallback/FallbackPath/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\AstFallback\FallbackPath;

                /**
                 * @see \App\AstFallback\FallbackPath\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\AstFallback\FallbackPath\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\AstFallback\FallbackPath\Facade');

        $this->assertStringContainsString('@method static \DateTimeImmutable fetch(string $class)', $contents);
        $this->assertStringNotContainsString('class-string<', $contents);
    }

    /**
     * Resolve magic method types against the child that owns the docblock.
     */
    public function testResolvesMagicMethodTypesAgainstChildWithInheritedConstructor(): void
    {
        $this->writeAppFile(
            'ClassDocblock/Inherited/ParentProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Inherited;

                use stdClass as Payload;

                class ParentProxy
                {
                    public function __construct()
                    {
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/Inherited/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Inherited;

                use DateTimeImmutable as Payload;

                /**
                 * @method static Payload fetch()
                 */
                class Proxy extends ParentProxy
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/Inherited/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Inherited;

                /**
                 * @see \App\ClassDocblock\Inherited\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\ClassDocblock\Inherited\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\ClassDocblock\Inherited\Facade');

        $this->assertStringContainsString('@method static \DateTimeImmutable fetch()', $contents);
        $this->assertStringNotContainsString('@method static \stdClass fetch()', $contents);
    }

    public function testCachedClassDocblocksAreResolvedIndependently(): void
    {
        $this->writeAppFile(
            'ClassDocblock/Cached/FirstProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Cached;

                /**
                 * @method $this duplicate(self $value)
                 */
                class FirstProxy
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/Cached/SecondProxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Cached;

                /**
                 * @method $this duplicate(self $value)
                 */
                class SecondProxy
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/Cached/FirstFacade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Cached;

                /** @see \App\ClassDocblock\Cached\FirstProxy */
                class FirstFacade
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/Cached/SecondFacade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\Cached;

                /** @see \App\ClassDocblock\Cached\SecondProxy */
                class SecondFacade
                {
                }
                PHP
        );

        $process = $this->runDocumenter([
            'App\ClassDocblock\Cached\FirstFacade',
            'App\ClassDocblock\Cached\SecondFacade',
        ]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString(
            '@method static \App\ClassDocblock\Cached\FirstProxy duplicate(\App\ClassDocblock\Cached\FirstProxy $value)',
            $this->appFileContents('App\ClassDocblock\Cached\FirstFacade'),
        );
        $this->assertStringContainsString(
            '@method static \App\ClassDocblock\Cached\SecondProxy duplicate(\App\ClassDocblock\Cached\SecondProxy $value)',
            $this->appFileContents('App\ClassDocblock\Cached\SecondFacade'),
        );
    }

    /**
     * Use facade imports only for global method types managed by the formatter.
     */
    public function testUsesFacadeImportsOnlyForGlobalMethodTypes(): void
    {
        $this->writeAppFile(
            'ClassDocblock/FacadeImports/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\FacadeImports;

                use DateTimeImmutable as OwnerPayload;
                use Hypervel\Support\Collection;

                /**
                 * @method static OwnerPayload transform(OwnerPayload $value)
                 * @method static \stdClass unimported()
                 * @method static Collection namespaced()
                 * @method static \App\ClassDocblock\FacadeImports\DateTimeImmutable collidingBasename()
                 */
                class Proxy
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/FacadeImports/DateTimeImmutable.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\FacadeImports;

                class DateTimeImmutable
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/FacadeImports/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\FacadeImports;

                use DateTimeImmutable as Payload;
                use Hypervel\Support\Collection as ImportedCollection;

                /**
                 * @see \App\ClassDocblock\FacadeImports\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\ClassDocblock\FacadeImports\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\ClassDocblock\FacadeImports\Facade');

        $this->assertStringContainsString('@method static Payload transform(Payload $value)', $contents);
        $this->assertStringContainsString('@method static \stdClass unimported()', $contents);
        $this->assertStringContainsString('@method static \Hypervel\Support\Collection namespaced()', $contents);
        $this->assertStringContainsString('@method static \App\ClassDocblock\FacadeImports\DateTimeImmutable collidingBasename()', $contents);
        $this->assertStringNotContainsString('@method static \App\ClassDocblock\FacadeImports\Payload collidingBasename()', $contents);
        $this->assertStringNotContainsString('@method static ImportedCollection namespaced()', $contents);
    }

    public function testPrintsTemplatedClassMethodTagsWithCompactUnionsAndTemplateDefaults(): void
    {
        $this->writeAppFile(
            'ClassDocblock/TemplatedUnions/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\TemplatedUnions;

                use Closure;
                use DateInterval;

                /**
                 * @method ($tasks is Closure ? array{0: TValue} : array<TKey, TValue>) run<TKey of array-key, TValue = mixed>(array<TKey, Closure(): TValue>|(Closure(): TValue) $tasks, DateInterval|int|null $timeout = null)
                 */
                class Proxy
                {
                }
                PHP
        );

        $this->writeAppFile(
            'ClassDocblock/TemplatedUnions/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\ClassDocblock\TemplatedUnions;

                /**
                 * @see \App\ClassDocblock\TemplatedUnions\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\ClassDocblock\TemplatedUnions\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\ClassDocblock\TemplatedUnions\Facade');

        $this->assertStringContainsString(
            '@method static ($tasks is \Closure ? array{0: TValue} : array<TKey, TValue>) run<TKey of array-key, TValue = mixed>(array<TKey, \Closure(): TValue>|\Closure(): TValue $tasks, \DateInterval|int|null $timeout = null)',
            $contents,
        );
    }
}
