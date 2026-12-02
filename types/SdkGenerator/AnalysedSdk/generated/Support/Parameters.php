<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support;

use GuzzleHttp\Cookie\SetCookie;
use Hypervel\Saloon\Data\MultipartValue;
use Hypervel\Saloon\Http\PendingRequest;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use stdClass;

class Parameters
{
    /**
     * Encode one query parameter without losing repeated names.
     */
    public static function query(
        string $name,
        mixed $value,
        bool $explode,
        string $pointer,
        string $separator = ',',
        bool $deep = false,
        string $encoding = 'uri',
        bool $allowReserved = false,
    ): string {
        $pairs = self::pairs($name, $value, $explode, $pointer, $separator, $deep, $encoding, $allowReserved);

        return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $pairs));
    }

    /**
     * Expand a form-style value into ordered name and value pairs.
     *
     * @return list<array{string, string}>
     */
    public static function pairs(
        string $name,
        mixed $value,
        bool $explode,
        string $pointer,
        string $separator = ',',
        bool $deep = false,
        string $encoding = 'uri',
        bool $allowReserved = false,
    ): array {
        $members = self::members($value, $pointer);

        if ($members === []) {
            return [];
        }

        $encodedName = self::encode($name, $encoding, false, $pointer);

        if ($members === null || ! $explode) {
            return [[$encodedName, self::join($value, $members, false, $pointer, $separator, $encoding, $allowReserved)]];
        }

        $pairs = [];

        foreach ($members as $key => $member) {
            $memberPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $memberName = $value instanceof stdClass
                ? self::encode((string) $key, $encoding, $allowReserved, $memberPointer)
                : $encodedName;

            if ($deep) {
                $memberName = $encodedName . self::encode('[', $encoding, false, $pointer)
                    . $memberName . self::encode(']', $encoding, false, $pointer);
            }

            $pairs[] = [$memberName, self::encode(self::scalar($member, $memberPointer), $encoding, $allowReserved, $memberPointer)];
        }

        return $pairs;
    }

    /**
     * Encode a simple, label or matrix path value.
     */
    public static function path(
        string $name,
        mixed $value,
        string $style,
        bool $explode,
        string $pointer,
        string $separator = ',',
    ): string {
        $members = self::members($value, $pointer);

        if ($members === []) {
            throw new InvalidArgumentException('An empty collection cannot supply a path parameter at [' . $pointer . '].');
        }

        if ($style !== 'matrix') {
            $separator = $style === 'label' && $explode ? '.' : $separator;

            return ($style === 'label' ? '.' : '') . self::join($value, $members, $explode, $pointer, $separator, 'uri', false);
        }

        $name = rawurlencode($name);

        if ($members === null || ! $explode) {
            $encoded = self::join($value, $members, false, $pointer, $separator, 'uri', false);

            return ';' . $name . ($encoded === '' ? '' : '=' . $encoded);
        }

        $parts = [];

        foreach ($members as $key => $member) {
            $memberPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $encoded = rawurlencode(self::scalar($member, $memberPointer));
            $memberName = $value instanceof stdClass ? rawurlencode((string) $key) : $name;
            $parts[] = ';' . $memberName . ($encoded === '' ? '' : '=' . $encoded);
        }

        return implode('', $parts);
    }

    /**
     * Expand a header without URI escaping or automatic quoting.
     */
    public static function header(mixed $value, bool $explode, string $pointer, string $separator = ','): ?string
    {
        $members = self::members($value, $pointer);

        return $members === []
            ? null
            : self::join($value, $members, $explode, $pointer, $separator, 'none', false);
    }

    /**
     * Encode one cookie value using its declared form expansion.
     */
    public static function cookie(mixed $value, bool $explode, string $pointer): ?string
    {
        if ($explode) {
            return rawurlencode(self::scalar($value, $pointer));
        }

        $members = self::members($value, $pointer);

        return $members === []
            ? null
            : self::join($value, $members, false, $pointer, ',', 'uri', false);
    }

    /**
     * Apply one host-only parameter cookie to the pending request.
     *
     * @template TDto
     * @param PendingRequest<TDto> $request
     */
    public static function applyCookie(PendingRequest $request, string $name, string $value): void
    {
        $uri = $request->uri();

        $request->withCookie(new SetCookie([
            'Name' => $name,
            'Value' => $value,
            'Domain' => $uri->getHost(),
            'HostOnly' => true,
            'Secure' => $uri->getScheme() === 'https',
            'Discard' => true,
        ]));
    }

    /**
     * Create a named multipart part with its effective headers.
     *
     * @param array<string, string|list<string>> $defaults
     * @param array<string, string|list<string>> $headers
     * @param list<string> $requiredHeaders
     */
    public static function part(
        string $name,
        mixed $value,
        string $pointer,
        array $defaults = [],
        array $headers = [],
        array $requiredHeaders = [],
    ): MultipartValue {
        if (! is_string($value) && ! $value instanceof StreamInterface && ! $value instanceof MultipartValue) {
            throw new InvalidArgumentException('Expected an encoded form value at [' . $pointer . '].');
        }

        if ($value instanceof MultipartValue && $value->name !== $name) {
            throw new InvalidArgumentException('Multipart name must be [' . $name . '] at [' . $pointer . '].');
        }

        $headers = array_replace(
            array_change_key_case($defaults, CASE_LOWER),
            array_change_key_case($headers, CASE_LOWER),
            $value instanceof MultipartValue ? array_change_key_case($value->headers, CASE_LOWER) : [],
        );

        foreach ($requiredHeaders as $header) {
            if (! array_key_exists(strtolower($header), $headers)) {
                throw new InvalidArgumentException('Missing required multipart header [' . $header . '] at [' . $pointer . '].');
            }
        }

        return new MultipartValue(
            $name,
            $value instanceof MultipartValue ? $value->value : $value,
            $value instanceof MultipartValue ? $value->filename : null,
            $headers,
        );
    }

    /**
     * Read a list of form values.
     *
     * @return list<mixed>
     */
    public static function list(mixed $value, string $pointer): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('Expected a list of form values at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Read an encoded form value without coercion.
     */
    public static function string(mixed $value, string $pointer): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Expected an encoded form value at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Read the members of a wire collection, or null for a scalar.
     *
     * @return array<array-key, mixed>|null
     */
    private static function members(mixed $value, string $pointer): ?array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        if (is_array($value)) {
            if (! array_is_list($value)) {
                throw new InvalidArgumentException('Expected a wire list or object at [' . $pointer . '].');
            }

            return $value;
        }

        return null;
    }

    /**
     * Join scalar members using the selected style delimiters.
     *
     * @param array<array-key, mixed>|null $members
     */
    private static function join(
        mixed $value,
        ?array $members,
        bool $explode,
        string $pointer,
        string $separator,
        string $encoding,
        bool $allowReserved,
    ): string {
        if ($members === null) {
            return self::encode(self::scalar($value, $pointer), $encoding, $allowReserved, $pointer);
        }

        $parts = [];

        foreach ($members as $key => $member) {
            $memberPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
            $encoded = self::encode(self::scalar($member, $memberPointer), $encoding, $allowReserved, $memberPointer);

            if ($value instanceof stdClass) {
                $key = self::encode((string) $key, $encoding, $allowReserved, $memberPointer);

                if ($explode) {
                    $parts[] = $key . ($encoded === '' ? '' : '=' . $encoded);
                    continue;
                }

                $parts[] = $key;
            }

            $parts[] = $encoded;
        }

        $delimiter = $separator === ',' ? ',' : self::encode($separator, $encoding, false, $pointer);

        return implode($delimiter, $parts);
    }

    /**
     * Encode data without changing already encoded reserved expansions.
     */
    private static function encode(string $value, string $encoding, bool $allowReserved, string $pointer): string
    {
        if ($encoding === 'none') {
            return $value;
        }

        if (! $allowReserved) {
            return $encoding === 'form' ? urlencode($value) : rawurlencode($value);
        }

        if ($encoding === 'uri' && str_contains($value, '#')) {
            throw new InvalidArgumentException('Percent-encode the query fragment character at [' . $pointer . '].');
        }

        /** @var string $encoded */
        $encoded = preg_replace_callback(
            '/%[0-9A-Fa-f]{2}|[^A-Za-z0-9\-._~:\/?#\[\]@!$&\x27()*+,;=]/',
            static fn (array $match): string => strlen($match[0]) === 3 && $match[0][0] === '%'
                ? $match[0]
                : ($encoding === 'form' ? urlencode($match[0]) : rawurlencode($match[0])),
            $value,
        );

        return $encoded;
    }

    /**
     * Format a scalar parameter value, retaining explicit null as empty.
     */
    public static function scalar(mixed $value, string $pointer): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }

        throw new InvalidArgumentException('Expected a finite scalar at [' . $pointer . ']; use JSON content for nested values.');
    }
}
