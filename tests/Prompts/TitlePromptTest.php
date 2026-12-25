<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Prompt;
use Hypervel\Tests\TestCase;

use function Hypervel\Prompts\title;

class TitlePromptTest extends TestCase
{
    public function testUpdatesTheTitle(): void
    {
        Prompt::fake();

        title('Hello, World!');

        Prompt::assertOutputContains("\033]0;Hello, World!\007");
    }

    public function testControlCharactersInTheTitleCannotEndItsSequence(): void
    {
        Prompt::fake();

        title("Deploy\x07\e]52;c;c2VjcmV0\x07 \u{9B}2J\tdone\n");

        $this->assertSame("\033]0;Deploy 2Jdone\007", Prompt::content());
    }

    public function testDoesNotUpdateTheTitleWhenOutputIsNotATerminal(): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('isOutputTty')->andReturn(false);

        title('Hello, World!');

        $this->assertSame('', Prompt::content());
    }
}
