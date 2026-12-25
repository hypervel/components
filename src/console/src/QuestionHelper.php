<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Hypervel\Console\View\Components\TwoColumnDetail;
use Hypervel\Support\Stringable;
use Override;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\SymfonyQuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

use function sprintf;

class QuestionHelper extends SymfonyQuestionHelper
{
    #[Override]
    protected function writePrompt(OutputInterface $output, Question $question): void
    {
        $text = OutputFormatter::escapeTrailingBackslash($question->getQuestion());

        $text = $this->ensureEndsWithPunctuation($text);

        $text = "  <fg=default;options=bold>{$text}</></>";

        $default = $question->getDefault();

        if ($question->isMultiline()) {
            $text .= ' (press <comment>Ctrl+D</comment> to continue)';
        }

        switch (true) {
            case $default === null:
                $text = sprintf('<info>%s</info>', $text);

                break;
            case $question instanceof ConfirmationQuestion:
                $text = sprintf('<info>%s (yes/no)</info> [<comment>%s</comment>]', $text, $default ? 'yes' : 'no');

                break;
            case $question instanceof ChoiceQuestion:
                $choices = $question->getChoices();
                // @phpstan-ignore argument.type (the console components pass string choices and string or key defaults), offsetAccess.invalidOffset (the console components pass string choices and string or key defaults)
                $text = sprintf('<info>%s</info> [<comment>%s</comment>]', $text, OutputFormatter::escape($choices[$default] ?? $default));

                break;
            default:
                // @phpstan-ignore argument.type (the console components pass a string default)
                $text = sprintf('<info>%s</info> [<comment>%s</comment>]', $text, OutputFormatter::escape($default));

                break;
        }

        $output->writeln($text);

        if ($question instanceof ChoiceQuestion) {
            foreach ($question->getChoices() as $key => $value) {
                // @phpstan-ignore argument.type (the console components pass string choices)
                (new TwoColumnDetail($output))->render($value, $key);
            }
        }

        $output->write('<options=bold>❯ </>');
    }

    /**
     * Ensure the given string ends with punctuation.
     */
    protected function ensureEndsWithPunctuation(string $string): string
    {
        if ((new Stringable($string))->doesntEndWith(['?', ':', '!', '.'])) {
            return "{$string}:";
        }

        return $string;
    }
}
