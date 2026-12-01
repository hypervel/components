<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\ExpirationReset;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\Priority;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\State;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Identifier;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

class PayloadData extends Data
{
    /**
     * Create the data object.
     *
     * @param array<array-key, NodeData|null> $byName Children grouped by &quot;name&quot;.
     * @param list<NodeData|null> $children
     * @param CarbonImmutable $createdAt Creation time in UTC&quot;.
     * @param list{0?: int, 1?: float}|null $coordinates
     * @param array<array-key, CarbonImmutable>|string|null $datesByName
     * @param array<array-key, bool> $additionalProperties
     */
    public function __construct(
        public readonly array $byName,
        public readonly array $children,
        public readonly FirstData|SecondData $choice,
        public readonly CarbonImmutable $createdAt,
        public readonly Identifier $id,
        public readonly ?string $aB = null,
        public readonly ?array $coordinates = null,
        public readonly array|string|null $datesByName = null,
        public readonly CarbonImmutable|ExpirationReset|null $expiresAt = null,
        public readonly mixed $extra = null,
        public readonly ?string $note = null,
        public readonly NodeData|string|null $nullableTemplate = null,
        public readonly ?Priority $priority = null,
        public readonly ?int $revision = null,
        public readonly int|string|null $scalar = null,
        public readonly State|string|null $state = null,
        public readonly NodeData|string|null $template = null,
        public readonly array $additionalProperties = [],
    ) {
    }

