<?php

declare(strict_types=1);

namespace Hypervel\Tests\Session;

use ArrayObject;
use Hypervel\Auth\Events\PasswordConfirmed;
use Hypervel\Auth\PasswordConfirmation;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Cookie\CookieJar;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\CookieSessionHandler;
use Hypervel\Session\SessionId;
use Hypervel\Session\SessionState;
use Hypervel\Session\Store;
use Hypervel\Session\UserSessionIdentity;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Json;
use Hypervel\Support\MessageBag;
use Hypervel\Support\Str;
use Hypervel\Support\Uri;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use SessionHandlerInterface;
use UnitEnum;

use function count;
use function Hypervel\Coroutine\parallel;
use function json_decode;
use function json_encode;
use function serialize;
use function spl_object_id;
use function str_repeat;
use function strlen;
use function unserialize;
use function usleep;

class SessionStoreTest extends TestCase
{
    use VerifiesDoubles;

    public function testSessionIsLoadedFromHandler(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->with($this->getSessionId())->returns(serialize(['foo' => 'bar', 'bagged' => ['name' => 'taylor'], '123' => 'bax']));
        $session->start();

        $this->assertSame('bar', $session->get('foo'));
        $this->assertSame('bax', $session->get('123'));
        $this->assertSame('baz', $session->get('bar', 'baz'));
        $this->assertTrue($session->has('foo'));
        $this->assertTrue($session->has('123'));
        $this->assertFalse($session->has('bar'));
        $this->assertTrue($session->isStarted());

        $session->put('baz', 'boom');
        $this->assertTrue($session->has('baz'));
    }

    public function testSessionMigration(): void
    {
        $session = $this->getSession();
        $oldId = $session->getId();
        $session->getHandler()->expects('destroy')->never();
        $this->assertTrue($session->migrate());
        $this->assertNotEquals($oldId, $session->getId());

        $session = $this->getSession();
        $oldId = $session->getId();
        $session->getHandler()->expects('destroy')->with($oldId)->returns(true);
        $this->assertTrue($session->migrate(true));
        $this->assertNotEquals($oldId, $session->getId());
    }

    public function testSessionRegeneration(): void
    {
        $session = $this->getSession();
        $oldId = $session->getId();
        $session->getHandler()->expects('destroy')->never();
        $this->assertTrue($session->regenerate());
        $this->assertNotSame($oldId, $session->getId());
        $this->assertFalse(UserSessionIdentity::resolve(null, $session->getId())->isUnowned());
    }

    public function testCantSetInvalidId(): void
    {
        $session = $this->getSession();
        $this->assertTrue($session->isValidId($session->getId()));

        $session->setId(null);
        $this->assertNotNull($session->getId());
        $this->assertTrue($session->isValidId($session->getId()));

        $session->setId('wrong');
        $this->assertNotSame('wrong', $session->getId());
    }

    public function testStoresUseIndependentCoroutineState(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns(serialize([]));

        $first = new Store('first', $handler, str_repeat('a', 40));
        $first->start();
        $first->put('name', 'first');

        $second = new Store('second', $handler, str_repeat('b', 40));
        $second->put('name', 'second');

        $this->assertSame(str_repeat('a', 40), $first->getId());
        $this->assertSame(str_repeat('b', 40), $second->getId());
        $this->assertSame('first', $first->get('name'));
        $this->assertSame('second', $second->get('name'));
        $this->assertTrue($first->isStarted());
        $this->assertFalse($second->isStarted());
    }

    public function testConstructionClearsStaleObjectSpecificCoroutineState(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();

        $session = new class('name', $handler, str_repeat('b', 40)) extends Store {
            public function __construct(string $name, SessionHandlerInterface $handler, ?string $id = null)
            {
                // Model stale slots from a released Store whose object ID PHP reused.
                $suffix = (string) spl_object_id($this);

                CoroutineContext::set(
                    self::STATE_CONTEXT_KEY_PREFIX . $suffix,
                    new SessionState(true, str_repeat('a', 40), ['name' => 'stale']),
                );
                CoroutineContext::set(self::READ_ONLY_CONTEXT_KEY_PREFIX . $suffix, true);

                parent::__construct($name, $handler, $id);
            }
        };

        $this->assertSame(str_repeat('b', 40), $session->getId());
        $this->assertSame([], $session->all());
        $this->assertFalse($session->isStarted());
        $this->assertFalse($session->isReadOnly());
    }

    public function testCopiedSessionStateIsIndependentOfTheParent(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->returns(serialize([]));
        $session->start();
        $session->put('profile.name', 'Taylor');

        [$inherited] = parallel([
            static function () use ($session): array {
                $inherited = [$session->isStarted(), $session->getId(), $session->get('profile.name')];
                $session->setId(str_repeat('b', 40));
                $session->put('profile.name', 'Abigail');

                return $inherited;
            },
        ], copyContext: true);

        $this->assertSame([true, $this->getSessionId(), 'Taylor'], $inherited);
        $this->assertSame($this->getSessionId(), $session->getId());
        $this->assertSame('Taylor', $session->get('profile.name'));
    }

    public function testPullThroughAnObjectKeepsCallbackWritesInTheirOwnCoroutine(): void
    {
        $session = $this->getSession();
        $item = new class(['price' => 10]) extends ArrayObject {
            public Store $session;

            public function offsetUnset(mixed $key): void
            {
                parallel([
                    fn () => $this->session->put('cart.item', null),
                ], copyContext: true);

                $this->session->put('cart.updated', true);
                parent::offsetUnset($key);
            }
        };
        $item->session = $session;
        $session->put('cart.item', $item);

        $this->assertSame(10, $session->pull('cart.item.price'));
        $this->assertSame($item, $session->get('cart.item'));
        $this->assertTrue($session->get('cart.updated'));
    }

