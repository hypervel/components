<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use Closure;
use Generator;
use Hypervel\Support\Json;
use Hypervel\Testing\Assert as PHPUnit;
use JsonException;
use stdClass;

use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_last;
use function array_map;
use function array_multisort;
use function array_slice;
use function count;
use function data_get;
use function explode;
use function get_debug_type;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function iterator_to_array;
use function ksort;
use function sort;

/** @internal */
class AssertableJsonString
{
    private readonly mixed $decoded;

    /** @throws JsonException */
    public function __construct(public readonly string $json)
    {
        $this->decoded = Json::decode($json);
    }

    public function json(?string $key = null): mixed
    {
        return $this->read($this->decoded, $key);
    }

    /** @throws JsonException */
    public function object(?string $key = null): mixed
    {
        return $this->read(Json::decode($this->json, false), $key);
    }

    private function read(mixed $root, ?string $key): mixed
    {
        if ($key === null) {
            return $root;
        }

        $segments = $this->segments($key);
        $wildcard = array_last(array_keys($segments, '*', true));
        if ($wildcard === null) {
            return $this->matches($root, $key, $segments, required: false)->current();
        }

        $items = data_get($root, array_slice($segments, 0, $wildcard + 1));
        if ($items === null || ! isset($segments[$wildcard + 1])) {
            return $items;
        }

        return array_map(
            fn (mixed $item) => $this->matches($item, $key, $segments, required: false, index: $wildcard + 1)->current(),
            $items
        );
    }

    public function assertCount(int $count, ?string $key = null): static
    {
        $data = $key === null ? $this->decoded : $this->valueAt($key);
        PHPUnit::assertIsArray($data, 'Expected a JSON array or object at [' . ($key ?? 'root') . '].');
        PHPUnit::assertCount($count, $data, "Failed to assert that the response count matched the expected {$count}");

        return $this;
    }

    public function assertIsArray(?string $key = null): static
    {
        foreach ($this->matches($this->object(), $key, $this->segments($key)) as $value) {
            PHPUnit::assertIsArray($value, 'Expected a JSON array at [' . ($key ?? 'root') . '], got ' . get_debug_type($value) . '.');
        }

        return $this;
    }

    public function assertIsObject(?string $key = null): static
    {
        foreach ($this->matches($this->object(), $key, $this->segments($key)) as $value) {
            PHPUnit::assertInstanceOf(stdClass::class, $value, 'Expected a JSON object at [' . ($key ?? 'root') . '], got ' . get_debug_type($value) . '.');
        }

        return $this;
    }

    public function assertMissingPath(string $path): static
    {
        PHPUnit::assertFalse(
            $this->matches($this->decoded, $path, $this->segments($path), required: false)->valid(),
            "Found unexpected path [{$path}] within the response JSON."
        );

        return $this;
    }

    public function assertPath(string $path, mixed $expect): static
    {
        $actual = $this->valueAt($path);

        if ($expect instanceof Closure) {
            PHPUnit::assertTrue($expect($actual), "Predicate failed for JSON path [{$path}].");
        } else {
            PHPUnit::assertSame($this->ordered($expect), $this->ordered($actual), "Unexpected value at JSON path [{$path}].");
        }

        return $this;
    }

    /** @param array<array-key, mixed> $expect */
    public function assertPathCanonicalizing(string $path, array $expect): static
    {
        $actual = $this->valueAt($path);
        PHPUnit::assertIsArray($actual, "Expected an array or object at [{$path}].");
        PHPUnit::assertSame($this->ordered($expect, sortList: true), $this->ordered($actual, sortList: true), "Unexpected value at JSON path [{$path}].");

        return $this;
    }

    private function valueAt(string $path): mixed
    {
        $segments = $this->segments($path);
        $matches = $this->matches($this->decoded, $path, $segments);

        return in_array('*', $segments, true) ? iterator_to_array($matches, false) : $matches->current();
    }

