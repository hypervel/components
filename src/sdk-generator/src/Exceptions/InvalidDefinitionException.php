<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Exceptions;

use function array_slice;
use function array_unique;
use function array_values;
use function implode;
use function levenshtein;
use function strcmp;
use function usort;

class InvalidDefinitionException extends GenerationException
{
    /**
     * Add a bounded, deterministic set of nearby names to a selector diagnostic.
     *
     * @param list<string> $available
     */
    public static function withSuggestions(string $message, string $selector, array $available): self
    {
        $available = array_values(array_unique($available));
        $distances = [];

        foreach ($available as $value) {
            $distances[$value] = levenshtein($selector, $value);
        }

        usort($available, static fn (string $left, string $right): int => ($distances[$left] <=> $distances[$right]) ?: strcmp($left, $right));
        $suggestions = $available === [] ? 'No targets are available.' : 'Available names: ' . implode(', ', array_slice($available, 0, 5)) . '.';

        return new self("{$message} {$suggestions}");
    }
}
