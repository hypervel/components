<?php

declare(strict_types=1);

namespace Hypervel\Support;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Hypervel\Contracts\Pagination\CursorPaginator;
use Hypervel\Contracts\Pagination\Paginator;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Data\Attributes\Hidden;
use Hypervel\Data\Contracts\IncludeableData;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Pivot;
use InvalidArgumentException;
use League\Uri\Contracts\UriInterface;
use PropertyHookType;
use Psr\Http\Message\UriInterface as PsrUri;
use SensitiveParameterValue;
use stdClass;
use Symfony\Component\Uid\AbstractUid;
use Throwable;
use UnitEnum;

use function array_is_list;
use function array_key_exists;
use function explode;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_nan;
use function is_object;
use function is_scalar;
use function is_string;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function spl_object_id;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strpos;
use function strstr;
use function strtolower;
use function strtr;
use function substr;
use function trim;
use function urldecode;

final readonly class Redactor
{
    public const string REDACTED = 'REDACTED';

    public const string OMITTED = 'OMITTED';

    // Depth alone doesn't bound a branching cycle of PHP array references.
    private const int MAX_ITEMS = 100_000;

    private const string CREDENTIAL = '/(?:password(?:confirmation|hash)?|passwd|pwd|passphrase|passcode|secret|token|credentials?|jwt|(?:recovery|backup)codes?|codeverifier|(?:api|access|secret|signing|encryption|master|app|session|client|private)key)\z/';

    // Skip failed scheme candidates to avoid quadratic retries at hyphens and dots without PCRE JIT.
    private const string EMBEDDED_URL = '(?:^/|\b[a-z][a-z0-9+.-]*+(*SKIP)://)[^\s"<>]+';

    private const array URL_FIELDS = [
        'url' => true, 'uri' => true, 'redirect' => true, 'location' => true, 'referer' => true,
        'xinertialocation' => true, 'xinertiaredirect' => true, 'redirectlocation' => true,
        'contentlocation' => true, 'intended' => true, 'urlintended' => true, 'urlprevious' => true,
    ];

    private const array DIAGNOSTIC_NAMES = [
        'cookie' => true, 'setcookie' => true, 'authorization' => true, 'proxyauthorization' => true,
        'phpauthpw' => true, 'dpop' => true, 'signature' => true, 'mcpsessionid' => true,
        'xamzsignature' => true, 'xgoogsignature' => true, 'xamzcredential' => true,
        'awsaccesskeyid' => true, 'accesskeyid' => true, 'csrf' => true, 'xsrf' => true,
    ];

    /** @var array<array-key, true> */
    private array $fields;

    /** @param array<array-key, mixed> $fields */
    public function __construct(array $fields = [])
    {
        if (! array_is_list($fields)) {
            throw new InvalidArgumentException('app.sensitive_fields must be a list of field and header names.');
        }

        $names = [];
        foreach ($fields as $field) {
            if (! is_string($field) || trim($field) === '' || strpbrk($field, '.[]*') !== false) {
                throw new InvalidArgumentException('Use nonblank field or header names in app.sensitive_fields, without paths or wildcards.');
            }
            $names[self::normalize($field)] = true;
        }
        $this->fields = $names;
    }

    private static function normalize(string $name): string
    {
        return strtolower(str_replace(['-', '_', '.', ' '], '', $name));
    }

    public function isCredential(string $name): bool
    {
        return $this->matches($name, diagnostic: false);
    }

    public function isSensitive(string $name, bool $httpInput = false): bool
    {
        return $this->matches($name, httpInput: $httpInput);
    }

    private function matches(string $name, bool $diagnostic = true, bool $httpInput = false, bool $explicitOnly = false): bool
    {
        if ($explicitOnly && $this->fields === []) {
            return false;
        }

        $plain = strpbrk($name, '.[]-_ ') === false;
        if (! $plain && strpbrk($name, '.[]') !== false) {
            $bracketed = strpbrk($name, '[]') !== false;
            $parts = $bracketed ? explode('[', str_replace(']', '[', $name)) : explode('.', $name);
            foreach ($parts as $index => $part) {
                if ($part !== '' && $this->matches($part, $diagnostic, $httpInput && $index === 0, $explicitOnly)) {
                    return true;
                }
            }

            if ($bracketed) {
                return false;
            }
        }

        $name = $plain ? strtolower($name) : self::normalize($name);

        return isset($this->fields[$name]) || (! $explicitOnly && (
            ($diagnostic && isset(self::DIAGNOSTIC_NAMES[$name]))
            || ($httpInput && $name === 'code')
            || $name === 'devicecode' || $name === 'clientassertion' || $name === 'idtokenhint'
            || preg_match(self::CREDENTIAL, $name) === 1
        ));
    }

    /**
     * @param array<array-key, mixed> $fields
     * @return array<array-key, mixed>
     */
    public function fields(array $fields, bool $httpInput = false): array
    {
        if ($fields === []) {
            return [];
        }

        $result = $this->snapshot($fields, httpInput: $httpInput);

        return is_array($result) ? $result : [];
    }

    /**
     * Only a top-level exception belongs to the log handlers.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public function logContext(array $context): array
    {
        $exception = $context['exception'] ?? null;
        if (! $exception instanceof Throwable) {
            return $this->fields($context);
        }

        unset($context['exception']);

        return $this->fields($context) + ['exception' => $exception];
    }

    /**
     * @param array<array-key, array<array-key, null|string>|string> $headers
     * @return array<array-key, string>
     */
    public function headers(array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $values) {
            $result[strtolower((string) $name)] = implode(', ', $this->headerValues((string) $name, (array) $values));
        }

        return $result;
    }

    /**
     * @template TValue of string|null
     * @param array<array-key, TValue> $values
     * @param bool|(Closure(string): ?string) $query
     * @return array<array-key, string|TValue>
     */
    public function headerValues(string $name, array $values, bool|Closure $query = true): array
    {
        if ($this->isSensitive($name)) {
            return [self::REDACTED];
        }

        $name = self::normalize($name);
        $url = isset(self::URL_FIELDS[$name]);
        $hasUrlTargets = $name === 'link' || $name === 'refresh';
        $result = [];
        foreach ($values as $index => $value) {
            $result[$index] = match (true) {
                $value === null => $value,
                $url, str_starts_with($value, '//') => $this->url($value, $query),
                $hasUrlTargets, str_starts_with($value, '/'), str_contains($value, '://') => $this->embeddedUrls($value, $query, $name),
                default => $value,
            };
        }

        return $result;
    }

    /** @param bool|(Closure(string): ?string) $query */
    private function embeddedUrls(string $value, bool|Closure $query = true, string $header = ''): string
    {
        if (! str_contains($value, '?') && ! str_contains($value, '@') && ! str_contains($value, '#')) {
            return $value;
        }

        $pattern = match ($header) {
            'refresh' => '~^[\d.\s;,]*+(?:url\s*+=\s*+)?+(?:"\K[^"]*|\'\K[^\']*|\K.*)~is',
            'link' => '~(?:(?<=<)[^<>]++(?=>)|' . self::EMBEDDED_URL . ')~i',
            default => '~' . self::EMBEDDED_URL . '~i',
        };

        return preg_replace_callback($pattern, fn (array $match) => $this->url($match[0], $query), $value) ?? self::OMITTED;
    }

    /** @param bool|(Closure(string): ?string) $query Pass false to omit the query or a closure to filter it after masking. */
    public function url(string $url, bool|Closure $query = true): string
    {
        if ($query === true && ! str_contains($url, '=') && ! str_contains($url, '@')) {
            return $url;
        }

        $fragment = strpos($url, '#');
        $suffix = '';
        if ($fragment !== false) {
            $fragmentValue = substr($url, $fragment + 1);
            if ($query !== false || ! str_contains($fragmentValue, '=')) {
                $suffix = '#' . $this->query($fragmentValue);
            }
            $url = substr($url, 0, $fragment);
        }

        $start = strpos($url, '?');
        $path = $start === false ? $url : substr($url, 0, $start);
        if (str_contains($path, '@')) {
            $path = preg_replace('~(?:^[^/?#]*//|://)\K[^/?#]*@~', self::REDACTED . '@', $path) ?? self::REDACTED;
        }

        if ($start === false || $query === false) {
            return $path . $suffix;
        }

        $parameters = $this->query(substr($url, $start + 1));
        if ($query instanceof Closure && $parameters !== '') {
            $parameters = $query($parameters);
        }

        return $path . ($parameters === null ? '' : '?' . $parameters) . $suffix;
    }

    public function query(string $query): string
    {
        // A semicolon can start another parameter or be part of the secret itself.
        $parts = explode('&', $query);
        foreach ($parts as $index => $part) {
            // A question mark may be part of a configured name or start a nested query.
            if (str_contains($part, '?') && ($name = strstr($part, '=', true)) !== false && ! $this->isSensitive(urldecode($name), httpInput: true)) {
                $part = strtr($part, '?', ';');
            }
            $offset = 0;
            foreach (explode(';', $part) as $pair) {
                $equals = strpos($pair, '=');
                if ($equals === false) {
                    $offset += strlen($pair) + 1;
                    continue;
                }
                $name = substr($pair, 0, $equals);
                $name = urldecode($name);
                if ($this->isSensitive($name, httpInput: true) || self::normalize($name) === 'sig') {
                    $parts[$index] = substr($parts[$index], 0, $offset + $equals + 1) . self::REDACTED;
                    break;
                }
                $offset += strlen($pair) + 1;
            }
        }

        $result = implode('&', $parts);

        return str_contains($result, '@') && str_contains($result, '//')
            ? preg_replace('~(?:=//|://)\K[^/?#&]*@~', self::REDACTED . '@', $result) ?? self::REDACTED
            : $result;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    public function oldInput(array $input): array
    {
        $names = [];
        $remaining = self::MAX_ITEMS;

        return $this->filterInput($input, $names, $remaining, Json::MAXIMUM_NESTING_DEPTH - 4);
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array<string, bool> $names
     * @return array<array-key, mixed>
     */
    private function filterInput(array $input, array &$names, int &$remaining, int $depth): array
    {
        $result = [];
        foreach ($input as $name => $value) {
            if (--$remaining < 0) {
                break;
            }
            if (is_string($name) && ($names[$name] ??= $this->isCredential($name))) {
                continue;
            }

            if (is_object($value)) {
                $value = match (true) {
                    $value::class === stdClass::class => (array) $value,
                    ($value instanceof Collection || $value instanceof Stringable) && ClassMetadataCache::sensitiveProperties($value) !== [] => $value,
                    $value instanceof Collection => $value->all(),
                    $value instanceof Stringable => $value->value(),
                    default => $value,
                };
            }

            if (is_float($value) && ! is_finite($value)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $result[$name] = $value;
            } elseif (is_array($value) && $depth > 1) {
                $result[$name] = $this->filterInput($value, $names, $remaining, $depth - 1);
            }
        }

        return $result;
    }

    /** @param array<string, bool> $names */
    private function masks(string $name, mixed $value, bool $httpInput, array &$names): bool
    {
        if ($value === null || is_bool($value)) {
            return $this->matches($name, explicitOnly: true);
        }

        return $httpInput ? $this->matches($name, httpInput: true) : ($names[$name] ??= $this->matches($name));
    }

    private function scalar(mixed $value, ?string $name): mixed
    {
        if (is_string($value) && (str_contains($value, '=') || str_contains($value, '@'))) {
            if (str_starts_with($value, '//') || ($name !== null && isset(self::URL_FIELDS[self::normalize($name)]))) {
                return $this->url($value);
            }
            if (str_starts_with($value, '/') || str_contains($value, '://')) {
                return $this->embeddedUrls($value);
            }
        }
        if (is_float($value) && ! is_finite($value)) {
            return is_nan($value) ? 'NaN' : ($value > 0 ? 'INF' : '-INF');
        }

        return is_scalar($value) || $value === null ? $value : get_debug_type($value);
    }

    public function snapshot(mixed $value, ?string $name = null, bool $httpInput = false): mixed
    {
        if ($name !== null && $this->matches($name, httpInput: $httpInput, explicitOnly: $value === null || is_bool($value))) {
            return self::REDACTED;
        }
        if (! is_array($value) && ! is_object($value)) {
            return $this->scalar($value, $name);
        }

        $active = $names = [];
        $remaining = self::MAX_ITEMS;
        return $this->walk($value, $name, $httpInput, $active, $names, $remaining, Json::MAXIMUM_NESTING_DEPTH + 1);
    }

    /**
     * Inspect the stored fields of a job or event, including private ones.
     *
     * @return array<string, mixed>
     */
    public function properties(object $object): array
    {
        if ($object instanceof SensitiveParameterValue) {
            return [];
        }

        $active = [spl_object_id($object) => true];
        $names = [];
        $remaining = self::MAX_ITEMS;

        return $this->readProperties($object, true, $active, $names, $remaining, Json::MAXIMUM_NESTING_DEPTH + 1);
    }

    /**
     * @param array<int, true> $active
     * @param array<string, bool> $names
     */
    private function walk(mixed $value, ?string $name, bool $httpInput, array &$active, array &$names, int &$remaining, int $depth): mixed
    {
        if ($depth <= 0 && (is_object($value) || is_array($value))) {
            return self::OMITTED;
        }

        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                if (--$remaining < 0) {
                    $result[$key] = self::OMITTED;
                    break;
                }
                $field = is_string($key) ? $key : $name;
                if (is_string($key) && $this->masks($key, $item, $httpInput, $names)) {
                    $result[$key] = self::REDACTED;
                } elseif (! is_array($item) && ! is_object($item)) {
                    $result[$key] = $this->scalar($item, $field);
                } else {
                    $result[$key] = $this->walk($item, $field, $key === '_old_input', $active, $names, $remaining, $depth - 1);
                }
            }

            return $result;
        }

        if (! is_object($value)) {
            return $this->scalar($value, $name);
        }

        $id = spl_object_id($value);
        if (isset($active[$id])) {
            return self::OMITTED;
        }
        $active[$id] = true;
        try {
            $data = match (true) {
                $value instanceof SensitiveParameterValue => self::REDACTED,
                $value instanceof Model => $this->model($value),
                $value instanceof BackedEnum => $value->value,
                $value instanceof UnitEnum => $value->name,
                $value instanceof AbstractUid => (string) $value,
                $value instanceof DateTimeInterface => $value->format('Y-m-d\TH:i:s.uP'),
                $value instanceof Uri, $value instanceof PsrUri, $value instanceof UriInterface => (string) $value,
                $value instanceof Throwable => ['class' => $value::class, 'message' => $value->getMessage(), 'file' => $value->getFile(), 'line' => $value->getLine()],
                $value::class === stdClass::class => (array) $value,
                ClassMetadataCache::sensitiveProperties($value) !== [] => $value,
                $value instanceof Stringable => $value->value(),
                $value instanceof MessageBag => $value->messages(),
                $value instanceof Fluent => $value->getAttributes(),
                $value instanceof Collection => $value->all(),
                $value instanceof Paginator, $value instanceof CursorPaginator => $value->items(),
                default => $value,
            };

            if ($data === $value) {
                return $this->readProperties($value, false, $active, $names, $remaining, $depth) ?: $value::class;
            }

            return $this->walk($data, $value instanceof Uri || $value instanceof PsrUri || $value instanceof UriInterface ? 'uri' : $name, $httpInput, $active, $names, $remaining, $depth);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return self::OMITTED;
        } finally {
            unset($active[$id]);
        }
    }

    /**
     * @param array<int, true> $active
     * @param array<string, bool> $names
     * @return array<string, mixed>
     */
    private function readProperties(object $object, bool $includePrivate, array &$active, array &$names, int &$remaining, int $depth): array
    {
        if ($object instanceof IncludeableData && $object->hasPartialsDefinition()) {
            return [];
        }

        $marks = ClassMetadataCache::sensitiveProperties($object);
        $data = [];
        foreach (ClassMetadataCache::instanceProperties($object) as $storageKey => $property) {
            if ((! $includePrivate && ! $property->isPublic()) || $property->hasHook(PropertyHookType::Get)
                || ! $property->isInitialized($object) || ClassMetadataCache::hasPropertyAttribute($property, Hidden::class)) {
                continue;
            }
            $name = $property->name;
            $key = array_key_exists($name, $data) ? $property->class . '::$' . $name : $name;
            if (--$remaining < 0) {
                $data[$key] = self::OMITTED;
                break;
            }
            if (isset($marks[$storageKey])) {
                $data[$key] = self::REDACTED;
                continue;
            }
            $value = $property->getRawValue($object);
            $data[$key] = $this->masks($name, $value, false, $names)
                ? self::REDACTED
                : $this->walk($value, $name, false, $active, $names, $remaining, $depth - 1);
        }

        return $data;
    }

    public function model(Model $model): string
    {
        $names = $model instanceof Pivot && ! $model->incrementing
            ? [$model->getForeignKey(), $model->getRelatedKey()]
            : [$model->getKeyName()];
        $keys = [];
        foreach ($names as $name) {
            if ($this->isSensitive($name) || in_array($name, $model->getHidden(), true)
                || ($model->getVisible() !== [] && ! in_array($name, $model->getVisible(), true))) {
                $keys[] = self::REDACTED;
                continue;
            }
            $key = $model->getAttribute($name);
            $keys[] = match (true) {
                $key instanceof BackedEnum => $key->value,
                $key instanceof AbstractUid => (string) $key,
                is_scalar($key), $key === null => $key,
                default => self::REDACTED,
            };
        }

        return $model::class . ':' . implode('_', $keys);
    }
}
