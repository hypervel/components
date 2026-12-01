<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\ExpirationReset;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\Priority;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\State;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Identifier;
use InvalidArgumentException;
use SensitiveParameter;
use stdClass;

class PayloadInput extends Data
{
    /**
     * Create the data object.
     *
     * @param array<array-key, NodeInput|null> $byName Children grouped by &quot;name&quot;.
     * @param list<NodeInput|null> $children
     * @param CarbonImmutable $createdAt Creation time in UTC&quot;.
     * @param list{0?: int, 1?: float}|Optional $coordinates
     * @param array<array-key, CarbonImmutable>|string|Optional|null $datesByName
     * @param array<array-key, bool> $additionalProperties
     */
    public function __construct(
        public array $byName,
        public array $children,
        public FirstInput|SecondInput $choice,
        public CarbonImmutable $createdAt,
        public Identifier $id,
        public string|Optional $aB = new Optional,
        public array|Optional $coordinates = new Optional,
        public array|string|Optional|null $datesByName = new Optional,
        public CarbonImmutable|ExpirationReset|Optional|null $expiresAt = new Optional,
        public mixed $extra = new Optional,
        public string|Optional|null $note = new Optional,
        public NodeInput|string|Optional|null $nullableTemplate = new Optional,
        public Priority|Optional $priority = new Optional,
        public int|string|Optional $scalar = new Optional,
        #[SensitiveParameter]
        public string|Optional $secret = new Optional,
        public State|string|Optional $state = new Optional,
        public NodeInput|string|Optional $template = new Optional,
        public array $additionalProperties = [],
    ) {
    }