    public function testSessionWritesHonorCustomAttributeStorage(): void
    {
        $session = new class('name', Double::for(SessionHandlerInterface::class)->strict()) extends Store {
            public array $data = ['name' => 'Taylor'];

            protected function getAttributes(): array
            {
                return $this->data;
            }

            protected function setAttributes(array $attributes): void
            {
                $this->data = $attributes;
            }
        };

        $session->put(['profile.locale' => 'en', 'theme' => 'dark']);
        $session->forget('theme');

        $this->assertSame('Taylor', $session->pull('name'));
        $this->assertSame(['profile' => ['locale' => 'en']], $session->data);
    }

    public function testStoreLazilyCreatesAnIdInAFreshCoroutine(): void
    {
        $session = new Store('name', Double::for(SessionHandlerInterface::class)->strict(), str_repeat('a', 40));

        [$id] = parallel([
            fn (): string => $session->getId(),
        ]);

        $this->assertSame(40, strlen($id));
        $this->assertTrue($session->isValidId($id));
        $this->assertNotSame(str_repeat('a', 40), $id);
    }

    public function testInvalidSerializationFailsBeforeWritingContext(): void
    {
        $context = CoroutineContext::captureFrom();

        try {
            new Store('name', Double::for(SessionHandlerInterface::class)->strict(), serialization: 'yaml');

            $this->fail('Expected invalid session serialization to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Session serialization [yaml] is not supported. Supported: "json", "php".',
                $exception->getMessage(),
            );
        }

        $this->assertSame($context, CoroutineContext::captureFrom());
    }

    public function testSessionInvalidate(): void
    {
        $session = $this->getSession();
        $oldId = $session->getId();

        $session->put('foo', 'bar');
        $this->assertGreaterThan(0, count($session->all()));

        $session->flash('name', 'Taylor');
        $this->assertTrue($session->has('name'));

        $session->getHandler()->expects('destroy')->with($oldId)->returns(true);
        $this->assertTrue($session->invalidate());

        $this->assertFalse($session->has('name'));
        $this->assertNotSame($oldId, $session->getId());
        $this->assertCount(0, $session->all());
        $this->assertTrue(UserSessionIdentity::resolve(null, $session->getId())->isUnowned());
    }

    public function testBrandNewSessionIsProperlySaved(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->returns(serialize([]));
        $session->start();
        $session->put('foo', 'bar');
        $session->flash('baz', 'boom');
        $session->now('qux', 'norf');
        $session->getHandler()->expects('write')->with(
            $this->getSessionId(),
            serialize([
                '_token' => $session->token(),
                'foo' => 'bar',
                'baz' => 'boom',
                '_flash' => [
                    'new' => [],
                    'old' => ['baz'],
                ],
            ])
        )->returns(true);
        $session->save();

        $this->assertFalse($session->isStarted());
    }

    public function testSessionIsProperlyUpdated(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->returns(serialize([
            '_token' => Str::random(40),
            'foo' => 'bar',
            'baz' => 'boom',
            '_flash' => [
                'new' => [],
                'old' => ['baz'],
            ],
        ]));
        $session->start();

        $session->getHandler()->expects('write')->with(
            $this->getSessionId(),
            serialize([
                '_token' => $session->token(),
                'foo' => 'bar',
                '_flash' => [
                    'new' => [],
                    'old' => [],
                ],
            ])
        )->returns(true);

        $session->save();

        $this->assertFalse($session->isStarted());
    }

    public function testSessionIsReSavedWhenNothingHasChanged(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->returns(serialize([
            '_token' => Str::random(40),
            'foo' => 'bar',
            'baz' => 'boom',
            '_flash' => [
                'new' => [],
                'old' => [],
            ],
        ]));
        $session->start();

        $session->getHandler()->expects('write')->with(
            $this->getSessionId(),
            serialize([
                '_token' => $session->token(),
                'foo' => 'bar',
                'baz' => 'boom',
                '_flash' => [
                    'new' => [],
                    'old' => [],
                ],
            ])
        )->returns(true);

        $session->save();

        $this->assertFalse($session->isStarted());
    }

    public function testSessionIsReSavedWhenNothingHasChangedExceptSessionId(): void
    {
        $session = $this->getSession();
        $oldId = $session->getId();
        $token = Str::random(40);
        $session->getHandler()->expects('read')->with($oldId)->returns(serialize([
            '_token' => $token,
            'foo' => 'bar',
            'baz' => 'boom',
            '_flash' => [
                'new' => [],
                'old' => [],
            ],
        ]));
        $session->start();

        $oldId = $session->getId();
        $session->migrate();
        $newId = $session->getId();

        $this->assertNotEquals($newId, $oldId);

        $session->getHandler()->expects('write')->with(
            $newId,
            serialize([
                '_token' => $token,
                'foo' => 'bar',
                'baz' => 'boom',
                '_flash' => [
                    'new' => [],
                    'old' => [],
                ],
            ])
        )->returns(true);

        $session->save();

        $this->assertFalse($session->isStarted());
    }

    public function testFailedSaveDoesNotPublishAgedFlashDataBeforeRetry(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns(serialize([]));

        $attempts = 0;
        $payloads = [];
        $handler->expects('write')->times(2)->resolves(
            function (string $sessionId, string $data) use (&$attempts, &$payloads): bool {
                $payloads[] = unserialize($data);

                if (++$attempts === 1) {
                    throw new RuntimeException('Unable to persist the session.');
                }

                return true;
            }
        );

        $session = new Store('name', $handler, $this->getSessionId());
        $session->start();
        $session->flash('status', 'saved');

        try {
            $session->save();

            $this->fail('Expected the first session write to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to persist the session.', $exception->getMessage());
        }

        $this->assertTrue($session->isStarted());
        $this->assertSame(['status'], $session->get('_flash.new'));
        $this->assertSame([], $session->get('_flash.old'));

        $session->save();

        $this->assertFalse($session->isStarted());
        $this->assertSame([], $session->get('_flash.new'));
        $this->assertSame(['status'], $session->get('_flash.old'));
        $this->assertSame($payloads[0], $payloads[1]);
    }

