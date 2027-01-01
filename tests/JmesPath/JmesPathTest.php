<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\JmesPath;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use WeakReference;

use function json_decode;
use function json_encode;
use function range;
use function serialize;
use function strtoupper;
use function unserialize;

class JmesPathTest extends TestCase
{
    public function testReusesCompiledExpressionsForTheSameModeAndLimits(): void
    {
        $jmespath = $this->app->make(JmesPath::class);
        $expression = $jmespath->compile('a.b');

        $this->assertSame($expression, $jmespath->compile('a.b'));
        $this->assertSame($expression, $jmespath->compile('a.b', new ExpressionLimits));
        $this->assertNotSame($expression, $jmespath->compile('a.b', new ExpressionLimits(nodes: 3)));
        $this->assertTrue($jmespath->compile('a.b', associative: true)->associative);
    }

    public function testCompilesWithTheConfiguredLimits(): void
    {
        config()->set('jmespath.limits.depth', 2);
        $jmespath = $this->app->make(JmesPath::class);

        $this->assertSame([], $jmespath->validate('a.b'));
        $this->assertSame(['The :attribute expression may not nest more than [2] levels.'], $jmespath->validate('a.b.c'));
        $this->assertSame([], $jmespath->validate('a.b.c', new ExpressionLimits));
        $this->assertSame(['The :attribute field must contain valid JMESPath syntax.'], $jmespath->validate('a ||'));
        $this->assertSame(
            ['The :attribute expression multi-select key [0] cannot be used in associative mode.'],
            $jmespath->validate('{"0": a}', new ExpressionLimits, associative: true),
        );
    }

    public function testTighterLimitsRejectASourceCachedUnderTheDefaultLimits(): void
    {
        $jmespath = $this->app->make(JmesPath::class);
        $expression = $jmespath->compile('a.b.c');

        $this->assertSame(
            ['The :attribute expression may not be greater than [4] bytes.'],
            $jmespath->validate('a.b.c', new ExpressionLimits(bytes: 4)),
        );
        $this->assertSame($expression, $jmespath->compile('a.b.c'));
    }

    public function testRestoresTheSameTreeFromTheCache(): void
    {
        $jmespath = $this->app->make(JmesPath::class);
        $ast = $jmespath->compile('a', associative: true)->ast;
        $restored = $jmespath->restore('a', $ast, associative: true);

        $this->assertSame($restored, $jmespath->restore('a', $ast, associative: true));
        $this->assertSame($restored, $jmespath->restore('a', json_decode(json_encode($ast), true), associative: true));

        $replacement = $jmespath->restore('a', $jmespath->compile('b', associative: true)->ast, associative: true);

        $this->assertNotSame($restored, $replacement);
        $this->assertSame(2, $replacement->search(['a' => 1, 'b' => 2]));
        $this->assertNotSame($replacement, $jmespath->restore('a', $ast, associative: true));
    }

    public function testStoredObjectLiteralsAreDetachedAndComparedStrictly(): void
    {
        $jmespath = $this->app->make(JmesPath::class);
        $source = '`{"x":[1],"y":2}`';
        $compiled = $jmespath->compile($source);
        $ast = $compiled->ast;
        $restored = $jmespath->restore($source, $ast);
        $this->assertSame($restored, $jmespath->restore($source, unserialize(serialize($ast))));
        $ast['value']->x[0] = '1';
        $this->assertSame([1], $compiled->search(null)->x);
        $this->assertSame([1], $restored->search(null)->x);
        $replacement = $jmespath->restore($source, $ast);
        $this->assertSame(['1'], $replacement->search(null)->x);
        $ast['value'] = (object) ['y' => 2, 'x' => ['1']];
        $this->assertNotSame($replacement, $jmespath->restore($source, $ast));
    }

    public function testRestoresNeverSatisfyCompiles(): void
    {
        $jmespath = $this->app->make(JmesPath::class);
        $jmespath->restore('a.b.c', Expression::compile('a.b.c')->ast);

        $this->assertSame(
            ['The :attribute expression may not nest more than [2] levels.'],
            $jmespath->validate('a.b.c', new ExpressionLimits(depth: 2)),
        );
    }

    public function testSearchesWithTheConfiguredBudget(): void
    {
        config()->set('jmespath.work_units', 50);
        $jmespath = $this->app->make(JmesPath::class);
        $data = ['items' => range(1, 100)];

        $this->assertSame(['a' => 1], $jmespath->search('{a: a}', ['a' => 1], associative: true));
        $this->assertEquals((object) ['a' => 1], $jmespath->search('{a: a}', ['a' => 1]));
        $this->assertSame(range(1, 100), $jmespath->search('items[*]', $data, 1_000));

        $this->expectException(ExpressionBudgetExceededException::class);

        $jmespath->search('items[*]', $data);
    }

