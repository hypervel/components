<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Override;
use Symfony\Component\Console\Question\ChoiceQuestion;

use function array_is_list;

/**
 * Prompts treats sparse integer choices as a map and returns their keys.
 *
 * @internal
 */
class PromptChoiceQuestion extends ChoiceQuestion
{
    /**
     * @param array<array-key, mixed> $array
     */
    #[Override]
    protected function isAssoc(array $array): bool
    {
        return ! array_is_list($array);
    }
}
