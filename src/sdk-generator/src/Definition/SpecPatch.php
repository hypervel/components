<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePatch;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Yaml\BigInteger;
use stdClass;

use function array_map;
use function array_slice;
use function count;
use function explode;
use function in_array;
use function preg_match;
use function str_starts_with;
use function strtr;
use function substr;
use function trim;

/**
 * @phpstan-import-type SourceValue from SourceNode
 */
class SpecPatch
{
    /**
     * Describe an asserted correction to one source document.
     *
     * @param SourceValue $value
     * @param SourceValue $expected
     */
    private function __construct(
        private readonly PatchOperation $operation,
        private readonly string $pointer,
        private readonly array|stdClass|BigInteger|string|int|float|bool|null $value,
        private readonly array|stdClass|BigInteger|string|int|float|bool|null $expected,
        private readonly string $description,
        private readonly ?string $from = null,
    ) {
    }

    /**
     * Add a value only when its target does not already exist.
     *
     * @param SourceValue $value
     */
    public static function add(string $pointer, array|stdClass|BigInteger|string|int|float|bool|null $value, string $description): self
    {
        return new self(PatchOperation::Add, $pointer, $value, null, $description);
    }

    /**
     * Replace a value only while the provider still supplies the expected value.
     *
     * @param SourceValue $expected
     * @param SourceValue $value
     */
    public static function replace(string $pointer, array|stdClass|BigInteger|string|int|float|bool|null $expected, array|stdClass|BigInteger|string|int|float|bool|null $value, string $description): self
    {
        return new self(PatchOperation::Replace, $pointer, $value, $expected, $description);
    }

    /**
     * Remove a value only while the provider still supplies the expected value.
     *
     * @param SourceValue $expected
     */
    public static function remove(string $pointer, array|stdClass|BigInteger|string|int|float|bool|null $expected, string $description): self
    {
        return new self(PatchOperation::Remove, $pointer, null, $expected, $description);
    }

    /**
     * Move an object member to an absent destination without changing its value.
     */
    public static function move(string $from, string $to, string $description): self
    {
        return new self(PatchOperation::Move, $to, null, null, $description, $from);
    }

    /**
     * Validate the pointer and snapshot configuration values before source loading.
     */
    public function freeze(SourcePointer $source): SourcePatch
    {
        $tokens = $this->tokens($this->pointer, $source);
        $from = $this->from === null ? null : $this->tokens($this->from, $source);

        if (trim($this->description) === '') {
            throw new InvalidDefinitionException("The patch at [{$source}{$this->pointer}] needs a description.");
        }

        if ($from !== null) {
            if ($from === [] || $tokens === []) {
                throw new InvalidDefinitionException("A move cannot target a document root in [{$source->definition}].");
            }

            if (array_slice($tokens, 0, count($from)) === $from) {
                throw new InvalidDefinitionException("A move cannot target its own source or subtree in [{$source->definition}].");
            }
        }

        $location = new SourcePointer($source->definition, $source->source, $source->file, $this->pointer);

        return new SourcePatch(
            $this->operation,
            $location,
            $tokens,
            $this->description,
            in_array($this->operation, [PatchOperation::Remove, PatchOperation::Move], true) ? null : SourceNode::from($this->value, $location),
            in_array($this->operation, [PatchOperation::Add, PatchOperation::Move], true) ? null : SourceNode::from($this->expected, $location),
            $from,
        );
    }

    /**
     * Validate and decode a JSON pointer once.
     *
     * @return list<string>
     */
    private function tokens(string $pointer, SourcePointer $source): array
    {
        if ($pointer !== '' && (! str_starts_with($pointer, '/') || preg_match('/~(?:[^01]|$)/', $pointer))) {
            throw new InvalidDefinitionException("Invalid patch pointer [{$pointer}] in [{$source->definition}].");
        }

        return $pointer === '' ? [] : array_map(
            static fn (string $token): string => strtr($token, ['~1' => '/', '~0' => '~']),
            explode('/', substr($pointer, 1)),
        );
    }
}
