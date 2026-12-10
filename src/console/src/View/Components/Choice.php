<?php

declare(strict_types=1);

namespace Hypervel\Console\View\Components;

use Hypervel\Console\OutputStyle;
use Symfony\Component\Console\Question\ChoiceQuestion;

use function array_is_list;

class Choice extends Component
{
    /**
     * Render the component using the given arguments.
     *
     * @param array<array-key, string> $choices
     */
    public function render(string $question, array $choices, mixed $default = null, ?int $attempts = null, bool $multiple = false): mixed
    {
        /** @var OutputStyle $output */
        $output = $this->output;

        return $this->usingQuestionHelper(
            fn () => $output->askQuestion(
                $this->getChoiceQuestion($question, $choices, $default)
                    ->setMaxAttempts($attempts)
                    ->setMultiselect($multiple)
            ),
        );
    }

    /**
     * Get a ChoiceQuestion instance that handles array keys like Prompts.
     *
     * @param array<array-key, string> $choices
     */
    protected function getChoiceQuestion(string $question, array $choices, mixed $default): ChoiceQuestion
    {
        return new class($question, $choices, $default) extends ChoiceQuestion {
            /**
             * @param array<array-key, mixed> $array
             */
            protected function isAssoc(array $array): bool
            {
                return ! array_is_list($array);
            }
        };
    }
}
