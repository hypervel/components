<?php

declare(strict_types=1);

namespace Hypervel\Tests\Log;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Log\Context\Events\ContextDehydrating;
use Hypervel\Log\Context\Events\ContextHydrated;
use Hypervel\Log\Context\Repository;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use stdClass;

use function serialize;
use function unserialize;

class ContextTest extends TestCase
{
    use VerifiesDoubles;

    protected Repository $context;

    protected Dispatcher $events;

    protected function setUp(): void
    {
        parent::setUp();

        $this->events = Double::for(Dispatcher::class)->strict();
        $this->events->allows('hasListeners')->returns(true);
        $this->context = new Repository($this->events);
    }

    // =========================================================================
    // Basic data operations
    // =========================================================================

    public function testItCanAddAndGetValues(): void
    {
        $this->context->add('string', 'hello');
        $this->context->add('int', 42);
        $this->context->add('bool', true);
        $this->context->add('null', null);
        $this->context->add('array', [1, 2, 3]);
        $object = new stdClass;
        $this->context->add('object', $object);

        $this->assertSame('hello', $this->context->get('string'));
        $this->assertSame(42, $this->context->get('int'));
        $this->assertTrue($this->context->get('bool'));
        $this->assertNull($this->context->get('null'));
        $this->assertSame([1, 2, 3], $this->context->get('array'));
        $this->assertSame($object, $this->context->get('object'));
    }

    public function testItCanAddMultipleValuesAtOnce(): void
    {
        $this->context->add(['key1' => 'val1', 'key2' => 'val2']);

        $this->assertSame('val1', $this->context->get('key1'));
        $this->assertSame('val2', $this->context->get('key2'));
    }

    public function testItPreservesNumericStringKeys(): void
    {
        $this->context->add('123', 'first');
        $this->assertSame('first', $this->context->get('123'));

        $this->context->add(['123' => 'updated', '456' => 'second']);

        $this->assertSame([123 => 'updated', 456 => 'second'], $this->context->all());
    }

    public function testItCanAddValuesWhenNotAlreadyPresent(): void
    {
        $this->context->addIf('key', 'first');
        $this->assertSame('first', $this->context->get('key'));

        $this->context->addIf('key', 'second');
        $this->assertSame('first', $this->context->get('key'));
    }

    public function testItCanCheckIfKeyExists(): void
    {
        $this->assertFalse($this->context->has('key'));
        $this->assertTrue($this->context->missing('key'));

        $this->context->add('key', 'value');

        $this->assertTrue($this->context->has('key'));
        $this->assertFalse($this->context->missing('key'));
    }

    public function testItCanCheckIfKeyExistsWithNullValue(): void
    {
        $this->context->add('key', null);

        $this->assertTrue($this->context->has('key'));
    }

    public function testItCanGetAllValues(): void
    {
        $this->context->add(['a' => 1, 'b' => 2]);

        $this->assertSame(['a' => 1, 'b' => 2], $this->context->all());
    }

    public function testItCanGetSubsetOfValues(): void
    {
        $this->context->add(['a' => 1, 'b' => 2, 'c' => 3]);

        $this->assertSame(['a' => 1, 'c' => 3], $this->context->only(['a', 'c']));
    }

    public function testItCanExcludeSubsetOfValues(): void
    {
        $this->context->add(['a' => 1, 'b' => 2, 'c' => 3]);

        $this->assertSame(['b' => 2, 'c' => 3], $this->context->except(['a']));
    }

    public function testItCanForgetAKey(): void
    {
        $this->context->add('key', 'value');
        $this->assertTrue($this->context->has('key'));

        $this->context->forget('key');
        $this->assertFalse($this->context->has('key'));
    }

    public function testItCanForgetMultipleKeys(): void
    {
        $this->context->add(['key1' => 'val1', 'key2' => 'val2', 'key3' => 'val3']);

        $this->context->forget(['key1', 'key2']);

        $this->assertFalse($this->context->has('key1'));
        $this->assertFalse($this->context->has('key2'));
        $this->assertTrue($this->context->has('key3'));
    }

    public function testItCanPullAValue(): void
    {
        $this->context->add('key', 'value');

        $this->assertSame('value', $this->context->pull('key'));
        $this->assertFalse($this->context->has('key'));
    }

    public function testItSilentlyIgnoresUnsetValues(): void
    {
        $this->assertNull($this->context->get('nonexistent'));
        $this->assertFalse($this->context->has('nonexistent'));
    }

