<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use JsonException;
use stdClass;

use function abs;
use function array_find;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_reverse;
use function ceil;
use function count;
use function floor;
use function get_debug_type;
use function implode;
use function intdiv;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function mb_check_encoding;
use function mb_str_split;
use function mb_strlen;
use function min;
use function preg_match;
use function property_exists;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strrev;
use function usort;

/**
 * The work budget, value rules and functions of one search.
 *
 * A unit is one node visited, one array element produced, one numeric
 * comparison, or 64 bytes of string produced, scanned or compared, and work
 * is charged before it is done. The result's encoded size is then measured
 * against a separate allowance of the same size, so callers can encode it
 * safely. It holds the remaining budget, so each search creates its own.
 *
 * @internal
 *
 * Lexical scoping follows jmespath.php commit 8346b99d0670964111b5abddd5b6abc84576224c.
 *
 * Derived from TreeInterpreter, FnDispatcher and Utils in mtdowling/jmespath.php
 * 2.9.2 (https://github.com/jmespath/jmespath.php, commit
 * 2157c5e50e813ec6a96c1eed3be7f64a20fb32a8), which is distributed under the
 * following license:
 *
 * Copyright (c) 2014 Michael Dowling, https://github.com/mtdowling
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */
class Evaluation
{
    /**
     * The most bytes json_encode() writes for one input byte (a \u00XX escape).
     */
    protected const int ENCODED_BYTE_GROWTH = 6;

    /**
     * The work units left in the current allowance; compiled programs spend them directly.
     */
    public int $remaining;

    /** @var array<string, mixed> The variables visible in this lexical scope. */
    protected array $variables = [];

    /** @var array<int, int> Active reference-capable operations on each executing coroutine. */
    private array $callDepth = [];

    private const int MAX_CALL_DEPTH = 32;

    /**
     * Create the state of one search.
     *
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     */
    public function __construct(
        protected int $workUnits,
        protected bool $associative = false,
    ) {
        $this->remaining = $workUnits;
        if ($workUnits <= 0) {
            throw $this->exhausted();
        }
    }

    /**
     * Enter a lexical scope, keeping expression references bound to their original scope.
     *
     * @param array<string, mixed> $variables
     */
    public function withScope(array $variables): self
    {
        $this->charge(count($this->variables));
        $scope = clone $this;
        // All scopes spend the same search budget, including calls through expression references.
        $scope->remaining = &$this->remaining;
        $scope->callDepth = &$this->callDepth;
        $scope->variables = $variables + $this->variables;

        return $scope;
    }

    /**
     * Read a variable, distinguishing an absent binding from one bound to null.
     */
    public function variable(string $name): mixed
    {
        if (! array_key_exists($name, $this->variables)) {
            throw new EvaluationException('Undefined variable: $' . $name);
        }

        return $this->variables[$name];
    }

    /**
     * Check a program's result against its own allowance and return it.
     *
     * @throws EvaluationException
     */
    public function result(mixed $result): mixed
    {
        // The result has its own allowance, so returning what the evaluation
        // produced never competes with the work of producing it.
        $this->remaining = $this->workUnits;
        $this->measure($result);

        return $result;
    }

    /**
     * Compare two numbers with an ordering operator, or return null for other values.
     */
    public static function compareNumbers(mixed $left, mixed $right, string $operator): ?bool
    {
        if (! (is_int($left) || is_float($left)) || ! (is_int($right) || is_float($right))) {
            return null;
        }

        return match ($operator) {
            '>' => $left > $right,
            '>=' => $left >= $right,
            '<' => $left < $right,
            '<=' => $left <= $right,
            default => throw new EvaluationException("Invalid comparison: {$operator}"),
        };
    }

