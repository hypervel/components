<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use Hypervel\Contracts\Container\Transient;

class ConsoleInput implements Transient
{
    /** @var list<array{question: string, answer: mixed, confirm?: true, choices?: array<array-key, mixed>, strict?: bool}> */
    public private(set) array $answers = [];

    public function answer(string $question, mixed $answer): static
    {
        $this->answers[] = ['question' => $question, 'answer' => $answer];

        return $this;
    }

    public function confirm(string $question, bool $answer): static
    {
        $this->answers[] = ['question' => $question, 'answer' => $answer, 'confirm' => true];

        return $this;
    }

    /**
     * Set $strict to check the order of the offered list.
     *
     * @param array<array-key, mixed> $choices
     */
    public function choice(string $question, mixed $answer, array $choices, bool $strict = false): static
    {
        $this->answers[] = ['question' => $question, 'answer' => $answer, 'choices' => $choices, 'strict' => $strict];

        return $this;
    }
}