    public function testGetReturnsDefaultForMissingKey(): void
    {
        $this->assertSame('fallback', $this->context->get('missing', 'fallback'));
    }

    public function testItIsSimpleKeyValueSystem(): void
    {
        $this->context->add('parent.child', 5);

        $this->assertNull($this->context->get('parent'));
        $this->assertSame(5, $this->context->get('parent.child'));
    }

    public function testItCanRememberAValue(): void
    {
        $callCount = 0;

        $result = $this->context->remember('key', function () use (&$callCount) {
            ++$callCount;
            return 'computed';
        });

        $this->assertSame('computed', $result);
        $this->assertSame(1, $callCount);

        $result = $this->context->remember('key', function () use (&$callCount) {
            ++$callCount;
            return 'recomputed';
        });

        $this->assertSame('computed', $result);
        $this->assertSame(1, $callCount);
    }

    public function testItCanRememberANonClosureValue(): void
    {
        $result = $this->context->remember('key', 42);
        $this->assertSame(42, $result);

        $result = $this->context->remember('key', 99);
        $this->assertSame(42, $result);
    }

    // =========================================================================
    // Stack operations
    // =========================================================================

    public function testItCanPushToList(): void
    {
        $this->context->push('breadcrumbs', 'foo');
        $this->context->push('breadcrumbs', 'bar', 'baz');

        $this->assertSame(['foo', 'bar', 'baz'], $this->context->get('breadcrumbs'));
    }

    public function testItThrowsWhenPushingToNonArray(): void
    {
        $this->context->add('key', 'string');

        $this->expectException(RuntimeException::class);
        $this->context->push('key', 'val');
    }

    public function testItThrowsWhenPushingToNonListArray(): void
    {
        $this->context->add('key', ['foo' => 'bar']);

        $this->expectException(RuntimeException::class);
        $this->context->push('key', 'val');
    }

    public function testItCanPopFromList(): void
    {
        $this->context->push('key', 'a', 'b');

        $this->assertSame('b', $this->context->pop('key'));
        $this->assertSame('a', $this->context->pop('key'));
    }

    public function testItThrowsWhenPoppingFromEmptyList(): void
    {
        $this->context->push('key', 'a');
        $this->context->pop('key');

        $this->expectException(RuntimeException::class);
        $this->context->pop('key');
    }

    public function testItThrowsWhenPoppingFromNonListArray(): void
    {
        $this->context->add('key', ['foo' => 'bar']);

        $this->expectException(RuntimeException::class);
        $this->context->pop('key');
    }

    public function testItCanCheckIfValueIsInStack(): void
    {
        $this->context->push('key', 'a', 'b', 'c');

        $this->assertTrue($this->context->stackContains('key', 'b'));
        $this->assertFalse($this->context->stackContains('key', 'z'));
    }

    public function testItCanCheckIfValueIsInStackWithClosure(): void
    {
        $this->context->push('key', 1, 2, 3);

        $this->assertTrue($this->context->stackContains('key', fn ($value) => $value === 2));
        $this->assertFalse($this->context->stackContains('key', fn ($value) => $value === 99));
    }

    // =========================================================================
    // Counter operations
    // =========================================================================

    public function testItCanIncrementACounter(): void
    {
        $this->context->increment('foo');
        $this->assertSame(1, $this->context->get('foo'));

        $this->context->increment('foo');
        $this->assertSame(2, $this->context->get('foo'));
    }

    public function testItCanIncrementWithCustomAmount(): void
    {
        $this->context->increment('foo', 5);
        $this->assertSame(5, $this->context->get('foo'));
    }

    public function testItCanDecrementACounter(): void
    {
        $this->context->increment('foo');
        $this->context->decrement('foo');
        $this->assertSame(0, $this->context->get('foo'));
    }

    public function testItCanDecrementWithCustomAmount(): void
    {
        $this->context->increment('foo', 10);
        $this->context->decrement('foo', 3);
        $this->assertSame(7, $this->context->get('foo'));
    }

    // =========================================================================
    // Hidden data operations
    // =========================================================================

    public function testItCanAddAndGetHiddenValues(): void
    {
        $this->context->addHidden('secret', 'data');

        $this->assertSame('data', $this->context->getHidden('secret'));
        $this->assertNull($this->context->get('secret'));
    }

