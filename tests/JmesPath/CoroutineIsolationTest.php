<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Closure;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionFunction;
use Hypervel\JmesPath\ExpressionFunctions;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\Tests\TestCase;

use function array_map;
use function array_slice;
use function Hypervel\Coroutine\parallel;
use function range;
use function str_repeat;
use function usleep;

class CoroutineIsolationTest extends TestCase
{
    public function testNestedReferenceOperationsStopAtTheRuntimeLimit(): void
    {
        $limits = new ExpressionLimits(depth: 160);
        $inner = str_repeat('map(&', 31) . '$v' . str_repeat(', `[1]`)[0]', 31);
        $query = 'let $ref = (let $v = `1` in &(' . $inner . ')) in map($ref, `[1]`)[0]';
        $this->assertSame(1, Expression::compile($query, $limits)->search(null));

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage('may not nest more than 32 levels');
        Expression::compile('map(&(' . $query . '), `[1]`)', $limits)->search(null);
    }

    public function testParallelReferenceCallsCountDepthOnTheirOwnStacks(): void
    {
        $events = [];
        $functions = new ExpressionFunctions(
            new ExpressionFunction('fan', ['expression'], static fn (Closure $reference): array => parallel([
                static fn () => $reference(1),
                static fn () => $reference(2),
            ])),
            new ExpressionFunction('pause', ['number'], static function (int $value) use (&$events): int {
                $events[] = 'start';
                usleep(5_000);
                $events[] = 'end';

                return $value;
            }),
        );
        $nested = str_repeat('map(&', 18) . 'pause(@)' . str_repeat(', [@])[0]', 18);
        $expression = Expression::compile('fan(&' . $nested . ')', new ExpressionLimits(depth: 100), functions: $functions);

        $this->assertSame([1, 2], $expression->search(null));
        $this->assertSame(['start', 'start', 'end', 'end'], $events);
    }

    public function testConcurrentSearchesKeepTheirOwnResultsAndBudgets(): void
    {
        $events = [];
        $functions = new ExpressionFunctions(new ExpressionFunction('pause', ['object'], static function (array $data) use (&$events): array {
            $events[] = "start {$data['name']}";
            usleep(5_000);
            $events[] = "end {$data['name']}";

            return $data['items'];
        }));
        $expression = Expression::compile('pause(@)[*].v', associative: true, functions: $functions);
        $items = static fn (int ...$values): array => array_map(static fn (int $value): array => ['v' => $value], $values);

        $results = parallel([
            'first' => static fn (): mixed => $expression->search(['name' => 'first', 'items' => $items(1, 2, 3)]),
            'second' => static fn (): mixed => $expression->search(['name' => 'second', 'items' => $items(7, 8)], workUnits: 50),
            'exhausted' => static function () use ($expression, $items): mixed {
                try {
                    return $expression->search(['name' => 'exhausted', 'items' => $items(...range(1, 1_000))], workUnits: 100);
                } catch (ExpressionBudgetExceededException $exception) {
                    return $exception;
                }
            },
        ]);

        $this->assertSame(['start first', 'start second', 'start exhausted'], array_slice($events, 0, 3));
        $this->assertSame([1, 2, 3], $results['first']);
        $this->assertSame([7, 8], $results['second']);
        $this->assertInstanceOf(ExpressionBudgetExceededException::class, $results['exhausted']);
    }
}
