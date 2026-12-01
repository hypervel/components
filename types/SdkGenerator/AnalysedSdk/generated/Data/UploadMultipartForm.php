<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use Hypervel\Saloon\Data\MultipartValue;
use Hypervel\Support\Json;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\Priority;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Parameters;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use stdClass;

class UploadMultipartForm extends Data
{
    /**
     * Create the form input.
     *
     * @param list<MultipartValue|StreamInterface|string>|Optional $files
     * @param array<string, string|list<string>> $filesHeaders X-Checksum (required)
     * @param list<string>|Optional $tags
     * @param array<array-key, int> $additionalFields
     */
    public function __construct(
        public array|Optional $files = new Optional,
        public array $filesHeaders = [],
        public NodeInput|Optional|null $metadata = new Optional,
        public Priority|Optional $priority = new Optional,
        public array|Optional $tags = new Optional,
        public array $additionalFields = [],
    ) {
    }

    /**
     * Create multipart parts without changing caller-owned bytes.
     *
     * @return list<MultipartValue>
     */
    public function toParts(string $pointer = ''): array
    {
        $parts = [];

        if (! $this->files instanceof Optional) {
            $fieldValue = $this->files;

            foreach (Parameters::list($fieldValue, $pointer . '/files') as $index => $item) {
                $partPointer = $pointer . '/files' . '/' . $index;
                $parts[] = Parameters::part('files', $item, $partPointer, ['Content-Type' => 'application/octet-stream'], $this->filesHeaders, ['X-Checksum']);
            }
        }

        if (! $this->metadata instanceof Optional) {
            $fieldValue = self::serializeValue1($this->metadata, $pointer . '/metadata');
            $parts[] = Parameters::part('metadata', Json::encode($fieldValue), $pointer . '/metadata', ['Content-Type' => 'application/json']);
        }

        if (! $this->priority instanceof Optional) {
            $fieldValue = $this->priority->value;
            $parts[] = Parameters::part('priority', Parameters::scalar($fieldValue, $pointer . '/priority'), $pointer . '/priority');
        }

        if (! $this->tags instanceof Optional) {
            $fieldValue = self::serializeValue2($this->tags, $pointer . '/tags');

            foreach ($fieldValue as $index => $item) {
                $partPointer = $pointer . '/tags' . '/' . $index;
                $parts[] = Parameters::part('tags', Parameters::scalar($item, $partPointer), $partPointer);
            }
        }

        foreach ($this->additionalFields as $name => $value) {
            $fieldPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $name);

            if (isset(['files' => true, 'metadata' => true, 'priority' => true, 'tags' => true][$name])) {
                throw new InvalidArgumentException('Additional form field collides with a declared or excluded name at [' . $fieldPointer . '].');
            }

            $fieldValue = self::serializeValue4($value, $fieldPointer);
            $parts[] = Parameters::part((string) $name, Parameters::scalar($fieldValue, $fieldPointer), $fieldPointer);
        }

        return $parts;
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