    public function testCompiledAndRestoredExpressionsSpendTheConfiguredBudget(): void
    {
        config()->set('jmespath.work_units', 50);
        $jmespath = $this->app->make(JmesPath::class);
        $data = ['items' => range(1, 100)];

        $compiled = $jmespath->compile('items[*]');
        $restored = $jmespath->restore('items[*]', $compiled->ast);
        $exhausted = 0;

        foreach ([$compiled, $restored] as $expression) {
            $this->assertSame(range(1, 100), $expression->search($data, 1_000));

            try {
                $expression->search($data);
            } catch (ExpressionBudgetExceededException) {
                ++$exhausted;
            }
        }

        $this->assertSame(2, $exhausted);
        $this->assertSame(range(1, 100), Expression::compile('items[*]')->search($data));
    }

    #[TestWith(['jmespath.limits.bytes', 0, 'Each expression limit must be at least 1.'])]
    #[TestWith(['jmespath.limits.nodes', 0, 'Each expression limit must be at least 1.'])]
    #[TestWith(['jmespath.limits.depth', -1, 'Each expression limit must be at least 1.'])]
    #[TestWith(['jmespath.work_units', 0, 'The jmespath.work_units setting must be at least 1.'])]
    #[TestWith(['jmespath.cache.bytes', -1, 'The jmespath.cache.bytes setting must be 0 or greater.'])]
    public function testRejectsSettingsThatCouldNeverCompileOrSearch(string $key, int $value, string $message): void
    {
        config()->set($key, $value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->app->make(JmesPath::class);
    }

    public function testRegisteredFunctionsApplyToLaterExpressions(): void
    {
        $jmespath = $this->app->make(JmesPath::class);
        $before = $jmespath->compile('a');

        $jmespath->extend('shout', ['string'], static fn (string $value): string => strtoupper($value));

        $this->assertNotSame($before, $jmespath->compile('a'));
        $this->assertNull($before->functions->find('shout'));
        $this->assertSame($jmespath->functions(), $jmespath->compile('a')->functions);
        $this->assertSame('HI', $jmespath->search('shout(a)', ['a' => 'hi']));
        $this->assertSame('HI', $jmespath->restore('shout(a)', Expression::compile('shout(a)', functions: $jmespath->functions())->ast)->search(['a' => 'hi']));
    }

    public function testEvictsTheLeastRecentlyUsedExpressions(): void
    {
        $jmespath = $this->jmespath(Expression::compile('a')->weight() + Expression::compile('b')->weight());
        $a = $jmespath->compile('a');
        $b = $jmespath->compile('b');

        $this->assertSame($a, $jmespath->compile('a'));

        $c = $jmespath->compile('c');

        $this->assertSame($a, $jmespath->compile('a'));
        $this->assertSame($c, $jmespath->compile('c'));
        $this->assertNotSame($b, $jmespath->compile('b'));
        $this->assertSame(1, $jmespath->search('b', ['b' => 1]));
    }

    public function testReleasesEvictedExpressionsOnceNoCallerHoldsThem(): void
    {
        $jmespath = $this->jmespath(Expression::compile('a')->weight());
        $expression = $jmespath->compile('a');
        $expression->search(['a' => 1]);
        $released = WeakReference::create($expression);
        unset($expression);
        $held = $jmespath->compile('b');

        $this->assertNull($released->get());

        $jmespath->compile('c');

        $this->assertSame(1, $held->search(['b' => 1]));
    }

    public function testReturnsOversizedExpressionsWithoutEvictingOthers(): void
    {
        $jmespath = $this->jmespath(Expression::compile('a')->weight());
        $cached = $jmespath->compile('a');
        $oversized = $jmespath->compile('ab');

        $this->assertNotSame($oversized, $jmespath->compile('ab'));
        $this->assertSame($cached, $jmespath->compile('a'));
    }

    public function testFailedCompilesEvictNothing(): void
    {
        $jmespath = $this->jmespath(Expression::compile('a')->weight());
        $cached = $jmespath->compile('a');

        $this->assertNotSame([], $jmespath->validate('a ||'));
        $this->assertSame($cached, $jmespath->compile('a'));
    }

    /**
     * Create a service whose cache holds about the given number of bytes.
     */
    protected function jmespath(int $bytes): JmesPath
    {
        config()->set('jmespath.cache.bytes', $bytes);

        return $this->app->make(JmesPath::class);
    }
}