    /** @return list<string> */
    private function segments(?string $path): array
    {
        if ($path === null || (is_array($this->decoded) && array_key_exists($path, $this->decoded))) {
            return [];
        }

        return explode('.', $path);
    }

    /**
     * @param list<string> $segments
     * @return Generator<int, mixed>
     */
    private function matches(mixed $value, ?string $path, array $segments, bool $required = true, int $index = 0): Generator
    {
        if ($segments === []) {
            yield $path === null ? $value : ((array) $value)[$path];
            return;
        }

        while (isset($segments[$index])) {
            $children = $value instanceof stdClass ? (array) $value : $value;
            if (! is_array($children) || $children === []) {
                break;
            }

            $segment = $segments[$index];
            if ($segment === '*') {
                foreach ($children as $child) {
                    yield from $this->matches($child, $path, $segments, $required, $index + 1);
                }

                return;
            }

            if ($index > 0 && isset($segments[$index + 1])) {
                $remaining = array_slice($segments, $index);
                if (! in_array('*', $remaining, true) && array_key_exists($literal = implode('.', $remaining), $children)) {
                    yield $children[$literal];
                    return;
                }
            }

            $key = match ($segment) {
                '\*' => '*',
                '\{first}' => '{first}',
                '\{last}' => '{last}',
                '{first}' => array_key_first($children),
                '{last}' => array_key_last($children),
                default => $segment,
            };

            if (! array_key_exists($key, $children)) {
                break;
            }

            $value = $children[$key];
            ++$index;
        }

        if (! isset($segments[$index])) {
            yield $value;
        } elseif ($required) {
            PHPUnit::fail("Missing JSON path [{$path}].");
        }
    }

    /** @param array<array-key, mixed> $structure */
    public function assertStructure(array $structure, bool $exact = false): static
    {
        $this->checkStructure($structure, $this->decoded, $exact);

        return $this;
    }

    /** @param array<array-key, mixed> $structure */
    private function checkStructure(array $structure, mixed $data, bool $exact): void
    {
        PHPUnit::assertIsArray($data, 'Expected a JSON array or object.');

        $keys = [];
        foreach ($structure as $key => $value) {
            if ($key === '*' && is_array($value)) {
                PHPUnit::assertNotEmpty($data, 'A wildcard structure requires at least one item.');
                foreach ($data as $child) {
                    $this->checkStructure($value, $child, $exact);
                }

                continue;
            }

            $field = is_array($value) ? $key : $value;
            if (! is_string($field) && ! is_int($field)) {
                PHPUnit::fail('List field names or supply a nested structure for each field.');
            }

            PHPUnit::assertArrayHasKey($field, $data);
            if ($exact) {
                $keys[] = (string) $field;
            }
            if (is_array($value)) {
                $this->checkStructure($value, $data[$field], $exact);
            }
        }

        if ($exact && (count($structure) !== 1 || ! is_array($structure['*'] ?? null))) {
            $actual = array_map('strval', array_keys($data));
            sort($actual, SORT_STRING);
            sort($keys, SORT_STRING);
            PHPUnit::assertSame($keys, $actual);
        }
    }

    /** @param array<array-key, mixed> $data */
    public function assertSubset(array $data): static
    {
        $expected = Json::encode($data, JSON_PRESERVE_ZERO_FRACTION);
        $matches = $this->matchesValue($this->object(), Json::decode($expected, false), subset: true);
        PHPUnit::assertTrue($matches, $matches ? '' : "Expected JSON subset {$expected} within {$this->json}.");

        return $this;
    }

    /** @param array<array-key, mixed> $data */
    public function assertExact(array $data): static
    {
        $this->compareDocument($data, unordered: false);

        return $this;
    }

    /** @param array<array-key, mixed> $data */
    public function assertSimilar(array $data): static
    {
        $this->compareDocument($data, unordered: true);

        return $this;
    }

