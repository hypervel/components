<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Exception;
use Hypervel\Prompts\Exceptions\NonInteractiveValidationException;
use Hypervel\Prompts\Key;
use Hypervel\Prompts\Prompt;
use Hypervel\Prompts\Support\Result;
use Hypervel\Prompts\TextPrompt;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;

use function Hypervel\Prompts\text;
use function strlen;
use function strrpos;
use function substr;
use function trim;

class TextPromptTest extends TestCase
{
    public function testReturnsTheInput(): void
    {
        Prompt::fake(['J', 'e', 's', 's', Key::ENTER]);
        $result = text(label: 'What is your name?');
        $this->assertSame('Jess', $result);
    }

    #[TestWith(['assertOutputContains'])]
    #[TestWith(['assertStrippedOutputContains'])]
    public function testOutputChecksRejectEmptySubstrings(string $method): void
    {
        Prompt::fake();

        $this->expectException(AssertionFailedError::class);
        Prompt::{$method}('');
    }

    public function testAcceptsDefaultValue(): void
    {
        Prompt::fake([Key::ENTER]);
        $result = text(
            label: 'What is your name?',
            default: 'Jess'
        );
        $this->assertSame('Jess', $result);
    }

    public function testPlacesTheCursorAfterAZeroDefault(): void
    {
        Prompt::fake(['1', Key::ENTER]);

        $this->assertSame('01', text(label: 'Version', default: '0'));
    }

    public function testTransformsValues(): void
    {
        Prompt::fake([Key::SPACE, 'J', 'e', 's', 's', Key::TAB, Key::ENTER]);
        $result = text(
            label: 'What is your name?',
            transform: fn ($value) => trim($value),
        );
        $this->assertSame('Jess', $result);
    }

    public function testValidates(): void
    {
        Prompt::fake(['J', 'e', 's', Key::ENTER, 's', Key::ENTER]);
        $result = text(
            label: 'What is your name?',
            validate: fn ($value) => $value !== 'Jess' ? 'Invalid name.' : '',
        );
        $this->assertSame('Jess', $result);
        Prompt::assertOutputContains('Invalid name.');
    }

    public function testCancels(): void
    {
        Prompt::fake([Key::CTRL_C]);
        text(label: 'What is your name?');
        Prompt::assertOutputContains('Cancelled.');
    }

    public function testCancelledZeroIsRenderedInsteadOfThePlaceholder(): void
    {
        Prompt::fake(['0', Key::CTRL_C]);

        text(label: 'Value', placeholder: 'placeholder');

        $output = Prompt::strippedContent();
        $cancelFrame = substr($output, strrpos($output, ' ┌'));

        $this->assertStringContainsString('│ 0 ', $cancelFrame);
        $this->assertStringNotContainsString('placeholder', $cancelFrame);
    }

    public function testBackspaceKeyRemovesCharacter(): void
    {
        Prompt::fake(['J', 'e', 'z', Key::BACKSPACE, 's', 's', Key::ENTER]);
        $result = text(label: 'What is your name?');
        $this->assertSame('Jess', $result);
    }

    public function testDeleteKeyRemovesCharacter(): void
    {
        Prompt::fake(['J', 'e', 'z', Key::LEFT, Key::DELETE, 's', 's', Key::ENTER]);
        $result = text(label: 'What is your name?');
        $this->assertSame('Jess', $result);
    }

    public function testCanFallBack(): void
    {
        Prompt::fallbackWhen(true);
        TextPrompt::fallbackUsing(function (TextPrompt $prompt) {
            $this->assertSame('What is your name?', $prompt->label);
            return 'result';
        });
        $result = text('What is your name?');
        $this->assertSame('result', $result);
    }