    public function testItPreservesNumericStringHiddenKeys(): void
    {
        $this->context->addHidden('123', 'first');
        $this->assertSame('first', $this->context->getHidden('123'));

        $this->context->addHidden(['123' => 'updated', '456' => 'second']);

        $this->assertSame([123 => 'updated', 456 => 'second'], $this->context->allHidden());
    }

    public function testItCanAddHiddenValuesWhenNotAlreadyPresent(): void
    {
        $this->context->addHiddenIf('key', 'first');
        $this->assertSame('first', $this->context->getHidden('key'));

        $this->context->addHiddenIf('key', 'second');
        $this->assertSame('first', $this->context->getHidden('key'));
    }

    public function testItCanCheckIfHiddenKeyExists(): void
    {
        $this->assertFalse($this->context->hasHidden('key'));
        $this->assertTrue($this->context->missingHidden('key'));

        $this->context->addHidden('key', 'value');

        $this->assertTrue($this->context->hasHidden('key'));
        $this->assertFalse($this->context->missingHidden('key'));
    }

    public function testItCanGetAllHiddenValues(): void
    {
        $this->context->addHidden(['a' => 1, 'b' => 2]);

        $this->assertSame(['a' => 1, 'b' => 2], $this->context->allHidden());
    }

    public function testItCanGetHiddenSubset(): void
    {
        $this->context->addHidden(['a' => 1, 'b' => 2, 'c' => 3]);

        $this->assertSame(['a' => 1, 'c' => 3], $this->context->onlyHidden(['a', 'c']));
        $this->assertSame(['b' => 2, 'c' => 3], $this->context->exceptHidden(['a']));
    }

    public function testItCanForgetHiddenKey(): void
    {
        $this->context->addHidden('key', 'value');
        $this->context->forgetHidden('key');

        $this->assertFalse($this->context->hasHidden('key'));
    }

    public function testItCanPullHiddenValue(): void
    {
        $this->context->addHidden('key', 'value');

        $this->assertSame('value', $this->context->pullHidden('key'));
        $this->assertFalse($this->context->hasHidden('key'));
    }

    public function testItCanRememberHiddenValue(): void
    {
        $result = $this->context->rememberHidden('key', fn () => 'secret');
        $this->assertSame('secret', $result);

        $result = $this->context->rememberHidden('key', fn () => 'other');
        $this->assertSame('secret', $result);
    }

    public function testItCanPushAndPopHiddenStack(): void
    {
        $this->context->pushHidden('key', 'a', 'b');

        $this->assertSame('b', $this->context->popHidden('key'));
        $this->assertSame('a', $this->context->popHidden('key'));
    }

    public function testItThrowsWhenPushingToNonListHidden(): void
    {
        $this->context->addHidden('key', ['foo' => 'bar']);

        $this->expectException(RuntimeException::class);
        $this->context->pushHidden('key', 'val');
    }

    public function testItThrowsWhenPoppingFromEmptyHiddenList(): void
    {
        $this->context->pushHidden('key', 'a');
        $this->context->popHidden('key');

        $this->expectException(RuntimeException::class);
        $this->context->popHidden('key');
    }

    public function testItCanCheckHiddenStackContains(): void
    {
        $this->context->pushHidden('key', 'a', 'b', 'c');

        $this->assertTrue($this->context->hiddenStackContains('key', 'b'));
        $this->assertFalse($this->context->hiddenStackContains('key', 'z'));
    }

    public function testItCanCheckHiddenStackContainsWithClosure(): void
    {
        $this->context->pushHidden('key', 1, 2, 3);

        $this->assertTrue($this->context->hiddenStackContains('key', fn ($value) => $value === 2));
        $this->assertFalse($this->context->hiddenStackContains('key', fn ($value) => $value === 99));
    }

    public function testItCannotCheckIfHiddenValueIsInNonHiddenContextStack(): void
    {
        $this->context->pushHidden('key', 'a', 'b');

        $this->assertFalse($this->context->stackContains('key', 'a'));
    }

    public function testHiddenDataIsSeparateFromVisibleData(): void
    {
        $this->context->add('key', 'visible');
        $this->context->addHidden('key', 'hidden');

        $this->assertSame('visible', $this->context->get('key'));
        $this->assertSame('hidden', $this->context->getHidden('key'));
    }

    // =========================================================================
    // Scope
    // =========================================================================

