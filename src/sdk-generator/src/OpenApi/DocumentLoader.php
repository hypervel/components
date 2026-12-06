<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\Yaml\BigInteger;
use JsonException;
use stdClass;

use function hash;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_string;
use function json_decode;
use function pathinfo;
use function strtolower;

class DocumentLoader
{
    /**
     * Load local sources without an application bootstrap or retained file cache.
     */
    public function __construct(
        private readonly Filesystem $files,
        private readonly YamlLoader $yaml,
    ) {
    }

    /**
     * Decode a source selected by its declared file extension.
     */
    public function load(SourcePointer $location): SourceDocument
    {
        $extension = strtolower(pathinfo($location->file, PATHINFO_EXTENSION));

        if (! in_array($extension, ['json', 'yaml', 'yml'], true)) {
            throw new InvalidOpenApiException('Source files must use a .json, .yaml or .yml extension.', $location);
        }

        try {
            $contents = $this->files->get($location->file);
        } catch (FileNotFoundException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $location, previous: $exception);
        }

        $hash = hash('xxh128', $contents);
        $root = $extension === 'json'
            ? $this->json($contents, $location)
            : $this->yaml->load($contents, $location);

        return new SourceDocument($root, $hash);
    }

    /**
     * Distinguish oversized integer literals from quoted numeric strings.
     */
    private function json(string $contents, SourcePointer $location): SourceNode
    {
        try {
            $value = json_decode($contents, associative: false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $shape = json_decode($contents, associative: false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $location, previous: $exception);
        }

        $value = $this->preserveNumbers($value, $shape, $location);

        return SourceNode::from($value, $location);
    }

    /**
     * Preserve oversized integers and reject non-finite numbers at their source pointer.
     */
    private function preserveNumbers(mixed $value, mixed $shape, SourcePointer $location): mixed
    {
        if (is_string($value) && is_float($shape)) {
            return BigInteger::fromString($value);
        }

        if (is_float($value) && ! is_finite($value)) {
            throw new InvalidOpenApiException('Non-finite numbers cannot be represented in OpenAPI.', $location);
        }

        if ($value instanceof stdClass || is_array($value)) {
            $shape = (array) $shape;

            foreach ((array) $value as $key => $child) {
                $child = $this->preserveNumbers($child, $shape[$key], $location->child($key));

                if ($value instanceof stdClass) {
                    $value->{$key} = $child;
                } else {
                    $value[$key] = $child;
                }
            }
        }

        return $value;
    }
}
