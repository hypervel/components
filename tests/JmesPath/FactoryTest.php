<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\Factory;
use Hypervel\JmesPath\JmesPathServiceProvider;
use Hypervel\Testbench\TestCase;
use WeakReference;

use function json_decode;
use function json_encode;
use function range;
use function serialize;
use function strtoupper;
use function unserialize;

class FactoryTest extends TestCase
{
    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [JmesPathServiceProvider::class];
    }

    public function testReusesCompiledExpressionsForTheSameModeAndLimits(): void
    {
        $factory = $this->app->make(Factory::class);
        $expression = $factory->compile('a.b');

        $this->assertSame($expression, $factory->compile('a.b'));
        $this->assertSame($expression, $factory->compile('a.b', new ExpressionLimits));
        $this->assertNotSame($expression, $factory->compile('a.b', new ExpressionLimits(nodes: 3)));
        $this->assertTrue($factory->compile('a.b', associative: true)->associative);
    }

    public function testCompilesWithTheConfiguredLimits(): void
    {
        config()->set('jmespath.limits.depth', 2);
        $factory = $this->app->make(Factory::class);

        $this->assertSame([], $factory->validate('a.b'));
        $this->assertSame(['The :attribute expression may not nest more than [2] levels.'], $factory->validate('a.b.c'));
        $this->assertSame([], $factory->validate('a.b.c', new ExpressionLimits));
        $this->assertSame(['The :attribute field must contain valid JMESPath syntax.'], $factory->validate('a ||'));
        $this->assertSame(
            ['The :attribute expression multi-select key [0] cannot be used in associative mode.'],
            $factory->validate('{"0": a}', new ExpressionLimits, associative: true),
        );
    }

    public function testRejectsOversizedSourcesBeforeHashingThem(): void
    {
        $factory = new class($this->app->make(Repository::class)) extends Factory {
            public int $keys = 0;

            protected function key(string $prefix, string $source): string
            {
                ++$this->keys;

                return parent::key($prefix, $source);
            }
        };

        $this->assertSame(
            ['The :attribute expression may not be greater than [4] bytes.'],
            $factory->validate('a.b.c', new ExpressionLimits(bytes: 4)),
        );
        $this->assertSame(0, $factory->keys);

        $factory->compile('a.b.c');

        $this->assertSame(1, $factory->keys);
    }

    public function testRestoresTheSameTreeFromTheCache(): void
    {
        $factory = $this->app->make(Factory::class);
        $ast = $factory->compile('a', associative: true)->ast;
        $restored = $factory->restore('a', $ast, associative: true);

        $this->assertSame($restored, $factory->restore('a', $ast, associative: true));
        $this->assertSame($restored, $factory->restore('a', json_decode(json_encode($ast), true), associative: true));

        $replacement = $factory->restore('a', $factory->compile('b', associative: true)->ast, associative: true);

        $this->assertNotSame($restored, $replacement);
        $this->assertSame(2, $replacement->search(['a' => 1, 'b' => 2]));
        $this->assertNotSame($replacement, $factory->restore('a', $ast, associative: true));
    }

    public function testStoredObjectLiteralsAreDetachedAndComparedStrictly(): void
    {
        $factory = $this->app->make(Factory::class);
        $source = '`{"x":[1],"y":2}`';
        $compiled = $factory->compile($source);
        $ast = $compiled->ast;
        $restored = $factory->restore($source, $ast);
        $this->assertSame($restored, $factory->restore($source, unserialize(serialize($ast))));
        $ast['value']->x[0] = '1';
        $this->assertSame([1], $compiled->search(null)->x);
        $this->assertSame([1], $restored->search(null)->x);
        $replacement = $factory->restore($source, $ast);
        $this->assertSame(['1'], $replacement->search(null)->x);
        $ast['value'] = (object) ['y' => 2, 'x' => ['1']];
        $this->assertNotSame($replacement, $factory->restore($source, $ast));
    }

    public function testRestoresNeverSatisfyCompiles(): void
    {
        $factory = $this->app->make(Factory::class);
        $factory->restore('a.b.c', Expression::compile('a.b.c')->ast);

        $this->assertSame(
            ['The :attribute expression may not nest more than [2] levels.'],
            $factory->validate('a.b.c', new ExpressionLimits(depth: 2)),
        );
    }

    public function testSearchesWithTheConfiguredBudget(): void
    {
        config()->set('jmespath.work_units', 50);
        $factory = $this->app->make(Factory::class);
        $data = ['items' => range(1, 100)];

        $this->assertSame(['a' => 1], $factory->search('{a: a}', ['a' => 1], associative: true));
        $this->assertEquals((object) ['a' => 1], $factory->search('{a: a}', ['a' => 1]));
        $this->assertSame(range(1, 100), $factory->search('items[*]', $data, 1_000));

        $this->expectException(ExpressionBudgetExceededException::class);

        $factory->search('items[*]', $data);
    }

    public function testRegisteredFunctionsApplyToLaterExpressions(): void
    {
        $factory = $this->app->make(Factory::class);
        $before = $factory->compile('a');

        $factory->extend('shout', ['string'], static fn (string $value): string => strtoupper($value));

        $this->assertNotSame($before, $factory->compile('a'));
        $this->assertNull($before->functions->find('shout'));
        $this->assertSame($factory->functions(), $factory->compile('a')->functions);
        $this->assertSame('HI', $factory->search('shout(a)', ['a' => 'hi']));
        $this->assertSame('HI', $factory->restore('shout(a)', Expression::compile('shout(a)', functions: $factory->functions())->ast)->search(['a' => 'hi']));
    }

    public function testEvictsTheLeastRecentlyUsedExpressions(): void
    {
        $factory = $this->factory(Expression::compile('a')->weight() + Expression::compile('b')->weight());
        $a = $factory->compile('a');
        $b = $factory->compile('b');

        $this->assertSame($a, $factory->compile('a'));

        $c = $factory->compile('c');

        $this->assertSame($a, $factory->compile('a'));
        $this->assertSame($c, $factory->compile('c'));
        $this->assertNotSame($b, $factory->compile('b'));
        $this->assertSame(1, $factory->search('b', ['b' => 1]));
    }

    public function testReleasesEvictedExpressionsOnceNoCallerHoldsThem(): void
    {
        $factory = $this->factory(Expression::compile('a')->weight());
        $expression = $factory->compile('a');
        $expression->search(['a' => 1]);
        $released = WeakReference::create($expression);
        unset($expression);
        $held = $factory->compile('b');

        $this->assertNull($released->get());

        $factory->compile('c');

        $this->assertSame(1, $held->search(['b' => 1]));
    }

    public function testReturnsOversizedExpressionsWithoutEvictingOthers(): void
    {
        $factory = $this->factory(Expression::compile('a')->weight());
        $cached = $factory->compile('a');
        $oversized = $factory->compile('ab');

        $this->assertNotSame($oversized, $factory->compile('ab'));
        $this->assertSame($cached, $factory->compile('a'));
    }

    public function testFailedCompilesEvictNothing(): void
    {
        $factory = $this->factory(Expression::compile('a')->weight());
        $cached = $factory->compile('a');

        $this->assertNotSame([], $factory->validate('a ||'));
        $this->assertSame($cached, $factory->compile('a'));
    }

    /**
     * Create a factory whose cache holds about the given number of bytes.
     */
    protected function factory(int $bytes): Factory
    {
        config()->set('jmespath.cache.bytes', $bytes);

        return $this->app->make(Factory::class);
    }
}
