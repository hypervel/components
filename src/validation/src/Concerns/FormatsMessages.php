<?php

declare(strict_types=1);

namespace Hypervel\Validation\Concerns;

use Closure;
use Hypervel\Contracts\Validation\Validator;
use Hypervel\Support\Arr;
use Hypervel\Support\Number;
use Hypervel\Support\Str;
use Symfony\Component\HttpFoundation\File\File;

use function array_keys;
use function array_last;
use function array_slice;
use function explode;
use function extension_loaded;
use function func_get_args;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_null;
use function is_numeric;
use function is_scalar;
use function is_string;
use function method_exists;
use function preg_match;
use function preg_quote;
use function random_int;
use function str_contains;
use function str_ends_with;
use function str_ireplace;
use function str_replace;
use function strlen;
use function strtolower;
use function strtr;
use function substr;

trait FormatsMessages
{
    use ReplacesAttributes;

    /**
     * Get the validation message for an attribute and rule.
     */
    protected function getMessage(string $attribute, string $rule): string
    {
        $inlineMessage = $this->getInlineMessage($attribute, $rule);

        // First we will retrieve the custom message for the validation rule if one
        // exists. If a custom validation message is being used we'll return the
        // custom message, otherwise we'll keep searching for a valid message.
        if (! is_null($inlineMessage)) {
            return $inlineMessage;
        }

        $lowerRule = Str::snake($rule);

        $customKey = "validation.custom.{$attribute}.{$lowerRule}";

        $customMessage = $this->getCustomMessageFromTranslator(
            in_array($rule, $this->sizeRules, true)
                ? [$customKey . ".{$this->getAttributeType($attribute)}", $customKey]
                : $customKey
        );

        // First we check for a custom defined validation message for the attribute
        // and rule. This allows the developer to specify specific messages for
        // only some attributes and rules that need to get specially formed.
        if ($customMessage !== $customKey) {
            return $customMessage;
        }

        // If the rule being validated is a "size" rule, we will need to gather the
        // specific error message for the type of attribute being validated such
        // as a number, file or string which all have different message types.
        if (in_array($rule, $this->sizeRules, true)) {
            return $this->getSizeMessage($attribute, $rule);
        }

        // Finally, if no developer specified messages have been set, and no other
        // special messages apply for this rule, we will just pull the default
        // messages out of the translator service for this validation rule.
        $key = "validation.{$lowerRule}";

        if ($key !== ($value = $this->translator->string($key))) {
            return $value;
        }

        $message = $this->getFromLocalArray(
            $attribute,
            $lowerRule,
            $this->fallbackMessages
        );

        return is_string($message) && $message !== '' && $message !== '0' ? $message : $key;
    }

    /**
     * Get the proper inline error message for standard and size rules.
     */
    protected function getInlineMessage(string $attribute, string $rule): ?string
    {
        $message = $this->getFromLocalArray($attribute, Str::snake($rule));

        if (is_array($message)) {
            return in_array($rule, $this->sizeRules, true)
                ? ($message[$this->getAttributeType($attribute)] ?? null)
                : null;
        }

        return $message;
    }