    /**
     * Serialize provider fields independently of application transformations.
     */
    public function toWire(string $pointer = ''): stdClass
    {
        $data = [];

        $data['by.name'] = self::serializeValue1($this->byName, $pointer . '/by.name');
        $data['children'] = self::serializeValue3($this->children, $pointer . '/children');
        $data['choice'] = self::serializeValue5($this->choice, $pointer . '/choice');
        $data['created_at'] = $this->createdAt->format('Y-m-d\TH:i:s.uP');
        $data['id'] = self::serializeValue8($this->id, $pointer . '/id');

        if (! $this->aB instanceof Optional) {
            $data['a/b~'] = $this->aB;
        }

        if (! $this->coordinates instanceof Optional) {
            $data['coordinates'] = self::serializeValue9($this->coordinates, $pointer . '/coordinates');
        }

        if (! $this->datesByName instanceof Optional) {
            $data['dates_by_name'] = self::serializeValue12($this->datesByName, $pointer . '/dates_by_name');
        }

        if (! $this->expiresAt instanceof Optional) {
            $data['expires_at'] = self::serializeValue15($this->expiresAt, $pointer . '/expires_at');
        }

        if (! $this->extra instanceof Optional) {
            $data['extra'] = self::serializeValue18($this->extra, $pointer . '/extra');
        }

        if (! $this->note instanceof Optional) {
            $data['note'] = $this->note;
        }

        if (! $this->nullableTemplate instanceof Optional) {
            $data['nullable_template'] = self::serializeValue19($this->nullableTemplate, $pointer . '/nullable_template');
        }

        if (! $this->priority instanceof Optional) {
            $data['priority'] = $this->priority->value;
        }

        if (! $this->scalar instanceof Optional) {
            $data['scalar'] = $this->scalar;
        }

        if (! $this->secret instanceof Optional) {
            $data['secret'] = $this->secret;
        }

        if (! $this->state instanceof Optional) {
            $data['state'] = ($this->state instanceof State ? $this->state->value : $this->state);
        }

        if (! $this->template instanceof Optional) {
            $data['template'] = self::serializeValue21($this->template, $pointer . '/template');
        }

        foreach ($this->additionalProperties as $key => $value) {
            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);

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
                'scalar' => true,
                'secret' => true,
                'state' => true,
                'template' => true,
                'revision' => true,
            ][$key])) {
                throw new InvalidArgumentException('Additional property collides with a declared or excluded field at [' . $itemPointer . '].');
            }

            $data[$key] = self::serializeValue23($value, $itemPointer);
        }

        return (object) $data;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue1(mixed $value, string $pointer): stdClass
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        foreach ($value as $key => $item) {
            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $result[$key] = self::serializeValue2($item, $itemPointer);
        }

        return (object) $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue2(mixed $value, string $pointer): ?stdClass
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof NodeInput) {
            return $value->toWire($pointer);
        }

        throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     *
     * @return list<mixed>
     */
    private static function serializeValue3(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = self::serializeValue4($value[$index], $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue4(mixed $value, string $pointer): ?stdClass
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof NodeInput) {
            return $value->toWire($pointer);
        }

        throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue5(mixed $value, string $pointer): stdClass
    {
        if ((int) ($value instanceof FirstInput) + (int) ($value instanceof SecondInput) !== 1) {
            throw new InvalidArgumentException('Ambiguous or incompatible discriminator case at [' . $pointer . '].');
        }

        if ($value instanceof FirstInput) {
            $result = self::serializeValue6($value, $pointer);
            $data = get_object_vars($result);

            if (! array_key_exists('kind', $data)) {
                throw new InvalidArgumentException('Missing required value at [' . $pointer . '/kind].');
            }

            $tag = $data['kind'];

            if (! (is_string($tag) || is_int($tag) || is_bool($tag) || (is_float($tag) && is_finite($tag)))) {
                throw new InvalidArgumentException('Invalid discriminator tag at [' . $pointer . '/kind].');
            }

            $tag = is_string($tag) ? $tag : json_encode($tag, JSON_THROW_ON_ERROR);

            if (! in_array($tag, ['First'], true)) {
                throw new InvalidArgumentException('Unexpected discriminator tag at [' . $pointer . '/kind].');
            }

            return $result;
        }

        $result = self::serializeValue7($value, $pointer);
        $data = get_object_vars($result);

        if (! array_key_exists('kind', $data)) {
            throw new InvalidArgumentException('Missing required value at [' . $pointer . '/kind].');
        }

        $tag = $data['kind'];

        if (! (is_string($tag) || is_int($tag) || is_bool($tag) || (is_float($tag) && is_finite($tag)))) {
            throw new InvalidArgumentException('Invalid discriminator tag at [' . $pointer . '/kind].');
        }

        $tag = is_string($tag) ? $tag : json_encode($tag, JSON_THROW_ON_ERROR);

        if (! in_array($tag, ['Second'], true)) {
            throw new InvalidArgumentException('Unexpected discriminator tag at [' . $pointer . '/kind].');
        }

        return $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue6(mixed $value, string $pointer): stdClass
    {
        if (! ($value instanceof FirstInput)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        return $value->toWire($pointer);
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue7(mixed $value, string $pointer): stdClass
    {
        if (! ($value instanceof SecondInput)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        return $value->toWire($pointer);
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue8(mixed $value, string $pointer): string
    {
        if (! $value instanceof Identifier) {
            throw new InvalidArgumentException('Expected mapped object at [' . $pointer . '].');
        }

        return $value->toString();
    }

    /**
     * Serialize a nested input value.
     *
     * @return list<mixed>
     */
    private static function serializeValue9(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        if (array_key_exists(0, $value)) {
            $result[] = self::serializeValue10($value[0], $pointer . '/0');
        }

        if (array_key_exists(1, $value)) {
            $result[] = self::serializeValue11($value[1], $pointer . '/1');
        }

        if (count($value) > 2) {
            throw new InvalidArgumentException('Unexpected tuple position at [' . $pointer . '/2].');
        }

        return $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue10(mixed $value, string $pointer): int
    {
        if ((is_int($value) || (is_float($value) && is_finite($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value))) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Unexpected wire kind at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue11(mixed $value, string $pointer): float
    {
        if ((is_int($value) || (is_float($value) && is_finite($value)))) {
            return (float) $value;
        }

        throw new InvalidArgumentException('Unexpected wire kind at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue12(mixed $value, string $pointer): stdClass|string|null
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            return self::serializeValue13($value, $pointer);
        }

        throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue13(mixed $value, string $pointer): stdClass
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        foreach ($value as $key => $item) {
            $itemPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $result[$key] = self::serializeValue14($item, $itemPointer);
        }

        return (object) $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue14(mixed $value, string $pointer): string
    {
        if (! $value instanceof CarbonImmutable) {
            throw new InvalidArgumentException('Expected mapped object at [' . $pointer . '].');
        }

        return $value->format('Y-m-d');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue15(mixed $value, string $pointer): int|string|null
    {
        if ((int) ($value instanceof ExpirationReset) + (int) ($value instanceof CarbonImmutable) + (int) ($value === null) !== 1) {
            throw new InvalidArgumentException('Ambiguous or incompatible input value at [' . $pointer . '].');
        }

        if ($value instanceof ExpirationReset) {
            return self::serializeValue16($value, $pointer);
        }

        if ($value instanceof CarbonImmutable) {
            return self::serializeValue17($value, $pointer);
        }

        return null;
    }

    /**
     * Serialize the selected scalar value.
     */
    private static function serializeValue16(mixed $value, string $pointer): int
    {
        if ($value instanceof ExpirationReset) {
            return $value->value;
        }

        throw new InvalidArgumentException('Expected enum value at [' . $pointer . '].');
    }

    /**
     * Serialize the selected scalar value.
     */
    private static function serializeValue17(mixed $value, string $pointer): string
    {
        if (! $value instanceof CarbonImmutable) {
            throw new InvalidArgumentException('Expected mapped object at [' . $pointer . '].');
        }

        return $value->format('Y-m-d');
    }

    /**
     * Serialize an unconstrained JSON value.
     */
    private static function serializeValue18(mixed $value, string $pointer): mixed
    {
        if (! ($value === null || is_bool($value) || (is_int($value) || (is_float($value) && is_finite($value))) || is_string($value) || $value instanceof stdClass || is_array($value))) {
            throw new InvalidArgumentException('Expected JSON-compatible value at [' . $pointer . '].');
        }

        return is_array($value) && ! array_is_list($value) ? (object) $value : $value;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue19(mixed $value, string $pointer): stdClass|string|null
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        if ($value instanceof NodeInput) {
            return self::serializeValue20($value, $pointer);
        }

        throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue20(mixed $value, string $pointer): ?stdClass
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof NodeInput) {
            return $value->toWire($pointer);
        }

        throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue21(mixed $value, string $pointer): stdClass|string
    {
        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof NodeInput) {
            return self::serializeValue22($value, $pointer);
        }

        throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue22(mixed $value, string $pointer): stdClass
    {
        if (! ($value instanceof NodeInput)) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        return $value->toWire($pointer);
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue23(mixed $value, string $pointer): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Unexpected wire kind at [' . $pointer . '].');
    }
}