    public function testReadOnlySessionIsNotSaved(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->returns(serialize([]));
        $session->getHandler()->expects('write')->never();
        $session->start();
        $session->markAsReadOnly();
        $session->flash('status', 'saved');

        $session->save();

        // The request keeps its changes, and its flash data is not aged.
        $this->assertSame('saved', $session->get('status'));
        $this->assertSame(['status'], $session->get('_flash.new'));
    }

    public function testReadOnlySessionRegenerationDoesNotDestroyTheStoredSession(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('destroy')->never();
        $session->markAsReadOnly();

        $this->assertTrue($session->regenerate(true));
        $this->assertNotSame($this->getSessionId(), $regeneratedId = $session->getId());

        $this->assertTrue($session->invalidate());
        $this->assertNotSame($regeneratedId, $session->getId());
    }

    public function testStartingTheSessionMakesItWritableAgain(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->times(2)->returns(serialize([]));
        $session->getHandler()->expects('write')->returns(true);

        $session->start();
        $session->markAsReadOnly();
        $session->save();

        $session->start();
        $this->assertFalse($session->isReadOnly());
        $session->save();
    }

    public function testReadOnlyIsIsolatedBetweenCoroutines(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->times(2)->returns(serialize([]));
        $handler->expects('write')->returns(true);
        $session = new Store('name', $handler, $this->getSessionId());

        [$readOnly, $writable] = parallel([
            function () use ($session): bool {
                $session->start();
                $session->markAsReadOnly();
                usleep(5000);
                $session->save();

                return $session->isReadOnly();
            },
            function () use ($session): bool {
                $session->start();
                usleep(5000);
                $session->save();

                return $session->isReadOnly();
            },
        ]);

        $this->assertTrue($readOnly);
        $this->assertFalse($writable);
    }

    #[TestWith(['json'])]
    #[TestWith(['php'])]
    public function testMergedInputCannotPublishCredentialsThroughObjects(string $codec): void
    {
        $handler = new ArraySessionHandler(60);
        $session = new Store('test', $handler, serialization: $codec);
        $session->start();
        $request = Request::create('/', 'POST', ['code' => 'coupon', 'signature' => 'signed']);
        $request->setHypervelSession($session);
        $address = (object) ['city' => 'London', 'plainTextToken' => 'private'];
        $request->merge(['rows' => [
            new Collection(['address' => $address, 'client_secret' => false, 'name' => Str::of('Sam')]),
            new ArrayObject(['password' => 'hidden']),
        ]]);
        $request->flash();
        $address->city = 'changed';
        $session->save();

        $next = new Store('test', $handler, $session->getId(), $codec);
        $next->start();
        $this->assertSame([
            'code' => 'coupon', 'signature' => 'signed', 'rows' => [['address' => ['city' => 'London'], 'name' => 'Sam']],
        ], $next->getOldInput());
    }

    public function testOldInputFlashing(): void
    {
        $session = $this->getSession();
        $session->put('boom', 'baz');
        $session->flashInput(['foo' => 'bar', 'bar' => 0, 'name' => null]);

        $this->assertTrue($session->hasOldInput('foo'));
        $this->assertSame('bar', $session->getOldInput('foo'));
        $this->assertEquals(0, $session->getOldInput('bar'));
        $this->assertFalse($session->hasOldInput('boom'));

        $session->ageFlashData();

        $this->assertTrue($session->hasOldInput('foo'));
        $this->assertSame('bar', $session->getOldInput('foo'));
        $this->assertEquals(0, $session->getOldInput('bar'));
        $this->assertFalse($session->hasOldInput('boom'));

        $this->assertSame('default', $session->getOldInput('input', 'default'));
        $this->assertNull($session->getOldInput('name', 'default'));
    }

    public function testDataFlashing(): void
    {
        $session = $this->getSession();
        $session->flash('foo', 'bar');
        $session->flash('bar', 0);
        $session->flash('baz');

        $this->assertTrue($session->has('foo'));
        $this->assertSame('bar', $session->get('foo'));
        $this->assertEquals(0, $session->get('bar'));
        $this->assertTrue($session->get('baz'));

        $session->ageFlashData();

        $this->assertTrue($session->has('foo'));
        $this->assertSame('bar', $session->get('foo'));
        $this->assertEquals(0, $session->get('bar'));

        $session->ageFlashData();

        $this->assertFalse($session->has('foo'));
        $this->assertNull($session->get('foo'));
    }

    public function testLiteralFlashKeysTakePrecedenceOverEmptyNestedLists(): void
    {
        $session = $this->getSession();
        $session->getHandler()->expects('read')->returns(serialize([
            'expired' => 'old',
            '_flash' => ['old' => [], 'new' => []],
            '_flash.old' => ['expired'],
            '_flash.new' => ['status'],
        ]));

        $session->start();
        $session->ageFlashData();

        $this->assertFalse($session->has('expired'));
        $this->assertSame(['status'], $session->get('_flash')['old']);
    }

    public function testDataFlashingNow(): void
    {
        $session = $this->getSession();
        $session->now('foo', 'bar');
        $session->now('bar', 0);

        $this->assertTrue($session->has('foo'));
        $this->assertSame('bar', $session->get('foo'));
        $this->assertEquals(0, $session->get('bar'));

        $session->ageFlashData();

        $this->assertFalse($session->has('foo'));
        $this->assertNull($session->get('foo'));
    }

