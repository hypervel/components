<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use Closure;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use stdClass;

use function array_key_first;
use function array_map;
use function count;
use function is_array;

/**
 * Compiles a JMESPath AST into a program of closures, one for each node.
 *
 * A program captures only its child closures and constants, so it is immutable and may be
 * shared by concurrent searches; each search passes in its own Evaluation, which holds the
 * work budget. Every node spends one unit before it runs, decremented inline because this
 * is the hottest path of every search.
 *
 * @internal
 *
 * Lexical scoping follows jmespath.php commit 8346b99d0670964111b5abddd5b6abc84576224c.
 *
 * Derived from TreeInterpreter in mtdowling/jmespath.php 2.9.2
 * (https://github.com/jmespath/jmespath.php, commit 2157c5e50e813ec6a96c1eed3be7f64a20fb32a8),
 * which is distributed under the following license:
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
class Compiler
{
    /**
     * Create a compiler for one representation and set of functions.
     *
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     */
    public function __construct(
        protected bool $associative,
        protected ExpressionFunctions $functions,
    ) {
    }

    /**
     * Compile an AST node into a program.
     *
     * @param array<string, mixed> $node
     * @return Closure(mixed, Evaluation): mixed
     */
    public function compile(array $node): Closure
    {
        return match ($node['type']) {
            'field' => $this->field($node['value']),
            'subexpression', 'pipe' => $this->chain($node),
            'index' => $this->index($node['value']),
            'projection' => $this->projection($node),
            'flatten' => $this->flatten($node),
            'literal' => $this->literal($node['value']),
            'current' => $this->current(),
            'variable' => $this->variable($node['value']),
            'let' => $this->let($node),
            'or' => $this->or($node),
            'and' => $this->and($node),
            'not' => $this->not($node),
            'multi_select_list' => $this->multiSelectList($node),
            'multi_select_hash' => $this->multiSelectHash($node),
            'comparator' => $this->comparator($node),
            'condition' => $this->condition($node),
            'function' => $this->function($node),
            'slice' => $this->slice($node['value']),
            'expref' => $this->expressionReference($node),
            default => throw new EvaluationException("Unknown node type: {$node['type']}"),
        };
    }

    /**
     * Compile a field lookup.
     */
    protected function field(string $name): Closure
    {
        if ($this->associative) {
            // Associative decoding turns an object named "0", "1"... into a list,
            // so this mode still reads a list's keys.
            return static function (mixed $value, Evaluation $evaluation) use ($name): mixed {
                if (--$evaluation->remaining < 0) {
                    throw $evaluation->exhausted();
                }

                if (is_array($value)) {
                    return $value[$name] ?? null;
                }

                return $value instanceof stdClass ? $value->{$name} ?? null : null;
            };
        }

        return static function (mixed $value, Evaluation $evaluation) use ($name): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            // A list has no fields; an empty array has none either way.
            if (is_array($value)) {
                return array_key_first($value) === 0 ? null : $value[$name] ?? null;
            }

            return $value instanceof stdClass ? $value->{$name} ?? null : null;
        };
    }

    /**
     * Compile a subexpression or pipe, which applies its right side to its left side's result.
     *
     * @param array<string, mixed> $node
     */
    protected function chain(array $node): Closure
    {
        $left = $this->compile($node['children'][0]);
        $right = $this->compile($node['children'][1]);

        return static function (mixed $value, Evaluation $evaluation) use ($left, $right): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            return $right($left($value, $evaluation), $evaluation);
        };
    }

    /**
     * Compile an index into a list, counting negative indexes from the end.
     */
    protected function index(int $index): Closure
    {
        return static function (mixed $value, Evaluation $evaluation) use ($index): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            if (! $evaluation->isArray($value)) {
                return null;
            }

            return $value[$index >= 0 ? $index : $index + count($value)] ?? null;
        };
    }

    /**
     * Compile a projection over a list or object's values, keeping its non-null results.
     *
     * @param array<string, mixed> $node
     */
    protected function projection(array $node): Closure
    {
        $left = $this->compile($node['children'][0]);
        $from = $node['from'] ?? null;

        // A projection that keeps its elements (`[*]`, `[]`, slices) needs no visit
        // for each. Arrays are counted in constant time; an object's properties are
        // charged as they are read.
        if ($node['children'][1]['type'] === 'current') {
            return static function (mixed $value, Evaluation $evaluation) use ($left, $from): mixed {
                if (--$evaluation->remaining < 0) {
                    throw $evaluation->exhausted();
                }

                $values = $left($value, $evaluation);

                if (! self::projectable($evaluation, $from, $values)) {
                    return null;
                }

                $counted = is_array($values);

                if ($counted) {
                    $evaluation->charge(count($values));
                }

                $collected = [];

                // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
                foreach ($values as $element) {
                    if (! $counted) {
                        $evaluation->charge(1);
                    }

                    if ($element !== null) {
                        $collected[] = $element;
                    }
                }

                return $collected;
            };
        }

        $right = $this->compile($node['children'][1]);

        return static function (mixed $value, Evaluation $evaluation) use ($left, $right, $from): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            $values = $left($value, $evaluation);

            if (! self::projectable($evaluation, $from, $values)) {
                return null;
            }

            // Each element's visit to the right-hand side charges for it.
            $collected = [];

            // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
            foreach ($values as $element) {
                $result = $right($element, $evaluation);

                if ($result !== null) {
                    $collected[] = $result;
                }
            }

            return $collected;
        };
    }

    /**
     * Determine whether a projection's left side can be projected.
     *
     * @phpstan-assert-if-true array<mixed>|stdClass $values
     */
    protected static function projectable(Evaluation $evaluation, ?string $from, mixed $values): bool
    {
        return match ($from) {
            'object' => $evaluation->isObject($values),
            'array' => $evaluation->isArray($values),
            default => is_array($values) || $values instanceof stdClass,
        };
    }

    /**
     * Compile a flatten, which splices each list element into its parent list.
     *
     * @param array<string, mixed> $node
     */
    protected function flatten(array $node): Closure
    {
        $child = $this->compile($node['children'][0]);

        return static function (mixed $value, Evaluation $evaluation) use ($child): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            $values = $child($value, $evaluation);

            if (! $evaluation->isArray($values)) {
                return null;
            }

            // Each element costs one unit, and a list its further elements.
            $evaluation->charge(count($values));
            $merged = [];

            foreach ($values as $element) {
                if (! $evaluation->isArray($element)) {
                    $merged[] = $element;

                    continue;
                }

                if (count($element) > 1) {
                    $evaluation->charge(count($element) - 1);
                }

                foreach ($element as $item) {
                    $merged[] = $item;
                }
            }

            return $merged;
        };
    }

    /**
     * Compile a literal, copying its objects on each search so no result shares the program's.
     */
    protected function literal(mixed $literal): Closure
    {
        if (self::containsObject($literal)) {
            return static function (mixed $value, Evaluation $evaluation) use ($literal): mixed {
                if (--$evaluation->remaining < 0) {
                    throw $evaluation->exhausted();
                }

                return $evaluation->copyObjects($literal);
            };
        }

        return static function (mixed $value, Evaluation $evaluation) use ($literal): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            return $literal;
        };
    }

    /**
     * Determine whether a literal holds an object anywhere.
     */
    protected static function containsObject(mixed $value): bool
    {
        if ($value instanceof stdClass) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $element) {
                if (self::containsObject($element)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Compile the current node, `@`.
     */
    protected function current(): Closure
    {
        return static function (mixed $value, Evaluation $evaluation): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            return $value;
        };
    }

    /**
     * Compile a lookup in the lexical scope where this node runs.
     */
    protected function variable(string $name): Closure
    {
        return static function (mixed $value, Evaluation $evaluation) use ($name): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            return $evaluation->variable($name);
        };
    }

    /**
     * Evaluate all bindings in the enclosing scope before entering the body.
     *
     * @param array<string, mixed> $node
     */
    protected function let(array $node): Closure
    {
        $bindings = [];
        foreach ($node['children'][0]['children'] as $binding) {
            $bindings[] = [$binding['value'], $this->compile($binding['children'][0])];
        }
        $body = $this->compile($node['children'][1]);

        return static function (mixed $value, Evaluation $evaluation) use ($bindings, $body): mixed {
            $evaluation->charge(2 + count($bindings)); // The let, bindings list and binding nodes.
            $variables = [];
            foreach ($bindings as [$name, $expression]) {
                $variables[$name] = $expression($value, $evaluation);
            }

            return $body($value, $evaluation->withScope($variables));
        };
    }

    /**
     * Compile an or-expression, which returns its left side when truthy and its right side otherwise.
     *
     * @param array<string, mixed> $node
     */
    protected function or(array $node): Closure
    {
        $left = $this->compile($node['children'][0]);
        $right = $this->compile($node['children'][1]);

        return static function (mixed $value, Evaluation $evaluation) use ($left, $right): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            $result = $left($value, $evaluation);

            return $evaluation->isTruthy($result) ? $result : $right($value, $evaluation);
        };
    }

    /**
     * Compile an and-expression, which returns its right side when its left side is truthy.
     *
     * @param array<string, mixed> $node
     */
    protected function and(array $node): Closure
    {
        $left = $this->compile($node['children'][0]);
        $right = $this->compile($node['children'][1]);

        return static function (mixed $value, Evaluation $evaluation) use ($left, $right): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            $result = $left($value, $evaluation);

            return $evaluation->isTruthy($result) ? $right($value, $evaluation) : $result;
        };
    }

    /**
     * Compile a not-expression.
     *
     * @param array<string, mixed> $node
     */
    protected function not(array $node): Closure
    {
        $child = $this->compile($node['children'][0]);

        return static function (mixed $value, Evaluation $evaluation) use ($child): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            return ! $evaluation->isTruthy($child($value, $evaluation));
        };
    }

    /**
     * Compile a multi-select list.
     *
     * @param array<string, mixed> $node
     */
    protected function multiSelectList(array $node): Closure
    {
        $children = array_map($this->compile(...), $node['children']);
        $count = count($children);

        return static function (mixed $value, Evaluation $evaluation) use ($children, $count): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            if ($value === null) {
                return null;
            }

            $evaluation->charge($count);
            $collected = [];

            foreach ($children as $child) {
                $collected[] = $child($value, $evaluation);
            }

            return $collected;
        };
    }

    /**
     * Compile a multi-select hash, building an array or stdClass object for the representation.
     *
     * @param array<string, mixed> $node
     */
    protected function multiSelectHash(array $node): Closure
    {
        $pairs = [];

        foreach ($node['children'] as $pair) {
            $pairs[] = [$pair['value'], $this->compile($pair['children'][0])];
        }

        $count = count($pairs);
        $associative = $this->associative;

        return static function (mixed $value, Evaluation $evaluation) use ($pairs, $count, $associative): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            if ($value === null) {
                return null;
            }

            $evaluation->charge($count);

            if ($associative) {
                $collected = [];

                foreach ($pairs as [$key, $child]) {
                    $collected[$key] = $child($value, $evaluation);
                }

                return $collected;
            }

            $collected = new stdClass;

            foreach ($pairs as [$key, $child]) {
                $collected->{$key} = $child($value, $evaluation);
            }

            return $collected;
        };
    }

    /**
     * Compile a comparison.
     *
     * @param array<string, mixed> $node
     */
    protected function comparator(array $node): Closure
    {
        $left = $this->compile($node['children'][0]);
        $right = $this->compile($node['children'][1]);
        $operator = $node['value'];

        return static function (mixed $value, Evaluation $evaluation) use ($left, $right, $operator): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            $leftValue = $left($value, $evaluation);
            $rightValue = $right($value, $evaluation);

            return match ($operator) {
                '==' => $evaluation->equals($leftValue, $rightValue),
                '!=' => ! $evaluation->equals($leftValue, $rightValue),
                default => Evaluation::compareNumbers($leftValue, $rightValue, $operator),
            };
        };
    }

    /**
     * Compile a filter condition, which returns its right side when its left side is truthy.
     *
     * @param array<string, mixed> $node
     */
    protected function condition(array $node): Closure
    {
        $test = $this->compile($node['children'][0]);
        $then = $this->compile($node['children'][1]);

        return static function (mixed $value, Evaluation $evaluation) use ($test, $then): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            return $evaluation->isTruthy($test($value, $evaluation)) ? $then($value, $evaluation) : null;
        };
    }

    /**
     * Compile a function call, resolving the function by name when compiled.
     *
     * @param array<string, mixed> $node
     */
    protected function function(array $node): Closure
    {
        $name = $node['value'];
        $function = $this->functions->find($name)
            ?? throw new EvaluationException("Call to undefined function {$name}().");
        $arguments = array_map($this->compile(...), $node['children']);

        if ($function->callback === null) {
            return static function (mixed $value, Evaluation $evaluation) use ($name, $arguments): mixed {
                if (--$evaluation->remaining < 0) {
                    throw $evaluation->exhausted();
                }

                $values = [];

                foreach ($arguments as $argument) {
                    $values[] = $argument($value, $evaluation);
                }

                return $evaluation->call($name, $values);
            };
        }

        return static function (mixed $value, Evaluation $evaluation) use ($function, $arguments): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            $values = [];

            foreach ($arguments as $argument) {
                $values[] = $argument($value, $evaluation);
            }

            return $evaluation->callExtension($function, $values);
        };
    }

    /**
     * Compile a slice.
     *
     * @param array{?int, ?int, ?int} $slice
     */
    protected function slice(array $slice): Closure
    {
        [$start, $stop, $step] = $slice;

        return static function (mixed $value, Evaluation $evaluation) use ($start, $stop, $step): mixed {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            // The parser places every slice inside an array projection, which
            // discards anything but a list, so strings are never sliced.
            return $evaluation->isArray($value) ? $evaluation->slice($value, $start, $stop, $step) : null;
        };
    }

    /**
     * Compile an expression reference into a closure over the searching evaluation.
     *
     * @param array<string, mixed> $node
     */
    protected function expressionReference(array $node): Closure
    {
        $child = $this->compile($node['children'][0]);

        return static function (mixed $value, Evaluation $evaluation) use ($child): Closure {
            if (--$evaluation->remaining < 0) {
                throw $evaluation->exhausted();
            }

            return static fn (mixed $element): mixed => $child($element, $evaluation);
        };
    }
}