    public function testScopeAddsTemporaryContextAndRestores(): void
    {
        $this->context->add('existing', 'original');

        $result = $this->context->scope(function () {
            $this->assertSame('scoped', $this->context->get('temp'));
            $this->assertSame('original', $this->context->get('existing'));
            return 'return-value';
        }, ['temp' => 'scoped']);

        $this->assertSame('return-value', $result);
        $this->assertFalse($this->context->has('temp'));
        $this->assertSame('original', $this->context->get('existing'));
    }

    public function testScopeRestoresOnException(): void
    {
        $this->context->add('existing', 'original');
        $expectedException = new RuntimeException('test');
        $caughtException = null;

        try {
            $this->context->scope(function () use ($expectedException): never {
                throw $expectedException;
            }, ['temp' => 'scoped']);
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertFalse($this->context->has('temp'));
        $this->assertSame('original', $this->context->get('existing'));
    }

    public function testScopeAddsHiddenContextAndRestores(): void
    {
        $this->context->addHidden('existing', 'original');

        $this->context->scope(function () {
            $this->assertSame('scoped', $this->context->getHidden('temp'));
            $this->assertSame('original', $this->context->getHidden('existing'));
        }, [], ['temp' => 'scoped']);

        $this->assertFalse($this->context->hasHidden('temp'));
        $this->assertSame('original', $this->context->getHidden('existing'));
    }

    // =========================================================================
    // Lifecycle
    // =========================================================================

    public function testIsEmptyWhenNoData(): void
    {
        $this->assertTrue($this->context->isEmpty());

        $this->context->add('key', 'value');
        $this->assertFalse($this->context->isEmpty());

        $this->context->flush();
        $this->assertTrue($this->context->isEmpty());
    }

    public function testFlushClearsAllData(): void
    {
        $this->context->add('key', 'value');
        $this->context->addHidden('secret', 'data');

        $this->context->flush();

        $this->assertSame([], $this->context->all());
        $this->assertSame([], $this->context->allHidden());
    }

    // =========================================================================
    // Serialization (dehydrate / hydrate)
    // =========================================================================

    public function testItCanSerializeAndDeserializeValues(): void
    {
        $this->context->add([
            'string' => 'hello',
            'bool' => true,
            'int' => 42,
            'float' => 3.14,
            'null' => null,
            'array' => [1, 2, 3],
            'enum' => Suit::Clubs,
            'backed_enum' => StringBackedSuit::Clubs,
        ]);

        $this->events->expects('dispatch')
            ->with(Argument::type(ContextDehydrating::class));

        $payload = $this->context->dehydrate();
        $this->assertNotNull($payload);
        $this->assertArrayHasKey('data', $payload);
        $this->assertArrayHasKey('hidden', $payload);

        // Hydrate into a fresh context
        $fresh = new Repository($this->events);
        $this->events->expects('dispatch')
            ->with(Argument::type(ContextHydrated::class));

        $fresh->hydrate($payload);

        $this->assertSame('hello', $fresh->get('string'));
        $this->assertTrue($fresh->get('bool'));
        $this->assertSame(42, $fresh->get('int'));
        $this->assertSame(3.14, $fresh->get('float'));
        $this->assertNull($fresh->get('null'));
        $this->assertSame([1, 2, 3], $fresh->get('array'));
        $this->assertSame(Suit::Clubs, $fresh->get('enum'));
        $this->assertSame(StringBackedSuit::Clubs, $fresh->get('backed_enum'));
    }

    public function testDehydrateReturnsNullWhenEmpty(): void
    {
        $this->events->allows('dispatch')->with(Argument::type(ContextDehydrating::class));

        $this->assertNull($this->context->dehydrate());
    }

    public function testDehydrateIncludesHiddenData(): void
    {
        $this->context->addHidden('secret', 'token');
        $this->events->expects('dispatch')
            ->with(Argument::type(ContextDehydrating::class));

        $payload = $this->context->dehydrate();

        $this->assertNotNull($payload);
        $this->assertArrayHasKey('hidden', $payload);
        $this->assertArrayHasKey('secret', $payload['hidden']);
    }

    public function testHydratingNullTriggersHydratedEvent(): void
    {
        $this->events->expects('dispatch')
            ->with(Argument::type(ContextHydrated::class));

        $this->context->hydrate(null);
    }

    public function testHydrateFlushesExistingDataBeforeRestoring(): void
    {
        $this->context->add('old', 'data');

        $this->events->expects('dispatch')
            ->with(Argument::type(ContextDehydrating::class));
        $this->events->expects('dispatch')
            ->with(Argument::type(ContextHydrated::class));

        $other = new Repository($this->events);
        $other->add('new', 'data');
        $payload = $other->dehydrate();

        $this->context->hydrate($payload);

        $this->assertFalse($this->context->has('old'));
        $this->assertSame('data', $this->context->get('new'));
    }

    public function testDehydratingCallbackCanModifyWithoutAffectingOriginal(): void
    {
        $this->context->add('key', 'original');

        $this->events->expects('dispatch')
            ->with(Argument::type(ContextDehydrating::class))
            ->resolves(function (ContextDehydrating $event): void {
                $event->context->add('key', 'modified');
                $event->context->add('extra', 'added');
            });

        $payload = $this->context->dehydrate();

        // Original is untouched
        $this->assertSame('original', $this->context->get('key'));
        $this->assertFalse($this->context->has('extra'));

        // Payload has the modifications
        $this->assertSame('modified', unserialize($payload['data']['key']));
        $this->assertSame('added', unserialize($payload['data']['extra']));
    }

    public function testHydratedCallbackFiresAfterHydration(): void
    {
        $callbackContext = null;

        $this->events->expects('dispatch')
            ->with(Argument::type(ContextDehydrating::class));
        $this->events->expects('dispatch')
            ->with(Argument::type(ContextHydrated::class))
            ->resolves(function (ContextHydrated $event) use (&$callbackContext): void {
                $callbackContext = $event->context;
            });

        $other = new Repository($this->events);
        $other->add('key', 'value');
        $payload = $other->dehydrate();

        $this->context->hydrate($payload);

        $this->assertNotNull($callbackContext);
        $this->assertSame('value', $callbackContext->get('key'));
    }

    // =========================================================================
    // Events
    // =========================================================================

    public function testContextDehydratingEventIsDispatched(): void
    {
        $this->context->add('key', 'value');

        $this->events->expects('dispatch')
            ->with(Argument::type(ContextDehydrating::class));

        $this->context->dehydrate();
    }

    public function testContextHydratedEventIsDispatched(): void
    {
        $this->events->expects('dispatch')
            ->with(Argument::type(ContextHydrated::class));

        $this->context->hydrate(null);
    }

    public function testContextDehydratingEventIsSkippedWhenNoListenersAreRegistered(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(ContextDehydrating::class)->returns(false);
        $events->expects('dispatch')->never();

        $context = new Repository($events);
        $context->add('key', 'value');

        $payload = $context->dehydrate();

        $this->assertNotNull($payload);
        $this->assertArrayHasKey('key', $payload['data']);
    }

    public function testContextHydratedEventIsSkippedWhenNoListenersAreRegistered(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(ContextHydrated::class)->returns(false);
        $events->expects('dispatch')->never();

        $context = new Repository($events);
        $context->hydrate([
            'data' => ['key' => serialize('value')],
        ]);

        $this->assertSame('value', $context->get('key'));
    }

    public function testHydrateReconcilerRunsBeforeContextHydratedEvent(): void
    {
        $observed = [];

        Repository::reconcileHydratedUsing(static function (Repository $context) use (&$observed): void {
            $observed[] = ['reconcile', $context->get('key')];
            $context->add('key', 'reconciled');
        });

        $this->events->expects('dispatch')
            ->with(Argument::type(ContextHydrated::class))
            ->resolves(static function (ContextHydrated $event) use (&$observed): void {
                $observed[] = ['hydrated', $event->context->get('key')];
            });

        $this->context->hydrate([
            'data' => ['key' => serialize('payload')],
        ]);

        $this->assertSame([
            ['reconcile', 'payload'],
            ['hydrated', 'reconciled'],
        ], $observed);
    }

    public function testDehydratingEventReceivesCloneNotOriginal(): void
    {
        $this->context->add('key', 'value');

        $eventContext = null;
        $this->events->expects('dispatch')
            ->with(Argument::type(ContextDehydrating::class))
            ->resolves(function (ContextDehydrating $event) use (&$eventContext): void {
                $eventContext = $event->context;
            });

        $this->context->dehydrate();

        $this->assertNotSame($this->context, $eventContext);
    }
}

enum Suit
{
    case Hearts;
    case Diamonds;
    case Clubs;
    case Spades;
}

enum StringBackedSuit: string
{
    case Hearts = 'hearts';
    case Diamonds = 'diamonds';
    case Clubs = 'clubs';
    case Spades = 'spades';
}