    public function testDataMergeNewFlashes(): void
    {
        $session = $this->getSession();
        $session->flash('foo', 'bar');
        $session->put('fu', 'baz');
        $session->put('_flash.old', ['qu']);
        $this->assertContains('foo', $session->get('_flash.new'));
        $this->assertNotContains('fu', $session->get('_flash.new'));
        $session->keep(['fu', 'qu']);
        $this->assertContains('foo', $session->get('_flash.new'));
        $this->assertContains('fu', $session->get('_flash.new'));
        $this->assertContains('qu', $session->get('_flash.new'));
        $this->assertNotContains('qu', $session->get('_flash.old'));
    }

    public function testReflash(): void
    {
        $session = $this->getSession();
        $session->flash('foo', 'bar');
        $session->put('_flash.old', ['foo']);
        $session->reflash();
        $this->assertContains('foo', $session->get('_flash.new'));
        $this->assertNotContains('foo', $session->get('_flash.old'));
    }

    public function testReflashWithNow(): void
    {
        $session = $this->getSession();
        $session->now('foo', 'bar');
        $session->reflash();
        $this->assertContains('foo', $session->get('_flash.new'));
        $this->assertNotContains('foo', $session->get('_flash.old'));
    }

    public function testOnly(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');
        $session->put('qu', 'ux');
        $this->assertEquals(['foo' => 'bar', 'qu' => 'ux'], $session->all());
        $this->assertEquals(['qu' => 'ux'], $session->only(['qu']));
    }

    public function testExcept(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');
        $session->put('bar', 'baz');
        $session->put('qu', 'ux');

        $this->assertEquals(['foo' => 'bar', 'qu' => 'ux', 'bar' => 'baz'], $session->all());
        $this->assertEquals(['bar' => 'baz', 'qu' => 'ux'], $session->except(['foo']));
    }

    public function testReplace(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');
        $session->put('qu', 'ux');
        $session->replace(['foo' => 'baz']);
        $this->assertSame('baz', $session->get('foo'));
        $this->assertSame('ux', $session->get('qu'));
    }

    public function testRemove(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');
        $pulled = $session->remove('foo');
        $this->assertFalse($session->has('foo'));
        $this->assertSame('bar', $pulled);
    }

    public function testClear(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');

        $session->flush();
        $this->assertFalse($session->has('foo'));

        $session->put('foo', 'bar');

        $session->flush();
        $this->assertFalse($session->has('foo'));
    }

    public function testIncrement(): void
    {
        $session = $this->getSession();

        $session->put('foo', 5);
        $foo = $session->increment('foo');
        $this->assertEquals(6, $foo);
        $this->assertEquals(6, $session->get('foo'));

        $foo = $session->increment('foo', 4);
        $this->assertEquals(10, $foo);
        $this->assertEquals(10, $session->get('foo'));

        $session->increment('bar');
        $this->assertEquals(1, $session->get('bar'));

        $session->put('fraction', 1.5);
        $this->assertSame(2.5, $session->increment('fraction'));
        $this->assertSame(2.5, $session->get('fraction'));
    }

    public function testDecrement(): void
    {
        $session = $this->getSession();

        $session->put('foo', 5);
        $foo = $session->decrement('foo');
        $this->assertEquals(4, $foo);
        $this->assertEquals(4, $session->get('foo'));

        $foo = $session->decrement('foo', 4);
        $this->assertEquals(0, $foo);
        $this->assertEquals(0, $session->get('foo'));

        $session->decrement('bar');
        $this->assertEquals(-1, $session->get('bar'));

        $session->put('fraction', 1.5);
        $this->assertSame(0.5, $session->decrement('fraction'));
        $this->assertSame(0.5, $session->get('fraction'));
    }

    public function testHasOldInputWithoutKey(): void
    {
        $session = $this->getSession();
        $session->flash('boom', 'baz');
        $this->assertFalse($session->hasOldInput());

        $session->flashInput(['foo' => 'bar']);
        $this->assertTrue($session->hasOldInput());
    }

    public function testHandlerNeedsRequest(): void
    {
        $session = $this->getSession();
        $this->assertFalse($session->handlerNeedsRequest());
        $session->setRequestOnHandler(new Request);
        $session->getHandler()->unused();

        $handler = Double::for(new CookieSessionHandler(new CookieJar, 60, false))->strict();
        $session = new Store('test', $handler);
        $this->assertTrue($session->handlerNeedsRequest());
        $handler->expects('setRequest');
        $session->setRequestOnHandler(new Request);
    }

    public function testToken(): void
    {
        $session = $this->getSession();
        $this->assertNull($session->token());

        $session->regenerate();
        $this->assertEquals($session->token(), $session->token());
    }

    public function testRegenerateToken(): void
    {
        $session = $this->getSession();
        $token = $session->token();
        $session->regenerateToken();
        $this->assertNotEquals($token, $session->token());
        $this->assertSame(40, strlen((string) $session->token()));
    }

    public function testName(): void
    {
        $session = $this->getSession();
        $this->assertEquals($session->getName(), $this->getSessionName());
        $session->setName('foo');
        $this->assertSame('foo', $session->getName());
    }

    public function testForget(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');
        $this->assertTrue($session->has('foo'));
        $session->forget('foo');
        $this->assertFalse($session->has('foo'));

        $session->put('foo', 'bar');
        $session->put('bar', 'baz');
        $session->forget(['foo', 'bar']);
        $this->assertFalse($session->has('foo'));
        $this->assertFalse($session->has('bar'));
    }

    public function testSetPreviousUrl(): void
    {
        $session = $this->getSession();
        $session->setPreviousUrl('https://example.com/foo/bar');

        $this->assertTrue($session->has('_previous.url'));
        $this->assertSame('https://example.com/foo/bar', $session->get('_previous.url'));

        $url = $session->previousUrl();
        $this->assertSame('https://example.com/foo/bar', $url);
    }

