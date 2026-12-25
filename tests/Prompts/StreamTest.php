<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Output\BufferedConsoleOutput;
use Hypervel\Prompts\Prompt;
use Hypervel\Prompts\Stream;
use Hypervel\Prompts\Support\Utils;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use WeakReference;

use function count;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function Hypervel\Prompts\stream;
use function implode;
use function str_repeat;

class StreamTest extends TestCase
{
    public function testDecoratedStreamKeepsMarkupLiteralAndAnsiStylesAligned(): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('cols')->andReturn(120); // @phpstan-ignore-line
        $stream = new Stream;

        try {
            $stream->append("\e[31m<info>Literal</info>\e[0m \\<fg=black;bg=black>Hidden");
        } finally {
            $stream->close();
        }

        $this->assertSame(
            '<info>Literal</info> \<fg=black;bg=black>Hidden',
            Utils::stripTerminalControls(implode('', $stream->lines())),
        );
        $this->assertStringContainsString("\e[31m<info>Literal</info>\e[0m", Prompt::content());
        $this->assertStringContainsString('\<fg=black;bg=black>Hidden', Prompt::content());
        $this->assertStringNotContainsString("\e[30;40m", Prompt::content());
    }

    public function testUndecoratedStreamWritesExactChunksWithoutTerminalWork(): void
    {
        Prompt::fake();
        Prompt::setOutput(new BufferedConsoleOutput(decorated: false));
        Prompt::terminal()->shouldNotReceive('cols'); // @phpstan-ignore-line
        Prompt::terminal()->shouldNotReceive('supportsTrueColor'); // @phpstan-ignore-line
        $stream = new Stream;

        $stream->append('Hello, ');
        $stream->append("World!\nDone.");
        $stream->append(' <info>literal</info> and <fg=red>tagged</>');
        $expected = "Hello, World!\nDone. <info>literal</info> and <fg=red>tagged</>";

        $this->assertSame($expected, Prompt::content());
        $this->assertSame($expected, $stream->value());
        $this->assertSame(['Hello, World!', 'Done. <info>literal</info> and <fg=red>tagged</>'], $stream->lines());

        $stream->close();
        $content = Prompt::content();
        unset($stream);

        $this->assertSame($content, Prompt::content());
        $this->assertStringNotContainsString("\e", Prompt::content());
    }

    public function testDecoratedStreamOutsideATerminalWritesExactChunks(): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('isOutputTty')->andReturn(false);
        $stream = new Stream;

        $stream->append('Hello, ');
        $stream->append("World!\nDone.");
        $stream->close();

        $this->assertSame("Hello, World!\nDone.", Prompt::content());
    }

    #[TestWith([true, "\e[31mRed\e[0m done"])]
    #[TestWith([false, 'Red done'])]
    public function testDirectStreamDoesNotCarryTerminalControls(bool $decorated, string $expected): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('isOutputTty')->andReturn(false);
        Prompt::setOutput(new BufferedConsoleOutput(decorated: $decorated));
        $chunk = "\e[31mRed\e[0m \e]52;c;c2VjcmV0\x07\rdone";
        $stream = new Stream;

        $stream->append($chunk);
        $stream->close();

        $this->assertSame($expected, Prompt::content());
        $this->assertSame($chunk, $stream->value());
    }

    public function testCloseRestoresCursorBeforeRetainedStreamIsDestroyed(): void
    {
        Prompt::fake();
        $stream = new Stream;

        $stream->append('Hello');
        $stream->close();

        $this->assertFalse(
            (new ReflectionProperty(Prompt::class, 'cursorHidden'))->getValue(),
        );

        $content = Prompt::content();
        unset($stream);

        $this->assertSame($content, Prompt::content());
    }

    #[DataProvider('trueColorProvider')]
    public function testAbandonedDecoratedStreamRestoresCursorImmediately(bool $supportsTrueColor): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('supportsTrueColor')->once()->andReturn($supportsTrueColor); // @phpstan-ignore-line

        if ($supportsTrueColor) {
            Prompt::terminal()->shouldReceive('foregroundColor')->once()->andReturn([204, 204, 204]); // @phpstan-ignore-line
            Prompt::terminal()->shouldReceive('backgroundColor')->once()->andReturn([0, 0, 0]); // @phpstan-ignore-line
        }

        $garbageCollectionEnabled = gc_enabled();
        gc_disable();

        try {
            $stream = new Stream;
            $reference = WeakReference::create($stream);

            $this->assertTrue(
                (new ReflectionProperty(Prompt::class, 'cursorHidden'))->getValue(),
            );

            unset($stream);

            $this->assertNull($reference->get());
            $this->assertFalse(
                (new ReflectionProperty(Prompt::class, 'cursorHidden'))->getValue(),
            );
        } finally {
            if ($garbageCollectionEnabled) {
                gc_enable();
            }
        }
    }

    /**
     * Provide terminal true-color support modes.
     *
     * @return iterable<string, array{bool}>
     */
    public static function trueColorProvider(): iterable
    {
        yield 'fallback colors' => [false];
        yield 'true colors' => [true];
    }

    public function testColorProbeFailureDoesNotAcquireCursorOwnership(): void
    {
        Prompt::fake();
        $failure = new RuntimeException('unable to query terminal colors');

        Prompt::terminal()->shouldReceive('supportsTrueColor')->once()->andReturnTrue(); // @phpstan-ignore-line
        Prompt::terminal()->shouldReceive('foregroundColor')->once()->andThrow($failure); // @phpstan-ignore-line

        try {
            new Stream;

            $this->fail('Expected stream construction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertStringNotContainsString("\e[?25l", Prompt::content());
        $this->assertFalse(
            (new ReflectionProperty(Prompt::class, 'cursorHidden'))->getValue(),
        );
    }

    public function testRendersAppendedText(): void
    {
        Prompt::fake();

        $stream = stream();
        $stream->append('Hello, ');
        $stream->append('World!');
        $stream->close();

        Prompt::assertOutputContains('Hello, ');
        Prompt::assertOutputContains('World!');
    }

    public function testReturnsFullMessageAsValue(): void
    {
        Prompt::fake();

        $stream = stream();
        $stream->append('Hello, ');
        $stream->append('World!');
        $stream->close();

        $this->assertSame('Hello, World!', $stream->value());
    }

    public function testAccumulatesMessageProperty(): void
    {
        Prompt::fake();

        $stream = stream();
        $stream->append('foo');
        $stream->append('bar');
        $stream->append('baz');

        // After enough appends exceed fading colors count, earlier messages move to $message
        $stream->close();

        $this->assertSame('foobarbaz', $stream->value());
    }

    public function testThrowsWhenPromptCalled(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Stream cannot be prompted');

        Prompt::fake();

        $stream = new Stream;
        $stream->prompt();
    }

    public function testReturnsLinesFromStream(): void
    {
        Prompt::fake();

        $stream = stream();
        $stream->append('Hello');

        $lines = $stream->lines();

        $this->assertIsArray($lines);
        $this->assertGreaterThanOrEqual(1, count($lines));
    }

    public function testWrapsLongLines(): void
    {
        Prompt::fake();

        $stream = stream();

        // Append a very long string that should wrap
        $longText = str_repeat('word ', 100);
        $stream->append($longText);
        $stream->close();

        $lines = $stream->lines();

        $this->assertGreaterThan(1, count($lines));
    }

    public function testHandlesNewlinesInAppendedText(): void
    {
        Prompt::fake();

        $stream = stream();
        $stream->append("Line 1\nLine 2\nLine 3");
        $stream->close();

        $this->assertSame("Line 1\nLine 2\nLine 3", $stream->value());

        $lines = $stream->lines();

        $this->assertGreaterThanOrEqual(3, count($lines));
    }

    public function testHandlesEmptyAppends(): void
    {
        Prompt::fake();

        $stream = stream();
        $stream->append('');
        $stream->append('Hello');
        $stream->append('');
        $stream->close();

        $this->assertSame('Hello', $stream->value());
    }

    public function testCanBeCreatedViaHelperFunction(): void
    {
        Prompt::fake();

        $stream = stream();

        $this->assertInstanceOf(Stream::class, $stream);
    }
}