    /**
     * Call a standard function.
     *
     * @param list<mixed> $arguments
     */
    public function call(string $function, array $arguments): mixed
    {
        return match ($function) {
            'abs' => abs($this->ensureNumber($function, 1, $arguments[0])),
            'avg' => $this->average($arguments[0]),
            'ceil' => ceil($this->ensureNumber($function, 1, $arguments[0])),
            'contains' => $this->contains($arguments[0], $arguments[1]),
            'ends_with' => $this->endsWith($arguments[0], $arguments[1]),
            'floor' => floor($this->ensureNumber($function, 1, $arguments[0])),
            'join' => $this->join($arguments[0], $arguments[1]),
            'keys' => $this->keys($arguments[0]),
            'length' => $this->length($arguments[0]),
            'map' => $this->withCallDepth(fn () => $this->map($arguments[0], $arguments[1])),
            'max' => $this->extreme($function, $arguments[0], 1),
            'max_by' => $this->withCallDepth(fn () => $this->extremeBy($function, $arguments[0], $arguments[1], 1)),
            'merge' => $this->merge($arguments),
            'min' => $this->extreme($function, $arguments[0], -1),
            'min_by' => $this->withCallDepth(fn () => $this->extremeBy($function, $arguments[0], $arguments[1], -1)),
            'not_null' => array_find($arguments, static fn (mixed $argument): bool => $argument !== null),
            'reverse' => $this->reverse($arguments[0]),
            'sort' => $this->sort($arguments[0]),
            'sort_by' => $this->withCallDepth(fn () => $this->sortBy($arguments[0], $arguments[1])),
            'starts_with' => $this->startsWith($arguments[0], $arguments[1]),
            'sum' => $this->sum($function, $this->ensureArray($function, 1, $arguments[0])),
            'to_array' => $this->isArray($arguments[0]) ? $arguments[0] : [$arguments[0]],
            'to_number' => $this->toNumber($arguments[0]),
            'to_string' => $this->toString($arguments[0]),
            'type' => $this->type($arguments[0]),
            'values' => $this->values($arguments[0]),
            default => throw new EvaluationException("Call to undefined function {$function}()."),
        };
    }

    /**
     * Call an extension function after checking its arguments against its signature.
     *
     * @param list<mixed> $arguments
     */
    public function callExtension(ExpressionFunction $function, array $arguments): mixed
    {
        $last = count($function->parameters) - 1;

        foreach ($arguments as $index => $argument) {
            // A variadic function's last parameter accepts every remaining argument.
            $parameter = min($index, $last);
            $arguments[$index] = $this->ensureSignature($function, $index + 1, $parameter, $argument);
        }

        // @phpstan-ignore callable.nonCallable (an extension function has a callback)
        return $this->withCallDepth(fn () => ($function->callback)(...$arguments));
    }

    /**
     * Bound dynamic nesting once per operation, outside its element loop.
     */
    private function withCallDepth(Closure $operation): mixed
    {
        $id = Coroutine::id();
        $depth = $this->callDepth[$id] ?? 0;
        if ($depth >= self::MAX_CALL_DEPTH) {
            throw new EvaluationException(sprintf('JMESPath expression reference calls may not nest more than %d levels.', self::MAX_CALL_DEPTH));
        }

        $this->callDepth[$id] = $depth + 1;
        try {
            return $operation();
        } finally {
            if ($depth === 0) {
                unset($this->callDepth[$id]);
            } else {
                $this->callDepth[$id] = $depth;
            }
        }
    }

    /**
     * Ensure an extension argument matches its signature, wrapping an expression reference that must return a type.
     */
    protected function ensureSignature(ExpressionFunction $function, int $position, int $parameter, mixed $value): mixed
    {
        $returns = [];

        foreach ($function->parameters[$parameter] as ['type' => $type, 'of' => $of]) {
            if ($type === 'expression' && $of !== null && $value instanceof Closure) {
                $returns[] = $of;
            } elseif ($this->matchesType($type, $of, $value)) {
                return $value;
            }
        }

        $expected = rtrim($function->arguments[$parameter], '.');

        if ($returns === []) {
            throw new EvaluationException("Argument {$position} of {$function->name}() must be of type {$expected}; {$this->type($value)} given.");
        }

        return function (mixed $element) use ($function, $position, $returns, $value): mixed {
            $result = $value($element);

            foreach ($returns as $type) {
                if ($this->matchesType($type, null, $result)) {
                    return $result;
                }
            }

            throw new EvaluationException("The expression in argument {$position} of {$function->name}() must return " . implode('|', $returns) . "; {$this->type($result)} returned.");
        };
    }

    /**
     * Determine whether a value has a signature type, charging one unit for each element of an array[T].
     */
    protected function matchesType(string $type, ?string $of, mixed $value): bool
    {
        return match ($type) {
            'any' => true,
            'array' => $this->isArray($value) && ($of === null || $this->elementsMatch($of, $value)),
            'object' => $this->isObject($value),
            'expression' => $value instanceof Closure,
            default => $this->type($value) === $type,
        };
    }