    public function testPasswordConfirmed(): void
    {
        $session = $this->getSession();
        $this->assertFalse($session->has('auth.password_confirmed_at_web'));
        $session->passwordConfirmed('web');
        $this->assertTrue($session->has('auth.password_confirmed_at_web'));
    }

    public function testPasswordConfirmationsKeepOverlappingGuardNamesSeparate(): void
    {
        $session = $this->getSession();
        foreach (['admin', 'admin.api', 'admin%2Eapi'] as $guard) {
            $session->passwordConfirmed($guard);
        }

        foreach (['admin', 'admin.api', 'admin%2Eapi'] as $guard) {
            $this->assertIsInt($session->remove(PasswordConfirmation::sessionKey($guard)));
        }
    }

    public function testPasswordConfirmedResolvesCurrentGuardWhenNoneGiven(): void
    {
        $previousContainer = Container::getInstance();
        $container = Container::setInstance(new Container);

        try {
            $auth = Double::for(AuthFactory::class)->strict();
            $auth->expects('getDefaultDriver')->returns('admin');
            $container->instance(AuthFactory::class, $auth);

            $session = $this->getSession();
            $session->passwordConfirmed();

            $this->assertTrue($session->has('auth.password_confirmed_at_admin'));
        } finally {
            Container::setInstance($previousContainer);
        }
    }

    public function testEachPasswordConfirmationDispatchesAfterStoringItsTimestamp(): void
    {
        $previousContainer = Container::getInstance();
        $container = Container::setInstance(new Container);

        try {
            Date::setTestNow('2026-01-01 12:00:00');
            $events = new Dispatcher($container);
            $container->instance('events', $events);
            $session = $this->getSession();
            $confirmations = [];

            $events->listen(PasswordConfirmed::class, function (PasswordConfirmed $event) use ($session, &$confirmations): void {
                $this->assertSame($event->confirmedAt, $session->get(PasswordConfirmation::sessionKey($event->guard)));
                $confirmations[] = [$event->guard, $event->confirmedAt];
            });

            $session->passwordConfirmed('admin');
            $session->passwordConfirmed('admin');

            $this->assertSame([
                ['admin', Date::now()->unix()],
                ['admin', Date::now()->unix()],
            ], $confirmations);
        } finally {
            Date::setTestNow();
            Container::setInstance($previousContainer);
        }
    }

    public function testKeyPush(): void
    {
        $session = $this->getSession();
        $session->put('language', ['PHP' => ['Laravel']]);
        $session->push('language.PHP', 'Symfony');

        $this->assertEquals(['PHP' => ['Laravel', 'Symfony']], $session->get('language'));
    }

    public function testKeyPull(): void
    {
        $session = $this->getSession();
        $session->put('name', 'Taylor');

        $this->assertSame('Taylor', $session->pull('name'));
        $this->assertSame('Taylor Otwell', $session->pull('name', 'Taylor Otwell'));
        $this->assertNull($session->pull('name'));
    }

    public function testPullPreservesOtherSessionChangesMadeByTheDefaultCallback(): void
    {
        $session = $this->getSession();
        $session->put('status', 'old');

        $redirect = $session->pull('checkout.redirect', function () use ($session) {
            $session->forget('status');
            $session->put('checkout', ['redirect' => '/later', 'source' => 'fallback']);

            return '/home';
        });

        $this->assertSame('/home', $redirect);
        $this->assertSame(['checkout' => ['source' => 'fallback']], $session->all());
    }

    public function testKeyHas(): void
    {
        $session = $this->getSession();
        $session->put('first_name', 'Mehdi');
        $session->put('last_name', 'Rajabi');

        $this->assertTrue($session->has('first_name'));
        $this->assertTrue($session->has('last_name'));
        $this->assertTrue($session->has('first_name', 'last_name'));
        $this->assertTrue($session->has(['first_name', 'last_name']));

        $this->assertFalse($session->has('first_name', 'foo'));
        $this->assertFalse($session->has('foo', 'bar'));
    }

    public function testKeyHasAny(): void
    {
        $session = $this->getSession();
        $session->put('first_name', 'Mahmoud');
        $session->put('last_name', 'Ramadan');

        $this->assertTrue($session->hasAny('first_name'));
        $this->assertTrue($session->hasAny('first_name', 'last_name'));
        $this->assertTrue($session->hasAny(['first_name', 'last_name']));
        $this->assertTrue($session->hasAny(['first_name', 'middle_name']));

        $this->assertFalse($session->hasAny('middle_name'));
        $this->assertFalse($session->hasAny('foo', 'bar'));
        $this->assertFalse($session->hasAny(['foo', 'bar']));
    }

    public function testHasAnyStopsAfterTheFirstPresentKey(): void
    {
        $session = new class('name', Double::for(SessionHandlerInterface::class)->strict(), $this->getSessionId()) extends Store {
            public int $getCalls = 0;

            public function get(UnitEnum|string $key, mixed $default = null): mixed
            {
                ++$this->getCalls;

                if ($key === 'first') {
                    return 'value';
                }

                throw new RuntimeException('The second key should not be read.');
            }
        };

        $this->assertTrue($session->hasAny(['first', 'second']));
        $this->assertSame(1, $session->getCalls);
    }

    public function testKeyExists(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');
        $this->assertTrue($session->exists('foo'));
        $session->put('baz', null);
        $session->put('hulk', ['one' => true]);
        $this->assertFalse($session->has('baz'));
        $this->assertTrue($session->exists('baz'));
        $this->assertFalse($session->exists('bogus'));
        $this->assertTrue($session->exists(['foo', 'baz']));
        $this->assertFalse($session->exists(['foo', 'baz', 'bogus']));
        $this->assertTrue($session->exists(['hulk.one']));
        $this->assertFalse($session->exists(['hulk.two']));
    }

