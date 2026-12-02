<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseConcernsPreventsCircularRecursionTest;

use Hypervel\Database\Eloquent\Concerns\PreventsCircularRecursion;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tests\TestCase;
use UnexpectedValueException;

class DatabaseConcernsPreventsCircularRecursionTest extends TestCase
{
    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        RecursiveMethodStub::$globalStack = 0;
    }

    public function testRecursiveCallsArePreventedWithoutPreventingSubsequentCalls(): void
    {
        $instance = new RecursiveMethodStub;

        $this->assertEquals(0, RecursiveMethodStub::$globalStack);
        $this->assertEquals(0, $instance->instanceStack);

        $this->assertEquals(0, $instance->callStack());
        $this->assertEquals(1, RecursiveMethodStub::$globalStack);
        $this->assertEquals(1, $instance->instanceStack);

        $this->assertEquals(1, $instance->callStack());
        $this->assertEquals(2, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
    }

    public function testRecursiveDefaultCallbackIsCalledOnlyOnRecursion(): void
    {
        $instance = new RecursiveMethodStub;

        $this->assertEquals(0, RecursiveMethodStub::$globalStack);
        $this->assertEquals(0, $instance->instanceStack);
        $this->assertEquals(0, $instance->defaultStack);

        $this->assertEquals(['instance' => 1, 'default' => 0], $instance->callCallableDefaultStack());
        $this->assertEquals(1, RecursiveMethodStub::$globalStack);
        $this->assertEquals(1, $instance->instanceStack);
        $this->assertEquals(1, $instance->defaultStack);

        $this->assertEquals(['instance' => 2, 'default' => 1], $instance->callCallableDefaultStack());
        $this->assertEquals(2, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
        $this->assertEquals(2, $instance->defaultStack);
    }

    public function testRecursiveDefaultCallbackIsCalledOnlyOncePerCallStack(): void
    {
        $instance = new RecursiveMethodStub;

        $this->assertEquals(0, RecursiveMethodStub::$globalStack);
        $this->assertEquals(0, $instance->instanceStack);
        $this->assertEquals(0, $instance->defaultStack);

        $this->assertEquals(
            [
                ['instance' => 1, 'default' => 0],
                ['instance' => 1, 'default' => 0],
                ['instance' => 1, 'default' => 0],
            ],
            $instance->callCallableDefaultStackRepeatedly(),
        );
        $this->assertEquals(1, RecursiveMethodStub::$globalStack);
        $this->assertEquals(1, $instance->instanceStack);
        $this->assertEquals(1, $instance->defaultStack);

        $this->assertEquals(
            [
                ['instance' => 2, 'default' => 1],
                ['instance' => 2, 'default' => 1],
                ['instance' => 2, 'default' => 1],
            ],
            $instance->callCallableDefaultStackRepeatedly(),
        );
        $this->assertEquals(2, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
        $this->assertEquals(2, $instance->defaultStack);
    }

    public function testRecursiveCallsAreLimitedToIndividualInstances(): void
    {
        $instance = new RecursiveMethodStub;
        $other = $instance->other;

        $this->assertEquals(0, RecursiveMethodStub::$globalStack);
        $this->assertEquals(0, $instance->instanceStack);
        $this->assertEquals(0, $other->instanceStack);

        $instance->callStack();
        $this->assertEquals(1, RecursiveMethodStub::$globalStack);
        $this->assertEquals(1, $instance->instanceStack);
        $this->assertEquals(0, $other->instanceStack);

        $instance->callStack();
        $this->assertEquals(2, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
        $this->assertEquals(0, $other->instanceStack);

        $other->callStack();
        $this->assertEquals(3, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
        $this->assertEquals(1, $other->instanceStack);

        $other->callStack();
        $this->assertEquals(4, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
        $this->assertEquals(2, $other->instanceStack);
    }

    public function testRecursiveCallsToCircularReferenceCallsOtherInstanceOnce(): void
    {
        $instance = new RecursiveMethodStub;
        $other = $instance->other;

        $this->assertEquals(0, RecursiveMethodStub::$globalStack);
        $this->assertEquals(0, $instance->instanceStack);
        $this->assertEquals(0, $other->instanceStack);

        $instance->callOtherStack();
        $this->assertEquals(2, RecursiveMethodStub::$globalStack);
        $this->assertEquals(1, $instance->instanceStack);
        $this->assertEquals(1, $other->instanceStack);

        $instance->callOtherStack();
        $this->assertEquals(4, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
        $this->assertEquals(2, $other->instanceStack);

        $other->callOtherStack();
        $this->assertEquals(6, RecursiveMethodStub::$globalStack);
        $this->assertEquals(3, $other->instanceStack);
        $this->assertEquals(3, $instance->instanceStack);

        $other->callOtherStack();
        $this->assertEquals(8, RecursiveMethodStub::$globalStack);
        $this->assertEquals(4, $other->instanceStack);
        $this->assertEquals(4, $instance->instanceStack);
    }

    public function testRecursiveCallsToCircularLinkedListCallsEachInstanceOnce(): void
    {
        $instance = new RecursiveMethodStub;
        $second = $instance->other;
        $third = new RecursiveMethodStub($second);
        $instance->other = $third;

        $this->assertEquals(0, RecursiveMethodStub::$globalStack);
        $this->assertEquals(0, $instance->instanceStack);
        $this->assertEquals(0, $second->instanceStack);
        $this->assertEquals(0, $third->instanceStack);

        $instance->callOtherStack();
        $this->assertEquals(3, RecursiveMethodStub::$globalStack);
        $this->assertEquals(1, $instance->instanceStack);
        $this->assertEquals(1, $second->instanceStack);
        $this->assertEquals(1, $third->instanceStack);

        $second->callOtherStack();
        $this->assertEquals(6, RecursiveMethodStub::$globalStack);
        $this->assertEquals(2, $instance->instanceStack);
        $this->assertEquals(2, $second->instanceStack);
        $this->assertEquals(2, $third->instanceStack);

        $third->callOtherStack();
        $this->assertEquals(9, RecursiveMethodStub::$globalStack);
        $this->assertEquals(3, $instance->instanceStack);
        $this->assertEquals(3, $second->instanceStack);
        $this->assertEquals(3, $third->instanceStack);
    }

    public function testModelSerializationClearsItsGuardAfterAnException(): void
    {
        $model = new class extends Model {
            public bool $throw = true;

            public function relationsToArray(): array
            {
                if ($this->throw) {
                    throw new UnexpectedValueException('relation failed');
                }

                return parent::relationsToArray();
            }
        };

        $model->setRawAttributes(['id' => 123]);
        $model->setRelation('self', $model);

        try {
            $model->toArray();
            $this->fail('Expected the relation to throw.');
        } catch (UnexpectedValueException $exception) {
            $this->assertSame('relation failed', $exception->getMessage());
        }

        $model->throw = false;
        $this->assertSame(['id' => 123, 'self' => ['id' => 123]], $model->toArray());
    }

    public function testModelSerializationRetainsCustomRecursionGuards(): void
    {
        $model = new class extends Model {
            protected function withoutRecursion(callable $callback, mixed $default = null): mixed
            {
                return ['custom' => $callback()];
            }
        };

        $model->setRawAttributes(['id' => 123]);
        $this->assertSame(['custom' => ['id' => 123]], $model->toArray());
    }

    public function testModelSerializationRetainsCustomRecursionStackStorage(): void
    {
        $model = new class extends Model {
            public int $writes = 0;

            protected static function setRecursiveCallValue(object $object, string $hash, mixed $value): mixed
            {
                ++$object->writes;

                return parent::setRecursiveCallValue($object, $hash, $value);
            }
        };

        $model->setRawAttributes(['id' => 123]);
        $model->setRelation('again', $model);
        $this->assertSame(['id' => 123, 'again' => ['id' => 123]], $model->toArray());
        $this->assertSame(2, $model->writes);
    }

    public function testModelSerializationKeepsAnotherGuardsResolvedDefault(): void
    {
        $model = new class extends Model {
            public int $defaults = 0;

            protected array $appends = ['walked'];

            public function walk(): mixed
            {
                return $this->withoutRecursion(
                    fn () => [$this->toArray(), $this->walk(), $this->walk()],
                    fn () => ++$this->defaults,
                );
            }

            public function getWalkedAttribute(): mixed
            {
                return $this->walk();
            }
        };

        $this->assertSame([['walked' => 1], 1, 1], $model->walk());
    }

    public function testEvaluatedCodeRunsWithoutARecursionCacheEntry(): void
    {
        // Mocking libraries call this from generated code, which has no stable source location for a recursion key.
        $callback = eval('return fn () => $this->withoutRecursion(fn () => 123);');

        $this->assertSame(123, $callback->call(new RecursiveMethodStub));
    }
}

class RecursiveMethodStub
{
    use PreventsCircularRecursion;

    /**
     * Create a circularly linked fixture.
     */
    public function __construct(
        public ?RecursiveMethodStub $other = null,
    ) {
        $this->other ??= new RecursiveMethodStub($this);
    }

    public static int $globalStack = 0;

    public int $instanceStack = 0;

    public int $defaultStack = 0;

    /**
     * Reenter the method with a scalar default.
     */
    public function callStack(): int
    {
        return $this->withoutRecursion(
            function (): int {
                ++static::$globalStack;
                ++$this->instanceStack;

                return $this->callStack();
            },
            $this->instanceStack,
        );
    }

    /**
     * Reenter the method with a callable default.
     */
    public function callCallableDefaultStack(): array
    {
        return $this->withoutRecursion(
            function (): array {
                ++static::$globalStack;
                ++$this->instanceStack;

                return $this->callCallableDefaultStack();
            },
            fn (): array => [
                'instance' => $this->instanceStack,
                'default' => $this->defaultStack++,
            ],
        );
    }

    /**
     * Reenter the method repeatedly within one call stack.
     */
    public function callCallableDefaultStackRepeatedly(): array
    {
        return $this->withoutRecursion(
            function (): array {
                ++static::$globalStack;
                ++$this->instanceStack;

                return [
                    $this->callCallableDefaultStackRepeatedly(),
                    $this->callCallableDefaultStackRepeatedly(),
                    $this->callCallableDefaultStackRepeatedly(),
                ];
            },
            fn (): array => [
                'instance' => $this->instanceStack,
                'default' => $this->defaultStack++,
            ],
        );
    }

    /**
     * Reenter the method through the linked fixture.
     */
    public function callOtherStack(): int
    {
        return $this->withoutRecursion(
            function (): int {
                $this->other->callStack();

                return $this->other->callOtherStack();
            },
            $this->instanceStack,
        );
    }
}
