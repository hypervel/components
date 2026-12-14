<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai;

use Closure;
use Generator;
use Hypervel\Ai\Ai;
use Hypervel\Ai\AnonymousAgent;
use Hypervel\Ai\Attributes\ConcurrentTools;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\CanActAsTool;
use Hypervel\Ai\Contracts\Gateway\Gateway;
use Hypervel\Ai\Contracts\Gateway\StepTextGateway;
use Hypervel\Ai\Contracts\Providers\TextProvider;
use Hypervel\Ai\Events\ToolFailed;
use Hypervel\Ai\Gateway\RunContext;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Gateway\TextGenerationLoop;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use Hypervel\Ai\Tools\AgentTool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Support\Facades\Context;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Ai\Fixtures\Tools\NamedTool;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function end;
use function iterator_to_array;
use function max;
use function str_repeat;
use function time;
use function usleep;

class ConcurrentToolsTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('deliveryModes')]
    public function testOptedInToolsAreBoundedOrderedAndUseTheCapturedContext(bool $streaming): void
    {
        CoroutineContext::set('tool-test.account', 'caller');
        Context::add('request_id', 'tool-request');
        Ai::captureContextUsing(static function (): Closure {
            $account = CoroutineContext::get('tool-test.account');

            return static function (Closure $work) use ($account): mixed {
                $previous = CoroutineContext::get('tool-test.account');
                CoroutineContext::set('tool-test.account', $account);

                try {
                    return $work();
                } finally {
                    CoroutineContext::set('tool-test.account', $previous);
                }
            };
        });
        Coroutine::afterCreated(static function (): void {
            CoroutineContext::set('tool-test.account', 'startup');
        });
        $providerGateway = Double::for(Gateway::class)->strict();
        Ai::extend('tool-test', static fn (Application $app, array $config): Provider => new class($providerGateway, $config, $app->make(Dispatcher::class)) extends Provider {});
        $accountProvider = Ai::build(['name' => 'tool-account', 'driver' => 'tool-test', 'key' => 'account-key']);
        $active = 0;
        $maximum = 0;
        $accounts = [];
        $requestIds = [];
        $resolvedProviders = [];
        $tool = Double::for(NamedTool::class)->strict();
        $tool->allows('name')->returns('tool');
        $tool->expects('handle')->times(3)->resolves(function (Request $request) use (&$active, &$maximum, &$accounts, &$requestIds, &$resolvedProviders): string {
            $this->assertSame('tool-connection', DB::getDefaultConnection());
            $maximum = max($maximum, ++$active);
            $accounts[] = CoroutineContext::get('tool-test.account');
            $requestIds[] = Context::get('request_id');
            $resolvedProviders[] = Ai::instance('tool-account');

            try {
                usleep($request->toolCallId() === 'first' ? 10000 : 5000);

                return $request->toolCallId();
            } finally {
                --$active;
            }
        });
        $calls = [new ToolCall('first', 'tool', []), new ToolCall('second', 'tool', []), new ToolCall('third', 'tool', [])];
        $provider = Double::for(TextProvider::class)->strict();
        $provider->allows('name')->returns('provider');
        $results = [];
        $gateway = $this->gateway($streaming, $calls, $results);
        $loop = new TextGenerationLoop($gateway);
        $options = new TextGenerationOptions(agent: new ConcurrentToolsTestAgent('', [], []));

        DB::usingConnection('tool-connection', static function () use ($streaming, $loop, $provider, $tool, $options): void {
            if ($streaming) {
                iterator_to_array($loop->stream('invocation', $provider, 'model', '', tools: [$tool], options: $options), false);
            } else {
                $loop->generate($provider, 'model', '', tools: [$tool], options: $options);
            }
        });

        $this->assertSame(2, $maximum);
        $this->assertSame(0, $active);
        $this->assertSame(['caller', 'caller', 'caller'], $accounts);
        $this->assertSame(['tool-request', 'tool-request', 'tool-request'], $requestIds);
        $this->assertSame([$accountProvider, $accountProvider, $accountProvider], $resolvedProviders);
        $this->assertSame(['first', 'second', 'third'], $results);
        $this->assertSame('caller', CoroutineContext::get('tool-test.account'));
    }

    /**
     * Provide both generation paths through the same tool group.
     */
    public static function deliveryModes(): array
    {
        return ['prompt' => [false], 'stream' => [true]];
    }

    public function testInvalidConcurrencyFailsClearlyThroughTheLoop(): void
    {
        $provider = Double::for(TextProvider::class)->strict();
        $provider->allows('name')->returns('provider');
        $gateway = Double::for(StepTextGateway::class)->strict();
        $gateway->expects('generateTextStep')->returns(new StepResponse('Finished', [], FinishReason::Stop, new TextUsage, new Meta));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool concurrency must be at least one.');

        (new TextGenerationLoop($gateway))->generate($provider, 'model', '', options: new TextGenerationOptions(agent: new InvalidConcurrentToolsTestAgent('', [], [])));
    }

    #[TestWith([false, false], 'rethrown tool failure')]
    #[TestWith([true, false], 'direct child cancellation')]
    #[TestWith([true, true], 'wrapped child cancellation')]
    public function testToolFailureCancelsAndJoinsTheOtherTools(bool $canceled, bool $cleanupThrows): void
    {
        $failure = $canceled ? new CanceledException : new RuntimeException('The tool failed.');
        $events = $this->app->make(Dispatcher::class);

        // An ordinary tool failure is returned to the model, so only a listener rethrowing it ends the run.
        if (! $canceled) {
            $events->listen(ToolFailed::class, fn (ToolFailed $event) => throw $event->exception);
        }

        if ($cleanupThrows) {
            $failure = new RuntimeException('Tool cleanup failed.', previous: $failure);
        }

        $active = 0;
        $resumed = false;
        $tool = Double::for(NamedTool::class)->strict();
        $tool->allows('name')->returns('tool');
        $tool->expects('handle')->times(2)->resolves(function (Request $request) use ($failure, &$active, &$resumed): string {
            ++$active;

            try {
                if ($request->toolCallId() === 'first') {
                    usleep(5000);

                    throw $failure;
                }

                usleep(1000000);
                $resumed = true;

                return 'unexpected completion';
            } finally {
                --$active;
            }
        });
        $provider = Double::for(TextProvider::class)->strict();
        $provider->allows('name')->returns('provider');
        $results = [];
        $gateway = $this->gateway(false, [new ToolCall('first', 'tool', []), new ToolCall('second', 'tool', [])], $results, completes: false);
        $caught = null;

        try {
            (new TextGenerationLoop($gateway))->generate($provider, 'model', '', tools: [$tool], options: new TextGenerationOptions(agent: new ConcurrentToolsTestAgent('', [], [])), context: new RunContext('invocation', Double::for(Agent::class)->strict(), $provider, 'model', $events));
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        if ($canceled) {
            $this->assertInstanceOf(ChildCancellationException::class, $caught);
            $this->assertSame($failure, $caught->getPrevious());
            $this->assertFalse(Coroutine::causedByCancellation($caught));
        } else {
            $this->assertSame($failure, $caught);
        }

        $this->assertSame(0, $active);
        $this->assertFalse($resumed);
    }

    public function testAbandoningLiveSubAgentOutputCancelsAndJoinsItsProducers(): void
    {
        $active = 0;
        $resumed = false;
        $waiting = new Channel(1);
        $agent = Double::for(Agent::class, CanActAsTool::class)->strict();
        $agent->allows('name')->returns('child');
        $agent->expects('stream')->times(2)->resolves(function (string $task) use (&$active, &$resumed, $waiting): StreamableAgentResponse {
            return new StreamableAgentResponse($task, function () use ($task, &$active, &$resumed, $waiting): Generator {
                ++$active;

                try {
                    yield new TextDelta($task, $task, str_repeat('x', 240), time());
                    $waiting->pop(1);
                    $resumed = true;
                } finally {
                    --$active;
                }
            });
        });
        $provider = Double::for(TextProvider::class)->strict();
        $provider->allows('name')->returns('provider');
        $results = [];
        $gateway = $this->gateway(true, [
            new ToolCall('first', 'child', ['task' => 'first']),
            new ToolCall('second', 'child', ['task' => 'second']),
        ], $results, completes: false);
        $iterator = (new TextGenerationLoop($gateway))->stream(
            'invocation',
            $provider,
            'model',
            '',
            tools: [new AgentTool($agent)],
            options: new TextGenerationOptions(agent: new ConcurrentToolsTestAgent('', [], [])),
        );
        $receivedLiveOutput = false;

        try {
            foreach ($iterator as $event) {
                if ($event instanceof ToolResultEvent && $event->preliminary) {
                    $receivedLiveOutput = true;
                    $this->assertSame(2, $active);
                    break;
                }
            }
        } finally {
            unset($iterator);
            $waiting->close();
        }

        $this->assertTrue($receivedLiveOutput);
        $this->assertSame(0, $active);
        $this->assertFalse($resumed);
    }

    #[WithConfig('app.debug', false)]
    public function testAFailingSubAgentReturnsAFailedResultWhileTheOtherToolsFinish(): void
    {
        Exceptions::fake();
        $agent = Double::for(Agent::class, CanActAsTool::class)->strict();
        $agent->allows('name')->returns('child');
        $agent->expects('stream')->times(2)->resolves(fn (string $task): StreamableAgentResponse => new StreamableAgentResponse($task, function () use ($task): Generator {
            yield new TextDelta($task, $task, $task, time());

            if ($task === 'first') {
                throw new RuntimeException('The sub-agent failed.');
            }
        }));
        $provider = Double::for(TextProvider::class)->strict();
        $provider->allows('name')->returns('provider');
        $results = [];
        $gateway = $this->gateway(true, [
            new ToolCall('first', 'child', ['task' => 'first']),
            new ToolCall('second', 'child', ['task' => 'second']),
        ], $results);

        iterator_to_array((new TextGenerationLoop($gateway))->stream(
            'invocation',
            $provider,
            'model',
            '',
            tools: [new AgentTool($agent)],
            options: new TextGenerationOptions(agent: new ConcurrentToolsTestAgent('', [], [])),
        ), false);

        $this->assertSame(['The tool call failed.', 'second'], $results);
    }

    #[DataProvider('cancellationModes')]
    public function testCancelingTheConsumerCancelsAndJoinsTheTools(bool $throwException): void
    {
        $active = 0;
        $resumed = false;
        $caught = null;
        $waiting = new Channel(1);
        $tool = Double::for(NamedTool::class)->strict();
        $tool->allows('name')->returns('tool');
        $tool->expects('handle')->times(2)->resolves(function () use ($waiting, &$active, &$resumed): string {
            ++$active;

            try {
                $waiting->pop(1);
                $resumed = true;

                return 'unexpected completion';
            } finally {
                --$active;
            }
        });
        $provider = Double::for(TextProvider::class)->strict();
        $provider->allows('name')->returns('provider');
        $results = [];
        $gateway = $this->gateway(true, [new ToolCall('first', 'tool', []), new ToolCall('second', 'tool', [])], $results, completes: false);
        $loop = new TextGenerationLoop($gateway);
        $consumer = EngineCoroutine::create(function () use ($loop, $provider, $tool, &$caught): void {
            try {
                iterator_to_array($loop->stream('invocation', $provider, 'model', '', tools: [$tool], options: new TextGenerationOptions(agent: new ConcurrentToolsTestAgent('', [], []))), false);
            } catch (CanceledException $exception) {
                $caught = $exception;
            }
        });

        try {
            $this->assertSame(2, $active);
            $this->assertTrue(EngineCoroutine::cancelById($consumer->getId(), $throwException));
            Coroutine::join([$consumer->getId()], 1);

            $this->assertInstanceOf(CanceledException::class, $caught);
            $this->assertSame(0, $active);
            $this->assertFalse($resumed);
        } finally {
            $waiting->close();

            if (Coroutine::exists($consumer->getId())) {
                EngineCoroutine::cancelById($consumer->getId(), throwException: true);
                Coroutine::join([$consumer->getId()], 1);
            }
        }
    }

    public static function cancellationModes(): array
    {
        return ['throw' => [true], 'return false' => [false]];
    }

    /**
     * Request tools, then observe their results when generation continues.
     */
    private function gateway(bool $streaming, array $calls, array &$results, bool $completes = true): StepTextGateway
    {
        $step = 0;
        $response = static function (array $messages) use ($calls, &$results, &$step): StepResponse {
            if ($step++ === 0) {
                return new StepResponse('', $calls, FinishReason::ToolCalls, new TextUsage, new Meta);
            }

            $results = end($messages)->toolResults->pluck('result')->all();

            return new StepResponse('Finished', [], FinishReason::Stop, new TextUsage, new Meta);
        };
        $gateway = Double::for(StepTextGateway::class)->strict();

        if ($streaming) {
            $gateway->expects('generateStreamStep')->times($completes ? 2 : 1)->resolves(static function (...$arguments) use ($response): Generator {
                yield from [];

                return $response($arguments[4]);
            });
        } else {
            $gateway->expects('generateTextStep')->times($completes ? 2 : 1)->resolves(static fn (...$arguments): StepResponse => $response($arguments[3]));
        }

        return $gateway;
    }
}

#[ConcurrentTools(max: 2)]
class ConcurrentToolsTestAgent extends AnonymousAgent
{
}

#[ConcurrentTools(max: 0)]
class InvalidConcurrentToolsTestAgent extends AnonymousAgent
{
}