    public function testKeyMissing(): void
    {
        $session = $this->getSession();
        $session->put('foo', 'bar');
        $this->assertFalse($session->missing('foo'));
        $session->put('baz', null);
        $session->put('hulk', ['one' => true]);
        $this->assertFalse($session->has('baz'));
        $this->assertFalse($session->missing('baz'));
        $this->assertTrue($session->missing('bogus'));
        $this->assertFalse($session->missing(['foo', 'baz']));
        $this->assertTrue($session->missing(['foo', 'baz', 'bogus']));
        $this->assertFalse($session->missing(['hulk.one']));
        $this->assertTrue($session->missing(['hulk.two']));
    }

    public function testBackedEnumKeyPut(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');

        $this->assertSame('Taylor', $session->get('user'));
        $this->assertSame('Taylor', $session->get(SessionTestKey::User));
    }

    public function testBackedEnumKeyGet(): void
    {
        $session = $this->getSession();
        $session->put('user', 'Taylor');

        $this->assertSame('Taylor', $session->get(SessionTestKey::User));
        $this->assertSame('default', $session->get(SessionTestKey::Settings, 'default'));
    }

    public function testBackedEnumKeyHas(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');
        $session->put(SessionTestKey::Settings, 'dark-mode');

        $this->assertTrue($session->has(SessionTestKey::User));
        $this->assertTrue($session->has(SessionTestKey::User, SessionTestKey::Settings));
        $this->assertTrue($session->has([SessionTestKey::User, SessionTestKey::Settings]));
        $this->assertFalse($session->has(SessionTestKey::Preference));
    }

    public function testBackedEnumKeyHasAny(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');
        $session->put(SessionTestKey::Settings, 'dark-mode');

        $this->assertTrue($session->hasAny(SessionTestKey::User));
        $this->assertTrue($session->hasAny('user'));
        $this->assertTrue($session->hasAny(SessionTestKey::User, SessionTestKey::Preference, 'foo'));
        $this->assertTrue($session->hasAny([SessionTestKey::User, SessionTestKey::Preference, 'foo']));

        $this->assertFalse($session->hasAny(SessionTestKey::Preference));
        $this->assertFalse($session->hasAny('preference'));
        $this->assertFalse($session->hasAny(SessionTestKey::Preference, 'foo'));
        $this->assertFalse($session->hasAny([SessionTestKey::Preference, 'foo']));
    }

    public function testBackedEnumKeyExists(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');
        $session->put(SessionTestKey::Settings, null);

        $this->assertTrue($session->exists(SessionTestKey::User));
        $this->assertTrue($session->exists(SessionTestKey::Settings));
        $this->assertFalse($session->exists(SessionTestKey::Preference));

        $this->assertTrue($session->exists('user'));
        $this->assertFalse($session->exists('preference'));
    }

    public function testBackedEnumKeyMissing(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');
        $session->put(SessionTestKey::Settings, null);

        $this->assertFalse($session->missing(SessionTestKey::User));
        $this->assertFalse($session->missing(SessionTestKey::Settings));
        $this->assertTrue($session->missing(SessionTestKey::Preference));

        $this->assertFalse($session->missing('user'));
        $this->assertTrue($session->missing('preference'));
    }

    public function testBackedEnumKeyForget(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');
        $session->put('User', 'keep');
        $this->assertTrue($session->has('user'));

        $session->forget(SessionTestKey::User);
        $this->assertFalse($session->has('user'));
        $this->assertSame('keep', $session->get('User'));

        $session->put(SessionTestKey::User, 'Taylor');
        $session->put(SessionTestKey::Settings, 'dark-mode');
        $session->forget([SessionTestKey::User, SessionTestKey::Settings]);
        $this->assertFalse($session->has('user'));
        $this->assertFalse($session->has('settings'));
    }

    public function testBackedEnumKeyPull(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');

        $this->assertSame('Taylor', $session->pull(SessionTestKey::User));
        $this->assertNull($session->pull(SessionTestKey::User));
        $this->assertSame('default', $session->pull(SessionTestKey::User, 'default'));
    }

    public function testBackedEnumKeyRemember(): void
    {
        $session = $this->getSession();

        $result = $session->remember(SessionTestKey::User, fn () => 'Taylor');

        $this->assertSame('Taylor', $result);
        $this->assertSame('Taylor', $session->get('user'));
        $this->assertSame('Taylor', $session->remember(SessionTestKey::User, fn () => 'Otwell'));
    }

    public function testBackedEnumKeyPush(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, ['Taylor']);
        $session->push(SessionTestKey::User, 'Otwell');

