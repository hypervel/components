<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Events\EventFakeTest;

use Closure;
use Exception;
use Hypervel\Contracts\Events\ShouldDispatchAfterCommit;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;
use LogicException;
use PHPUnit\Framework\ExpectationFailedException;

use function sprintf;

class EventFakeTest extends TestCase
{
    use RefreshDatabase;

    protected function afterRefreshingDatabase()
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title');
            $table->string('slug')->unique();
            $table->timestamps();
        });
    }

    protected function beforeRefreshingDatabase()
    {
        Schema::dropIfExists('posts');
    }

    public function testNonFakedEventGetsProperlyDispatched(): void
    {
        Event::fake(NonImportantEvent::class);
        Post::observe([PostObserver::class]);

        $post = new Post;
        $post->title = 'xyz';
        $post->save();

        $this->assertSame('xyz-Test', $post->slug);

        Event::assertNotDispatched(NonImportantEvent::class);
    }

    public function testNonFakedEventRunsEveryListener(): void
    {
        Event::fake(NonImportantEvent::class);
        $received = [];
        Event::listen('test', fn () => 'one');
        Event::listen('test', fn () => false);
        Event::listen('test', function () use (&$received): void {
            $received[] = 'three';
        });

        Event::dispatch('test');

        $this->assertSame(['three'], $received);
        Event::assertNothingDispatched();
    }

    public function testFakeRejectsAfterCommitBeforeEvents(): void
    {
        Event::fake();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ShouldDispatchAfterCommit');

        Event::dispatchBefore(new class implements ShouldDispatchAfterCommit {});
    }

    public function testNonFakedBeforeEventRejectsListenerResults(): void
    {
        Event::fake(NonImportantEvent::class);
        Event::listen('test', fn () => false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must return nothing');

        Event::dispatchBefore('test');
    }

    public function testFakeExceptAllowsGivenEventToBeDispatched(): void
    {
        Event::fakeExcept(NonImportantEvent::class);

        Event::dispatch(NonImportantEvent::class);

        Event::assertNotDispatched(NonImportantEvent::class);
    }

    public function testFakeExceptAllowsGivenEventsToBeDispatched(): void
    {
        Event::fakeExcept([
            NonImportantEvent::class,
            'non-fake-event',
        ]);

        Event::dispatch(NonImportantEvent::class);
        Event::dispatch('non-fake-event');

        Event::assertNotDispatched(NonImportantEvent::class);
        Event::assertNotDispatched('non-fake-event');
    }

    public function testEventsListedInExceptAreProperlyDispatched(): void
    {
        Event::fake()->except('important-event');

        $received = [];
        Event::listen('test', function () use (&$received): void {
            $received[] = 'test';
        });
        Event::listen('important-event', function () use (&$received): void {
            $received[] = 'important';
        });

        Event::dispatch('test');
        Event::dispatch('important-event');

        Event::assertDispatched('test');
        $this->assertSame(['important'], $received);
    }

    public function testAssertListening(): void
    {
        Event::fake();

        $listenersOfSameEventInRandomOrder = Arr::shuffle([
            'listener',
            'Hypervel\Tests\Integration\Events\EventFakeTest\PostAutoEventSubscriber@handle',
            PostEventSubscriber::class,
            [PostEventSubscriber::class, 'foo'],
            InvokableEventSubscriber::class,
        ]);

        foreach ($listenersOfSameEventInRandomOrder as $listener) {
            Event::listen('event', $listener);
        }

        Event::subscribe(PostEventSubscriber::class);

        Event::listen(function (NonImportantEvent $event) {
            // do something
        });

        Post::observe(new PostObserver);

        $post = new Post;
        $post->title = 'Post';
        $post->slug = 'post';
        $post->save();

        Event::assertListening('event', 'listener');
        Event::assertListening('event', PostEventSubscriber::class);
        Event::assertListening('event', PostAutoEventSubscriber::class);
        Event::assertListening('event', [PostEventSubscriber::class, 'foo']);
        Event::assertListening('post-created', [PostEventSubscriber::class, 'handlePostCreated']);
        Event::assertListening('post-deleted', [PostEventSubscriber::class, 'handlePostDeleted']);
        Event::assertListening(NonImportantEvent::class, Closure::class);
        Event::assertListening('eloquent.saving: ' . Post::class, PostObserver::class . '@saving');
        Event::assertListening('eloquent.saving: ' . Post::class, [PostObserver::class, 'saving']);
        Event::assertListening('event', InvokableEventSubscriber::class);
    }

    public function testMissingMethodsAreForwarded(): void
    {
        Event::macro('foo', fn () => 'bar');

        $this->assertSame('bar', Event::fake()->foo());
    }

    public function testShouldDispatchAfterCommitEventsAreNotDispatchedIfTransactionFails(): void
    {
        Event::fake();

        try {
            DB::transaction(function (): void {
                Event::dispatch(new ShouldDispatchAfterCommitEvent);

                throw new Exception('foo');
            });
        } catch (Exception) {
        }

        Event::assertNotDispatched(ShouldDispatchAfterCommitEvent::class);
    }

    public function testShouldDispatchAfterCommitEventsAreDispatchedIfTransactionSucceeds(): void
    {
        Event::fake();

        DB::transaction(function () {
            Event::dispatch(new ShouldDispatchAfterCommitEvent);
        });

        Event::assertDispatched(ShouldDispatchAfterCommitEvent::class);
    }

    public function testShouldDispatchAfterCommitEventsAreDispatchedIfThereIsNoTransaction(): void
    {
        Event::fake();

        Event::dispatch(new ShouldDispatchAfterCommitEvent);
        Event::assertDispatched(ShouldDispatchAfterCommitEvent::class);
    }

    public function testAssertNothingDispatchedShouldDispatchAfterCommit(): void
    {
        Event::fake();
        Event::assertNothingDispatched();

        Event::dispatch(new ShouldDispatchAfterCommitEvent);
        Event::dispatch(new ShouldDispatchAfterCommitEvent);

        try {
            Event::assertNothingDispatched();
            $this->fail();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString("2 unexpected events were dispatched:\n\n- Hypervel\\Tests\\Integration\\Events\\EventFakeTest\\ShouldDispatchAfterCommitEvent dispatched 2 times", $e->getMessage());
        }
    }
}

class Post extends Model
{
    protected ?string $table = 'posts';
}

class NonImportantEvent
{
}

class PostEventSubscriber
{
    public function handlePostCreated($event)
    {
    }

    public function handlePostDeleted($event)
    {
    }

    public function subscribe($events)
    {
        $events->listen(
            'post-created',
            [PostEventSubscriber::class, 'handlePostCreated']
        );

        $events->listen(
            'post-deleted',
            PostEventSubscriber::class . '@handlePostDeleted'
        );
    }
}

class PostAutoEventSubscriber
{
    public function handle($event)
    {
    }
}

class PostObserver
{
    public function saving(Post $post)
    {
        $post->slug = sprintf('%s-Test', $post->title);
    }
}

class InvokableEventSubscriber
{
    public function __invoke($event)
    {
    }
}

class ShouldDispatchAfterCommitEvent implements ShouldDispatchAfterCommit
{
}
