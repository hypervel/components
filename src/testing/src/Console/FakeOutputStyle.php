<?php

declare(strict_types=1);

namespace Hypervel\Testing\Console;

use Hypervel\Console\OutputStyle;
use Hypervel\Testing\ConsoleInput;
use Override;
use PHPUnit\Framework\Assert as PHPUnit;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

use function array_is_list;

/** @internal */
class FakeOutputStyle extends OutputStyle
{
    private int $position = 0;

    private ?AssertionFailedError $failure = null;

    /** @var list<string> */
    public private(set) array $frames = [];

    public function __construct(InputInterface $input, BufferedOutput $output, private readonly ?ConsoleInput $script)
    {
        parent::__construct($input, $output);
    }

    public function capturePromptFrame(string $frame): void
    {
        if ($this->shouldWrite(0)) {
            $this->frames[] = $frame;
        }
    }

    #[Override]
    public function askQuestion(Question $question): mixed
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $text = $question->getQuestion();
        $step = $this->script->answers[$this->position] ?? null;

        try {
            if ($step === null) {
                PHPUnit::fail('Unexpected question "' . $text . '" was asked.');
            }

            PHPUnit::assertSame($step['question'], $text, 'Expected question "' . $step['question'] . '", got "' . $text . '".');

            $confirmation = $question instanceof ConfirmationQuestion;
            if (($step['confirm'] ?? false) !== $confirmation) {
                PHPUnit::fail($confirmation
                    ? 'Use confirm() for "' . $text . '".'
                    : 'Question "' . $text . '" is not a confirmation. Use answer() or choice().');
            }

            if (isset($step['choices'])) {
                $actual = $question instanceof ChoiceQuestion && ! array_is_list($step['choices'])
                    ? $question->getChoices()
                    : $question->getAutocompleterValues();

                $message = 'Question "' . $text . '" has different options.';
                if ($step['strict'] ?? false) {
                    PHPUnit::assertEquals($step['choices'], $actual, $message);
                } else {
                    PHPUnit::assertEqualsCanonicalizing($step['choices'], $actual, $message);
                }
            }
        } catch (AssertionFailedError $failure) {
            // A command may catch the assertion and return normally.
            $this->failure = $failure;

            throw $failure;
        }

        ++$this->position;

        return $step['answer'];
    }

    public function verifyInput(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if (isset($this->script->answers[$this->position])) {
            PHPUnit::fail('Question "' . $this->script->answers[$this->position]['question'] . '" was not asked.');
        }
    }
}
