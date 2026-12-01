<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionFunction;
use Hypervel\JmesPath\ExpressionFunctions;
use Hypervel\Tests\TestCase;

use function Hypervel\Coroutine\parallel;

class CoroutineIsolationTest extends TestCase
{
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
