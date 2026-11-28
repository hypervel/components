<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules\Validation;

use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;

use function array_any;
use function array_key_last;
use function array_map;
use function array_push;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function sprintf;
use function str_contains;
use function strtolower;
use function trim;
use function var_export;

/**
 * Finds the validation rule strings the framework splits at "|", where they are written.
 *
 * The validator splits a string given as one attribute's rules, but never the strings of a
 * rules array, so `['regex:/a|b/']` keeps its pattern.
 *
 * @phpstan-type Shape self::MAP|self::SET|self::ANY_OF|self::PROMPT
 */
#[AutowiredService]
class ValidationRuleHelper
{
    /**
     * Attributes mapped to their rules, as Validator::make() takes them.
     */
    public const string MAP = 'map';

    /**
     * One attribute's rules.
     */
    public const string SET = 'set';

    /**
     * Rule::anyOf()'s alternatives: rules mapped by attribute when keyed, otherwise one set of rules.
     */
    public const string ANY_OF = 'anyOf';

    /**
     * A prompt's validate argument: one set of rules, or a keyed array whose first value is one.
     */
    public const string PROMPT = 'prompt';

    /**
     * Get the argument values the call passes for the given parameter, none when an argument is unpacked.
     *
     * @param array<Arg> $arguments
     * @param list<ParametersAcceptor> $variants
     *
     * @return list<Expr>
     */
    public function getArgumentValues(array $arguments, array $variants, string $parameter, Scope $scope): array
    {
        if (array_any($arguments, static fn (Arg $argument): bool => $argument->unpack)) {
            return [];
        }

        $parameters = ParametersAcceptorSelector::selectFromArgs($scope, $arguments, $variants)->getParameters();
        $last = $parameters === [] ? null : $parameters[array_key_last($parameters)];
        $values = [];

        // Positional arguments come first, and those past the last parameter belong to it when it is variadic.
        foreach (array_values($arguments) as $position => $argument) {
            $positional = $parameters[$position] ?? ($last?->isVariadic() ? $last : null);

            if (($argument->name?->toString() ?? $positional?->getName()) === $parameter) {
                $values[] = $argument->value;
            }
        }

        return $values;
    }

    /**
     * Report the rule strings in a validation value of the given shape that are split at "|".
     *
     * @param Shape $shape
     *
     * @return list<IdentifierRuleError>
     */
    public function check(Expr $value, string $shape, Scope $scope): array
    {
        return match ($shape) {
            self::MAP => $this->checkMap($value, $scope),
            self::SET => $this->checkString($value, $scope),
            self::ANY_OF => $this->checkAlternatives($value, $scope),
            self::PROMPT => $this->checkPrompt($value, $scope),
        };
    }

    /**
     * Report the split rule strings among the values of an array literal.
     *
     * @return list<IdentifierRuleError>
     */
    private function checkMap(Expr $value, Scope $scope): array
    {
        if (! $value instanceof Array_) {
            return [];
        }

        $errors = [];

        foreach ($value->items as $item) {
            if (! $item->unpack) {
                array_push($errors, ...$this->checkString($item->value, $scope));
            }
        }

        return $errors;
    }

    /**
     * Report the split rule strings among Rule::anyOf()'s alternatives, read as AnyOf::passes() reads them.
     *
     * @return list<IdentifierRuleError>
     */
    private function checkAlternatives(Expr $value, Scope $scope): array
    {
        if (! $value instanceof Array_) {
            return [];
        }

        $errors = [];

        foreach ($value->items as $item) {
            if ($item->unpack) {
                continue;
            }

            $alternative = $item->value;

            array_push($errors, ...match (true) {
                ! $alternative instanceof Array_ => $this->checkString($alternative, $scope),
                $scope->getType($alternative)->isList()->no() => $this->checkMap($alternative, $scope),
                default => [],
            });
        }

        return $errors;
    }

