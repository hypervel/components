<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Validation;

use Closure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Validation\ValidationException;

interface Factory
{
    /**
     * Create a new Validator instance.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $rules
     * @param array<array-key, array<string, array<string, string>|string>|string> $messages
     * @param array<array-key, string> $attributes
     */
    public function make(array $data, array $rules, array $messages = [], array $attributes = []): Validator;

    /**
     * Validate the given data against the provided rules.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $rules
     * @param array<array-key, array<string, array<string, string>|string>|string> $messages
     * @param array<array-key, string> $attributes
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $data, array $rules, array $messages = [], array $attributes = []): array;

    /**
     * Register a custom validator extension.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $rule, Closure|string $extension, ?string $message = null): void;

    /**
     * Register a custom implicit validator extension.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function extendImplicit(string $rule, Closure|string $extension, ?string $message = null): void;

    /**
     * Register a custom dependent validator extension.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function extendDependent(string $rule, Closure|string $extension, ?string $message = null): void;

    /**
     * Register a custom validator message replacer.
     *
     * On the shared factory, the message replacer persists for the worker
     * lifetime and applies to validators built by every concurrent request.
     */
    #[BootOnly(whenShared: true)]
    public function replacer(string $rule, Closure|string $replacer): void;
}
