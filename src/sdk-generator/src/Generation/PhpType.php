<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\Data\Optional;
use Hypervel\SdkGenerator\Rendering\Imports;
use Nette\PhpGenerator\Helpers;
use Nette\PhpGenerator\PhpNamespace;
use RuntimeException;

use function array_keys;
use function array_map;
use function count;
use function explode;
use function implode;
use function ltrim;
use function preg_last_error_msg;
use function preg_replace_callback;
use function strcmp;
use function strtolower;
use function usort;

readonly class PhpType
{
    public string $native;

    public string $doc;

    /** @var non-empty-list<string> */
    private array $alternatives;

    /**
     * Keep native signatures and precise PHPDoc together during generation.
     *
     * @param null|non-empty-list<string>|string $doc
     */
    public function __construct(string $native, string|array|null $doc = null)
    {
        $members = explode('|', $native);
        usort($members, self::compare(...));
        $this->native = implode('|', $members);
        $alternatives = $doc === null
            ? array_map(static fn (string $type): string => isset(Helpers::Keywords[strtolower($type)]) ? $type : '\\' . ltrim($type, '\\'), $members)
            : (array) $doc;
        usort($alternatives, self::compare(...));
        $this->alternatives = $alternatives;
        $this->doc = implode('|', $this->alternatives);
    }

    /**
     * Import class names in generated PHPDoc without interpreting shape keys as types.
     */
    public function document(PhpNamespace $namespace): string
    {
        return preg_replace_callback('~\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff\\\]*~', static function (array $match) use ($namespace): string {
            return Imports::add($namespace, ltrim($match[0], '\\'));
        }, $this->doc) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Register native class imports and use nullable shorthand in declarations.
     */
    public function signature(PhpNamespace $namespace): string
    {
        $members = explode('|', $this->native);

        foreach ($members as $member) {
            if (! isset(Helpers::Keywords[strtolower($member)])) {
                Imports::add($namespace, ltrim($member, '\\'));
            }
        }

        return count($members) === 2 && $members[1] === 'null'
            ? '?' . $members[0] : $this->native;
    }

    /**
     * Combine alternatives without emitting duplicate or mixed unions.
     */
    public static function union(self $first, self ...$others): self
    {
        $native = [];
        $docs = [];

        foreach ([$first, ...$others] as $type) {
            foreach (explode('|', $type->native) as $member) {
                $native[$member] = true;
            }

            foreach ($type->alternatives as $alternative) {
                $docs[$alternative] = true;
            }
        }

        if (isset($native['mixed'])) {
            return new self('mixed');
        }

        return new self(implode('|', array_keys($native)), array_keys($docs));
    }

    /**
     * Keep value alternatives stable and place absence and null at the end.
     */
    private static function compare(string $left, string $right): int
    {
        $rank = static fn (string $type): int => match (ltrim($type, '\\')) {
            Optional::class => 1,
            'null' => 2,
            default => 0,
        };

        return ($rank($left) <=> $rank($right)) ?: strcmp($left, $right);
    }

    /**
     * Preserve list keys while retaining the element's complete PHPDoc type.
     */
    public static function listOf(self $item): self
    {
        return new self('array', 'list<' . $item->doc . '>');
    }

    /**
     * Describe PHP maps whose integer-like wire keys may become integer array keys.
     */
    public static function mapOf(self $value): self
    {
        return new self('array', 'array<array-key, ' . $value->doc . '>');
    }

    /**
     * Describe positional values without implying a minimum tuple length.
     *
     * @param list<self> $prefix
     */
    public static function tuple(array $prefix, ?self $items): self
    {
        if ($prefix === []) {
            return $items === null ? new self('array', 'array{}') : self::listOf($items);
        }

        $positions = [];

        foreach ($prefix as $index => $type) {
            $positions[] = $index . '?: ' . $type->doc;
        }

        if ($items !== null) {
            $positions[] = '...<' . $items->doc . '>';
        }

        return new self('array', 'list{' . implode(', ', $positions) . '}');
    }
}
