<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Queue\ClearableQueue;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Queue\Console\ClearCommand;
use Hypervel\Queue\Console\ListenCommand;
use Hypervel\Queue\Listener;
use Hypervel\Queue\QueueManager;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class QueueCommandIdentifierTest extends TestCase
{
    use VerifiesDoubles;

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');

        $config->set('queue.default', 'redis');
        $config->set('queue.connections.redis.queue', 'default');
        $config->set('queue.connections.0.queue', 'zero-default');
    }

    /**
     * @param array<string, string> $input
     */
    #[TestWith([['connection' => '0'], '0', 'zero-default'], 'zero connection')]
    #[TestWith([['connection' => 'redis', '--queue' => '0'], 'redis', '0'], 'zero queue')]
    public function testClearCommandPreservesZeroIdentifiers(
        array $input,
        string $expectedConnection,
        string $expectedQueue,
    ): void {
        $resolvedQueue = Double::for(Queue::class, ClearableQueue::class)->strict();
        $resolvedQueue->expects('clear')->with($expectedQueue)->returns(1);

        $manager = Double::for(QueueManager::class)->strict();
        $manager->expects('connection')->with($expectedConnection)->returns($resolvedQueue);
        $this->app->instance('queue', $manager);

        $command = new ClearCommand;
        $command->setHypervel($this->app);

        $this->assertSame(0, $command->run(
            new ArrayInput($input + ['--force' => true]),
            new BufferedOutput,
        ));
    }

    #[DataProvider('queueIdentifierProvider')]
    public function testListenCommandPreservesZeroAndDefaultsEmptyIdentifiers(
        string $connection,
        string $queue,
        string $expectedConnection,
        string $expectedQueue,
    ): void {
        $this->app->make('config')->set("queue.connections.{$expectedConnection}.queue", $expectedQueue);

        $listener = Double::for(Listener::class)->strict();
        $listener->expects('setOutputHandler');

        $command = new QueueIdentifierListenCommand($this->app->make('config'), $listener);

        $this->assertSame($expectedQueue, $command->resolveQueue($connection, $queue));
    }

    /**
     * Provide queue identifiers and their resolved values.
     */
    public static function queueIdentifierProvider(): array
    {
        return [
            'zero connection' => ['0', '', '0', 'zero-default'],
            'zero queue' => ['redis', '0', 'redis', '0'],
            'empty identifiers' => ['', '', 'redis', 'default'],
        ];
    }
}

class QueueIdentifierListenCommand extends ListenCommand
{
    /**
     * Resolve the configured queue for the given command input.
     */
    public function resolveQueue(string $connection, string $queue): string
    {
        $this->input = new ArrayInput(['--queue' => $queue], $this->getDefinition());

        return $this->getQueue($connection);
    }
}
