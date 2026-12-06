<?php

declare(strict_types=1);

namespace Hypervel\Data\Attributes\Validation;

use Attribute;
use Closure;
use Hypervel\Data\Attributes\Concerns\AppliesDatabaseConstraints;
use Hypervel\Data\Exceptions\CannotBuildValidationRule;
use Hypervel\Data\Support\Validation\Constraints\DatabaseConstraint;
use Hypervel\Data\Support\Validation\References\ExternalReference;
use Hypervel\Data\Support\Validation\ValidationPath;
use Hypervel\Validation\Rules\Unique as BaseUnique;

use function count;
use function is_bool;
use function is_string;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Unique extends ObjectValidationAttribute
{
    use AppliesDatabaseConstraints;

    /**
     * Create a new unique validation attribute.
     *
     * @param null|array<int, Closure|DatabaseConstraint>|Closure|DatabaseConstraint $where
     */
    public function __construct(
        protected string|ExternalReference|null $table = null,
        protected string|ExternalReference|null $column = 'NULL',
        protected string|ExternalReference|null $connection = null,
        protected int|string|ExternalReference|null $ignore = null,
        protected string|ExternalReference|null $ignoreColumn = null,
        protected bool|ExternalReference $withoutTrashed = false,
        protected string|ExternalReference $deletedAtColumn = 'deleted_at',
        protected Closure|DatabaseConstraint|array|null $where = null,
        protected ?BaseUnique $rule = null,
    ) {
        if ($rule === null && $table === null) {
            throw CannotBuildValidationRule::create('Could not make unique rule since a table or rule is required.');
        }
    }

    /**
     * Get the Validator rule object.
     */
    public function getRule(ValidationPath $path): object|string
    {
        if ($this->rule !== null) {
            return $this->rule;
        }

        $table = $this->normalizePossibleExternalReferenceParameter($this->table);
        $column = $this->normalizePossibleExternalReferenceParameter($this->column);
        $connection = $this->normalizePossibleExternalReferenceParameter($this->connection);
        $ignore = $this->normalizePossibleExternalReferenceParameter($this->ignore);
        $ignoreColumn = $this->normalizePossibleExternalReferenceParameter($this->ignoreColumn);
        $withoutTrashed = $this->normalizePossibleExternalReferenceParameter($this->withoutTrashed);
        $deletedAtColumn = $this->normalizePossibleExternalReferenceParameter($this->deletedAtColumn);

        if (! is_string($table)) {
            throw CannotBuildValidationRule::create('Unique table must resolve to a string.');
        }

        if ($column !== null && ! is_string($column)) {
            throw CannotBuildValidationRule::create('Unique column must resolve to a string or null.');
        }

        if ($connection !== null && ! is_string($connection)) {
            throw CannotBuildValidationRule::create('Unique connection must resolve to a string or null.');
        }

        if ($ignoreColumn !== null && ! is_string($ignoreColumn)) {
            throw CannotBuildValidationRule::create('Unique ignoreColumn must resolve to a string or null.');
        }

        if (! is_bool($withoutTrashed)) {
            throw CannotBuildValidationRule::create('Unique withoutTrashed must resolve to a boolean.');
        }

        if (! is_string($deletedAtColumn)) {
            throw CannotBuildValidationRule::create('Unique deletedAtColumn must resolve to a string.');
        }

        $rule = new BaseUnique(
            $connection !== null && $connection !== '' ? "{$connection}.{$table}" : $table,
            $column ?? 'NULL',
        );

        if ($withoutTrashed) {
            $rule->withoutTrashed($deletedAtColumn);
        }

        if ($ignore !== null) {
            $rule->ignore($ignore, $ignoreColumn);
        }

        if ($this->where !== null) {
            $this->applyDatabaseConstraints($rule, $this->where);
        }

        return $rule;
    }

    /**
     * Get the Validator rule keyword.
     */
    public static function keyword(): string
    {
        return 'unique';
    }

    /**
     * Create the attribute from parsed string parameters.
     */
    public static function create(string ...$parameters): static
    {
        // An ignored id, id column and where conditions stay in the original rule string.
        if (count($parameters) > 2) {
            throw CannotBuildValidationRule::create('Could not make a unique rule from more than a table and column.');
        }

        return new static(rule: new BaseUnique($parameters[0], $parameters[1] ?? 'NULL'));
    }
}
