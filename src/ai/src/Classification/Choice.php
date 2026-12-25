<?php

declare(strict_types=1);

namespace Hypervel\Ai\Classification;

use Hypervel\Ai\Contracts\Question;
use InvalidArgumentException;

use function count;

final readonly class Choice implements Question
{
    /** @var non-empty-array<array-key, null|array<array-key, mixed>|string> */
    public array $options;

    /**
     * Create a new single-choice question whose answer is one of the given options.
     *
     * @param array<array-key, mixed>|string $instructions
     * @param array<array-key, null|array<array-key, mixed>|string> $options option names mapped to an optional description
     *
     * @throws InvalidArgumentException if fewer than two options are given
     */
    public function __construct(
        public string|array $instructions,
        array $options,
    ) {
        if (count($options) < 2) {
            throw new InvalidArgumentException('A choice question requires at least two options.');
        }

        $this->options = $options;
    }

    /**
     * Get the question as a provider-neutral array.
     */
    public function toArray(): array
    {
        return [
            'type' => 'choice',
            'instructions' => $this->instructions,
            'options' => $this->options,
        ];
    }
}
