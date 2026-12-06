<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use InvalidArgumentException;

use function array_values;

/**
 * The functions an expression may call: the standard JMESPath functions and any extensions.
 */
final readonly class ExpressionFunctions
{
    /**
     * The standard functions' signatures.
     */
    private const array STANDARD = [
        'abs' => ['number'],
        'avg' => ['array[number]'],
        'ceil' => ['number'],
        'contains' => ['array|string', 'any'],
        'ends_with' => ['string', 'string'],
        'floor' => ['number'],
        'join' => ['string', 'array[string]'],
        'keys' => ['object'],
        'length' => ['string|array|object'],
        'map' => ['expression->any', 'array'],
        'max' => ['array[number]|array[string]'],
        'max_by' => ['array', 'expression->number|expression->string'],
        'merge' => ['object...'],
        'min' => ['array[number]|array[string]'],
        'min_by' => ['array', 'expression->number|expression->string'],
        'not_null' => ['any...'],
        'reverse' => ['string|array'],
        'sort' => ['array[number]|array[string]'],
        'sort_by' => ['array', 'expression->number|expression->string'],
        'starts_with' => ['string', 'string'],
        'sum' => ['array[number]'],
        'to_array' => ['any'],
        'to_number' => ['any'],
        'to_string' => ['any'],
        'type' => ['any'],
        'values' => ['object'],
    ];

    /**
     * The extensions by name.
     *
     * @var array<string, ExpressionFunction>
     */
    private array $extensions;

    /**
     * Create the standard functions with the given extensions; a later extension replaces an earlier one of the same name.
     */
    public function __construct(ExpressionFunction ...$extensions)
    {
        $byName = [];

        foreach ($extensions as $function) {
            if ($function->callback === null) {
                throw new InvalidArgumentException("The JMESPath function [{$function->name}] needs a callback.");
            }

            if (isset(self::STANDARD[$function->name])) {
                throw new InvalidArgumentException("The JMESPath function [{$function->name}] is a standard function and cannot be replaced.");
            }

            $byName[$function->name] = $function;
        }

        $this->extensions = $byName;
    }

    /**
     * Return a copy with the given extensions added.
     */
    public function with(ExpressionFunction ...$functions): self
    {
        return new self(...array_values($this->extensions), ...$functions);
    }

    /**
     * Return the function with the given name, or null when there is none.
     */
    public function find(string $name): ?ExpressionFunction
    {
        if (isset($this->extensions[$name])) {
            return $this->extensions[$name];
        }

        return isset(self::STANDARD[$name]) ? new ExpressionFunction($name, self::STANDARD[$name]) : null;
    }
}
