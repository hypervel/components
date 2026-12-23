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
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    public function validate(): array;

    /**
     * Run the validator's rules against its data and store errors in a named bag.
     *
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    public function validateWithBag(string $errorBag): array;

    /**
     * Get the attributes and values that were validated.
     *
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    public function validated(): array;

    /**
     * Determine if the data passes the validation rules.
     */
    public function passes(): bool;

    /**
     * Determine if the data fails the validation rules.
     */
    public function fails(): bool;

    /**
     * Execute the callback if the data passes the validation rules.
     *
     * @template TWhenReturnType = never
     *
     * @param (callable($this): (null|TWhenReturnType|void)) $callback
     * @param null|(callable($this): (null|TWhenReturnType|void)) $default
     * @return $this|TWhenReturnType
     */
    public function whenPasses(callable $callback, ?callable $default = null): mixed;

    /**
     * Execute the callback if the data fails the validation rules.
     *
     * @template TWhenReturnType = never
     *
     * @param (callable($this): (null|TWhenReturnType|void)) $callback
     * @param null|(callable($this): (null|TWhenReturnType|void)) $default
     * @return $this|TWhenReturnType
     */
    public function whenFails(callable $callback, ?callable $default = null): mixed;

    /**
     * Return the data which was valid.
     *
     * @return array<array-key, mixed>
     */
    public function valid(): array;

    /**
     * Return the data which was invalid.
     *
     * @return array<array-key, mixed>
     */
    public function invalid(): array;

    /**
     * Get the failed validation rules.
     *
     * @return array<array-key, array<string, array<array-key, mixed>>>
     */
    public function failed(): array;

    /**
     * Add conditions to a given field based on a Closure.
     *
     * @param array<int, string>|string $attribute
     * @param array<int, mixed>|object|string $rules
     * @return $this
     */
    public function sometimes(array|string $attribute, array|object|string $rules, callable $callback): static;

    /**
     * Add an after validation callback.
     *
     * @param array<array-key, callable|object|string>|callable|string $callback
     * @return $this
     */
    public function after(array|callable|string $callback): static;

    /**
     * Add a failed rule and error message to the collection.
     *
     * @param array<int, mixed> $parameters
     */
    public function addFailure(string $attribute, string $rule, array $parameters = []): void;

    /**
     * Get the message container for the validator.
     */
    public function messages(): MessageBag;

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
     *
     * @return array<array-key, mixed>
     */
    public function getData(): array;

    /**
     * Set the data under validation.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function setData(array $data): static;

    /**
     * Get the validation rules.
     *
     * @return array<array-key, array<int, array<array-key, mixed>|object|string>>
     */
    public function getRules(): array;

    /**
     * Get the validation rules with key placeholders removed.
     *
     * @return array<array-key, array<int, array<array-key, mixed>|object|string>>
     */
    public function getRulesWithoutPlaceholders(): array;

    /**
     * Set the validation rules.
     *
     * @param array<array-key, mixed> $rules
     * @return $this
     */
    public function setRules(array $rules): static;

    /**
     * Append new validation rules to the validator.
     *
     * @param array<array-key, mixed> $rules
     * @return $this
     */
    public function appendRules(array $rules): static;

    /**
     * Retain the selected rules from the graph prepared for the current data.
     *
     * Retention applies only to the current prepared graph. Calling setData()
     * rebuilds the complete original rule graph.
     *
     * @param array<int, array-key> $attributes
     * @return $this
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
     *
     * @param array<int, string>|string $rules
     */
    public function hasRule(string $attribute, array|string $rules): bool;

    /**
     * Get the exception to throw upon failed validation.
     *
     * @return class-string<ValidationException>|ValidationException
     */
    public function getException(): string|ValidationException;
}