    /**
     * Get the inline message for a rule if it exists.
     *
     * @param null|array<array-key, array<string, array<string, string>|string>|string> $source
     * @return null|array<string, string>|string
     */
    protected function getFromLocalArray(string $attribute, string $lowerRule, ?array $source = null): array|string|null
    {
        $source = $source ?: $this->customMessages;

        $displayAttribute = $this->replacePlaceholderInString($attribute);

        $shortRuleName = $this->getAttributeType($attribute) !== 'file'
            ? Str::snake(class_basename($lowerRule))
            : null;

        $keys = ["{$attribute}.{$lowerRule}", $lowerRule, $attribute];

        if ($shortRuleName !== null) {
            $shortRule = "{$attribute}.{$shortRuleName}";

            if (! in_array($shortRule, $keys)) {
                $keys[] = $shortRule;
            }
        }

        // First we will check for a custom message for an attribute specific rule
        // message for the fields, then we will check for a general custom line
        // that is not attribute specific. If we find either we'll return it.
        foreach ($keys as $index => $key) {
            $displayKey = $this->replacePlaceholderInString($key);

            if ($key !== $displayKey) {
                $decodedKey = static::decodeAttributeWithPlaceholder($key);

                if (isset($source[$decodedKey])) {
                    $message = $source[$decodedKey];

                    if ($index === 2 && is_array($message)) {
                        if (isset($message[$lowerRule])) {
                            return $message[$lowerRule];
                        }
                    } else {
                        // @phpstan-ignore return.type (a key that names a rule holds a message or its size messages)
                        return $message;
                    }
                }
            }

            $ruleSuffix = match ($index) {
                0 => ".{$lowerRule}",
                3 => ".{$shortRuleName}",
                default => null,
            };
            $isRuleOnlyKey = $index === 1;

            foreach (array_keys($source) as $sourceKey) {
                $sourceKey = (string) $sourceKey;

                if (str_contains($sourceKey, '*')) {
                    // Wildcards match only the attribute part of a key; rule names must match literally.
                    if ($isRuleOnlyKey) {
                        continue;
                    }

                    if ($ruleSuffix !== null) {
                        if (! str_ends_with($sourceKey, $ruleSuffix)) {
                            continue;
                        }

                        $attributePattern = substr($sourceKey, 0, -strlen($ruleSuffix));

                        if (preg_match($this->getWildcardMessagePattern($attributePattern), $attribute) !== 1) {
                            continue;
                        }

                        // @phpstan-ignore return.type (a key that names a rule holds a message or its size messages)
                        return $source[$sourceKey];
                    }

                    if (preg_match($this->getWildcardMessagePattern($sourceKey), $attribute) === 1) {
                        $message = $source[$sourceKey];

                        // Only attribute keys hold rule maps; rule keys like items.*.min
                        // hold per-type size maps (unlike Laravel #59339).
                        if (is_array($message)) {
                            if (isset($message[$lowerRule])) {
                                return $message[$lowerRule];
                            }

                            continue;
                        }

                        return $message;
                    }

                    continue;
                }

                if ($sourceKey === $displayKey) {
                    $message = $source[$sourceKey];

                    if ($sourceKey === $displayAttribute && is_array($message)) {
                        if (isset($message[$lowerRule])) {
                            return $message[$lowerRule];
                        }

                        continue;
                    }

                    // @phpstan-ignore return.type (a key that names a rule holds a message or its size messages)
                    return $message;
                }
            }
        }

        return null;
    }

    /**
     * Get the custom error message from the translator.
     *
     * @param non-empty-array<int, string>|string $keys
     */
    protected function getCustomMessageFromTranslator(array|string $keys): string
    {
        $keys = Arr::wrap($keys);

        foreach ($keys as $key) {
            $displayKey = $this->replacePlaceholderInString($key);

            if (($message = $this->translator->string($displayKey)) !== $displayKey) {
                return $message;
            }

            // If an exact match was not found for the key, we will collapse all of these
            // messages and loop through them and try to find a wildcard match for the
            // given key. Otherwise, we will simply return the key's value back out.
            $shortKey = Str::replaceStart('validation.custom.', '', $key);

            $message = $this->getWildcardCustomMessages(Arr::dot(
                (array) $this->translator->get('validation.custom')
            ), $shortKey, $key);

            if ($message !== $key) {
                return $message;
            }
        }

        return array_last($keys);
    }

    /**
     * Check the given messages for a wildcard key.
     *
     * @param array<array-key, string> $messages
     */
    protected function getWildcardCustomMessages(array $messages, string $search, string $default): string
    {
        $displaySearch = $this->replacePlaceholderInString($search);

        foreach ($messages as $key => $message) {
            $key = (string) $key;
            if ($displaySearch === $key || (str_contains($key, '*')
                && preg_match($this->getWildcardMessagePattern($key, multipleSegments: true), $search) === 1)) {
                return $message;
            }
        }

        return $default;
    }

