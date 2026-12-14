<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use ArrayIterator;
use Carbon\CarbonInterval as Duration;
use Generator;
use Hypervel\Foundation\Testing\Wormhole;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use stdClass;
use WeakReference;

use function array_keys;
use function range;

class SupportLazyCollectionTest extends TestCase
{
    public function testCanCreateEmptyCollection(): void
    {
        $this->assertSame([], LazyCollection::make()->all());
        $this->assertSame([], LazyCollection::empty()->all());
    }

    public function testCanCreateCollectionFromArray(): void
    {
        $array = [1, 2, 3];

        $data = LazyCollection::make($array);

        $this->assertSame($array, $data->all());

        $array = ['a' => 1, 'b' => 2, 'c' => 3];

        $data = LazyCollection::make($array);

        $this->assertSame($array, $data->all());
    }

    public function testCanCreateCollectionFromArrayable(): void
    {
        $array = [1, 2, 3];

        $data = LazyCollection::make(new Collection($array));

        $this->assertSame($array, $data->all());

        $array = ['a' => 1, 'b' => 2, 'c' => 3];

        $data = LazyCollection::make(new Collection($array));

        $this->assertSame($array, $data->all());
    }

    public function testCanCreateCollectionFromGeneratorFunction(): void
    {
        $data = LazyCollection::make(function () {
            yield 1;
            yield 2;
            yield 3;
        });

        $this->assertSame([1, 2, 3], $data->all());

        $data = LazyCollection::make(function () {
            yield 'a' => 1;
            yield 'b' => 2;
            yield 'c' => 3;
        });

        $this->assertSame([
            'a' => 1,
            'b' => 2,
            'c' => 3,
        ], $data->all());
    }

    public function testCanCreateCollectionFromNonGeneratorFunction(): void
    {
        $data = LazyCollection::make(function () {
            return 'hypervel';
        });

        $this->assertSame(['hypervel'], $data->all());
    }

    public function testDoesNotCreateCollectionFromGenerator(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $generateNumber = function () {
            yield 1;
        };

        LazyCollection::make($generateNumber());
    }

    public function testCombineAcceptsPlainIterators(): void
    {
        $keys = new LazyCollection(['first', 'second']);

        $this->assertSame(
            ['first' => 1, 'second' => 2],
            $keys->combine(new ArrayIterator([1, 2]))->all()
        );

        $values = (function (): Generator {
            yield 3;
            yield 4;
        })();

        $this->assertSame(
            ['first' => 3, 'second' => 4],
            $keys->combine($values)->all()
        );
    }

    public function testZipAcceptsPlainIterators(): void
    {
        $values = new LazyCollection([1, 2]);

        $this->assertSame(
            [[1, 3], [2, 4]],
            $values->zip(new ArrayIterator([3, 4]))->map->all()->all()
        );

        $items = (function (): Generator {
            yield 5;
            yield 6;
        })();

        $this->assertSame(
            [[1, 5], [2, 6]],
            $values->zip($items)->map->all()->all()
        );
    }

    public function testEager(): void
    {
        $source = [1, 2, 3, 4, 5];

        $data = LazyCollection::make(function () use (&$source) {
            yield from $source;
        })->eager();

        $source[] = 6;

        $this->assertSame([1, 2, 3, 4, 5], $data->all());
    }

    public function testRemember(): void
    {
        $source = [1, 2, 3, 4];

        $collection = LazyCollection::make(function () use (&$source) {
            yield from $source;
        })->remember();

        $this->assertSame([1, 2, 3, 4], $collection->all());

        $source = [];

        $this->assertSame([1, 2, 3, 4], $collection->all());
    }

