<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Expression;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function array_combine;
use function array_fill;
use function array_map;
use function implode;
use function ini_set;
use function range;
use function shuffle;
use function str_repeat;
use function usort;

/**
 * Each case runs in its own process with a 128M memory limit, so a budget regression fails the test instead of the worker.
 */
class EvaluationBudgetTest extends TestCase
{
    #[DataProvider('exhaustingProvider')]
    #[RunInSeparateProcess]
    public function testRunsOutOfBudget(string $expression, string $data, int $workUnits = Expression::DEFAULT_WORK_UNITS): void
    {
        ini_set('memory_limit', '128M');
        $compiled = Expression::compile($expression);
        $data = $this->data($data);
        $exception = null;

        try {
            $compiled->search($data, $workUnits);
        } catch (ExpressionBudgetExceededException $exception) {
        }

        $this->assertInstanceOf(ExpressionBudgetExceededException::class, $exception);
    }

    /**
     * Return expressions whose work grows past the budget.
     *
     * @return iterable<string, array{0: string, 1: string, 2?: int}>
     */
    public static function exhaustingProvider(): iterable
    {
        yield 'let bodies share one search budget' => ['map(&(let $x = @ in [$x, $x, $x, $x]), @) | length(@)', 'ten numbers', 75];
        yield 'repeated flattened doubling' => ['@' . str_repeat(' | [@, @][]', 24), 'ten numbers'];
        yield 'repeated string doubling' => ['@' . str_repeat(" | join('', [@, @])", 24), 'short string'];
        yield 'reverse of a grown non-ASCII string' => ['@' . str_repeat(" | join('', [@, @])", 17) . ' | reverse(@)', 'non-ASCII string'];
        yield 'to_string of escape-heavy strings' => ['to_string(@)', 'escape-heavy strings'];
        yield 'to_string of nested shared objects' => ['@' . str_repeat(' | {a: @, b: @}', 20) . ' | to_string(@)', 'one'];
        yield 'equality of nested shared lists' => ['@' . str_repeat(' | [@, @]', 20) . ' | @ == @', 'one'];
        yield 'returned nested shared lists' => ['@' . str_repeat(' | [@, @]', 20), 'one'];
        yield 'sort of long strings with a common prefix' => ['sort(@)', 'prefixed strings'];
        yield 'string contains with a crafted needle' => ['contains(subject, needle)', 'crafted needle'];
        yield 'flatten beyond the budget' => ['@[]', 'large list'];
        yield 'minimum integer budget' => ['@', 'one', PHP_INT_MIN];
        yield 'projection of a large object' => ['*', 'large object', 1_000];
        yield 'length of a large object' => ['length(@)', 'large object', 1_000];
        yield 'returned list beyond the budget' => ['@', 'medium list', 1_000];
    }

    #[DataProvider('cheapProvider')]
    #[RunInSeparateProcess]
    public function testFinishesWorkThatStaysSmall(string $expression, string $data, mixed $expected): void
    {
        ini_set('memory_limit', '128M');

        $this->assertSame($expected, Expression::compile($expression)->search($this->data($data)));
    }

    /**
     * Return expressions the library made expensive but whose real work is small.
     *
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function cheapProvider(): iterable
    {
        yield 'repeated indexing of a large list' => ['[' . implode(', ', array_fill(0, 200, 'a')) . '][*][0]', 'indexed list', array_fill(0, 200, 1)];
        yield 'slice of a grown string' => ['@' . str_repeat(" | join('', [@, @])", 17) . ' | @[:1]', 'short string', null];
        yield 'max_by over many elements' => ['max_by(@, &a).a', 'many objects', 100_000];
        yield 'max_by over shared large lists' => ['length(max_by([' . implode(', ', array_fill(0, 200, '@')) . '], &length(@)))', 'many numbers', 100_000];
        yield 'contains with a large search value' => ['contains(small, big)', 'small and big lists', false];
        yield 'starts_with with a crafted needle' => ['starts_with(subject, needle)', 'crafted needle', false];
    }

    #[RunInSeparateProcess]
    public function testChargesEverySortComparison(): void
    {
        ini_set('memory_limit', '128M');
        $sort = Expression::compile('sort(@)');
        $crafted = self::craftedSortOrder(2_000);
        $shuffled = range(0, 1_999);
        shuffle($shuffled);
        $exception = null;

        try {
            $sort->search($crafted);
        } catch (ExpressionBudgetExceededException $exception) {
        }

        $this->assertInstanceOf(ExpressionBudgetExceededException::class, $exception);
        $this->assertSame(range(0, 1_999), $sort->search($shuffled));
    }

    /**
     * Build the named test data inside the isolated process.
     */
    protected function data(string $name): mixed
    {
        $crafted = static fn (): array => [
            'subject' => str_repeat('a', 4_000_000),
            'needle' => str_repeat('a', 2_000) . 'b' . str_repeat('a', 2_000),
        ];

        return match ($name) {
            'ten numbers' => range(1, 10),
            'one' => 1,
            'short string' => str_repeat('a', 16),
            'non-ASCII string' => str_repeat("\u{00E9}", 8),
            'escape-heavy strings' => array_fill(0, 1_500, str_repeat("\x01", 2_000)),
            'prefixed strings' => array_map(static fn (int $index): string => str_repeat('p', 4_000) . $index, range(1, 3_000)),
            'crafted needle' => $crafted(),
            'large list' => range(1, 300_000),
            'large object' => (object) array_combine(array_map(static fn (int $index): string => "k{$index}", range(1, 100_000)), range(1, 100_000)),
            'medium list' => range(1, 5_000),
            'indexed list' => ['a' => range(1, 300_000)],
            'many objects' => array_map(static fn (int $index): array => ['a' => $index], range(1, 100_000)),
            'many numbers' => range(1, 100_000),
            'small and big lists' => ['small' => range(1, 2_000), 'big' => range(1, 100_000)],
        };
    }

    /**
     * Build an order that makes PHP's quicksort compare quadratically, using McIlroy's adversary.
     *
     * @return list<int>
     */
    protected static function craftedSortOrder(int $count): array
    {
        $unknown = $count;
        $values = array_fill(0, $count, $unknown);
        $next = 0;
        $candidate = 0;
        $indexes = range(0, $count - 1);

        usort($indexes, static function (int $left, int $right) use (&$values, &$next, &$candidate, $unknown): int {
            if ($values[$left] === $unknown && $values[$right] === $unknown) {
                $values[$left === $candidate ? $left : $right] = $next++;
            }

            if ($values[$left] === $unknown) {
                $candidate = $left;
            } elseif ($values[$right] === $unknown) {
                $candidate = $right;
            }

            return $values[$left] <=> $values[$right];
        });

        foreach ($values as $index => $value) {
            if ($value === $unknown) {
                $values[$index] = $next++;
            }
        }

        return $values;
    }
}
