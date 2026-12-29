<?php

declare(strict_types=1);

namespace Hypervel\Console\View\Components;

use Hypervel\Console\OutputStyle;
use Hypervel\Console\PromptChoiceQuestion;

class Choice extends Component
{
    /**
     * Render the component using the given arguments.
     *
     * @param array<array-key, string> $choices
     */
    public function render(string $question, array $choices, string|int|float|bool|null $default = null, ?int $attempts = null, bool $multiple = false): mixed
    {
        /** @var OutputStyle $output */
        $output = $this->output;

        return $this->usingQuestionHelper(
            fn () => $output->askQuestion(
                (new PromptChoiceQuestion($question, $choices, $default))
                    ->setMaxAttempts($attempts)
                    ->setMultiselect($multiple)
            ),
        );
    }
}
