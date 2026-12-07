<?php

declare(strict_types=1);

namespace Hypervel\Tests\FacadeDocumenter;

class GenericPreservationTest extends FacadeDocumenterTestCase
{
    public function testArrayWithKeyAndValueTypes(): void
    {
        $this->writeAppFile(
            'Generic/AssocArray/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\AssocArray;

                class Proxy
                {
                    /**
                     * @return array<string, bool>
                     */
                    public function flags(): array
                    {
                        return [];
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Generic/AssocArray/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\AssocArray;

                /**
                 * @see \App\Generic\AssocArray\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Generic\AssocArray\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Generic\AssocArray\Facade');

        $this->assertStringContainsString('@method static array<string, bool> flags()', $contents);
    }

    public function testGeneratorWithKeyAndValueTypes(): void
    {
        $this->writeAppFile(
            'Generic/Generator/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\Generator;

                class Proxy
                {
                    /**
                     * @return \Generator<int, \stdClass>
                     */
                    public function cursor(): \Generator
                    {
                        yield;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Generic/Generator/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\Generator;

                /**
                 * @see \App\Generic\Generator\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Generic\Generator\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Generic\Generator\Facade');

        $this->assertStringContainsString('@method static \Generator<int, \stdClass> cursor()', $contents);
    }

    public function testNestedUnionInsideGenericSurvives(): void
    {
        $this->writeAppFile(
            'Generic/NestedUnion/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\NestedUnion;

                class Proxy
                {
                    /**
                     * @param array<int, int|string> $parameters
                     */
                    public function accept(array $parameters): void
                    {
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Generic/NestedUnion/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\NestedUnion;

                /**
                 * @see \App\Generic\NestedUnion\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Generic\NestedUnion\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Generic\NestedUnion\Facade');

        $this->assertStringContainsString('@method static void accept(array<int, int|string> $parameters)', $contents);
    }

    public function testGenericArgumentVarianceIsPreserved(): void
    {
        $this->writeAppFile(
            'Generic/Variance/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\Variance;

                use Hypervel\Database\Eloquent\Builder;
                use Hypervel\Database\Eloquent\Model;
                use Hypervel\Support\Collection;

                class Proxy
                {
                    /**
                     * @param Builder<*> $query
                     * @return Builder<*>
                     */
                    public function query(Builder $query): Builder
                    {
                        return $query;
                    }

                    /** @param array<int, Builder<*>> $queries */
                    public function nested(array $queries): void
                    {
                    }

                    /** @param Builder<covariant Model> $query */
                    public function covariant(Builder $query): void
                    {
                    }

                    /** @param Builder<contravariant Model> $query */
                    public function contravariant(Builder $query): void
                    {
                    }

                    /** @param Collection<int, mixed> $values */
                    public function invariant(Collection $values): void
                    {
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Generic/Variance/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\Variance;

                /** @see \App\Generic\Variance\Proxy */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Generic\Variance\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Generic\Variance\Facade');

        $this->assertStringContainsString('@method static \Hypervel\Database\Eloquent\Builder<*> query(\Hypervel\Database\Eloquent\Builder<*> $query)', $contents);
        $this->assertStringContainsString('@method static void nested(array<int, \Hypervel\Database\Eloquent\Builder<*>> $queries)', $contents);
        $this->assertStringContainsString('@method static void covariant(\Hypervel\Database\Eloquent\Builder<covariant \Hypervel\Database\Eloquent\Model> $query)', $contents);
        $this->assertStringContainsString('@method static void contravariant(\Hypervel\Database\Eloquent\Builder<contravariant \Hypervel\Database\Eloquent\Model> $query)', $contents);
        $this->assertStringContainsString('@method static void invariant(\Hypervel\Support\Collection<int, mixed> $values)', $contents);
    }

    public function testCallbackSignaturesKeepTheirDeclarationScope(): void
    {
        $this->writeAppFile('Generic/Callbacks/Proxy.php', <<<'PHP'
            <?php
            namespace App\Generic\Callbacks;

            use BackedEnum as EnumType;
            use DateTimeImmutable as Date;

            class ParentProxy
            {
                /**
                 * @template T of EnumType
                 * @param class-string<T> $enum
                 * @param callable(T): void $callback
                 */
                public function select(string $enum, callable $callback): void {}
            }

            /**
             * @template TClass
             * @method void visit<T of EnumType>(callable(T): bool $callback)
             * @method void fallback<T of Date>(callable(T, TClass): void $callback)
             */
            class Proxy extends ParentProxy
            {
                public function select(string $enum, callable $callback): void {}

                /** @param callable(array{Date: non-empty-string}, Date &$date=): (int|string) $callback */
                public function inspect(?callable $callback = null): void {}

                /**
                 * @template T of int|null
                 * @param (callable(): T)|T $fallback
                 * @return T
                 */
                public function value(callable|int|null $fallback = 0): ?int {}

                /**
                 * @template T of object
                 * @param callable(): T $factory
                 * @return ?T
                 */
                public function optional(callable $factory): ?object {}

                /** @param callable(TClass): void $callback */
                public function consume(callable $callback): void {}

                /**
                 * @template T
                 * @param callable(T, TClass): void $callback
                 * @param int $limit
                 */
                public function limited(callable $callback, int $limit): void {}

                /**
                 * @template TBase of EnumType|null
                 * @template T of TBase
                 * @param callable(T): void $callback
                 * @param array{a: int|null|string, b: int|string|bool} $shape
                 * @return T
                 */
                public function shaped(callable $callback, ?array $shape = null): ?EnumType {}
            }
            PHP);
        $this->writeAppFile('Generic/Callbacks/Facade.php', <<<'PHP'
            <?php
            namespace App\Generic\Callbacks;

            /**
             * @see Proxy
             */
            class Facade {}
            PHP);

        $facade = 'App\Generic\Callbacks\Facade';
        $process = $this->runDocumenter([$facade]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $contents = $this->appFileContents($facade);

        $this->assertStringContainsString('select<T of \BackedEnum>(class-string<T> $enum, (callable(T): void) $callback)', $contents);
        $this->assertStringContainsString('visit<T of \BackedEnum>(callable(T): bool $callback)', $contents);
        $this->assertStringContainsString('(callable(array{Date: non-empty-string}, \DateTimeImmutable &$date=): (int|string))|null $callback = null', $contents);
        $this->assertStringContainsString('consume(callable $callback)', $contents);
        $this->assertStringContainsString('static ?T optional<T of object>((callable(): T) $factory)', $contents);
        $this->assertStringContainsString('fallback(callable $callback)', $contents);
        $this->assertStringContainsString('limited(callable $callback, int $limit)', $contents);
        $this->assertStringContainsString('static T shaped<TBase of \BackedEnum|null, T of TBase>((callable(T): void) $callback, array{a: int|null|string, b: int|string|bool}|null $shape = null)', $contents);
        $this->assertStringContainsString('T value<T of int|null>(callable(): T|T $fallback = 0)', $contents);
    }

    public function testParameterBoundMethodTemplatesArePreservedWithoutEmittingUnboundReturnTemplates(): void
    {
        $this->writeAppFile('Generic/ParameterBound/Proxy.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Generic\ParameterBound;

            use DateTimeInterface;
            use Hypervel\Database\Eloquent\Builder;
            use Hypervel\Database\Eloquent\Model;
            use stdClass;

            interface ScopeContract
            {
                /**
                 * @template TModel of Model
                 *
                 * @param Builder<TModel> $query
                 * @return Builder<TModel>
                 */
                public function scope(Builder $query): Builder;
            }

            /**
             * @template TClass
             */
            class Proxy implements ScopeContract
            {
                public function scope(Builder $query): Builder
                {
                    return $query;
                }

                /**
                 * @template TTarget of object
                 *
                 * @param class-string<TTarget>|string $concrete
                 * @phpstan-return ($concrete is class-string<TTarget> ? TTarget : mixed)
                 */
                public function make(string $concrete): mixed
                {
                    return $concrete;
                }

                /**
                 * @template T
                 *
                 * @param callable(T, TClass): void $callback
                 * @return T
                 */
                public function unresolvableParam(callable $callback): mixed
                {
                    return null;
                }

                /**
                 * @template TBound of DateTimeInterface
                 * @template TUnbound of stdClass
                 *
                 * @param TBound $input
                 * @return TBound|TUnbound
                 */
                public function partialBound(DateTimeInterface $input): DateTimeInterface|stdClass
                {
                    return $input;
                }
            }
            PHP);
        $this->writeAppFile('Generic/ParameterBound/Facade.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Generic\ParameterBound;

            /**
             * @see Proxy
             */
            class Facade
            {
            }
            PHP);

        $facade = 'App\Generic\ParameterBound\Facade';
        $process = $this->runDocumenter([$facade]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $contents = $this->appFileContents($facade);

        $this->assertStringContainsString(
            '@method static \Hypervel\Database\Eloquent\Builder<TModel> scope<TModel of \Hypervel\Database\Eloquent\Model>(\Hypervel\Database\Eloquent\Builder<TModel> $query)',
            $contents,
        );
        $this->assertStringContainsString(
            '@method static ($concrete is class-string<TTarget> ? TTarget : mixed) make<TTarget of object>(class-string<TTarget>|string $concrete)',
            $contents,
        );
        $this->assertStringContainsString(
            '@method static mixed unresolvableParam(callable $callback)',
            $contents,
        );
        $this->assertStringContainsString(
            '@method static \DateTimeInterface|\stdClass partialBound<TBound of \DateTimeInterface>(TBound $input)',
            $contents,
        );
        $this->assertStringNotContainsString('TUnbound', $contents);
    }

    public function testUnionTypedTemplateBoundRemainsBalanced(): void
    {
        $this->writeAppFile(
            'Generic/UnionTemplate/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\UnionTemplate;

                class Proxy
                {
                    /**
                     * @template TEnum of \BackedEnum
                     * @template TDefault of TEnum|null
                     * @return TEnum|TDefault
                     */
                    public function pickEnum(mixed $key, mixed $enumClass, mixed $default = null)
                    {
                        return $default;
                    }
                }
                PHP
        );

        $this->writeAppFile(
            'Generic/UnionTemplate/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\UnionTemplate;

                /**
                 * @see \App\Generic\UnionTemplate\Proxy
                 */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Generic\UnionTemplate\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Generic\UnionTemplate\Facade');

        $this->assertStringContainsString(
            '@method static \BackedEnum|null pickEnum(mixed $key, mixed $enumClass, mixed $default = null)',
            $contents
        );
        $this->assertStringNotContainsString('\BackedEnum|(', $contents);
    }

    public function testRefinedArraysPreserveTheirSupportedGenericTypes(): void
    {
        $this->writeAppFile(
            'Generic/RefinedArrays/Proxy.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\RefinedArrays;

                class Proxy
                {
                    /** @return non-empty-list<string> */
                    public function nonEmptyList(): mixed { return null; }

                    /** @return non-empty-array<string> */
                    public function valueArray(): mixed { return null; }

                    /** @return non-empty-array<string, int> */
                    public function keyedArray(): mixed { return null; }

                    /** @return non-empty-list<non-empty-string|positive-int> */
                    public function nestedUnion(): mixed { return null; }

                    /** @return non-empty-array<string, non-empty-list<positive-int>> */
                    public function nestedGeneric(): mixed { return null; }

                    /** @return non-empty-list<string>&\Countable */
                    public function intersection(): mixed { return null; }

                    /** @return UnknownContainer<string> */
                    public function unknownGeneric(): mixed { return null; }
                }
                PHP
        );

        $this->writeAppFile(
            'Generic/RefinedArrays/Facade.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Generic\RefinedArrays;

                /** @see \App\Generic\RefinedArrays\Proxy */
                class Facade
                {
                }
                PHP
        );

        $process = $this->runDocumenter(['App\Generic\RefinedArrays\Facade']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $contents = $this->appFileContents('App\Generic\RefinedArrays\Facade');

        $this->assertStringContainsString('@method static array<int, string> nonEmptyList()', $contents);
        $this->assertStringContainsString('@method static array<string> valueArray()', $contents);
        $this->assertStringContainsString('@method static array<string, int> keyedArray()', $contents);
        $this->assertStringContainsString('@method static array<int, string|int> nestedUnion()', $contents);
        $this->assertStringContainsString('@method static array<string, array<int, int>> nestedGeneric()', $contents);
        $this->assertStringContainsString('@method static array<int, string>&\Countable intersection()', $contents);
        $this->assertStringContainsString('@method static mixed unknownGeneric()', $contents);
        $this->assertStringNotContainsString('mixed<', $contents);
    }

    public function testArrayShapesOnNonTemplatedMethodsArePreservedUnlessUnresolvable(): void
    {
        $this->writeAppFile('Generic/ArrayShapes/Proxy.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Generic\ArrayShapes;

            use DateTimeImmutable as Date;

            /**
             * @template TClass
             */
            class Proxy
            {
                /**
                 * @param array{class-string, string}|callable|string $callback
                 * @return array{date: Date, count: int}
                 */
                public function define(array|callable|string $callback): array
                {
                    return ['date' => new Date, 'count' => 1];
                }

                /**
                 * @return array{item: TClass}
                 */
                public function templatedShape(): array
                {
                    return [];
                }
            }
            PHP);
        $this->writeAppFile('Generic/ArrayShapes/Facade.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Generic\ArrayShapes;

            /**
             * @see Proxy
             */
            class Facade
            {
            }
            PHP);

        $facade = 'App\Generic\ArrayShapes\Facade';
        $process = $this->runDocumenter([$facade]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $contents = $this->appFileContents($facade);

        $this->assertStringContainsString(
            '@method static array{date: \DateTimeImmutable, count: int} define(array{class-string, string}|callable|string $callback)',
            $contents,
        );
        $this->assertStringContainsString(
            '@method static array templatedShape()',
            $contents,
        );
    }
}
