<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh;

use Hypervel\Engine\Channel;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\Events\CommandExecuted;
use Hypervel\Ssh\Events\SessionConnected;
use Hypervel\Ssh\Events\SessionDisconnected;
use Hypervel\Ssh\Exceptions\OperationCancelledException;
use Hypervel\Tests\Integration\Ssh\Concerns\InteractsWithSshServer;
use Hypervel\Tests\Ssh\TestCase;

use function str_contains;

class AsyncOperationTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithSshServer;

    /**
     * Assert async handles and lifecycle events share one operation identity.
     */
    public function testAsyncOperationIdentityMatchesItsEvents(): void
    {
        $connected = [];
        $executed = [];
        $disconnected = [];
        $events = $this->app->make('events');
        $events->listen(SessionConnected::class, function (SessionConnected $event) use (&$connected): void {
            $connected[] = $event->operationId;
        });
        $events->listen(CommandExecuted::class, function (CommandExecuted $event) use (&$executed): void {
            $executed[] = $event->operationId;
        });
        $events->listen(SessionDisconnected::class, function (SessionDisconnected $event) use (&$disconnected): void {
            $disconnected[] = $event->operationId;
        });

        $operation = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group('integration:async-identity')
            ->operationId('integration-async-operation')
            ->runAsync('printf async-complete');

        $this->assertSame('integration-async-operation', $operation->id());
        $this->assertSame('integration:async-identity', $operation->group());
        $this->assertSame('async-complete', $operation->wait()->output());
        $this->assertSame(['integration-async-operation'], $connected);
        $this->assertSame(['integration-async-operation'], $executed);
        $this->assertSame(['integration-async-operation'], $disconnected);
    }

    /**
     * Assert local-group cancellation drains its operation without crossing groups.
     */
    public function testLocalGroupCancellationDrainsOnlyTheSelectedGroup(): void
    {
        $firstStarted = new Channel(1);
        $secondStarted = new Channel(1);
        $firstSignalled = false;
        $secondSignalled = false;
        $first = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group('integration:cancel-first')
            ->operationId('integration-cancelled-operation')
            ->runAsync(
                'printf first-started; sleep 5',
                function (StreamType $type, string $chunk) use ($firstStarted, &$firstSignalled): void {
                    if (! $firstSignalled && $type === StreamType::Stdout && str_contains($chunk, 'first-started')) {
                        $firstSignalled = true;
                        $firstStarted->push(true);
                    }
                },
            );
        $second = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group('integration:cancel-second')
            ->operationId('integration-uncancelled-operation')
            ->runAsync(
                'printf second-started; sleep 0.2; printf second-complete',
                function (StreamType $type, string $chunk) use ($secondStarted, &$secondSignalled): void {
                    if (! $secondSignalled && $type === StreamType::Stdout && str_contains($chunk, 'second-started')) {
                        $secondSignalled = true;
                        $secondStarted->push(true);
                    }
                },
            );

        $this->assertTrue($firstStarted->pop(2.0));
        $this->assertTrue($secondStarted->pop(2.0));
        $this->sshManager()->cancelLocalGroup('integration:cancel-first');

        try {
            $first->wait();
            $this->fail('Expected the selected async operation to be cancelled.');
        } catch (OperationCancelledException $exception) {
            $this->assertStringContainsString('integration-cancelled-operation', $exception->getMessage());
        }

        $this->assertSame('second-startedsecond-complete', $second->wait()->output());

        $replacement = $this->sshConnection()
            ->withoutHostKeyVerification()
            ->group('integration:cancel-first')
            ->operationId('integration-cancelled-operation')
            ->runAsync('printf replacement');

        $this->assertSame('replacement', $replacement->wait()->output());
    }
}