    public function testFallbackWhenIsAdditive(): void
    {
        TextPrompt::fallbackUsing(fn () => 'result');

        Prompt::fallbackWhen(true);
        $this->assertTrue(TextPrompt::shouldFallback());

        // Once enabled, fallbackWhen(false) should NOT disable it (additive behavior)
        Prompt::fallbackWhen(false);
        $this->assertTrue(TextPrompt::shouldFallback());
    }

    public function testSupportsEmacsStyleKeyBinding(): void
    {
        Prompt::fake(['J', 'z', 'e', Key::CTRL_B, Key::CTRL_H, Key::CTRL_F, 's', 's', Key::ENTER]);
        $result = text(label: 'What is your name?');
        $this->assertSame('Jess', $result);
    }

    public function testMoveToBeginningAndEndOfLine(): void
    {
        Prompt::fake(['A', 'r', Key::HOME[0], 's', Key::END[0], 'c', Key::HOME[1], 's', Key::END[1], 'h', Key::HOME[2], 'e', Key::END[2], 'e', Key::HOME[3], 'J', Key::END[3], 'r', Key::ENTER]);
        $result = text(label: 'What is your name?');
        $this->assertSame('JessArcher', $result);
    }

    public function testOptionBackspaceDeletesThePreviousWord(): void
    {
        Prompt::fake(['f', 'o', 'o', ' ', 'b', 'a', 'r', Key::OPTION_BACKSPACE, Key::ENTER]);
        $this->assertSame('foo ', text(label: 'Value'));

        Prompt::fake(['a', '.', 'b', Key::OPTION_BACKSPACE, 'c', Key::ENTER]);
        $this->assertSame('a.c', text(label: 'Value'));
    }

    public function testReturnsEmptyStringWhenNonInteractive(): void
    {
        Prompt::interactive(false);
        $result = text('What is your name?');
        $this->assertSame('', $result);
    }

    public function testReturnsDefaultValueWhenNonInteractive(): void
    {
        Prompt::interactive(false);
        $result = text('What is your name?', default: 'Taylor');
        $this->assertSame('Taylor', $result);
    }

    public function testValidatesDefaultValueWhenNonInteractive(): void
    {
        $this->expectException(NonInteractiveValidationException::class);
        $this->expectExceptionMessageIs('Required.');

        Prompt::interactive(false);
        text('What is your name?', required: true);
    }

    public function testSupportsCustomValidation(): void
    {
        Prompt::validateUsing(function (Prompt $prompt) {
            $this->assertSame('What is your name?', $prompt->label);
            $this->assertSame('min:2', $prompt->validate);
            return $prompt->validate === 'min:2' && strlen($prompt->value()) < 2 ? 'Minimum 2 chars!' : null;
        });

        Prompt::fake(['J', Key::ENTER, 'e', 's', 's', Key::ENTER]);

        $result = text(
            label: 'What is your name?',
            validate: 'min:2',
        );

        $this->assertSame('Jess', $result);
        Prompt::assertOutputContains('Minimum 2 chars!');

        Prompt::validateUsing(fn () => null);
    }

    public function testAllowsCustomizingCancellation(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessageIs('Cancelled.');

        Prompt::cancelUsing(fn () => throw new Exception('Cancelled.'));
        Prompt::fake([Key::CTRL_C]);
        text('What is your name?');
    }

    public function testHandlesFailedTerminalReadGracefully(): void
    {
        Prompt::fake(['', Key::ENTER]);
        $result = text('What is your name?');
        $this->assertSame('', $result);
    }

    public function testRunLoopRetriesTransientEmptyTerminalReads(): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('read')->once()->andReturn(''); // @phpstan-ignore-line
        Prompt::terminal()->shouldReceive('read')->once()->andReturn('x'); // @phpstan-ignore-line
        $keys = [];

        $result = (new TextPrompt('Name'))->runLoop(function (string $key) use (&$keys): Result {
            $keys[] = $key;

            return Result::from('done');
        });

        $this->assertSame(['x'], $keys);
        $this->assertSame('done', $result);
    }
}