    public function testRememberWithTwoRunners(): void
    {
        $source = [1, 2, 3, 4];

        $collection = LazyCollection::make(function () use (&$source) {
            yield from $source;
        })->remember();

        $a = $collection->getIterator();
        $b = $collection->getIterator();

        $this->assertEquals(1, $a->current());
        $this->assertEquals(1, $b->current());

        $b->next();

        $this->assertEquals(1, $a->current());
        $this->assertEquals(2, $b->current());

        $b->next();

        $this->assertEquals(1, $a->current());
        $this->assertEquals(3, $b->current());

        $a->next();

        $this->assertEquals(2, $a->current());
        $this->assertEquals(3, $b->current());

        $a->next();

        $this->assertEquals(3, $a->current());
        $this->assertEquals(3, $b->current());

        $a->next();

        $this->assertEquals(4, $a->current());
        $this->assertEquals(3, $b->current());

        $b->next();

        $this->assertEquals(4, $a->current());
        $this->assertEquals(4, $b->current());
    }

    public function testRememberWithDuplicateKeys(): void
    {
        $collection = LazyCollection::make(function () {
            yield 'key' => 1;
            yield 'key' => 2;
        })->remember();

        $results = $collection->map(function ($value, $key) {
            return [$key, $value];
        })->values()->all();

        $this->assertSame([['key', 1], ['key', 2]], $results);
    }

    public function testTakeUntilTimeout(): void
    {
        $timeout = CarbonImmutable::now();

        $timedOutWith = [];

        CarbonImmutable::setTestNow($timeout->sub(2, 'minute'));

        // The clock moves forward one minute for each item, reaching the timeout on the second.
        $results = LazyCollection::times(10)
            ->tapEach(fn ($number) => CarbonImmutable::setTestNow($timeout->sub(2 - $number, 'minute')))
            ->takeUntilTimeout($timeout, function ($value, $key) use (&$timedOutWith) {
                $timedOutWith = [$value, $key];
            })
            ->all();

        $this->assertSame([1, 2], $results);
        $this->assertSame([2, 1], $timedOutWith);
    }

    public function testTapEach(): void
    {
        $data = LazyCollection::times(10);

        $tapped = [];

        $data = $data->tapEach(function ($value, $key) use (&$tapped) {
            $tapped[$key] = $value;
        });

        $this->assertEmpty($tapped);

        $data = $data->take(5)->all();

        $this->assertSame([1, 2, 3, 4, 5], $data);
        $this->assertSame([1, 2, 3, 4, 5], $tapped);
    }

    public function testThrottle(): void
    {
        Sleep::fake();

        $data = LazyCollection::times(3)
            ->throttle(2)
            ->all();

        Sleep::assertSlept(function (Duration $duration) {
            $this->assertEqualsWithDelta(
                2_000_000,
                $duration->totalMicroseconds,
                1_000
            );

            return true;
        }, times: 3);

        $this->assertSame([1, 2, 3], $data);
    }

    public function testThrottleAccountsForTimePassed(): void
    {
        Sleep::fake();
        CarbonImmutable::setTestNow(now());

        $data = LazyCollection::times(3)
            ->throttle(3)
            ->tapEach(function (int $value, int $index): void {
                if ($index === 1) {
                    // Travel in time...
                    (new Wormhole(1))->second();
                }
            })
            ->all();

        Sleep::assertSlept(function (Duration $duration, int $index): bool {
            $expectation = $index === 1 ? 2_000_000 : 3_000_000;

            $this->assertEqualsWithDelta(
                $expectation,
                $duration->totalMicroseconds,
                1_000
            );

            return true;
        }, times: 3);

        $this->assertSame([1, 2, 3], $data);
    }

    public function testUniqueDoubleEnumeration(): void
    {
        $data = LazyCollection::times(2)->unique();

        $data->all();

        $this->assertSame([1, 2], $data->all());
    }

    public function testAfter(): void
    {
        $data = new LazyCollection([1, '2', 3, 4]);

        // Test finding item after value with non-strict comparison
        $result = $data->after(1);
        $this->assertSame('2', $result);

        // Test with strict comparison
        $result = $data->after('2', true);
        $this->assertSame(3, $result);

        $users = new LazyCollection([
            ['name' => 'Taylor', 'age' => 35],
            ['name' => 'Jeffrey', 'age' => 45],
            ['name' => 'Mohamed', 'age' => 35],
        ]);

        // Test finding item after the one that matches a condition
        $result = $users->after(function ($user) {
            return $user['name'] === 'Jeffrey';
        });

        $this->assertSame(['name' => 'Mohamed', 'age' => 35], $result);
    }

