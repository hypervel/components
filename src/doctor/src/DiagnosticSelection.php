<?php

declare(strict_types=1);

namespace Hypervel\Doctor;

use InvalidArgumentException;

use function array_unique;
use function array_values;
use function explode;
use function get_debug_type;
use function is_string;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function substr;
use function trim;

final readonly class DiagnosticSelection
{
    /**
     * Create a new diagnostic selection instance.
     *
     * @param list<list<string>> $only Selector groups: a diagnostic must match a selector in every group
     * @param list<string> $except Selectors a diagnostic must not match
     */
    private function __construct(
        private array $only,
        private array $except,
    ) {
    }

    /**
     * Create a new normalized diagnostic selection.
     *
     * @param iterable<array-key, mixed> $only
     * @param iterable<array-key, mixed> $except
     *
     * @throws InvalidArgumentException
     */
    public static function make(iterable $only = [], iterable $except = []): self
    {
        return (new self([], []))->constrain($only, $except);
    }

    /**
     * Add another selection constraint.
     *
     * @param iterable<array-key, mixed> $only
     * @param iterable<array-key, mixed> $except
     *
     * @throws InvalidArgumentException
     */
    public function constrain(iterable $only = [], iterable $except = []): self
    {
        $only = self::normalize($only);

        return new self(
            $only === [] ? $this->only : [...$this->only, $only],
            [...$this->except, ...self::normalize($except)],
        );
    }

    /**
     * Determine whether a diagnostic matches the selection.
     */
    public function matches(DiagnosticDefinition $diagnostic): bool
    {
        foreach ($this->only as $selectors) {
            if (! $this->matchesAny($selectors, $diagnostic)) {
                return false;
            }
        }

        if ($this->except !== [] && $this->matchesAny($this->except, $diagnostic)) {
            return false;
        }

        return true;
    }

    /**
     * Normalize selection values.
     *
     * A blank selector is rejected instead of dropped, because dropping it
     * would widen the run to every diagnostic.
     *
     * @param iterable<array-key, mixed> $values
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private static function normalize(iterable $values): array
    {
        $selectors = [];

        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new InvalidArgumentException(sprintf(
                    'A diagnostic selector must be a string, %s given.',
                    get_debug_type($value),
                ));
            }

            foreach (explode(',', $value) as $selector) {
                $selector = trim($selector);

                if ($selector === '') {
                    throw new InvalidArgumentException("The diagnostic selector [{$value}] is blank or has an empty entry.");
                }

                $selectors[] = $selector;
            }
        }

        return array_values(array_unique($selectors));
    }

    /**
     * Determine whether any criterion matches the diagnostic.
     *
     * @param list<string> $criteria
     */
    private function matchesAny(array $criteria, DiagnosticDefinition $diagnostic): bool
    {
        foreach ($criteria as $criterion) {
            if ($this->matchesCriterion($criterion, $diagnostic)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a criterion matches the diagnostic.
     */
    private function matchesCriterion(string $criterion, DiagnosticDefinition $diagnostic): bool
    {
        return $criterion === $diagnostic->class
            || $criterion === class_basename($diagnostic->class)
            || $criterion === $diagnostic->group
            || $this->matchesPackage($criterion, $diagnostic);
    }

    /**
     * Determine whether a criterion matches the diagnostic's package.
     */
    private function matchesPackage(string $criterion, DiagnosticDefinition $diagnostic): bool
    {
        $package = $diagnostic->source()->package;

        if ($package === null) {
            return false;
        }

        return $criterion === $package
            || (str_ends_with($criterion, '/*') && str_starts_with($package, substr($criterion, 0, -1)));
    }
}
