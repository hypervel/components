<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Note;
use Hypervel\Prompts\Output\BufferedConsoleOutput;
use Hypervel\Prompts\Prompt;
use Hypervel\Tests\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function Hypervel\Prompts\intro;
use function Hypervel\Prompts\note;
use function mb_strwidth;

class NoteTest extends TestCase
{
    public function testRendersNote(): void
    {
        Prompt::fake();

        note('Hello, World!');

        Prompt::assertOutputContains('Hello, World!');
    }

    public function testUndecoratedNotePreservesEscapedTagsAndDropsStyles(): void
    {
        Prompt::fake();
        Prompt::setOutput(new BufferedConsoleOutput(decorated: false));

        note(OutputFormatter::escape('<info>Literal</info>') . ' <info>Styled</info>');

        $this->assertSame("\n <info>Literal</info> Styled\n\n", Prompt::content());
    }

    public function testDecoratedNoteKeepsColorsAndLinksButNoOtherTerminalControls(): void
    {
        Prompt::fake();
        $link = "\e]8;;https://hypervel.org\e\\Docs\e]8;;\e\\";

        note("\e[31mRed\e[0m \e]52;c;c2VjcmV0\x07\e[2J\u{9B}2J\rdone {$link}");

        $content = Prompt::content();
        $this->assertStringContainsString("\e[31mRed\e[0m 2Jdone {$link}", $content);
        $this->assertStringNotContainsString("\e]52", $content);
    }

    public function testCanFallBack(): void
    {
        Prompt::fallbackWhen(true);
        $invoked = false;

        Note::fallbackUsing(function (Note $note) use (&$invoked): bool {
            $invoked = true;
            $this->assertSame('Hello, World!', $note->message);

            return true;
        });

        $result = (new Note('Hello, World!'))->display();

        $this->assertNull($result);
        $this->assertTrue($invoked);
    }

    public function testPadsIntroLinesToTheWidestDisplayedLine(): void
    {
        Prompt::fake();

        intro("Deploying\n日本語\n\e[1mBold\e[0m");

        $widths = array_map(
            fn (string $line): int => mb_strwidth($line),
            array_values(array_filter(explode(PHP_EOL, Prompt::strippedContent()))),
        );

        $this->assertSame([12, 12, 12], $widths);
    }
}
