<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Elicitations;

use ArrayAccess;
use Closure;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\JsonSchema\Rules\Uri;
use Hypervel\Mcp\Enums\ElicitationAction;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Number;
use InvalidArgumentException;
use LogicException;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_values;
use function func_num_args;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_null;
use function is_scalar;
use function is_string;
use function mb_strlen;
use function sprintf;
use function str_replace;

/**
 * @implements ArrayAccess<string, mixed>
 */
class ElicitResponse implements ArrayAccess
{
    /**
     * @var array<int, string>
     */
    protected const array PRIMITIVE_TYPES = ['string', 'number', 'integer', 'boolean'];

    /**
     * Create a new elicitation response.
     *
     * @param array<string, mixed> $content
     */
    public function __construct(
        protected ?ElicitationAction $action = null,
        protected array $content = [],
    ) {
    }

    /**
     * Create an elicitation response from a raw client payload.
     *
     * @param array<string, mixed> $response
     *
     * @throws JsonRpcException
     */
    public static function from(array $response): static
    {
        $action = Arr::get($response, 'action');
        $resolved = ElicitationAction::tryFrom(is_string($action) ? $action : '');

        if (is_null($resolved)) {
            throw new JsonRpcException(sprintf(
                'Invalid params: The elicitation response action [%s] must be one of [accept, decline, cancel].',
                is_string($action) ? $action : get_debug_type($action),
            ), -32602);
        }

        $content = Arr::get($response, 'content');

        if ($resolved === ElicitationAction::Accept && ! is_null($content) && ! is_array($content)) {
            throw new JsonRpcException('Invalid params: The elicitation response content must be an object.', -32602);
        }

        return new static($resolved, is_array($content) ? $content : []);
    }

    /**
     * Get the elicitation action returned by the client.
     */
    public function action(): ?ElicitationAction
    {
        return $this->action;
    }

    /**
     * Determine whether the client accepted the elicitation.
     */
    public function accepted(): bool
    {
        return $this->action === ElicitationAction::Accept;
    }

    /**
     * Determine whether the client declined the elicitation.
     */
    public function declined(): bool
    {
        return $this->action === ElicitationAction::Decline;
    }

    /**
     * Determine whether the client cancelled the elicitation.
     */
    public function cancelled(): bool
    {
        return $this->action === ElicitationAction::Cancel;
    }

