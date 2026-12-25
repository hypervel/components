<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Enums\Version;
use InvalidArgumentException;

use function array_any;
use function array_shift;
use function count;
use function implode;
use function ltrim;
use function mb_check_encoding;
use function preg_match;
use function preg_split;
use function rawurldecode;
use function rawurlencode;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strspn;
use function substr;
use function trim;

class Directives
{
    private const array DEFAULT_TAGS = ['!' => '!', '!!' => 'tag:yaml.org,2002:'];

    private const string URI_CHARACTERS = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz-#;/?:@&=+$,_.!~*'()[]";

    public bool $explicitVersion = false;

    public ?bool $documentStart = null;

    public bool $documentEnd = false;

    /** @var array<string, string> */
    public private(set) array $tags = self::DEFAULT_TAGS;

    private bool $atNextDocument = false;

    private bool $yamlDeclared = false;

    /** @var array<string, true> */
    private array $declaredHandles = [];

    /**
     * Create directive state from decoded tag prefixes.
     *
     * @param array<string, string> $tags
     */
    public function __construct(public Version $version = Version::Yaml12, array $tags = [])
    {
        foreach ($tags as $handle => $prefix) {
            $this->setTag($handle, $prefix);
        }
    }

    /**
     * Associate a handle with a decoded tag prefix.
     */
    public function setTag(string $handle, string $prefix): static
    {
        if (preg_match('/\A(?:!|!!|![0-9A-Za-z-]+!)\z/', $handle) !== 1) {
            throw new InvalidArgumentException('A tag handle must be !, !!, or a name of letters, digits or hyphens bounded by !.');
        }

        if ($prefix === '' || ! mb_check_encoding($prefix, 'UTF-8')) {
            throw new InvalidArgumentException('A tag prefix must be nonempty UTF-8 text.');
        }

        $this->tags[$handle] = $prefix;

        return $this;
    }

    /**
     * Copy directive values and document boundary flags.
     */
    public function copy(): static
    {
        return clone $this;
    }

    /**
     * Capture document directives and advance the stream's inheritance state.
     */
    public function forDocument(): static
    {
        $document = new static($this->version);
        $document->tags = $this->tags;
        $document->explicitVersion = $this->explicitVersion;
        $this->yamlDeclared = false;
        $this->declaredHandles = [];

        if ($this->version === Version::Yaml11) {
            $this->atNextDocument = true;
        } else {
            $this->atNextDocument = false;
            $this->explicitVersion = false;
            $this->tags = self::DEFAULT_TAGS;
        }

        return $document;
    }

    /**
     * Apply one directive line and report recoverable errors to its composer.
     *
     * @param Closure(int, string, bool): void $onError
     */
    public function add(string $line, Closure $onError): bool
    {
        if ($this->atNextDocument) {
            $this->explicitVersion = false;
            $this->tags = self::DEFAULT_TAGS;
            $this->atNextDocument = false;
        }

        $parts = preg_split('/[ \t]+/', trim($line, " \t"));
        // @phpstan-ignore argument.type (preg_split with this fixed pattern returns a list)
        $name = array_shift($parts);

        if ($name === '%YAML') {
            if ($this->yamlDeclared) {
                $onError(0, 'The YAML directive may only appear once per document.', false);

                return false;
            }

            $this->yamlDeclared = true;
            $this->explicitVersion = true;

            if (count($parts) !== 1 || preg_match('/\A([0-9]+)\.([0-9]+)\z/', $parts[0], $version) !== 1) {
                $onError(0, 'The YAML directive must contain one major.minor version.', false);

                return false;
            }

            $major = ltrim($version[1], '0') ?: '0';
            $minor = ltrim($version[2], '0') ?: '0';

            if ($major === '1' && ($minor === '1' || $minor === '2')) {
                $this->version = $minor === '1' ? Version::Yaml11 : Version::Yaml12;

                return true;
            }

            $futureMinor = $major === '1' && $minor !== '0';

            if ($futureMinor) {
                $this->version = Version::Yaml12;
            }

            $onError(6, 'Unsupported YAML version.', $futureMinor);

            return false;
        }

        if ($name === '%TAG') {
            if (count($parts) !== 2 || preg_match('/\A(?:!|!!|![0-9A-Za-z-]+!)\z/', $parts[0]) !== 1) {
                $onError(0, 'The TAG directive must contain a valid handle and one prefix.', false);

                return false;
            }

            [$handle, $source] = $parts;

            if (isset($this->declaredHandles[$handle])) {
                $onError(0, 'The TAG directive may only appear once per handle in a document.', false);

                return false;
            }

            $this->declaredHandles[$handle] = true;
            if (str_contains(',[]', $source[0])) {
                $onError(0, 'A global tag prefix must escape an initial flow delimiter.', false);

                return false;
            }

            $prefix = $this->decode($source, fn (string $message) => $onError(0, $message, false));

            if ($prefix === null) {
                return false;
            }

            $this->tags[$handle] = $prefix;

            return true;
        }

        $onError(0, 'Unknown directive.', true);

        return false;
    }

