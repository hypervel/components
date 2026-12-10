<?php

declare(strict_types=1);

namespace Hypervel\Console\View\Components;

use Hypervel\Console\OutputStyle;
use Symfony\Component\Console\Question\Question;

use function is_callable;

class AskWithCompletion extends Component
{
    /**
     * Render the component using the given arguments.
     *
     * @param callable|iterable<mixed, string> $choices
     */
    public function render(string $question, iterable|callable $choices, ?string $default = null): mixed
    {
        $question = new Question($question, $default);

        is_callable($choices)
            ? $question->setAutocompleterCallback($choices)
            : $question->setAutocompleterValues($choices);

        /** @var OutputStyle $output */
        $output = $this->output;

        return $this->usingQuestionHelper(
            fn () => $output->askQuestion($question)
        );
    }
}
