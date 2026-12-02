<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Validation;

use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Contracts\Translation\Translator;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ValidatedInput;
use Hypervel\Validation\ValidationException;

interface Validator extends MessageProvider
{
    /**
     * Run the validator's rules against its data.
     *
     * @throws ValidationException
     */
    public function validate(): array;

    /**
     * Get the attributes and values that were validated.
     *
     * @throws ValidationException
     */
    public function validated(): array;

    /**
     * Determine if the data fails the validation rules.
     */
    public function fails(): bool;

    /**
     * Get the failed validation rules.
     */
    public function failed(): array;

    /**
     * Add conditions to a given field based on a Closure.
     *
     * @return $this
     */
    public function sometimes(array|string $attribute, array|object|string $rules, callable $callback): static;

    /**
     * Add an after validation callback.
     *
     * @return $this
     */
    public function after(callable|string $callback): static;

    /**
     * Get all of the validation error messages.
     */
    public function errors(): MessageBag;

    /**
     * Get the Translator implementation.
     */
    public function getTranslator(): Translator;

    /**
     * Get the data under validation.
     */
    public function getData(): array;

    /**
     * Set the data under validation.
     */
    public function setData(array $data): static;

    /**
     * Get the validation rules with key placeholders removed.
     */
    public function getRulesWithoutPlaceholders(): array;

    /**
     * Set the validation rules.
     */
    public function setRules(array $rules): static;

    /**
     * Append new validation rules to the validator.
     *
     * @return $this
     */
    public function appendRules(array $rules): static;

    /**
     * Retain the selected rules from the graph prepared for the current data.
     *
     * Retention applies only to the current prepared graph. Calling setData()
     * rebuilds the complete original rule graph.
     *
     * @param list<string> $attributes
     */
    public function retainRules(array $attributes): static;

    /**
     * Get a validated input container for the validated input.
     *
     * @param null|array<int, string> $keys
     * @return ($keys is array ? array<array-key, mixed> : ValidatedInput)
     *
     * @throws ValidationException
     */
    public function safe(?array $keys = null): array|ValidatedInput;

    /**
     * Instruct the validator to stop validating after the first rule failure.
     *
     * @return $this
     */
    public function stopOnFirstFailure(bool $stopOnFirstFailure = true): static;

    /**
     * Determine if a given rule is defined for a given attribute.
     */
    public function hasRule(string $attribute, array|string $rules): bool;

    /**
     * Get the exception to throw upon failed validation.
     *
     * @return class-string<ValidationException>|ValidationException
     */
    public function getException(): string|ValidationException;
}