    /**
     * Build a wildcard message pattern that preserves literal path segments.
     */
    protected function getWildcardMessagePattern(string $key, bool $multipleSegments = false): string
    {
        $key = static::encodeAttributeWithPlaceholder($key);
        $segments = [];

        foreach (explode('.', $key) as $segment) {
            $pattern = str_replace('\*', $multipleSegments ? '.*' : '[^.]*', preg_quote($segment, '#'));

            // Fixed dots may name literal keys, but a wildcard segment must not split one.
            $segments[] = str_contains($segment, '*')
                ? '(?<![^.])' . $pattern . '(?![^.])'
                : $pattern;
        }

        $dot = '(?:\.|' . preg_quote(static::encodeAttributeWithPlaceholder('\.'), '#') . ')';

        return '#^' . implode($dot, $segments) . '\z#su';
    }

    /**
     * Get the proper error message for an attribute and size rule.
     */
    protected function getSizeMessage(string $attribute, string $rule): string
    {
        $lowerRule = Str::snake($rule);

        // There are three different types of size validations. The attribute may be
        // either a number, file, or string so we will check a few things to know
        // which type of value it is and return the correct line for that type.
        $type = $this->getAttributeType($attribute);

        $key = "validation.{$lowerRule}.{$type}";

        return $this->translator->string($key);
    }

    /**
     * Get the data type of the given attribute.
     */
    protected function getAttributeType(string $attribute): string
    {
        // Keep file-message selection consistent with sizeOf().
        return match (true) {
            $this->hasRule($attribute, $this->numericRules) => 'numeric',
            $this->hasRule($attribute, ['Array', 'List']) => 'array',
            $this->getValue($attribute) instanceof File => 'file',
            default => 'string',
        };
    }

    /**
     * Replace all error message place-holders with actual values.
     *
     * Attribute paths and dependent field parameters retain their encoded literal
     * dots and asterisks until display or delivery to a registered custom replacer.
     *
     * @param array<int, mixed> $parameters
     */
    public function makeReplacements(string $message, string $attribute, string $rule, array $parameters): string
    {
        $values = [];
        $displayableAttribute = null;

        foreach ([':attribute', ':ATTRIBUTE', ':Attribute'] as $placeholder) {
            if (str_contains($message, $placeholder)) {
                $displayableAttribute ??= $this->getDisplayableAttribute($attribute);
                $values[$placeholder] = $this->replaceAttributePlaceholder($placeholder, $displayableAttribute);
            }
        }

        if (str_contains($message, ':input')) {
            $values[':input'] = $this->replaceInputPlaceholder(':input', $attribute);
        }

        $message = $this->replacePositionPlaceholders($message, $attribute);

        $lowerRule = Str::snake($rule);

        if (isset($this->replacers[$lowerRule])) {
            return $this->callReplacer(
                $values === [] ? $message : strtr($message, $values),
                $this->replacePlaceholderInString($attribute),
                $lowerRule,
                $this->dependsOnOtherFields($rule) ? $this->replaceDotPlaceholderInParameters($parameters) : $parameters,
                $this
            );
        }

        if (method_exists($this, $replacer = "replace{$rule}")) {
            if ($values === []) {
                return $this->{$replacer}($message, $attribute, $rule, $parameters);
            }

            // Shield attribute/input values while built-in rule replacers run so
            // literal keys or inputs matching rule placeholders (like :max) stay intact.
            $nonce = random_int(100000000, PHP_INT_MAX);
            $tokens = [];
            $restorations = [];
            $index = 0;

            foreach ($values as $placeholder => $value) {
                $token = "\x1F{$nonce}{$index}\x1F";
                $tokens[$placeholder] = $token;
                $restorations[$token] = $value;
                ++$index;
            }

            $message = $this->{$replacer}(strtr($message, $tokens), $attribute, $rule, $parameters);

            return strtr($message, $restorations);
        }

        return $values === [] ? $message : strtr($message, $values);
    }

