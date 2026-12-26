<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\PatchOperation;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;

use function array_values;
use function count;
use function is_array;
use function substr;

readonly class SourcePatch
{
    /**
     * Retain an immutable patch and its original source target.
     *
     * @param list<string> $tokens
     * @param null|list<string> $from
     */
    public function __construct(
        public PatchOperation $operation,
        public SourcePointer $location,
        public array $tokens,
        public string $description,
        public ?SourceNode $value,
        public ?SourceNode $expected,
        public ?array $from = null,
    ) {
    }

    /**
     * Apply a correction without changing any existing source nodes.
     */
    public function apply(SourceNode $root): SourceNode
    {
        if ($this->from !== null) {
            $value = $root;

            foreach ($this->from as $offset => $key) {
                if ($offset === count($this->from) - 1 && $value->kind !== SourceKind::Object) {
                    $this->fail('A move source must be an object member.');
                }

                $value = $value->get($key);

                if ($value === null) {
                    $this->fail('The move source does not exist.');
                }
            }

            $removed = $this->update($root, 0, $this->from, null);

            return $this->update($removed, 0, $this->tokens, $value);
        }

        if ($this->tokens === []) {
            if ($this->operation !== PatchOperation::Replace) {
                $this->fail('Only replace can target a document root.');
            }

            $this->checkExpected($root);

            // @phpstan-ignore return.type (the patch operation says whether a value and an expected value are set)
            return $this->value;
        }

        return $this->update($root, 0, $this->tokens, $this->value);
    }

    /**
     * Copy only the affected branch and keep untouched source provenance.
     *
     * @param list<string> $tokens
     */
    private function update(SourceNode $node, int $offset, array $tokens, ?SourceNode $value): SourceNode
    {
        if (! is_array($node->value)) {
            $this->fail('The target parent is not an object or array.');
        }

        $key = $tokens[$offset];
        $current = $node->get($key);
        $children = $node->value;

        if ($offset < count($tokens) - 1) {
            if ($current === null) {
                $this->fail('The target parent does not exist.');
            }

            $children[$key] = $this->update($current, $offset + 1, $tokens, $value);

            return $node->withChildren($children);
        }

        if ($this->operation === PatchOperation::Move && $node->kind !== SourceKind::Object) {
            $this->fail('A move destination must be an object member.');
        }

        if ($this->operation === PatchOperation::Add || ($this->operation === PatchOperation::Move && $value !== null)) {
            if ($current !== null) {
                $this->fail('The add target already exists.');
            }

            if ($node->kind === SourceKind::Array) {
                if ($key !== '-' && $key !== (string) count($children)) {
                    $this->fail('An array add must append at its next index or use -.');
                }

                $children[] = $key === '-'
                    // @phpstan-ignore method.nonObject (the patch operation says whether a value and an expected value are set)
                    ? $value->withLocation(new SourcePointer(
                        $this->location->definition,
                        $this->location->source,
                        $this->location->file,
                        substr($this->location->pointer, 0, -1) . count($children),
                    ))
                    : $value;
            } else {
                $children[$key] = $value;
            }
        } else {
            if ($this->operation !== PatchOperation::Move) {
                $this->checkExpected($current);
            }

            if ($this->operation === PatchOperation::Replace) {
                $children[$key] = $value;
            } else {
                unset($children[$key]);

                if ($node->kind === SourceKind::Array) {
                    $children = array_values($children);
                }
            }
        }

        // @phpstan-ignore argument.type (the patch operation says whether a value and an expected value are set)
        return $node->withChildren($children);
    }

    /**
     * Refuse a correction whose provider value has changed or disappeared.
     */
    private function checkExpected(?SourceNode $current): void
    {
        // @phpstan-ignore argument.type (the patch operation says whether a value and an expected value are set)
        if ($current === null || ! $current->equals($this->expected)) {
            $this->fail('The target does not match the expected value.');
        }
    }

    /**
     * Identify the stale correction and its definition without hiding the target.
     */
    private function fail(string $message): never
    {
        throw new InvalidDefinitionException("Patch [{$this->description}] at [{$this->location}]: {$message}");
    }
}
