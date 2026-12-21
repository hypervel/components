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
        $messages = [new UserMessage('Earlier question'), new UserMessage('Follow-up')];
        $tools = [new NamedTool('search'), new NamedTool('summarize')];
        $grouped = static function (array $items): Generator {
            foreach ($items as $item) {
                yield 'group' => $item;
            }
        };
        $agent = new $class(
            'Be helpful',
            $grouped($messages),
            $grouped($tools),
        );

        for ($iteration = 0; $iteration < 2; ++$iteration) {
            $this->assertSame($messages, [...$agent->messages()]);
            $this->assertSame($tools, [...$agent->tools()]);
        }

        $restored = unserialize(serialize($agent));
        $this->assertEquals($messages, [...$restored->messages()]);
        $this->assertEquals($tools, [...$restored->tools()]);
    }

    /**
     * Provide both anonymous-agent constructor paths.
     */
    public static function agentClasses(): array
    {
        return [[AnonymousAgent::class], [StructuredAnonymousAgent::class]];
    }
}