    /**
     * Get the displayable name of the attribute.
     */
    public function getDisplayableAttribute(string $attribute): string
    {
        $primaryAttribute = $this->getPrimaryAttribute($attribute);

        // Resolve wildcard metadata before decoding a literal dot into a path separator.
        $expectedAttributes = $attribute !== $primaryAttribute
            ? [$attribute, $primaryAttribute]
            : [$attribute];

        foreach ($expectedAttributes as $name) {
            // The developer may dynamically specify the array of custom attributes on this
            // validator instance. If the attribute exists in this array it is used over
            // the other ways of pulling the attribute name for this given attributes.
            if ($inlineAttribute = $this->getAttributeFromLocalArray($name)) {
                return $this->replacePositionPlaceholders($inlineAttribute, $attribute);
            }

            // We allow for a developer to specify language lines for any attribute in this
            // application, which allows flexibility for displaying a unique displayable
            // version of the attribute name instead of the name used in an HTTP POST.
            if ($translatedAttribute = $this->getAttributeFromTranslations($name)) {
                return $this->replacePositionPlaceholders($translatedAttribute, $attribute);
            }
        }

        $attribute = $this->replacePlaceholderInString($attribute);

        // When no language line has been specified for the attribute and it is also
        // an implicit attribute we will display the raw attribute's name and not
        // modify it with any of these replacements before we display the name.
        if (isset($this->implicitAttributes[$primaryAttribute])) {
            return ($formatter = $this->implicitAttributesFormatter)
                ? $formatter($attribute)
                : $attribute;
        }

        return str_replace('_', ' ', Str::snake($attribute));
    }

    /**
     * Get the given attribute from the attribute translations.
     */
    protected function getAttributeFromTranslations(string $name): ?string
    {
        if (! is_array($attributes = $this->translator->get('validation.attributes'))) {
            return null;
        }

        return $this->getAttributeFromLocalArray($name, Arr::dot($attributes));
    }

    /**
     * Get the custom name for an attribute if it exists in the given array.
     *
     * @param null|array<array-key, string> $source
     */
    protected function getAttributeFromLocalArray(string $attribute, ?array $source = null): ?string
    {
        $source = $source ?: $this->customAttributes;

        $displayAttribute = $this->replacePlaceholderInString($attribute);

        if ($attribute !== $displayAttribute) {
            $decodedAttribute = static::decodeAttributeWithPlaceholder($attribute);

            if (isset($source[$decodedAttribute])) {
                return $source[$decodedAttribute];
            }
        }

        if (isset($source[$displayAttribute])) {
            return $source[$displayAttribute];
        }

        foreach (array_keys($source) as $sourceKey) {
            $sourceKey = (string) $sourceKey;

            if (str_contains($sourceKey, '*')) {
                if (preg_match($this->getWildcardMessagePattern($sourceKey), $attribute) === 1) {
                    return $source[$sourceKey];
                }
            }
        }

        return null;
    }

    /**
     * Replace the :attribute placeholder in the given message.
     */
    protected function replaceAttributePlaceholder(string $message, string $value): string
    {
        $replacements = [];

        if (str_contains($message, ':attribute')) {
            $replacements[':attribute'] = $value;
        }

        if (str_contains($message, ':ATTRIBUTE')) {
            $replacements[':ATTRIBUTE'] = Str::upper($value);
        }

        if (str_contains($message, ':Attribute')) {
            $replacements[':Attribute'] = Str::ucfirst($value);
        }

        return $replacements === [] ? $message : strtr($message, $replacements);
    }

    /**
     * Replace the :index, :position, and :ordinal-position placeholders in the given message.
     */
    protected function replacePositionPlaceholders(string $message, string $attribute): string
    {
        $message = $this->replaceIndexPlaceholder($message, $attribute);
        $message = $this->replacePositionPlaceholder($message, $attribute);

        return $this->replaceOrdinalPositionPlaceholder($message, $attribute);
    }

    /**
     * Replace the :index placeholder in the given message.
     */
    protected function replaceIndexPlaceholder(string $message, string $attribute): string
    {
        return $this->replaceIndexOrPositionPlaceholder(
            $message,
            $attribute,
            'index'
        );
    }

    /**
     * Replace the :position placeholder in the given message.
     */
    protected function replacePositionPlaceholder(string $message, string $attribute): string
    {
        return $this->replaceIndexOrPositionPlaceholder(
            $message,
            $attribute,
            'position',
            fn ($segment) => $segment + 1
        );
    }

    /**
     * Replace the :ordinal-position placeholder in the given message.
     */
    protected function replaceOrdinalPositionPlaceholder(string $message, string $attribute): string
    {
        if (! extension_loaded('intl')) {
            return $message;
        }

        return $this->replaceIndexOrPositionPlaceholder(
            $message,
            $attribute,
            'ordinal-position',
            fn ($segment) => Number::ordinal($segment + 1)
        );
    }