    /**
     * Hydrate the provider response at the given wire pointer.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromWire(array $data, string $pointer): self
    {
        if (! array_key_exists('by.name', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/by.name].');
        }

        if (! array_key_exists('children', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/children].');
        }

        if (! array_key_exists('choice', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/choice].');
        }

        if (! array_key_exists('created_at', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/created_at].');
        }

        if (! array_key_exists('id', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/id].');
        }

        $additional = [];

        foreach ($data as $key => $value) {
            if (isset([
                'a/b~' => true,
                'by.name' => true,
                'children' => true,
                'choice' => true,
                'coordinates' => true,
                'created_at' => true,
                'dates_by_name' => true,
                'expires_at' => true,
                'extra' => true,
                'id' => true,
                'note' => true,
                'nullable_template' => true,
                'priority' => true,
                'revision' => true,
                'scalar' => true,
                'state' => true,
                'template' => true,
                'secret' => true,
            ][$key])) {
                continue;
            }

            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $additional[$key] = Wire::boolean($value, $itemPointer);
        }

        return new self(
            byName: self::hydrateValue1($data['by.name'], $pointer . '/by.name'),
            children: self::hydrateValue3($data['children'], $pointer . '/children'),
            choice: self::hydrateValue5($data['choice'], $pointer . '/choice'),
            createdAt: Wire::dateTime($data['created_at'], $pointer . '/created_at'),
            id: self::hydrateValue8($data['id'], $pointer . '/id'),
            aB: array_key_exists('a/b~', $data) ? Wire::string($data['a/b~'], $pointer . '/a~1b~0') : null,
            coordinates: array_key_exists('coordinates', $data) ? self::hydrateValue9($data['coordinates'], $pointer . '/coordinates') : null,
            datesByName: array_key_exists('dates_by_name', $data) ? self::hydrateValue10($data['dates_by_name'], $pointer . '/dates_by_name') : null,
            expiresAt: array_key_exists('expires_at', $data) ? self::hydrateValue12($data['expires_at'], $pointer . '/expires_at') : null,
            extra: array_key_exists('extra', $data) ? self::hydrateValue15($data['extra'], $pointer . '/extra') : null,
            note: array_key_exists('note', $data) ? self::hydrateValue16($data['note'], $pointer . '/note') : null,
            nullableTemplate: array_key_exists('nullable_template', $data) ? self::hydrateValue17($data['nullable_template'], $pointer . '/nullable_template') : null,
            priority: array_key_exists('priority', $data) ? self::hydrateValue19($data['priority'], $pointer . '/priority') : null,
            revision: array_key_exists('revision', $data) ? Wire::integer($data['revision'], $pointer . '/revision') : null,
            scalar: array_key_exists('scalar', $data) ? self::hydrateValue20($data['scalar'], $pointer . '/scalar') : null,
            state: array_key_exists('state', $data) ? self::hydrateValue21($data['state'], $pointer . '/state') : null,
            template: array_key_exists('template', $data) ? self::hydrateValue22($data['template'], $pointer . '/template') : null,
            additionalProperties: $additional,
        );
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return array<array-key, NodeData|null>
     */
    private static function hydrateValue1(mixed $value, string $pointer): array
    {
        if (! ($value instanceof stdClass)) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $value = get_object_vars($value);

        $result = [];

        foreach ($value as $key => $item) {
            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $result[$key] = self::hydrateValue2($item, $itemPointer);
        }

        return $result;
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue2(mixed $value, string $pointer): ?NodeData
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof stdClass) {
            return NodeData::fromWire(get_object_vars($value), $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return list<NodeData|null>
     */
    private static function hydrateValue3(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = self::hydrateValue4($value[$index], $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue4(mixed $value, string $pointer): ?NodeData
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof stdClass) {
            return NodeData::fromWire(get_object_vars($value), $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue5(mixed $value, string $pointer): FirstData|SecondData
    {
        if (! ($value instanceof stdClass)) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $data = get_object_vars($value);

        if (! array_key_exists('kind', $data)) {
            throw new HydrationException('Missing required value at [' . $pointer . '/kind].');
        }

        $tag = Wire::tag($data['kind'], $pointer . '/kind');

        if (in_array($tag, ['First'], true)) {
            return self::hydrateValue6($value, $pointer);
        }

        if (in_array($tag, ['Second'], true)) {
            return self::hydrateValue7($value, $pointer);
        }

        throw new HydrationException('Unknown discriminator value at [' . $pointer . '/kind].');
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue6(mixed $value, string $pointer): FirstData
    {
        if (! ($value instanceof stdClass)) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        return FirstData::fromWire(get_object_vars($value), $pointer);
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue7(mixed $value, string $pointer): SecondData
    {
        if (! ($value instanceof stdClass)) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        return SecondData::fromWire(get_object_vars($value), $pointer);
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue8(mixed $value, string $pointer): Identifier
    {
        $value = Wire::string($value, $pointer);

        return Identifier::fromString($value);
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return list{0?: int, 1?: float}
     */
    private static function hydrateValue9(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        if (array_key_exists(0, $value)) {
            $result[] = Wire::integer($value[0], $pointer . '/0');
        }

        if (array_key_exists(1, $value)) {
            $result[] = Wire::number($value[1], $pointer . '/1');
        }

        if (count($value) > 2) {
            throw new HydrationException('Unexpected tuple position at [' . $pointer . '/2].');
        }

        /** @var list{0?: int, 1?: float} $result */
        return $result;
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return array<array-key, CarbonImmutable>|string|null
     */
    private static function hydrateValue10(mixed $value, string $pointer): array|string|null
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        if ($value instanceof stdClass) {
            return self::hydrateValue11($value, $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return array<array-key, CarbonImmutable>
     */
    private static function hydrateValue11(mixed $value, string $pointer): array
    {
        if (! ($value instanceof stdClass)) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $value = get_object_vars($value);

        $result = [];

        foreach ($value as $key => $item) {
            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $result[$key] = Wire::date($item, $itemPointer);
        }

        return $result;
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue12(mixed $value, string $pointer): CarbonImmutable|ExpirationReset|null
    {
        if ((is_int($value) || (is_float($value) && is_finite($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value))) {
            return self::hydrateValue13($value, $pointer);
        }

        if (is_string($value)) {
            return self::hydrateValue14($value, $pointer);
        }

        if ($value === null) {
            return null;
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Hydrate the selected scalar value.
     */
    private static function hydrateValue13(mixed $value, string $pointer): ExpirationReset
    {
        $value = Wire::integer($value, $pointer);

        return ExpirationReset::tryFrom($value) ?? throw new HydrationException('Unknown enum value at [' . $pointer . '].');
    }

    /**
     * Hydrate the selected scalar value.
     */
    private static function hydrateValue14(mixed $value, string $pointer): CarbonImmutable
    {
        return Wire::date($value, $pointer);
    }

    /**
     * Read an unconstrained JSON value.
     */
    private static function hydrateValue15(mixed $value, string $pointer): mixed
    {
        if (! ($value === null || is_bool($value) || (is_int($value) || (is_float($value) && is_finite($value))) || is_string($value) || $value instanceof stdClass || (is_array($value) && array_is_list($value)))) {
            throw new HydrationException('Expected JSON-compatible value at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue16(mixed $value, string $pointer): ?string
    {
        if ($value === null) {
            return $value;
        }

        if (is_string($value)) {
            return $value;
        }

        throw new HydrationException('Unexpected wire kind at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue17(mixed $value, string $pointer): NodeData|string|null
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        if ($value instanceof stdClass) {
            return self::hydrateValue18($value, $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue18(mixed $value, string $pointer): ?NodeData
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof stdClass) {
            return NodeData::fromWire(get_object_vars($value), $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue19(mixed $value, string $pointer): Priority
    {
        $value = Wire::integer($value, $pointer);

        return Priority::tryFrom($value) ?? throw new HydrationException('Unknown enum value at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue20(mixed $value, string $pointer): int|string
    {
        if ((is_int($value) || (is_float($value) && is_finite($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value))) {
            return (int) $value;
        }

        if (is_string($value)) {
            return $value;
        }

        throw new HydrationException('Unexpected wire kind at [' . $pointer . '].');
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue21(mixed $value, string $pointer): State|string
    {
        $value = Wire::string($value, $pointer);

        return State::tryFrom($value) ?? $value;
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue22(mixed $value, string $pointer): NodeData|string
    {
        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof stdClass) {
            return NodeData::fromWire(get_object_vars(Wire::object($value, $pointer)), $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }
}
