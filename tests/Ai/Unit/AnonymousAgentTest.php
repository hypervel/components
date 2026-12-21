<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Unit;

use Generator;
use Hypervel\Ai\AnonymousAgent;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\StructuredAnonymousAgent;
use Hypervel\Tests\Ai\Fixtures\Tools\NamedTool;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function serialize;
use function unserialize;

class AnonymousAgentTest extends TestCase
{
    #[DataProvider('agentClasses')]
    public function testGeneratorInputsCanBeReusedAndSerialized(string $class): void
    {
        $message = new UserMessage('Earlier question');
        $followUp = new UserMessage('Follow-up');
        $tool = new NamedTool;
        $agent = new $class(
            'Be helpful',
            (static function () use ($message, $followUp): Generator {
                yield 'user' => $message;
                yield 'user' => $followUp;
            })(),
            (static fn (): Generator => yield $tool)(),
        );

        for ($iteration = 0; $iteration < 2; ++$iteration) {
            $this->assertSame([$message, $followUp], [...$agent->messages()]);
            $this->assertSame([$tool], [...$agent->tools()]);
        }

        $restored = unserialize(serialize($agent));
        $this->assertEquals([$message, $followUp], [...$restored->messages()]);
        $this->assertEquals([$tool], [...$restored->tools()]);
    }

    /**
     * Provide both anonymous-agent constructor paths.
     */
    public static function agentClasses(): array
    {
        return [[AnonymousAgent::class], [StructuredAnonymousAgent::class]];
    }
}