    public function testBefore(): void
    {
        // Test finding item before value with non-strict comparison
        $data = new LazyCollection([1, 2, '3', 4]);
        $result = $data->before(2);
        $this->assertSame(1, $result);

        // Test finding item before value with strict comparison
        $result = $data->before(4, true);
        $this->assertSame('3', $result);

        // Test finding item before the one that matches a callback condition
        $users = new LazyCollection([
            ['name' => 'Taylor', 'age' => 35],
            ['name' => 'Jeffrey', 'age' => 45],
            ['name' => 'Mohamed', 'age' => 35],
        ]);
        $result = $users->before(function ($user) {
            return $user['name'] === 'Jeffrey';
        });
        $this->assertSame(['name' => 'Taylor', 'age' => 35], $result);
    }

    public function testShuffle(): void
    {
        $data = new LazyCollection([1, 2, 3, 4, 5]);
        $shuffled = $data->shuffle();

        $this->assertCount(5, $shuffled);
        $this->assertEquals([1, 2, 3, 4, 5], $shuffled->sort()->values()->all());

        // Test shuffling associative array maintains key-value pairs
        $users = new LazyCollection([
            'first' => ['name' => 'Taylor'],
            'second' => ['name' => 'Jeffrey'],
        ]);
        $shuffled = $users->shuffle();

        $this->assertCount(2, $shuffled);
        $this->assertTrue($shuffled->contains('name', 'Taylor'));
        $this->assertTrue($shuffled->contains('name', 'Jeffrey'));
    }

    public function testCollapseWithKeys(): void
    {
        $collection = new LazyCollection([
            ['a' => 1, 'b' => 2],
            ['c' => 3, 'd' => 4],
        ]);
        $collapsed = $collection->collapseWithKeys();

        $this->assertEquals(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4], $collapsed->all());

        $collection = new LazyCollection([
            ['a' => 1],
            new LazyCollection(['b' => 2]),
        ]);
        $collapsed = $collection->collapseWithKeys();