    /**
     * Determine whether every element of a list has a signature type.
     *
     * @param list<mixed> $values
     */
    protected function elementsMatch(string $type, array $values): bool
    {
        $this->charge(count($values));

        foreach ($values as $value) {
            if (! $this->matchesType($type, null, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return the average of a list of numbers, or null for an empty list.
     */
    protected function average(mixed $values): int|float|null
    {
        $values = $this->ensureArray('avg', 1, $values);

        if ($values === []) {
            return null;
        }

        $sum = $this->sum('avg', $values);
        $count = count($values);
        if (is_finite($sum)) {
            return $sum / $count;
        }

        // Divide by a power of two just large enough to keep the sum finite.
        $this->charge($count);
        $scale = 2 ** ceil(log($count, 2));
        $scaled = 0.0;
        foreach ($values as $value) {
            $scaled += $value / $scale;
        }

        return $scaled / ($count / $scale);
    }

    /**
     * Return the sum of a list of numbers.
     *
     * @param list<mixed> $values
     */
    protected function sum(string $function, array $values): int|float
    {
        $this->charge(count($values));
        $sum = 0;

        foreach ($values as $value) {
            if (! is_int($value) && ! is_float($value)) {
                throw $this->invalidElement($function, 'numbers', $value);
            }

            $sum += $value;
        }

        return $sum;
    }

    /**
     * Determine whether an array holds a value or a string holds a substring.
     */
    protected function contains(mixed $subject, mixed $search): bool
    {
        if (is_string($subject)) {
            if (! is_string($search)) {
                return false;
            }

            // A byte search compares up to the whole needle at each position.
            $this->charge($this->byteUnits(strlen($subject)) * $this->byteUnits(strlen($search)));

            return str_contains($subject, $search);
        }

        foreach ($this->ensureArray('contains', 1, $subject, 'an array or a string') as $element) {
            if ($this->equals($element, $search)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a string starts with a prefix.
     */
    protected function startsWith(mixed $subject, mixed $prefix): bool
    {
        $subject = $this->ensureString('starts_with', 1, $subject);
        $prefix = $this->ensureString('starts_with', 2, $prefix);
        $this->charge($this->byteUnits(strlen($prefix)));

        return str_starts_with($subject, $prefix);
    }

    /**
     * Determine whether a string ends with a suffix.
     */
    protected function endsWith(mixed $subject, mixed $suffix): bool
    {
        $subject = $this->ensureString('ends_with', 1, $subject);
        $suffix = $this->ensureString('ends_with', 2, $suffix);
        $this->charge($this->byteUnits(strlen($suffix)));

        return str_ends_with($subject, $suffix);
    }

    /**
     * Join a list of strings with a separator.
     */
    protected function join(mixed $glue, mixed $values): string
    {
        $glue = $this->ensureString('join', 1, $glue);
        $values = $this->ensureArray('join', 2, $values);
        $this->charge(count($values));
        $bytes = strlen($glue) * max(0, count($values) - 1);

        foreach ($values as $value) {
            if (! is_string($value)) {
                throw $this->invalidElement('join', 'strings', $value, position: 2);
            }

            $bytes += strlen($value);
        }

        $this->charge($this->byteUnits($bytes));

        return implode($glue, $values);
    }

    /**
     * Return an object's member names.
     *
     * @return list<string>
     */
    protected function keys(mixed $object): array
    {
        $keys = [];

        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($this->ensureObject('keys', 1, $object) as $key => $value) {
            $this->charge(1);
            $keys[] = (string) $key;
        }

        return $keys;
    }

    /**
     * Return the values of an object.
     *
     * @return list<mixed>
     */
    protected function values(mixed $value): array
    {
        $values = [];

        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($this->ensureObject('values', 1, $value) as $element) {
            $this->charge(1);
            $values[] = $element;
        }

        return $values;
    }

    /**
     * Return the length of a string in characters, or of an array or object.
     */
    protected function length(mixed $value): int
    {
        if (is_string($value)) {
            return $this->characters($value);
        }

        if (is_array($value) || $value instanceof stdClass) {
            return $this->size($value);
        }

        throw $this->invalidArgument('length', 1, 'a string, an array or an object', $value);
    }

    /**
     * Apply an expression to each element of a list.
     *
     * @return list<mixed>
     */
    protected function map(mixed $expression, mixed $values): array
    {
        $expression = $this->ensureExpression('map', 1, $expression);
        $mapped = [];

        foreach ($this->ensureArray('map', 2, $values) as $value) {
            $mapped[] = $expression($value);
        }

        return $mapped;
    }

    /**
     * Return the first greatest (direction 1) or least (direction -1) element of a list.
     */
    protected function extreme(string $function, mixed $values, int $direction): int|float|string|null
    {
        $type = null;
        $extreme = null;

        foreach ($this->ensureArray($function, 1, $values) as $value) {
            $type = $this->ensureComparable($function, $value, $type);

            if ($extreme === null || $this->compare($value, $extreme) * $direction > 0) {
                $extreme = $value;
            }
        }

        return $extreme;
    }

    /**
     * Return the first element with the greatest (direction 1) or least (direction -1) key.
     */
    protected function extremeBy(string $function, mixed $values, mixed $expression, int $direction): mixed
    {
        $values = $this->ensureArray($function, 1, $values);
        $expression = $this->ensureExpression($function, 2, $expression);
        $type = null;
        $extreme = null;
        $extremeKey = null;

        foreach ($values as $value) {
            $key = $expression($value);
            $type = $this->ensureComparable($function, $key, $type, expression: true);

            if ($extremeKey === null || $this->compare($key, $extremeKey) * $direction > 0) {
                $extreme = $value;
                $extremeKey = $key;
            }
        }

        return $extreme;
    }

    /**
     * Sort a list of numbers or strings, keeping equal elements in order.
     *
     * @return list<float|int|string>
     */
    protected function sort(mixed $values): array
    {
        $values = $this->ensureArray('sort', 1, $values);
        $this->charge(count($values));
        $type = null;

        foreach ($values as $value) {
            $type = $this->ensureComparable('sort', $value, $type);
        }

        // PHP's sort has no worst-case bound, so each comparison is charged.
        /** @var list<float|int|string> $values */
        usort($values, $this->compare(...));

        return $values;
    }

    /**
     * Sort a list by an expression evaluated once per element, keeping equal keys in order.
     *
     * @return list<mixed>
     */
    protected function sortBy(mixed $values, mixed $expression): array
    {
        $values = $this->ensureArray('sort_by', 1, $values);
        $expression = $this->ensureExpression('sort_by', 2, $expression);
        $this->charge(count($values));
        $keys = [];
        $type = null;

        foreach ($values as $value) {
            $keys[] = $key = $expression($value);
            $type = $this->ensureComparable('sort_by', $key, $type, expression: true);
        }

        /** @var list<float|int|string> $keys */
        $order = array_keys($values);
        usort($order, fn (int $left, int $right): int => $this->compare($keys[$left], $keys[$right]));

        return array_map(static fn (int $index): mixed => $values[$index], $order);
    }

    /**
     * Compare two numbers or two strings, charging for the comparison.
     */
    protected function compare(int|float|string $left, int|float|string $right): int
    {
        if (is_string($left) && is_string($right)) {
            $this->charge(max(1, $this->byteUnits(max(strlen($left), strlen($right)))));

            return strcmp($left, $right);
        }

        $this->charge(1);

        return $left <=> $right;
    }

    /**
     * Merge objects, later members replacing earlier ones, without changing the operands.
     *
     * @param list<mixed> $objects
     * @return array<string, mixed>|stdClass
     */
    protected function merge(array $objects): array|stdClass
    {
        $merged = $this->associative ? [] : new stdClass;

        foreach ($objects as $index => $object) {
            $position = $index + 1;

            // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
            foreach ($this->ensureObject('merge', $position, $object) as $key => $value) {
                $this->charge(1);
                $key = (string) $key;

                if (is_array($merged)) {
                    if ($object instanceof stdClass && is_int(array_key_first([$key => true]))) {
                        throw new EvaluationException("Argument {$position} of merge() has a property name that cannot be an array key in associative mode.");
                    }

                    $merged[$key] = $value;
                } else {
                    if (str_starts_with($key, "\0")) {
                        throw new EvaluationException("Argument {$position} of merge() has a key that cannot be an object property.");
                    }

                    $merged->{$key} = $value;
                }
            }
        }

        return $merged;
    }

    /**
     * Reverse a list or a string.
     *
     * @return list<mixed>|string
     */
    protected function reverse(mixed $value): array|string
    {
        if ($this->isArray($value)) {
            $this->charge(count($value));

            return array_reverse($value);
        }

        $string = $this->ensureString('reverse', 1, $value, 'an array or a string');
        $characters = $this->characters($string);

        if ($characters === strlen($string)) {
            $this->charge($this->byteUnits($characters));

            return strrev($string);
        }

        $this->charge($characters);

        return implode('', array_reverse(mb_str_split($string, 1, 'UTF-8')));
    }

    /**
     * Return a Python-style slice of a list, visiting only the positions it returns.
     *
     * @param list<mixed> $values
     * @return list<mixed>
     */
    public function slice(array $values, ?int $start, ?int $stop, ?int $step): array
    {
        [$start, $stop, $step] = self::adjustSlice(count($values), $start, $stop, $step);
        $positions = $step > 0
            ? ($start < $stop ? intdiv($stop - $start - 1, $step) + 1 : 0)
            : ($start > $stop ? 1 - intdiv($start - $stop - 1, $step) : 0);
        $this->charge($positions);
        $slice = [];

        for ($position = 0; $position < $positions; ++$position) {
            $slice[] = $values[$start + $position * $step];
        }

        return $slice;
    }

    /**
     * Resolve a slice's start, stop and step against a length.
     *
     * @return array{int, int, int}
     */
    protected static function adjustSlice(int $length, ?int $start, ?int $stop, ?int $step): array
    {
        if ($step === null) {
            $step = 1;
        } elseif ($step === 0) {
            throw new EvaluationException('The slice step may not be zero.');
        }

        if ($start === null) {
            $start = $step < 0 ? $length - 1 : 0;
        } else {
            $start = self::adjustEndpoint($length, $start, $step);
        }

        if ($stop === null) {
            $stop = $step < 0 ? -1 : $length;
        } else {
            $stop = self::adjustEndpoint($length, $stop, $step);
        }

        return [$start, $stop, $step];
    }

    /**
     * Clamp a slice endpoint to a length.
     */
    protected static function adjustEndpoint(int $length, int $endpoint, int $step): int
    {
        if ($endpoint < 0) {
            $endpoint += $length;

            if ($endpoint < 0) {
                $endpoint = $step < 0 ? -1 : 0;
            }
        } elseif ($endpoint >= $length) {
            $endpoint = $step < 0 ? $length - 1 : $length;
        }

        return $endpoint;
    }

    /**
     * Convert a number or a JSON number string to a number.
     */
    protected function toNumber(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $this->charge($this->byteUnits(strlen($value)));

        if (preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D', $value) !== 1) {
            return null;
        }

        $number = json_decode($value);

        return is_float($number) && ! is_finite($number) ? null : $number;
    }

    /**
     * Encode a value as a JSON string; strings are returned as they are.
     */
    protected function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        $this->measure($value);

        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new EvaluationException('The to_string() argument could not be encoded as JSON.', previous: $exception);
        }
    }

    /**
     * Determine whether two values are equal as JSON, charging for each value compared.
     */
    public function equals(mixed $left, mixed $right): bool
    {
        $this->charge(1);
        $type = $this->type($left);

        if ($type !== $this->type($right)) {
            // Associative decoding cannot tell an empty object from an empty array.
            return $this->associative && $this->isEmpty($left) && $this->isEmpty($right);
        }

        switch ($type) {
            case 'number':
                return $left == $right;
            case 'string':
                $this->charge($this->byteUnits(max(strlen($left), strlen($right))));

                return $left === $right;
            case 'array':
                if (count($left) !== count($right)) {
                    return false;
                }

                foreach ($left as $index => $element) {
                    if (! $this->equals($element, $right[$index])) {
                        return false;
                    }
                }

                return true;
            case 'object':
                if ($this->size($left) !== $this->size($right)) {
                    return false;
                }

                foreach ($left as $key => $element) {
                    if (is_array($right)) {
                        if (! array_key_exists($key, $right) || ! $this->equals($element, $right[$key])) {
                            return false;
                        }
                    } elseif (! property_exists($right, (string) $key) || ! $this->equals($element, $right->{$key})) {
                        return false;
                    }
                }

                return true;
            default:
                return $left === $right;
        }
    }

    /**
     * Copy a literal's objects, so a result never shares the compiled AST's objects.
     *
     * @param-out bool $copied
     */
    public function copyObjects(mixed $value, bool &$copied = false): mixed
    {
        if ($value instanceof stdClass) {
            $copied = true;
            $copy = new stdClass;

            foreach ($value as $name => $property) { // @phpstan-ignore foreach.nonIterable (stdClass yields its properties.)
                $this->charge(1);
                $copy->{$name} = $this->copyObjects($property);
            }

            return $copy;
        }

        if (is_array($value)) {
            // Arrays without objects stay shared; PHP copies them on write.
            foreach ($value as $key => $element) {
                $this->charge(1);
                $elementCopied = false;
                $element = $this->copyObjects($element, $elementCopied);

                if ($elementCopied) {
                    $value[$key] = $element;
                    $copied = true;
                }
            }
        }

        return $value;
    }

    /**
     * Charge for a value's encoded size, and reject values that are not JSON.
     */
    protected function measure(mixed $value): void
    {
        if (! is_array($value) && ! $value instanceof stdClass) {
            $this->charge($this->scalarUnits($value));
            if (is_string($value)) {
                $this->checkUtf8($value);
            }

            return;
        }

        $this->charge(1);

        // This loop visits every value of a result, so it computes and spends
        // units inline rather than through method calls; each value is charged
        // before the next is read, and a container before it is entered.
        // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
        foreach ($value as $key => $element) {
            if (is_string($key)) {
                $this->charge($this->byteUnits(self::ENCODED_BYTE_GROWTH * strlen($key)));
                $this->checkUtf8($key);
            }

            if (is_array($element) || $element instanceof stdClass) {
                $this->measure($element);

                continue;
            }

            if (is_int($element) || is_bool($element) || $element === null) {
                $units = 1;
            } elseif (is_string($element)) {
                $units = 1 + intdiv(self::ENCODED_BYTE_GROWTH * strlen($element) + 63, 64);
            } else {
                $units = $this->scalarUnits($element);
            }

            $this->remaining -= $units;

            if ($this->remaining < 0) {
                throw $this->exhausted();
            }

            if (is_string($element)) {
                $this->checkUtf8($element);
            }
        }
    }

    private function checkUtf8(string $value): void
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new EvaluationException('The JMESPath result contains a string that is not valid UTF-8.');
        }
    }

    /**
     * Return the encoded-size units of a scalar, rejecting values that are not JSON.
     */
    protected function scalarUnits(mixed $value): int
    {
        if (is_string($value)) {
            return 1 + $this->byteUnits(self::ENCODED_BYTE_GROWTH * strlen($value));
        }

        if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return 1;
        }

        throw new EvaluationException(sprintf(
            'The JMESPath expression produced a value that is not JSON [%s].',
            is_float($value) ? 'non-finite number' : get_debug_type($value),
        ));
    }

    /**
     * Return a string's length in characters, charging for the scan.
     */
    protected function characters(string $string): int
    {
        $this->charge($this->byteUnits(strlen($string)));

        return mb_strlen($string, 'UTF-8');
    }

    /**
     * Return the number of members in an array or object, charging for each property counted.
     *
     * @param array<mixed>|stdClass $value
     */
    protected function size(array|stdClass $value): int
    {
        if (is_array($value)) {
            return count($value);
        }

        // An object has no constant-time count, and get_object_vars() would scan it before any charge.
        $size = 0;

        foreach ($value as $property) { // @phpstan-ignore foreach.nonIterable (stdClass yields its properties.)
            $this->charge(1);
            ++$size;
        }

        return $size;
    }

    /**
     * Return the JMESPath type of a value.
     */
    protected function type(mixed $value): string
    {
        return match (true) {
            is_string($value) => 'string',
            is_int($value), is_float($value) => 'number',
            is_bool($value) => 'boolean',
            $value === null => 'null',
            $value instanceof stdClass => 'object',
            is_array($value) => $this->isArray($value) ? 'array' : 'object',
            $value instanceof Closure => 'expression',
            default => get_debug_type($value),
        };
    }

    /**
     * Determine whether a value is a JSON array.
     *
     * Supported arrays are lists or maps with only string keys, so the first key decides.
     *
     * @phpstan-assert-if-true list<mixed> $value
     */
    public function isArray(mixed $value): bool
    {
        return is_array($value) && ($value === [] || array_key_first($value) === 0);
    }

    /**
     * Determine whether a value is a JSON object.
     *
     * @phpstan-assert-if-true array<mixed>|stdClass $value
     */
    public function isObject(mixed $value): bool
    {
        if (is_array($value)) {
            return $value === [] ? $this->associative : array_key_first($value) !== 0;
        }

        return $value instanceof stdClass;
    }

    /**
     * Determine whether a value is an empty array or object.
     */
    protected function isEmpty(mixed $value): bool
    {
        return $value === [] || ($value instanceof stdClass && ! $this->isTruthy($value));
    }

    /**
     * Determine whether a value is truthy: not false, null, or an empty string, array or object.
     */
    public function isTruthy(mixed $value): bool
    {
        if ($value instanceof stdClass) {
            // Stop at the first property; counting them all would scan the whole object.
            foreach ($value as $property) { // @phpstan-ignore foreach.nonIterable (stdClass yields its properties.)
                return true;
            }

            return false;
        }

        return $value !== null && $value !== false && $value !== '' && $value !== [];
    }

    /**
     * Ensure a function argument is a JSON array.
     *
     * @return list<mixed>
     */
    protected function ensureArray(string $function, int $position, mixed $value, string $expected = 'an array'): array
    {
        if (! $this->isArray($value)) {
            throw $this->invalidArgument($function, $position, $expected, $value);
        }

        return $value;
    }

    /**
     * Ensure a function argument is a JSON object.
     *
     * @return array<mixed>|stdClass
     */
    protected function ensureObject(string $function, int $position, mixed $value, string $expected = 'an object'): array|stdClass
    {
        if (! $this->isObject($value)) {
            throw $this->invalidArgument($function, $position, $expected, $value);
        }

        return $value;
    }

    /**
     * Ensure a function argument is a string.
     */
    protected function ensureString(string $function, int $position, mixed $value, string $expected = 'a string'): string
    {
        if (! is_string($value)) {
            throw $this->invalidArgument($function, $position, $expected, $value);
        }

        return $value;
    }

    /**
     * Ensure a function argument is a number.
     */
    protected function ensureNumber(string $function, int $position, mixed $value): int|float
    {
        if (! is_int($value) && ! is_float($value)) {
            throw $this->invalidArgument($function, $position, 'a number', $value);
        }

        return $value;
    }

    /**
     * Ensure a function argument is an expression reference.
     */
    protected function ensureExpression(string $function, int $position, mixed $value): Closure
    {
        if (! $value instanceof Closure) {
            throw $this->invalidArgument($function, $position, 'an expression reference', $value);
        }

        return $value;
    }

    /**
     * Ensure a value continues a sequence of only numbers or only strings, and return its type.
     */
    protected function ensureComparable(string $function, mixed $value, ?string $type, bool $expression = false): string
    {
        $valueType = $this->type($value);

        if (($valueType === 'number' || $valueType === 'string') && ($type === null || $type === $valueType)) {
            return $valueType;
        }

        if ($expression) {
            throw new EvaluationException("The expression in argument 2 of {$function}() must return only numbers or only strings; {$valueType} returned.");
        }

        throw $this->invalidElement($function, 'numbers or only strings', $value);
    }

    /**
     * Create the exception for a function argument of the wrong type.
     */
    protected function invalidArgument(string $function, int $position, string $expected, mixed $value): EvaluationException
    {
        return new EvaluationException("Argument {$position} of {$function}() must be {$expected}; {$this->type($value)} given.");
    }

    /**
     * Create the exception for a list element of the wrong type.
     */
    protected function invalidElement(string $function, string $expected, mixed $value, int $position = 1): EvaluationException
    {
        return new EvaluationException("Argument {$position} of {$function}() must contain only {$expected}; {$this->type($value)} found.");
    }

    /**
     * Return the work units for a number of bytes, rounded up.
     */
    protected function byteUnits(int $bytes): int
    {
        return intdiv($bytes + 63, 64);
    }

    /**
     * Spend work units, failing once the allowance runs out.
     *
     * @throws ExpressionBudgetExceededException
     */
    public function charge(int $units): void
    {
        $this->remaining -= $units;

        if ($this->remaining < 0) {
            throw $this->exhausted();
        }
    }

    /**
     * Create the exception for an exhausted allowance.
     */
    public function exhausted(): ExpressionBudgetExceededException
    {
        return new ExpressionBudgetExceededException(
            "The JMESPath expression exceeded its budget of [{$this->workUnits}] work units.",
        );
    }
}