    /** @param array<array-key, mixed> $data */
    private function compareDocument(array $data, bool $unordered): void
    {
        $flags = JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE;
        PHPUnit::assertSame(
            Json::encode($this->ordered($data, $unordered, document: true), $flags),
            Json::encode($this->ordered($this->object(), $unordered, document: true), $flags)
        );
    }

    private function ordered(mixed $value, bool $sortList = false, bool $document = false): mixed
    {
        $object = $value instanceof stdClass;
        if (! $object && ! is_array($value)) {
            return enum_value($value);
        }

        $value = (array) $value;
        foreach ($value as $key => $child) {
            $value[$key] = $this->ordered($child, $document && $sortList, $document);
        }

        if ($object || ! array_is_list($value)) {
            ksort($value, SORT_STRING);

            // Sorting numeric object keys can turn a map into a PHP list.
            return $document ? (object) $value : $value;
        }

        if ($sortList && count($value) > 1) {
            $keys = array_map(static fn (mixed $item): string => Json::encode($item, JSON_PRESERVE_ZERO_FRACTION), $value);
            array_multisort($keys, SORT_STRING, $value);
        }

        return $value;
    }

    /** @param array<array-key, mixed> $data */
    public function assertFragment(array $data): static
    {
        $found = $this->hasFragment($data);
        PHPUnit::assertTrue($found, $found ? '' : 'Unable to find JSON fragment ' . Json::encode($data) . ' within ' . Json::encode($this->decoded) . '.');

        return $this;
    }

    /** @param array<array-key, mixed> $data */
    public function assertMissing(array $data): static
    {
        $found = $this->hasFragment($data, any: true);
        PHPUnit::assertFalse($found, $found ? 'Found an unexpected JSON field from ' . Json::encode($data) . '.' : '');

        return $this;
    }

    /** @param array<array-key, mixed> $data */
    public function assertMissingExact(array $data): static
    {
        $found = $this->hasFragment($data);
        PHPUnit::assertFalse($found, $found ? 'Found unexpected JSON fragment ' . Json::encode($data) . '.' : '');

        return $this;
    }

    /** @param array<array-key, mixed> $data */
    private function hasFragment(array $data, bool $any = false): bool
    {
        if (array_is_list($data)) {
            PHPUnit::fail('Provide a nonempty JSON fragment with field names.');
        }

        $root = $this->object();
        $fields = (array) Json::decode(Json::encode($data, JSON_PRESERVE_ZERO_FRACTION), false);

        return (is_array($root) || $root instanceof stdClass) && $this->findFragment($root, $fields, $any);
    }

    /**
     * @param array<array-key, mixed>|stdClass $node
     * @param array<array-key, mixed> $fields
     */
    private function findFragment(array|stdClass $node, array $fields, bool $any): bool
    {
        $object = $node instanceof stdClass;
        $remaining = $any ? 1 : count($fields);
        foreach ((array) $node as $key => $child) {
            if ($object && array_key_exists($key, $fields) && $this->matchesValue($child, $fields[$key])) {
                if (--$remaining === 0) {
                    return true;
                }
            }

            if ((is_array($child) || $child instanceof stdClass) && $this->findFragment($child, $fields, $any)) {
                return true;
            }
        }

        return false;
    }

    private function matchesValue(mixed $actual, mixed $expected, bool $subset = false): bool
    {
        if (! is_array($expected) && ! $expected instanceof stdClass) {
            return $actual === $expected;
        }

        if (is_array($expected) ? ! is_array($actual) : ! $actual instanceof stdClass) {
            return false;
        }

        $fields = (array) $expected;
        $children = (array) $actual;
        if ((! $subset || $fields === []) && count($children) !== count($fields)) {
            return false;
        }

        foreach ($fields as $key => $value) {
            if (! array_key_exists($key, $children) || ! $this->matchesValue($children[$key], $value, $subset)) {
                return false;
            }
        }

        return true;
    }
}