        $this->assertEquals(['a' => 1, 'b' => 2], $collapsed->all());
    }

    // REMOVED: Tests for Laravel's deprecated containsOneItem() and containsManyItems(); use hasSole() and hasMany().

    public function testDoesntContain(): void
    {
        $collection = new LazyCollection([1, 2, 3, 4, 5]);

        $this->assertTrue($collection->doesntContain(10));
        $this->assertFalse($collection->doesntContain(3));
        $this->assertTrue($collection->doesntContain('value', '>', 10));
        $this->assertTrue($collection->doesntContain(function ($value) {
            return $value > 10;
        }));

        $users = new LazyCollection([
            [
                'name' => 'Taylor',
                'role' => 'developer',
            ],
            [
                'name' => 'Jeffrey',
                'role' => 'designer',
            ],
        ]);

        $this->assertTrue($users->doesntContain('name', 'Adam'));
        $this->assertFalse($users->doesntContain('name', 'Taylor'));
    }

    public function testDot(): void
    {
        $collection = new LazyCollection([
            'foo' => [
                'bar' => 'baz',
            ],
            'user' => [
                'name' => 'Taylor',
                'profile' => [
                    'age' => 30,
                ],
            ],
            'users' => [
                0 => [
                    'name' => 'Taylor',
                ],
                1 => [
                    'name' => 'Jeffrey',
                ],
            ],
        ]);

        $dotted = $collection->dot();

        $expected = [
            'foo.bar' => 'baz',
            'user.name' => 'Taylor',
            'user.profile.age' => 30,
            'users.0.name' => 'Taylor',
            'users.1.name' => 'Jeffrey',
        ];

        $this->assertEquals($expected, $dotted->all());
    }

    public function testWithHeartbeat(): void
    {
        $start = CarbonImmutable::create(2000, 1, 1);
        $after2Minutes = $start->addMinutes(2);
        $after5Minutes = $start->addMinutes(5);
        $after7Minutes = $start->addMinutes(7);
        $after11Minutes = $start->addMinutes(11);

        CarbonImmutable::setTestNow($start);

        $output = new Collection;

        $numbers = LazyCollection::range(1, 10)

            // Move the clock to possibly trigger the heartbeat...
            ->tapEach(fn ($number) => CarbonImmutable::setTestNow(
                match ($number) {
                    3 => $after2Minutes,
                    4 => $after5Minutes,
                    6 => $after7Minutes,
                    9 => $after11Minutes,
                    default => CarbonImmutable::now(),
                }
            ))

            // Push the current date to `output` when heartbeat is triggered...
            ->withHeartbeat(Duration::minutes(5), fn () => $output[] = CarbonImmutable::now())

            // Push every number onto `output` as it's enumerated...
            ->tapEach(fn ($number) => $output[] = $number)->all();

        $this->assertEquals(range(1, 10), $numbers);

        $this->assertEquals(
            [
                1, 2, 3,
                $after5Minutes,
                4, 5, 6, 7, 8,
                $after11Minutes,
                9, 10,
            ],
            $output->all(),
        );
    }

    public function testRandomPreservesKeys(): void
    {
        $collection = new LazyCollection([
            'first' => 1,
            'second' => 2,
            'third' => 3,
        ]);

        $this->assertSame([0, 1], array_keys($collection->random(2)->all()));

        foreach (array_keys($collection->random(2, true)->all()) as $key) {
            $this->assertContains($key, ['first', 'second', 'third']);
        }
    }

    public function testHasDoesNotCountDuplicateKeys(): void
    {
        $collection = LazyCollection::make(function (): iterable {
            yield 'a' => 1;
            yield 'a' => 2;
            yield 'c' => 3;
        });

        $this->assertFalse($collection->has('a', 'b'));
        $this->assertFalse($collection->has(['a', 'b']));
        $this->assertTrue($collection->has('a'));
    }

    public function testHasTreatsAnEmptyKeySetAsSatisfied(): void
    {
        $this->assertTrue(LazyCollection::empty()->has([]));
        $this->assertTrue((new LazyCollection([1, 2, 3]))->has([]));
    }

    public function testKeyPresenceChecksAcceptKeysYieldedByKeyBy(): void
    {
        $items = LazyCollection::make([['price' => 2.0]])->keyBy('price');
        $other = LazyCollection::make([['price' => 9.0]])->keyBy('price');

        $this->assertFalse($items->has($other->keys()->all()));
        $this->assertTrue($items->hasAny($items->keys()->all()));
    }

    public function testBufferedOperationsUseTheSubclassIterator(): void
    {
        $collection = new class([]) extends LazyCollection {
            public function getIterator(): Generator
            {
                if ($this->source === []) {
                    yield 'a' => 2;
                    yield 'b' => 4;
                } else {
                    yield from parent::getIterator();
                }
            }
        };

        $this->assertSame(['b' => 4, 'a' => 2], $collection->reverse()->all());
        $this->assertSame(3, $collection->median());
        $this->assertSame([[2, 4]], $collection->groupBy(fn () => 0)->map->all()->all());
    }

    public function testValueResultsKeepItemsWithRepeatedKeys(): void
    {
        $collection = $this->repeatedKeys();

        $this->assertSame(2.5, $collection->median());
        $this->assertSame([1], $this->repeatedKeys(1, 9, 1, 9, 1)->mode());
        $this->assertSame('4, 3, 2 and 1', $collection->join(', ', ' and '));
        $this->assertSame('4,3,2,1', $collection->implode(','));
        $this->assertSame('a4,b3,a2,b1', $collection->implode(fn ($value, $key) => $key . $value, ','));
        $this->assertSame('4|3|2|1', $collection->implode(strval(...), '|'));
        $this->assertSame([1, 2, 3, 4], $collection->random(4)->sort()->values()->all());
        $this->assertSame([1, 2, 3, 4], $collection->random(fn (Collection $items) => $items->has('a') ? 4 : 0)->sort()->values()->all());
        $this->assertSame([['b', 1], ['a', 2], ['b', 3], ['a', 4]], $this->pairs($collection->random(4, true)->sort()));
        $sample = $collection->random(2, true);
        $this->assertSame($this->pairs($sample), $this->pairs($sample), 'A sample can be iterated again.');
        $this->assertSame([1, 2, 3, 4], $collection->shuffle()->sort()->values()->all());
        $this->assertSame([4, 3, 2, 1, 4, 3, 2, 1], $collection->multiply(2)->all());
        $this->assertSame([[4, 0], [3, 0], [2, 0], [1, 0]], $collection->crossJoin([0])->all());
        $this->assertSame([[0, 4], [0, 3], [0, 2], [0, 1]], LazyCollection::make([0])->crossJoin($collection)->all());
    }

    public function testReorderingKeepsItemsWithRepeatedKeys(): void
    {
        $collection = $this->repeatedKeys();

        $this->assertSame([['b', 1], ['a', 2], ['b', 3], ['a', 4]], $this->pairs($collection->sort()));
        $this->assertSame([['a', 4], ['b', 3], ['a', 2], ['b', 1]], $this->pairs($collection->sortDesc()));
        $this->assertSame([['b', 1], ['a', 2], ['b', 3], ['a', 4]], $this->pairs($collection->sortBy(fn ($value) => $value)));
        $this->assertSame([['a', 2], ['a', 4], ['b', 1], ['b', 3]], $this->pairs($collection->sortBy(fn ($value, $key) => $key . $value)));
        $this->assertSame([['a', 4], ['a', 2], ['b', 3], ['b', 1]], $this->pairs($collection->sortKeys()));
        $this->assertSame([['b', 3], ['b', 1], ['a', 4], ['a', 2]], $this->pairs($collection->sortKeysDesc()));
        $this->assertSame([['b', 1], ['a', 2], ['b', 3], ['a', 4]], $this->pairs($collection->reverse()));
        $this->assertSame([['b', 3], ['a', 2], ['b', 1]], $this->pairs($collection->slice(-3)));
        $this->assertSame([['a', 4], ['a', 2]], $this->pairs($collection->intersect([4, 2])));
        $this->assertSame([['b', 3], ['b', 1]], $this->pairs($collection->diff([4, 2])));
        $this->assertSame([['a', 4], ['a', 2]], $this->pairs($collection->diffKeys(['b' => 0])));
        $this->assertSame([['a', 4], ['a', 2]], $this->pairs($collection->intersectByKeys(['a' => 0])));
        $this->assertSame([['a', 2]], $this->pairs($collection->intersectAssoc(['a' => 2])));
        $this->assertSame([['a', 4], ['b', 3], ['b', 1]], $this->pairs($collection->diffAssoc(['a' => '2'])));
        $this->assertSame([['a', 4], ['a', 2]], $this->pairs($collection->diffKeysUsing(['B' => 0], strcasecmp(...))));
        $this->assertSame([['b', 3]], $this->pairs($collection->intersectAssocUsing(['B' => 3, 'A' => 1], strcasecmp(...))));
        $this->assertSame([['a', 4], ['b', 3]], $this->pairs($collection->diffAssocUsing(['A' => 2, 'B' => 1], strcasecmp(...))));

        $unrelated = LazyCollection::make(function () {
            yield 'a' => 2;
            yield 'z' => 0;
            yield 'z' => 0;
        });
        $this->assertSame([['a', 2]], $this->pairs($unrelated->intersectAssocUsing(['a' => 1, 'A' => 2], strcasecmp(...))));
        $this->assertSame([['z', 0], ['z', 0]], $this->pairs($unrelated->diffAssocUsing(['a' => 1, 'A' => 2], strcasecmp(...))));

        $rows = LazyCollection::make(function () {
            yield 'a' => 2;
            yield 'a' => 2;
            yield 'z' => 2;
            yield 'z' => 0;
        });
        $this->assertSame([['a', 2], ['a', 2]], $this->pairs($rows->intersectAssocUsing(['A' => 2, 'b' => 2], strcasecmp(...))));
        $this->assertSame([['z', 2], ['z', 0]], $this->pairs($rows->diffAssocUsing(['A' => 2, 'b' => 2], strcasecmp(...))));

        $repeatedA = LazyCollection::make(function () {
            yield 'a' => 1;
            yield 'a' => 2;
        });
        $compared = fn () => (function () {
            yield 'a' => 2;
        })();
        $this->assertSame([['a', 1]], $this->pairs($repeatedA->diffAssocUsing($compared(), strcmp(...))), 'Lazy compared items are read once.');
        $this->assertSame([['a', 2]], $this->pairs($repeatedA->intersectAssocUsing($compared(), strcmp(...))));

        $object = new stdClass;
        $unmatched = LazyCollection::make(function () use ($object) {
            yield 'b' => $object;
            yield 'b' => $object;
        });
        $this->assertSame([['a', 1]], $this->pairs($repeatedA->diffAssocUsing(['a' => 2, 'unused' => $object], strcmp(...))), 'Values are compared only for matching keys.');
        $this->assertSame([['b', $object], ['b', $object]], $this->pairs($unmatched->diffAssocUsing(['a' => 2], strcmp(...))));
        $this->assertSame([], $this->pairs($unmatched->intersectAssocUsing(['a' => 2], strcmp(...))));
        $this->assertSame([['a', 4], ['a', 2]], $this->pairs($collection->except('b')));

        $nested = LazyCollection::make(function () {
            yield 'a' => ['b' => 1];
            yield 'a' => ['b' => 2];
            yield 'a.b' => 3;
        });
        $this->assertSame([['a', ['b' => 1]], ['a', ['b' => 2]]], $this->pairs($nested->except(['a.b'])));
        $this->assertSame([['a', []], ['a', []]], $this->pairs($nested->except(['a.b', 'a.b'])), 'A repeated key removes the path once the exact key is gone.');

        $read = false;
        $excluded = $collection->except(LazyCollection::make(function () use (&$read) {
            $read = true;

            yield 'b';
        }));
        $this->assertFalse($read, 'Lazy exclusions are read on iteration.');
        $this->assertSame([['a', 4], ['a', 2]], $this->pairs($excluded));
        $this->assertSame([['a', 1]], $this->pairs(LazyCollection::make(function () {
            yield 'a' => 1;
            yield 'a' => 1;
            yield 'b' => 2;
        })->duplicates()));
    }

    public function testGroupingKeepsItemsWithRepeatedKeys(): void
    {
        $collection = $this->repeatedKeys();

        $this->assertSame([0 => [4, 2], 1 => [3, 1]], $collection->groupBy(fn ($value) => $value % 2)->map->all()->all());
        $this->assertSame(['a' => [4, 2], 'b' => [3, 1]], $collection->groupBy(fn ($value, $key) => $key)->map->all()->all());
        $this->assertSame(['a' => [4, 2], 'b' => [3, 1]], $collection->mapToDictionary(fn ($value, $key) => [$key => $value])->all());
        $this->assertSame(['a' => [4, 2], 'b' => [3, 1]], $collection->mapToGroups(fn ($value, $key) => [$key => $value])->map->all()->all());
        $this->assertSame([['a' => 4, 'b' => 3], ['a' => 2, 'b' => 1]], $collection->split(2)->map->all()->all());

        $numeric = LazyCollection::make(function () {
            yield 0 => 'x';
            yield 0 => 'y';
        });

        $this->assertSame(['x', 'y', 'z'], $numeric->merge(['z'])->all());
        $this->assertSame(['z', 'x', 'y'], $numeric->pad(-3, 'z')->all());
        $this->assertSame([['x'], ['y']], $numeric->split(2)->map->all()->all());
        $this->assertSame(['x', 'y', 'z'], LazyCollection::make(function () {
            yield '0' => 'x';
            yield '0' => 'y';
        })->merge(['z'])->all());
    }

    public function testNestedGroupingPreservesKeysUntilTheLastCriterion(): void
    {
        $rows = LazyCollection::make(function () {
            yield '5' => ['team' => 'ops', 'role' => 'reader'];
            yield '5' => ['team' => 'ops', 'role' => 'writer'];
        });
        $role = static fn (array $row, int $key) => $row['role'] . $key;

        $this->assertSame([
            'ops' => [
                'reader5' => [5 => ['team' => 'ops', 'role' => 'reader']],
                'writer5' => [5 => ['team' => 'ops', 'role' => 'writer']],
            ],
        ], $rows->groupBy(['team', $role], preserveKeys: true)->toArray());
        $this->assertSame([5 => ['reader5', 'writer5']], $rows->mapToDictionary(
            static fn (array $row, int $key) => [$key => $role($row, $key)]
        )->all());
    }

    public function testMappedOperationsPreserveNativeCallbackCoercionWithRepeatedKeys(): void
    {
        $rows = $this->repeatedKeys(10, 7, 20, 9);

        $this->assertSame('2,1,2,1', $rows->implode(strlen(...), ','));
        $this->assertSame([['a', 2], ['b', 1]], $this->pairs($rows->duplicates(strlen(...))));
    }

    public function testExceptAppliesPathsInOrderToSharedNestedCollections(): void
    {
        $shared = new Collection(['secret' => 1]);
        $items = LazyCollection::make(function () use ($shared) {
            yield 'a' => $shared;
            yield 'a' => new Collection(['secret' => 2]);
            yield 'b' => $shared;
        });

        $this->assertSame(['b' => []], $items->except(['a.secret', 'a'])->toArray());
    }

    public function testReorderingReadsEachIteratorValueOnce(): void
    {
        $iterator = new class([1, 2]) extends ArrayIterator {
            private int $reads = 0;

            public function key(): string
            {
                return 'a';
            }

            public function current(): int
            {
                return ++$this->reads;
            }
        };

        $this->assertSame([2, 1], LazyCollection::make(fn () => $iterator)->reverse()->values()->all());
    }

    public function testPaddingCountsItemsAndPreservesRepeatedKeys(): void
    {
        $items = LazyCollection::make(static function () {
            yield 'a' => 1;
            yield 8 => 2;
            yield 'a' => 3;
        });

        $this->assertSame([['a', 1], [8, 2], ['a', 3]], $this->pairs($items->pad(-3, 0)));
        $this->assertSame([[0, 0], ['a', 1], [1, 2], ['a', 3]], $this->pairs($items->pad(-4, 0)));
        $this->assertSame([['a', 1], [8, 2], ['a', 3]], $this->pairs($items->pad(3, 0)));
        $this->assertSame([['a', 1], [0, 2], ['a', 3], [1, 0]], $this->pairs($items->pad(4, 0)));
    }

    public function testPadUsesTheItemsActuallyYieldedByAnArrayIterator(): void
    {
        $source = new ArrayIterator(['a', 'b']);
        $padded = LazyCollection::make(fn () => $source)->pad(2, 'fill')->getIterator();

        $this->assertSame('a', $padded->current());
        unset($source[1]);
        $padded->next();
        $this->assertSame('fill', $padded->current());
    }

    public function testWindowsCountAndKeepItemsWithRepeatedKeys(): void
    {
        $flags = LazyCollection::make([['active' => false], ['active' => false]])->keyBy('active');
        $this->assertSame([0], $flags->chunk(1)->first()->keys()->all());
        $this->assertSame([0, 0], $flags->sliding(2)->first()->keys()->all());

        $collection = LazyCollection::make(function () {
            foreach ([1, 2, 3, 4] as $value) {
                yield 'a' => $value;
            }
        });

        $chunks = $collection->chunk(2);
        $window = $chunks->first();

        $this->assertSame([[['a', 1], ['a', 2]], [['a', 3], ['a', 4]]], $chunks->map($this->pairs(...))->all());
        $this->assertSame([['a', 1], ['a', 2]], $this->pairs($window));
        $this->assertSame([['a', 1], ['a', 2]], $this->pairs($window), 'A window can be iterated again.');

        $owner = new stdClass;
        $owner->values = [1, 2];
        $source = LazyCollection::make(function () use ($owner) {
            foreach ($owner->values as $value) {
                yield 'a' => $value;
            }
        });
        $released = WeakReference::create($owner);
        $saved = $source->chunk(2)->first();
        unset($owner, $source);
        $this->assertNull($released->get(), 'A saved window does not keep its source alive.');
        $this->assertSame([['a', 1], ['a', 2]], $this->pairs($saved));
        $this->assertSame([[1, 2], [3, 4]], $collection->chunk(2, false)->map->all()->all());
        $this->assertSame([[['a', 1], ['a', 2]], [['a', 3], ['a', 4]]], $collection->splitIn(2)->map($this->pairs(...))->all());
        $this->assertSame([[['a', 1], ['a', 2], ['a', 3]], [['a', 2], ['a', 3], ['a', 4]]], $collection->sliding(3)->map($this->pairs(...))->all());
        $this->assertSame(
            [[['a', 1], ['b', 2], ['a', 3], ['c', 4]]],
            LazyCollection::make(function () {
                yield 'a' => 1;
                yield 'b' => 2;
                yield 'a' => 3;
                yield 'c' => 4;
            })->chunkWhile(fn ($value, $key, Collection $chunk) => $value === $chunk->last() + 1)->map($this->pairs(...))->all()
        );
    }

    public function testChunkWhileKeepsCallbackEditsAndInsertionOrder(): void
    {
        $chunk = LazyCollection::make([1, 2])->chunkWhile(function ($value, $key, Collection $chunk) {
            $chunk[0] = 10;
            $chunk[1] = 20;
            $chunk['tail'] = 30;

            return true;
        })->first();

        $this->assertSame([0 => 10, 1 => 2, 'tail' => 30], $chunk->all());
    }

    public function testChunkWhileKeepsRepeatedRowsAndHonorsDeletedKeys(): void
    {
        $source = LazyCollection::make(function () {
            yield '5' => null;
            yield '5' => 2;
            yield 'b' => 3;
            yield 'a' => 1;
            yield 'a' => 2;
            yield 'c' => 4;
            yield 'a' => 9;
        });
        $chunk = $source->chunkWhile(function ($value, $key, Collection $chunk) {
            if ($key === 'c') {
                $chunk->forget('a');
                $chunk['b'] = 30;
            }

            return true;
        })->first();

        $this->assertSame([[5, null], [5, 2], ['b', 30], ['c', 4], ['a', 9]], $this->pairs($chunk));
    }

    /**
     * Create a lazy collection yielding 4, 3, 2 and 1 under the repeating keys a, b, a, b.
     */
    protected function repeatedKeys(int ...$values): LazyCollection
    {
        $values = $values ?: [4, 3, 2, 1];

        return LazyCollection::make(function () use ($values) {
            foreach ($values as $position => $value) {
                yield ($position % 2 ? 'b' : 'a') => $value;
            }
        });
    }

    /**
     * Get every key and value pair, including pairs whose keys repeat.
     *
     * @return list<array{array-key, mixed}>
     */
    protected function pairs(iterable $items): array
    {
        $pairs = [];

        foreach ($items as $key => $value) {
            $pairs[] = [$key, $value];
        }

        return $pairs;
    }
}