    /**
     * Resolve a tag spelling to its decoded name or non-specific marker.
     *
     * @param Closure(string): void $onError
     */
    public function resolveTag(string $source, Closure $onError): ?string
    {
        if ($source === '!') {
            return '!';
        }

        if (str_starts_with($source, '!<')) {
            if (! str_ends_with($source, '>')) {
                $onError('A verbatim tag must end with >.');

                return null;
            }

            $tag = $this->decode(substr($source, 2, -1), $onError);

            if ($tag === '!') {
                $onError('A verbatim tag cannot be the non-specific ! marker.');

                return null;
            }

            return $tag;
        }

        if (preg_match('/\A(![0-9A-Za-z-]*!|!)([^!]*)\z/s', $source, $parts) !== 1) {
            $onError('Invalid tag handle.');

            return null;
        }

        [, $handle, $suffix] = $parts;

        if ($suffix === '' || strcspn($suffix, ',[]{}') !== strlen($suffix)) {
            $onError('A tag suffix must be nonempty and escape flow delimiters.');

            return null;
        }

        if (! isset($this->tags[$handle])) {
            $onError('Undefined tag handle.');

            return null;
        }

        $decoded = $this->decode($suffix, $onError);

        return $decoded === null ? null : $this->tags[$handle] . $decoded;
    }

    /**
     * Format a decoded tag using its most specific applicable handle.
     */
    public function formatTag(string $tag): string
    {
        if ($tag === '!') {
            return '!';
        }

        $handle = null;
        $prefixLength = 0;

        foreach ($this->tags as $candidate => $prefix) {
            $length = strlen($prefix);

            if ($length > $prefixLength && strlen($tag) > $length && str_starts_with($tag, $prefix)) {
                $handle = $candidate;
                $prefixLength = $length;
            }
        }

        return $handle === null
            ? '!<' . $this->encode($tag) . '>'
            : $handle . $this->encode(substr($tag, $prefixLength), shorthand: true);
    }

    /**
     * Emit directive lines, optionally limiting prefixes to tags in use.
     *
     * @param null|list<string> $usedTags
     */
    public function toYaml(?array $usedTags = null): string
    {
        $lines = $this->explicitVersion ? ['%YAML ' . $this->version->value] : [];

        foreach ($this->tags as $handle => $prefix) {
            if ((self::DEFAULT_TAGS[$handle] ?? null) === $prefix) {
                continue;
            }

            if ($usedTags !== null && ! array_any($usedTags, fn (string $tag) => str_starts_with($tag, $prefix))) {
                continue;
            }

            $encoded = $this->encode($prefix);

            if (str_contains('#,[]', $encoded[0])) {
                $encoded = rawurlencode($encoded[0]) . substr($encoded, 1);
            }

            $lines[] = '%TAG ' . $handle . ' ' . $encoded;
        }

        return implode("\n", $lines);
    }

    /**
     * Decode YAML tag escapes exactly once, without URI normalization.
     *
     * @param Closure(string): void $onError
     */
    private function decode(string $source, Closure $onError): ?string
    {
        if ($source === ''
            || strspn($source, self::URI_CHARACTERS . '%') !== strlen($source)
            || preg_match('/%(?![0-9a-fA-F]{2})/', $source) === 1) {
            $onError('Invalid tag characters or percent escape.');

            return null;
        }

        $decoded = rawurldecode($source);

        if (! mb_check_encoding($decoded, 'UTF-8')) {
            $onError('Tag escapes must encode valid UTF-8.');

            return null;
        }

        return $decoded;
    }

    /**
     * Escape bytes that cannot appear in the selected YAML tag spelling.
     */
    private function encode(string $tag, bool $shorthand = false): string
    {
        if ($tag === '' || ! mb_check_encoding($tag, 'UTF-8')) {
            throw new InvalidArgumentException('A tag must be nonempty UTF-8 text.');
        }

        $characters = $shorthand ? str_replace(['!', ',', '[', ']'], '', self::URI_CHARACTERS) : self::URI_CHARACTERS;
        $result = '';

        for ($offset = 0, $length = strlen($tag); $offset < $length;) {
            $run = strspn($tag, $characters, $offset);
            $result .= substr($tag, $offset, $run);
            $offset += $run;

            if ($offset < $length) {
                $result .= rawurlencode($tag[$offset++]);
            }
        }

        return $result;
    }
}
