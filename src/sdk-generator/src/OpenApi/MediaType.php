<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;

use function array_key_exists;
use function array_shift;
use function array_values;
use function count;
use function explode;
use function ksort;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;

readonly class MediaType
{
    private const string TOKEN = '[!#$%&\'*+.^_`|~0-9A-Za-z-]++';

    private const string QUOTED = '"(?:[\t\x20\x21\x23-\x5B\x5D-\x7E\x80-\xFF]++|\x5C[\t\x20-\x7E\x80-\xFF])*+"';

    private const string SYNTAX = self::TOKEN . '/' . self::TOKEN
        . '(?:[ \t]*+;[ \t]*+(?:' . self::TOKEN . '=(?:' . self::TOKEN . '|' . self::QUOTED . '))?)*+[ \t]*+';

    /**
     * Retain a declaration's wire spelling and normalized matching fields.
     *
     * @param array<array-key, string> $parameters
     */
    private function __construct(
        public string $value,
        public string $type,
        public string $subtype,
        public array $parameters,
    ) {
    }

    /**
     * Validate one source media type or range without repairing malformed syntax.
     */
    public static function parse(string $value): self
    {
        $trimmed = trim($value, " \t");

        if (preg_match('@\A' . self::SYNTAX . '\z@D', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid media type [{$value}].");
        }

        $parts = HeaderUtils::split($trimmed, ';=');
        [$type, $subtype] = explode('/', strtolower(array_shift($parts)[0]), 2);

        if (($type === '*' && $subtype !== '*')
            || ($type !== '*' && str_contains($type, '*'))
            || ($subtype !== '*' && str_contains($subtype, '*'))) {
            throw new InvalidArgumentException("Media range [{$value}] must use only [type/*] or [*/*] wildcards.");
        }

        $parameters = [];

        foreach ($parts as [$name, $parameter]) {
            $name = strtolower($name);

            if (array_key_exists($name, $parameters)) {
                throw new InvalidArgumentException("Duplicate parameter [{$name}] in media type [{$value}].");
            }

            $parameters[$name] = $name === 'charset' ? strtolower($parameter) : $parameter;
        }

        ksort($parameters, SORT_STRING);

        return new self($value, $type, $subtype, $parameters);
    }

    /**
     * Read encoding alternatives without splitting commas inside quoted parameters.
     *
     * @return non-empty-list<self>
     */
    public static function parseList(string $value): array
    {
        $types = [];
        $offset = 0;

        do {
            if (preg_match('@\G[ \t]*+(' . self::SYNTAX . ')(,|\z)@D', $value, $match, offset: $offset) !== 1) {
                throw new InvalidArgumentException("Invalid media type list [{$value}].");
            }

            $type = self::parse(trim($match[1], " \t"));
            $types[$type->key()] ??= $type;
            $offset += strlen($match[0]);
        } while ($match[2] === ',');

        return array_values($types);
    }

    /**
     * Determine whether the declaration leaves its concrete subtype unspecified.
     */
    public function isRange(): bool
    {
        return $this->subtype === '*';
    }

    /**
     * Match a concrete media type while allowing unrelated actual parameters.
     */
    public function matches(self $actual): bool
    {
        return ! $actual->isRange() && $this->covers($actual);
    }

    /**
     * Determine whether every representation in the other range matches this declaration.
     */
    public function covers(self $actual): bool
    {
        if (($this->type !== '*' && $this->type !== $actual->type)
            || ($this->subtype !== '*' && $this->subtype !== $actual->subtype)) {
            return false;
        }

        foreach ($this->parameters as $name => $value) {
            if (($actual->parameters[$name] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether one concrete media type could satisfy both declarations.
     */
    public function overlaps(self $other): bool
    {
        if (($this->type !== '*' && $other->type !== '*' && $this->type !== $other->type)
            || ($this->subtype !== '*' && $other->subtype !== '*' && $this->subtype !== $other->subtype)) {
            return false;
        }

        foreach ($this->parameters as $name => $value) {
            if (array_key_exists($name, $other->parameters) && $other->parameters[$name] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find the range accepted by both declarations.
     */
    public function intersection(self $other): ?self
    {
        if (! $this->overlaps($other)) {
            return null;
        }

        $type = $this->type === '*' ? $other->type : $this->type;
        $subtype = $this->subtype === '*' ? $other->subtype : $this->subtype;
        $parameters = $this->parameters + $other->parameters;
        ksort($parameters, SORT_STRING);
        $value = $type . '/' . $subtype . ($parameters === [] ? '' : '; ' . HeaderUtils::toString($parameters, ';'));

        return new self($value, $type, $subtype, $parameters);
    }

    /**
     * Rank subtype specificity before the number of matching parameter constraints.
     *
     * @return array{int, int}
     */
    public function priority(): array
    {
        return [$this->type === '*' ? 0 : ($this->subtype === '*' ? 1 : 2), count($this->parameters)];
    }

    /**
     * Identify equivalent declarations independently of case, quoting and order.
     */
    public function key(): string
    {
        return $this->type . '/' . $this->subtype . ($this->parameters === [] ? '' : '; ' . HeaderUtils::toString($this->parameters, ';'));
    }
}