    /**
     * Report a split rule string given as a prompt's rules, read as validatePrompt() reads them.
     *
     * @return list<IdentifierRuleError>
     */
    private function checkPrompt(Expr $value, Scope $scope): array
    {
        if (! $value instanceof Array_) {
            return $this->checkString($value, $scope);
        }

        // A keyed array names the attribute with its first key and gives the rules as its first value.
        $first = $value->items[0] ?? null;

        return $first !== null && ! $first->unpack && $scope->getType($value)->isList()->no()
            ? $this->checkString($first->value, $scope)
            : [];
    }

    /**
     * Report a rule string that is split at "|".
     *
     * @return list<IdentifierRuleError>
     */
    private function checkString(Expr $value, Scope $scope): array
    {
        $type = $scope->getType($value);

        $strings = $type->getConstantStrings();

        if ($type->isString()->yes() && $strings !== []) {
            foreach ($strings as $string) {
                $rules = $string->getValue();

                if (str_contains($rules, '|')) {
                    // One of several values has no single replacement to name.
                    return [$this->buildError($value, count($strings) === 1 ? $rules : null)];
                }
            }

            return [];
        }

        if (! $value instanceof Concat && ! $value instanceof InterpolatedString) {
            return [];
        }

        return $this->containsKnownPipe($value, $scope) ? [$this->buildError($value, null)] : [];
    }

    /**
     * Determine whether a known part of a built string contains a pipe.
     */
    private function containsKnownPipe(Expr|InterpolatedStringPart $value, Scope $scope): bool
    {
        if ($value instanceof InterpolatedStringPart) {
            return str_contains($value->value, '|');
        }

        if ($value instanceof Concat) {
            return $this->containsKnownPipe($value->left, $scope) || $this->containsKnownPipe($value->right, $scope);
        }

        if ($value instanceof InterpolatedString) {
            return array_any($value->parts, fn (Expr|InterpolatedStringPart $part): bool => $this->containsKnownPipe($part, $scope));
        }

        $strings = $scope->getType($value)->getConstantStrings();

        return count($strings) === 1 && str_contains($strings[0]->getValue(), '|');
    }

    /**
     * Determine whether a rule string's name is a regex rule, as ValidationRuleParser::ruleIsRegex() matches it.
     */
    private function isRegex(string $rule): bool
    {
        return in_array(strtolower(explode(':', $rule, 2)[0]), ['regex', 'not_regex', 'notregex'], true);
    }

    /**
     * Build the error for split rules, with the array to use when the rules are known and splitting them is unambiguous.
     */
    private function buildError(Expr $value, ?string $rules): IdentifierRuleError
    {
        $segments = $rules === null ? [] : explode('|', $rules);
        // A regex is split at its own "|", so where it ends is unknown.
        $regex = array_any($segments, $this->isRegex(...));
        $unambiguous = $rules !== null
            && ! $regex
            && ! array_any($segments, static fn (string $segment): bool => $segment === '' || $segment !== trim($segment));

        $error = RuleErrorBuilder::message(match (true) {
            $rules === null => 'Validation rules are pipe-separated; list them in an array.',
            $unambiguous => sprintf(
                'Validation rules %s are pipe-separated; list them in an array: [%s].',
                var_export($rules, true),
                implode(', ', array_map(static fn (string $segment): string => var_export($segment, true), $segments)),
            ),
            default => sprintf('Validation rules %s are pipe-separated; list them in an array.', var_export($rules, true)),
        })
            ->identifier('hypervel.pipeSeparatedValidationRules')
            ->line($value->getStartLine());

        if ($regex) {
            $error->addTip('A regex containing "|" must be its own array element.');
        }

        if ($unambiguous && $value instanceof String_) {
            $error->fixNode($value, static function (String_ $string): Array_ {
                // The fixer passes its own copy of the string; the new elements keep its quoting.
                $attributes = in_array($string->getAttribute('kind'), [String_::KIND_SINGLE_QUOTED, String_::KIND_DOUBLE_QUOTED], true)
                    ? ['kind' => $string->getAttribute('kind')]
                    : [];

                return new Array_(
                    array_map(static fn (string $segment): ArrayItem => new ArrayItem(new String_($segment, $attributes)), explode('|', $string->value)),
                    ['kind' => Array_::KIND_SHORT],
                );
            });
        }

        return $error->build();
    }
}
