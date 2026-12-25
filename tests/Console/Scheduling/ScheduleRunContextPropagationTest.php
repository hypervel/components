<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use Hypervel\Console\Commands\ScheduleRunCommand;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\Scheduling\CallbackEvent;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Concurrent;
use Hypervel\Engine\Channel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Stringable;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionMethod;
use ReflectionProperty;
use Swoole\Coroutine;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

use function base64_decode;
use function serialize;
use function unserialize;

class ScheduleRunContextPropagationTest extends TestCase
{
    use VerifiesDoubles;

    protected Dispatcher $dispatcher;

    protected ExceptionHandler $handler;

    protected ?string $outputFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatcher = Double::for(Dispatcher::class)->strict();
        $this->dispatcher->allows('hasListeners')->returns(true);
        $this->dispatcher->allows('dispatch');

        $this->handler = Double::for(ExceptionHandler::class)->strict();
    }

    /**
     * Remove captured process output.
     */
    protected function tearDown(): void
    {
        try {
            if ($this->outputFile !== null) {
                (new Filesystem)->delete($this->outputFile);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testBackgroundTaskReceivesParentContext(): void
    {
        ContextRepository::getInstance()->add('trace_id', 'parent-trace-123');

        $channel = new Channel(1);

        $event = $this->makeBackgroundEvent(function () use ($channel) {
            $channel->push(ContextRepository::getInstance()->get('trace_id'));
        });

        $this->runBackgroundEvents([$event]);

        $this->assertSame('parent-trace-123', $channel->pop(1.0));
    }

    public function testBackgroundTaskReceivesHiddenContext(): void
    {
        ContextRepository::getInstance()->addHidden('checkin_id', 'secret-id-456');

        $channel = new Channel(1);

        $event = $this->makeBackgroundEvent(function () use ($channel) {
            $channel->push(ContextRepository::getInstance()->getHidden('checkin_id'));
        });

        $this->runBackgroundEvents([$event]);

        $this->assertSame('secret-id-456', $channel->pop(1.0));
    }

    public function testBackgroundTaskContextDoesNotLeakBackToParent(): void
    {
        ContextRepository::getInstance()->add('parent_key', 'parent_value');

        $channel = new Channel(1);

        $event = $this->makeBackgroundEvent(function () use ($channel) {
            ContextRepository::getInstance()->add('parent_key', 'modified_by_child');
            ContextRepository::getInstance()->add('child_only', 'child_data');
            $channel->push(true);
        });

        $this->runBackgroundEvents([$event]);

        $channel->pop(1.0);

        $this->assertSame('parent_value', ContextRepository::getInstance()->get('parent_key'));
        $this->assertNull(ContextRepository::getInstance()->get('child_only'));
    }

    public function testBackgroundTaskDoesNotReceiveNonContextCoroutineState(): void
    {
        CoroutineContext::set('__request_specific', 'should-not-propagate');
        ContextRepository::getInstance()->add('should_propagate', 'yes');

        $channel = new Channel(2);

        $event = $this->makeBackgroundEvent(function () use ($channel) {
            $channel->push(CoroutineContext::get('__request_specific'));
            $channel->push(ContextRepository::getInstance()->get('should_propagate'));
        });

        $this->runBackgroundEvents([$event]);

        $this->assertNull($channel->pop(1.0));
        $this->assertSame('yes', $channel->pop(1.0));
    }

    public function testForegroundTaskReceivesIndependentCopyOfParentLogContext(): void
    {
        ContextRepository::getInstance()->add('parent_key', 'original');
        $childValues = [];

        $eventMutex = Double::for(EventMutex::class)->strict();
        $eventMutex->allows('create')->returns(true);
        $eventMutex->allows('forget');

        $event = new CallbackEvent($eventMutex, function () use (&$childValues) {
            $context = ContextRepository::getInstance();
            $childValues['inherited'] = $context->get('parent_key');

            $context->add('parent_key', 'modified');
            $context->add('child_only', 'child');

            $childValues['modified'] = $context->get('parent_key');
            $childValues['child_only'] = $context->get('child_only');

            return 0;
        });

        $command = $this->makeCommand();
        $this->invokeRunEvents($command, [$event]);

        $this->assertSame('original', $childValues['inherited']);
        $this->assertSame('modified', $childValues['modified']);
        $this->assertSame('child', $childValues['child_only']);
        $this->assertSame('original', ContextRepository::getInstance()->get('parent_key'));
        $this->assertNull(ContextRepository::getInstance()->get('child_only'));
    }

    public function testSystemTaskReceivesContextThroughItsEnvironment(): void
    {
        ContextRepository::getInstance()
            ->add('trace_id', 'parent-trace-123')
            ->addHidden('token', 'secret');

        $context = null;
        $event = new Event(Double::for(EventMutex::class)->strict(), 'printf %s "$__HYPERVEL_CONTEXT"', isSystem: true);
        $event->thenWithOutput(static function (Stringable $output) use (&$context): void {
            $context = (string) $output;
        });
        $this->outputFile = $event->output;

        $event->run($this->app);

        $this->assertSame(0, $event->exitCode());
        $this->assertSame([
            'data' => ['trace_id' => serialize('parent-trace-123')],
            'hidden' => ['token' => serialize('secret')],
        ], unserialize(base64_decode($context, true), ['allowed_classes' => false]));
    }

    /**
     * Create a background Event mock that executes a callback inside run().
     */
    protected function makeBackgroundEvent(callable $callback): Event
    {
        $eventMutex = Double::for(EventMutex::class)->strict();
        $eventMutex->allows('create')->returns(true);
        $eventMutex->allows('forget');

        $event = Double::for(new Event($eventMutex, 'test:context', null, false))->passthru();
        $event->expects('run')->resolves(function () use ($callback) {
            $callback();
        });
        $event->runInBackground();

        return $event;
    }

    /**
     * Run background events and wait for completion.
     */
    protected function runBackgroundEvents(array $events): void
    {
        $command = $this->makeCommand();
        $concurrent = new Concurrent(10);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);

        $this->invokeRunEvents($command, $events);

        while (! $concurrent->isEmpty()) {
            Coroutine::sleep(0.01);
        }
    }

    /**
     * Create a ScheduleRunCommand with mocked dependencies.
     */
    protected function makeCommand(): ScheduleRunCommand
    {
        $command = new ScheduleRunCommand;
        $command->setHypervel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));

        (new ReflectionProperty($command, 'schedule'))->setValue($command, Double::for(Schedule::class)->strict());
        (new ReflectionProperty($command, 'dispatcher'))->setValue($command, $this->dispatcher);
        $cache = Double::for(Cache::class)->strict();
        $cache->allows('get')
            ->with('hypervel:schedule:paused', false)
            ->returns(false);
        (new ReflectionProperty($command, 'cache'))->setValue($command, $cache);
        (new ReflectionProperty($command, 'handler'))->setValue($command, $this->handler);

        return $command;
    }

    /**
     * Invoke the protected runEvents method.
     */
    protected function invokeRunEvents(ScheduleRunCommand $command, array $events): void
    {
        $method = new ReflectionMethod($command, 'runEvents');
        $method->invoke($command, new Collection($events), CarbonImmutable::now());
    }
}