    /**
     * Get a value from the accepted elicitation content.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if (! $this->accepted()) {
            return func_num_args() > 1 ? $default : $this->reject();
        }

        return $this->content[$key] ?? $default;
    }

    /**
     * Validate that the requested schema follows the restricted form elicitation grammar.
     *
     * @param array<string, mixed> $schema
     */
    public static function assertFormSchema(array $schema): void
    {
        if (($schema['type'] ?? 'object') !== 'object') {
            throw new InvalidArgumentException('Form elicitation schemas must declare a root type of [object].');
        }

        $properties = (array) ($schema['properties'] ?? []);

        foreach ($properties as $name => $property) {
            $type = is_array($property) ? $property['type'] ?? null : null;

            if ($type === 'object') {
                throw new InvalidArgumentException("The [{$name}] property must be a primitive. Form elicitation schemas may not nest objects.");
            }

            if ($type === 'array') {
                $items = is_array($property['items'] ?? null) ? $property['items'] : [];

                if (static::allowedValues(Arr::only($items, ['enum', 'anyOf'])) === null) {
                    throw new InvalidArgumentException("The [{$name}] property must be an enum array. Form elicitation schemas only allow arrays of enum values.");
                }

                continue;
            }

            if (! in_array($type, static::PRIMITIVE_TYPES, true)) {
                throw new InvalidArgumentException("The [{$name}] property must declare one of the [" . implode(', ', static::PRIMITIVE_TYPES) . '] types.');
            }
        }

        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (! is_string($name) || ! array_key_exists($name, $properties)) {
                throw new InvalidArgumentException('The [required] member may only list declared properties.');
            }
        }
    }

    /**
     * Build validation rules for the declared form schema properties.
     *
     * @param array<array-key, mixed> $properties
     * @param array<array-key, mixed> $required
     * @return array<string, array<int, mixed>>
     */
    public static function rulesFor(array $properties, array $required): array
    {
        $types = [
            'string' => 'string',
            'integer' => 'numeric',
            'number' => 'numeric',
            'boolean' => 'boolean',
            'array' => 'array',
        ];

        $wholeNumber = static fn (mixed $value): ?int => match (true) {
            is_int($value) => $value,
            is_float($value) => Number::tryConvertFloatToInteger($value),
            default => null,
        };

        return Arr::mapWithKeys($properties, function (mixed $property, int|string $name) use ($required, $types, $wholeNumber): array {
            $name = (string) $name;
            $key = str_replace(['.', '*'], ['\.', '\*'], $name);
            $property = is_array($property) ? $property : [];
            $type = $property['type'] ?? null;
            $allowed = static::allowedValues($property);
            $minLength = $wholeNumber($property['minLength'] ?? null);
            $maxLength = $wholeNumber($property['maxLength'] ?? null);
            $min = $property['minimum'] ?? $property['minItems'] ?? null;
            $max = $property['maximum'] ?? $property['maxItems'] ?? null;

            $format = match ($property['format'] ?? null) {
                'email' => ['email'],
                'uri' => [new Uri],
                'date' => ['date_format:Y-m-d'],
                'date-time' => [
                    'regex:/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/i',
                    'date',
                ],
                default => [],
            };

            $rules = [$key => array_values(array_filter([
                in_array($name, $required, true) ? 'present' : 'sometimes',
                $format !== [] ? 'required' : null,
                is_string($type) ? $types[$type] ?? null : null,
                is_string($type) || ! is_null($allowed) || $minLength !== null || $maxLength !== null
                    ? static::strictValue(is_string($type) ? $type : null, $allowed, $minLength, $maxLength)
                    : null,
                is_scalar($min) ? "min:{$min}" : null,
                is_scalar($max) ? "max:{$max}" : null,
                ...$format,
            ]))];

            $items = static::allowedValues(is_array($property['items'] ?? null) ? $property['items'] : []);

            if (! is_null($items)) {
                $rules["{$key}.*"] = [static::strictValue(null, $items)];
            }

            return $rules;
        });
    }

    /**
     * Create an implicit strict-type, length and allowed-value rule so blank strings cannot bypass schema constraints.
     *
     * @param null|array<int, mixed> $allowed
     */
    protected static function strictValue(?string $type, ?array $allowed, ?int $minLength = null, ?int $maxLength = null): ValidationRule
    {
        return new class($type, $allowed, $minLength, $maxLength) implements ValidationRule {
            public bool $implicit = true;

            /**
             * Create a strict JSON schema value rule.
             *
             * @param null|array<int, mixed> $allowed
             */
            public function __construct(
                protected readonly ?string $type,
                protected readonly ?array $allowed,
                protected readonly ?int $minLength,
                protected readonly ?int $maxLength,
            ) {
            }

            /**
             * Validate the value against the declared JSON type, string length and allowed enum values.
             */
            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                if ($this->type !== null) {
                    $valid = match ($this->type) {
                        'string' => is_string($value),
                        'integer' => is_int($value) || (is_float($value) && Number::tryConvertFloatToInteger($value) !== null),
                        'number' => is_int($value) || is_float($value),
                        'boolean' => is_bool($value),
                        'array' => is_array($value) && array_is_list($value),
                        default => true,
                    };

                    if (! $valid) {
                        $fail("The {$attribute} field must be of type {$this->type}.");

                        return;
                    }
                }

                if (is_string($value) && ($this->minLength !== null || $this->maxLength !== null)) {
                    $length = mb_strlen($value);

                    if ($this->minLength !== null && $length < $this->minLength) {
                        $fail("The {$attribute} field must be at least {$this->minLength} characters.");

                        return;
                    }

                    if ($this->maxLength !== null && $length > $this->maxLength) {
                        $fail("The {$attribute} field must not be greater than {$this->maxLength} characters.");

                        return;
                    }
                }

                if ($this->allowed === null) {
                    return;
                }

                foreach ($this->allowed as $candidate) {
                    if ($value === $candidate
                        || (is_int($value) && is_float($candidate) && Number::tryConvertFloatToInteger($candidate) === $value)
                        || (is_float($value) && is_int($candidate) && Number::tryConvertFloatToInteger($value) === $candidate)
                    ) {
                        return;
                    }
                }

                $fail("The selected {$attribute} is invalid.");
            }
        };
    }

    /**
     * Extract allowed enum or constant values from a schema fragment.
     *
     * @param array<string, mixed> $schema
     * @return null|array<int, mixed>
     */
    protected static function allowedValues(array $schema): ?array
    {
        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            return array_values($schema['enum']);
        }

        foreach (['oneOf', 'anyOf'] as $key) {
            if (! is_array($schema[$key] ?? null)) {
                continue;
            }

            $values = array_values(array_filter(
                Arr::pluck($schema[$key], 'const'),
                fn (mixed $const): bool => ! is_null($const),
            ));

            if ($values !== []) {
                return $values;
            }
        }

        return null;
    }

    /**
     * Validate the accepted elicitation content against the given rules.
     *
     * @param array<string, mixed> $rules
     * @return array<string, mixed>
     */
    public function validate(array $rules): array
    {
        return $this->accepted() ? Validator::validate($this->content, $rules) : $this->reject();
    }

    /**
     * Throw an exception when reading content from an unaccepted elicitation.
     */
    protected function reject(): never
    {
        throw new LogicException(sprintf(
            'The elicitation was not accepted. Check accepted() before reading the response [action: %s].',
            $this->action instanceof ElicitationAction ? $this->action->value : 'missing',
        ));
    }

    /**
     * Determine whether an offset exists in the accepted content.
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->accepted() && isset($this->content[$offset]);
    }

    /**
     * Get the value at the given offset.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->get((string) $offset);
    }

    /**
     * Get the accepted elicitation content.
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        return $this->accepted() ? $this->content : [];
    }

    /**
     * Reject attempts to mutate elicitation response content.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Elicitation responses are immutable.');
    }

    /**
     * Reject attempts to unset elicitation response content.
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Elicitation responses are immutable.');
    }
}