    /**
     * Replace the :index or :position placeholder in the given message.
     */
    protected function replaceIndexOrPositionPlaceholder(string $message, string $attribute, string $placeholder, ?Closure $modifier = null): string
    {
        if (! str_contains(strtolower($message), ':' . $placeholder)
            && ! str_contains(strtolower($message), '-' . $placeholder)) {
            return $message;
        }

        $segments = explode('.', $attribute);

        $modifier ??= fn ($value) => $value;

        $numericIndex = 1;

        foreach ($segments as $segment) {
            if (is_numeric($segment)) {
                $modifiedSegment = (string) $modifier((int) $segment);
                if ($numericIndex === 1) {
                    $message = str_ireplace(':' . $placeholder, $modifiedSegment, $message);
                }

                $message = str_ireplace(
                    ':' . $this->numberToIndexOrPositionWord($numericIndex) . '-' . $placeholder,
                    $modifiedSegment,
                    $message
                );

                ++$numericIndex;
            }
        }

        return $message;
    }

    /**
     * Get the word for a index or position segment.
     */
    protected function numberToIndexOrPositionWord(int $value): string
    {
        return [
            1 => 'first',
            2 => 'second',
            3 => 'third',
            4 => 'fourth',
            5 => 'fifth',
            6 => 'sixth',
            7 => 'seventh',
            8 => 'eighth',
            9 => 'ninth',
            10 => 'tenth',
        ][(int) $value] ?? 'other';
    }

    /**
     * Replace the :input placeholder in the given message.
     */
    protected function replaceInputPlaceholder(string $message, string $attribute): string
    {
        if (! str_contains($message, ':input')) {
            return $message;
        }

        $actualValue = $this->getValue($attribute);

        if (is_scalar($actualValue) || is_null($actualValue)) {
            $message = str_replace(':input', $this->getDisplayableValue($attribute, $actualValue), $message);
        }

        return $message;
    }

    /**
     * Get the displayable name of the value.
     */
    public function getDisplayableValue(string $attribute, mixed $value): string
    {
        $attribute = $this->replacePlaceholderInString($attribute);

        if (is_array($value)) {
            return 'array';
        }

        if (is_float($value)) {
            $value = Number::toString($value);
        }

        if (isset($this->customValues[$attribute][$value])) {
            return $this->customValues[$attribute][$value];
        }

        $key = "validation.values.{$attribute}.{$value}";

        if (($line = $this->translator->string($key)) !== $key) {
            return $line;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_null($value)) {
            return 'empty';
        }

        return (string) $value;
    }

    /**
     * Transform an array of attributes to their displayable form.
     *
     * @param array<array-key, string> $values
     * @return array<array-key, string>
     */
    protected function getAttributeList(array $values): array
    {
        $attributes = [];

        // For each attribute in the list we will simply get its displayable form as
        // this is convenient when replacing lists of parameters like some of the
        // replacement functions do when formatting out the validation message.
        foreach ($values as $key => $value) {
            $attributes[$key] = $this->getDisplayableAttribute($value);
        }

        return $attributes;
    }

    /**
     * Call a custom validator message replacer.
     *
     * @param array<int, mixed> $parameters
     */
    protected function callReplacer(string $message, string $attribute, string $rule, array $parameters, Validator $validator): string
    {
        $callback = $this->replacers[$rule];

        if ($callback instanceof Closure) {
            return $callback(...func_get_args());
        }

        return $this->callClassBasedReplacer($callback, $message, $attribute, $rule, $parameters, $validator);
    }

    /**
     * Call a class based validator message replacer.
     *
     * @param array<int, mixed> $parameters
     */
    protected function callClassBasedReplacer(string $callback, string $message, string $attribute, string $rule, array $parameters, Validator $validator): string
    {
        [$class, $method] = Str::parseCallback($callback, 'replace');

        // @phpstan-ignore method.nonObject (rules that need the container run through the factory, which sets it)
        return $this->container->make($class)
            ->{$method}(...array_slice(func_get_args(), 1));
    }
}
