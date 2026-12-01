<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use Hypervel\Support\Json;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\Priority;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Parameters;
use InvalidArgumentException;
use stdClass;

class UploadUrlEncodedForm extends Data
{
    /**
     * Create the form input.
     *
     * @param list<string>|Optional $files
     * @param list<string>|Optional $tags
     * @param array<array-key, int> $additionalFields
     */
    public function __construct(
        public array|Optional $files = new Optional,
        public NodeInput|Optional|null $metadata = new Optional,
        public Priority|Optional $priority = new Optional,
        public array|Optional $tags = new Optional,
        public array $additionalFields = [],
    ) {
    }

    /**
     * Encode form fields without losing repeated names.
     */
    public function toQuery(string $pointer = ''): string
    {
        $pairs = [];

        if (! $this->files instanceof Optional) {
            $fieldValue = $this->files;

            foreach (Parameters::list($fieldValue, $pointer . '/files') as $index => $item) {
                $itemPointer = $pointer . '/files' . '/' . $index;
                $pairs[] = urlencode('files') . '=' . urlencode(Parameters::string($item, $itemPointer));
            }
        }

        if (! $this->metadata instanceof Optional) {
            $fieldValue = self::serializeValue1($this->metadata, $pointer . '/metadata');
            $pairs[] = urlencode('metadata') . '=' . urlencode(Json::encode($fieldValue));
        }

        if (! $this->priority instanceof Optional) {
            $fieldValue = $this->priority->value;
            $pairs[] = urlencode('priority') . '=' . urlencode(Parameters::scalar($fieldValue, $pointer . '/priority'));
        }

        if (! $this->tags instanceof Optional) {
            $fieldValue = self::serializeValue2($this->tags, $pointer . '/tags');

            foreach ($fieldValue as $index => $item) {
                $itemPointer = $pointer . '/tags' . '/' . $index;
                $pairs[] = urlencode('tags') . '=' . urlencode(Parameters::scalar($item, $itemPointer));
            }
        }

        foreach ($this->additionalFields as $name => $value) {
            $fieldPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $name);

            if (isset(['files' => true, 'metadata' => true, 'priority' => true, 'tags' => true][$name])) {
                throw new InvalidArgumentException('Additional form field collides with a declared or excluded name at [' . $fieldPointer . '].');
            }

            $fieldValue = self::serializeValue4($value, $fieldPointer);
            $pairs[] = urlencode((string) $name) . '=' . urlencode(Parameters::scalar($fieldValue, $fieldPointer));
        }

        return implode('&', $pairs);
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue1(mixed $value, string $pointer): ?stdClass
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
    private static function serializeValue2(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = self::serializeValue3($value[$index], $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue3(mixed $value, string $pointer): string
    {
        if (is_string($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Unexpected wire kind at [' . $pointer . '].');
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue4(mixed $value, string $pointer): int
    {
        if ((is_int($value) || (is_float($value) && is_finite($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value))) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Unexpected wire kind at [' . $pointer . '].');
    }
}