        $this->assertSame(['Taylor', 'Otwell'], $session->get('user'));
    }

    public function testBackedEnumKeyIncrement(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 5);

        $this->assertSame(6, $session->increment(SessionTestKey::User));
        $this->assertSame(6, $session->get('user'));

        $this->assertSame(10, $session->increment(SessionTestKey::User, 4));
        $this->assertSame(10, $session->get('user'));
    }

    public function testBackedEnumKeyDecrement(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 5);

        $this->assertSame(4, $session->decrement(SessionTestKey::User));
        $this->assertSame(4, $session->get('user'));
    }

    public function testBackedEnumKeyRemove(): void
    {
        $session = $this->getSession();
        $session->put(SessionTestKey::User, 'Taylor');

        $this->assertSame('Taylor', $session->remove(SessionTestKey::User));
        $this->assertFalse($session->has('user'));
    }

    public function testBackedEnumKeyFlash(): void
    {
        $session = $this->getSession();
        $session->flash(SessionTestKey::User, 'Taylor');
        $this->assertTrue($session->has(SessionTestKey::User));
    }

    public function testBackedEnumKeyNow(): void
    {
        $session = $this->getSession();
        $session->now(SessionTestKey::User, 'Taylor');
        $this->assertTrue($session->has(SessionTestKey::User));
    }

    public function testRememberMethodCallsPutAndReturnsDefault(): void
    {
        $session = $this->getSession();
        $result = $session->remember('foo', function (): string {
            return 'bar';
        });
        $this->assertSame('bar', $session->get('foo'));
        $this->assertSame('bar', $result);
    }

    public function testRememberMethodReturnsPreviousValueIfItAlreadySets(): void
    {
        $session = $this->getSession();
        $session->put('key', 'foo');
        $result = $session->remember('key', function (): string {
            return 'bar';
        });
        $this->assertSame('foo', $session->get('key'));
        $this->assertSame('foo', $result);
    }

    public function testValidationErrorsCanBeSerializedAsJson(): void
    {
        $session = $this->getSession('json');
        $session->getHandler()->expects('read')->returns(json_encode([]));
        $session->start();
        $session->put('errors', $this->getErrorBag());

        $session->getHandler()->expects('write')->with(
            $this->getSessionId(),
            json_encode([
                '_token' => $session->token(),
                'errors' => [
                    'default' => [
                        'format' => '<p>:message</p>',
                        'messages' => [
                            'first_name' => [
                                'Your first name is required',
                                'Your first name must be at least 1 character',
                            ],
                        ],
                    ],
                ],
                '_flash' => [
                    'old' => [],
                    'new' => [],
                ],
            ])
        )->returns(true);
        $session->save();

        $this->assertFalse($session->isStarted());
    }

    public function testFailedJsonSaveKeepsLiveErrorBagAndFlashUntilRetry(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns(json_encode([]));

        $attempts = 0;
        $payloads = [];
        $handler->expects('write')->times(2)->resolves(
            function (string $sessionId, string $data) use (&$attempts, &$payloads): bool {
                $payloads[] = json_decode($data, true, flags: JSON_THROW_ON_ERROR);

                if (++$attempts === 1) {
                    throw new RuntimeException('Unable to persist the session.');
                }

                return true;
            }
        );

        $session = new Store('name', $handler, $this->getSessionId(), 'json');
        $session->start();
        $session->put('errors', $this->getErrorBag());
        $session->flash('status', 'saved');

        try {
            $session->save();

            $this->fail('Expected the first session write to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to persist the session.', $exception->getMessage());
        }

        $this->assertInstanceOf(ViewErrorBag::class, $session->get('errors'));
        $this->assertSame(['status'], $session->get('_flash.new'));
        $this->assertSame([], $session->get('_flash.old'));
        $this->assertTrue($session->isStarted());

        $session->save();

        $this->assertInstanceOf(ViewErrorBag::class, $session->get('errors'));
        $this->assertSame([], $session->get('_flash.new'));
        $this->assertSame(['status'], $session->get('_flash.old'));
        $this->assertFalse($session->isStarted());
        $this->assertSame($payloads[0], $payloads[1]);
    }

    public function testConsecutiveJsonSavesKeepTheLiveErrorBag(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns(json_encode([]));
        $handler->expects('write')->times(2)->returns(true);

        $session = new Store('name', $handler, $this->getSessionId(), 'json');
        $session->start();
        $session->put('errors', $this->getErrorBag());

        $session->save();
        $session->save();

        $this->assertInstanceOf(ViewErrorBag::class, $session->get('errors'));
    }

    public function testJsonSessionRoundTripsAtTheMaximumSupportedNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 1; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $storedPayload = null;
        $writer = Double::for(SessionHandlerInterface::class)->strict();
        $writer->expects('read')->returns('{}');
        $writer->expects('write')->resolves(
            function (string $sessionId, string $payload) use (&$storedPayload): bool {
                $storedPayload = $payload;

                return true;
            }
        );

        $session = new Store('name', $writer, $this->getSessionId(), 'json');
        $session->start();
        $session->put('nested', $value);
        $session->save();

        $reader = Double::for(SessionHandlerInterface::class)->strict();
        $reader->expects('read')->returns($storedPayload);

        $restored = new Store('name', $reader, $this->getSessionId(), 'json');
        $restored->start();

        $this->assertSame($value, $restored->get('nested'));
    }

    public function testJsonSessionRejectsOneLevelOverTheMaximumNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns('{}');
        $handler->expects('write')->never();

        $session = new Store('name', $handler, $this->getSessionId(), 'json');
        $session->start();
        $session->put('nested', $value);

        $this->expectException(JsonException::class);

        $session->save();
    }

    public function testStartingJsonSessionRetainsLiveErrorBagWhenStorageHasNone(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns(json_encode([]));

        $session = new Store('name', $handler, $this->getSessionId(), 'json');
        $errorBag = $this->getErrorBag();
        $session->put('errors', $errorBag);

        $session->start();

        $this->assertSame($errorBag, $session->get('errors'));
        $this->assertSame([
            'first_name' => [
                'Your first name is required',
                'Your first name must be at least 1 character',
            ],
        ], $errorBag->getBag('default')->getMessages());
    }

    public function testPersistedJsonErrorBagOverridesLiveErrorBagOnStart(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns(json_encode([
            'errors' => [
                'persisted' => [
                    'format' => ':message',
                    'messages' => [
                        'email' => ['The email address is invalid.'],
                    ],
                ],
            ],
        ]));

        $session = new Store('name', $handler, $this->getSessionId(), 'json');
        $liveErrorBag = $this->getErrorBag();
        $session->put('errors', $liveErrorBag);

        $session->start();

        $errorBag = $session->get('errors');

        $this->assertInstanceOf(ViewErrorBag::class, $errorBag);
        $this->assertNotSame($liveErrorBag, $errorBag);
        $this->assertFalse($errorBag->hasBag('default'));
        $this->assertSame(
            ['email' => ['The email address is invalid.']],
            $errorBag->getBag('persisted')->getMessages()
        );
    }

    public function testJsonEncodingFailureLeavesLiveStateUntouched(): void
    {
        $handler = Double::for(SessionHandlerInterface::class)->strict();
        $handler->expects('read')->returns(json_encode([]));
        $handler->expects('write')->never();

        $session = new Store('name', $handler, $this->getSessionId(), 'json');
        $session->start();

        $recursive = [];
        $recursive['self'] = &$recursive;
        $session->put('recursive', $recursive);

        try {
            $session->save();

            $this->fail('Expected recursive session data to fail JSON encoding.');
        } catch (JsonException) {
            $this->assertTrue($session->isStarted());
            $this->assertTrue($session->has('recursive'));
        }
    }

    public function testValidationErrorsCanBeReadAsJson(): void
    {
        $session = $this->getSession('json');
        $session->getHandler()->expects('read')->with($this->getSessionId())->returns(json_encode([
            'errors' => [
                'default' => [
                    'format' => '<p>:message</p>',
                    'messages' => [
                        'first_name' => [
                            'Your first name is required',
                            'Your first name must be at least 1 character',
                        ],
                    ],
                ],
            ],
        ]));
        $session->start();

        $errors = $session->get('errors');

        $this->assertInstanceOf(ViewErrorBag::class, $errors);
        $this->assertInstanceOf(MessageBag::class, $errors->getBags()['default']);
        $this->assertSame('<p>:message</p>', $errors->getBags()['default']->getFormat());
        $this->assertEquals(['first_name' => [
            'Your first name is required',
            'Your first name must be at least 1 character',
        ]], $errors->getBags()['default']->getMessages());
    }

    public function testInvalidUtf8DoesNotEmptyJsonSerializedSession(): void
    {
        $session = new Store('name', $handler = new ArraySessionHandler(10), $this->getSessionId(), 'json');
        $session->start();
        $session->put('login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d', 1);
        $session->put('url.intended', "https://hypervel.org/\xB1");
        $token = $session->token();
        $session->save();

        $session = new Store('name', $handler, $this->getSessionId(), 'json');
        $session->start();

        $this->assertSame(1, $session->get('login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d'));
        $this->assertSame($token, $session->token());
        $this->assertSame("https://hypervel.org/\u{FFFD}", $session->get('url.intended'));
    }

    public function testItIsMacroable(): void
    {
        $this->getSession()->macro('foo', function () {
            return 'macroable';
        });

        $this->assertSame('macroable', $this->getSession()->foo());
    }

    public function testFlushStateClearsMacros(): void
    {
        Store::macro('foo', function () {
            return 'macroable';
        });

        $this->assertTrue(Store::hasMacro('foo'));

        Store::flushState();

        $this->assertFalse(Store::hasMacro('foo'));
    }

    public function testSessionIdentifiersUseTheSharedFormat(): void
    {
        $session = $this->getSession();
        $id = $session->getId();
        $this->assertSame(SessionId::LENGTH, strlen($id));
        $this->assertTrue($session->isValidId($id));
        $this->assertTrue(SessionId::isValid($id));
        $this->assertFalse($session->isValidId(str_repeat('a', 39)));
        $this->assertFalse($session->isValidId(str_repeat('a', 41)));
        $this->assertFalse($session->isValidId(str_repeat('-', SessionId::LENGTH)));

        $generatedId = SessionId::generate();

        $this->assertSame(SessionId::LENGTH, strlen($generatedId));
        $this->assertTrue($session->isValidId($generatedId));
    }

    public function testPreviousUri(): void
    {
        $session = $this->getSession();
        $session->setPreviousUrl('https://example.com/foo');

        $uri = $session->previousUri();
        $this->assertInstanceOf(Uri::class, $uri);
        $this->assertSame('https://example.com/foo', (string) $uri);
    }

    public function testPreviousUriThrowsWhenNoPreviousUrl(): void
    {
        $session = $this->getSession();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to generate URI instance for previous URL. No previous URL detected.');

        $session->previousUri();
    }

    public function testPreviousRoute(): void
    {
        $session = $this->getSession();
        $this->assertNull($session->previousRoute());

        $session->setPreviousRoute('home.index');
        $this->assertSame('home.index', $session->previousRoute());
    }

    public function testSetPreviousRoute(): void
    {
        $session = $this->getSession();
        $session->setPreviousRoute('dashboard');
        $this->assertSame('dashboard', $session->get('_previous.route'));

        $session->setPreviousRoute(null);
        $this->assertNull($session->get('_previous.route'));
    }

    /**
     * Create a validation error bag for session serialization.
     */
    protected function getErrorBag(): ViewErrorBag
    {
        $messageBag = new MessageBag([
            'first_name' => [
                'Your first name is required',
                'Your first name must be at least 1 character',
            ],
        ]);
        $messageBag->setFormat('<p>:message</p>');

        return (new ViewErrorBag)->put('default', $messageBag);
    }

    /**
     * Create a session store using the given serialization strategy.
     */
    public function getSession(string $serialization = 'php'): Store
    {
        return new Store(
            $this->getSessionName(),
            Double::for(SessionHandlerInterface::class)->strict(),
            $this->getSessionId(),
            $serialization
        );
    }

    /**
     * Get the session ID.
     */
    protected function getSessionId(): string
    {
        return 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    }

    /**
     * Get the session name.
     */
    protected function getSessionName(): string
    {
        return 'name';
    }
}

enum SessionTestKey: string
{
    case User = 'user';
    case Settings = 'settings';
    case Preference = 'preference';
}
