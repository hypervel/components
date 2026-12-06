<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Generator;
use GuzzleHttp\Cookie\SetCookie;
use Hypervel\Saloon\Data\MultipartValue;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use InvalidArgumentException;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\PhpNamespace;
use Psr\Http\Message\StreamInterface;
use stdClass;

use function array_diff_key;
use function array_fill_keys;
use function sprintf;

class ParameterGenerator
{
    /**
     * Select repeated array names for this generation without changing standard defaults.
     */
    public function __construct(private readonly bool $bracketedArrays = false)
    {
    }

    /**
     * Emit only the style encoders used by this SDK's parameters and forms.
     *
     * @param 'applyCookie'|'cookie'|'header'|'list'|'pairs'|'part'|'path'|'query'|'rackPairs'|'scalar'|'string' ...$methods
     */
    public function generate(string $namespace, SourceNode $source, string ...$methods): ?GeneratedType
    {
        if ($methods === []) {
            return null;
        }

        $scope = new PhpNamespace($namespace . '\Support');
        $class = $scope->addClass('Parameters');
        $methods = array_fill_keys($methods, true);

        if (isset($methods['query'])) {
            $methods['pairs'] = true;
            $this->query($class);
        }

        if (isset($methods['pairs'])) {
            $this->pairs($class);
        }

        if (isset($methods['rackPairs'])) {
            $scope->addUse(Generator::class)->addUse(stdClass::class);
            $this->rackPairs($class);
        }

        if (isset($methods['path'])) {
            $this->path($class);
        }

        if (isset($methods['header'])) {
            $this->header($class);
        }

        if (isset($methods['cookie'])) {
            $this->cookie($class);
        }

        if (isset($methods['applyCookie'])) {
            $scope->addUse(SetCookie::class)->addUse(PendingRequest::class);
            $this->applyCookie($class);
        }

        if (isset($methods['part'])) {
            $scope->addUse(MultipartValue::class)->addUse(StreamInterface::class)->addUse(InvalidArgumentException::class);
            $this->part($class);
        }

        if (isset($methods['list'])) {
            $scope->addUse(InvalidArgumentException::class);
            $this->list($class);
        }

        if (isset($methods['string'])) {
            $scope->addUse(InvalidArgumentException::class);
            $this->string($class);
        }

        if (array_diff_key($methods, ['scalar' => true, 'applyCookie' => true, 'part' => true, 'list' => true, 'string' => true, 'rackPairs' => true]) !== []) {
            $scope->addUse(stdClass::class);
            $this->members($class);
            $this->join($class);
            $this->encode($class);
        }

        if (array_diff_key($methods, ['applyCookie' => true, 'part' => true, 'list' => true, 'string' => true]) !== []) {
            $scope->addUse(InvalidArgumentException::class);
            $this->scalar($class);
        }

        return new GeneratedType(ArtifactKind::Support, $namespace . '\Support\Parameters', 'Support/Parameters.php', $scope, $class, $source);
    }

    /**
     * Preserve raw multipart carriers while applying field-owned headers once per part.
     */
    private function part(ClassType $class): void
    {
        $method = $class->addMethod('part')->setStatic()->setReturnType(MultipartValue::class)
            ->addComment('Create a named multipart part with its effective headers.')
            ->addComment('@param array<string, string|list<string>> $defaults')
            ->addComment('@param array<string, string|list<string>> $headers')
            ->addComment('@param list<string> $requiredHeaders');
        $method->addParameter('name')->setType('string');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('pointer')->setType('string');
        $method->addParameter('defaults', [])->setType('array');
        $method->addParameter('headers', [])->setType('array');
        $method->addParameter('requiredHeaders', [])->setType('array');
        $method->setBody(<<<'PHP'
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
            PHP);
    }

    /**
     * Check list shape without copying raw form values or reading streams.
     */
    private function list(ClassType $class): void
    {
        $method = $class->addMethod('list')->setStatic()->setReturnType('array')
            ->addComment('Read a list of form values.')
            ->addComment('@return list<mixed>');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('pointer')->setType('string');
        $method->setBody(<<<'PHP'
            if (! is_array($value) || ! array_is_list($value)) {
                throw new InvalidArgumentException('Expected a list of form values at [' . $pointer . '].');
            }

            return $value;
            PHP);
    }

    /**
     * Require an already encoded value from raw field lists and bags.
     */
    private function string(ClassType $class): void
    {
        $method = $class->addMethod('string')->setStatic()->setReturnType('string')
            ->addComment('Read an encoded form value without coercion.');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('pointer')->setType('string');
        $method->setBody(<<<'PHP'
            if (! is_string($value)) {
                throw new InvalidArgumentException('Expected an encoded form value at [' . $pointer . '].');
            }

            return $value;
            PHP);
    }

    /**
     * Join encoded pairs without passing repeated names through a PHP map.
     */
    private function query(ClassType $class): void
    {
        $method = $class->addMethod('query')->setStatic()->setReturnType('string')
            ->addComment('Encode one query parameter without losing repeated names.');
        $this->pairParameters($method);
        $method->setBody(<<<'PHP'
            $pairs = self::pairs($name, $value, $explode, $pointer, $separator, $deep, $encoding, $allowReserved);

            return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $pairs));
            PHP);
    }

    /**
     * Share form-style expansion with query, URL-encoded and multipart bodies.
     */
    private function pairs(ClassType $class): void
    {
        $method = $class->addMethod('pairs')->setStatic()->setReturnType('array')
            ->addComment('Expand a form-style value into ordered name and value pairs.')
            ->addComment('@return list<array{string, string}>');
        $this->pairParameters($method);
        $arrayName = $this->bracketedArrays
            ? "\$encodedName . self::encode('[]', \$encoding, false, \$pointer)"
            : '$encodedName';
        $method->setBody(sprintf(<<<'PHP'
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
                    : %s;

                if ($deep) {
                    $memberName = $encodedName . self::encode('[', $encoding, false, $pointer)
                        . $memberName . self::encode(']', $encoding, false, $pointer);
                }

                $pairs[] = [$memberName, self::encode(self::scalar($member, $memberPointer), $encoding, $allowReserved, $memberPointer)];
            }

            return $pairs;
            PHP, $arrayName));
    }

    /**
     * Keep the pair-producing APIs on the same argument contract.
     */
    private function pairParameters(Method $method): void
    {
        $method->addParameter('name')->setType('string');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('explode')->setType('bool');
        $method->addParameter('pointer')->setType('string');
        $method->addParameter('separator', ',')->setType('string');
        $method->addParameter('deep', false)->setType('bool');
        $method->addParameter('encoding', 'uri')->setType('string');
        $method->addParameter('allowReserved', false)->setType('bool');
    }

    /**
     * Encode dynamic Rack fields without guessing boundaries between object-list entries.
     */
    private function rackPairs(ClassType $class): void
    {
        $method = $class->addMethod('rackPairs')->setStatic()->setReturnType(Generator::class)
            ->addComment('Expand Rack objects and scalar lists without URL encoding.')
            ->addComment('@return Generator<int, array{string, string}>');
        $method->addParameter('name')->setType('string');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('pointer')->setType('string');
        $method->setBody(<<<'PHP'
            if ($value instanceof stdClass || (is_array($value) && ! array_is_list($value))) {
                foreach ((array) $value as $key => $member) {
                    $memberPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);
                    yield from self::rackPairs($name . '[' . $key . ']', $member, $memberPointer);
                }

                return;
            }

            if (is_array($value) && $value !== []) {
                foreach ($value as $index => $member) {
                    yield [$name . '[]', self::scalar($member, $pointer . '/' . $index)];
                }

                return;
            }

            yield [$name, $value === [] ? '' : self::scalar($value, $pointer)];
            PHP);
    }

    /**
     * Render path expansion without interpreting replacement text as a template.
     */
    private function path(ClassType $class): void
    {
        $method = $class->addMethod('path')->setStatic()->setReturnType('string')
            ->addComment('Encode a simple, label or matrix path value.');
        $method->addParameter('name')->setType('string');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('style')->setType('string');
        $method->addParameter('explode')->setType('bool');
        $method->addParameter('pointer')->setType('string');
        $method->addParameter('separator', ',')->setType('string');
        $method->setBody(<<<'PHP'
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
            PHP);
    }

    /**
     * Keep header values unescaped and empty collections absent.
     */
    private function header(ClassType $class): void
    {
        $method = $class->addMethod('header')->setStatic()->setReturnType('?string')
            ->addComment('Expand a header without URI escaping or automatic quoting.');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('explode')->setType('bool');
        $method->addParameter('pointer')->setType('string');
        $method->addParameter('separator', ',')->setType('string');
        $method->setBody(<<<'PHP'
            $members = self::members($value, $pointer);

            return $members === []
                ? null
                : self::join($value, $members, $explode, $pointer, $separator, 'none', false);
            PHP);
    }

    /**
     * Produce one cookie value rather than inventing separate member cookies.
     */
    private function cookie(ClassType $class): void
    {
        $method = $class->addMethod('cookie')->setStatic()->setReturnType('?string')
            ->addComment('Encode one cookie value using its declared form expansion.');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('explode')->setType('bool');
        $method->addParameter('pointer')->setType('string');
        $method->setBody(<<<'PHP'
            if ($explode) {
                return rawurlencode(self::scalar($value, $pointer));
            }

            $members = self::members($value, $pointer);

            return $members === []
                ? null
                : self::join($value, $members, false, $pointer, ',', 'uri', false);
            PHP);
    }

    /**
     * Scope parameter cookies to the finalized pending host on each attempt.
     */
    private function applyCookie(ClassType $class): void
    {
        $method = $class->addMethod('applyCookie')->setStatic()->setReturnType('void')
            ->addComment('Apply one host-only parameter cookie to the pending request.')
            ->addComment('@template TDto')
            ->addComment('@param PendingRequest<TDto> $request');
        $method->addParameter('request')->setType(PendingRequest::class);
        $method->addParameter('name')->setType('string');
        $method->addParameter('value')->setType('string');
        $method->setBody(<<<'PHP'
            $uri = $request->uri();

            $request->withCookie(new SetCookie([
                'Name' => $name,
                'Value' => $value,
                'Domain' => $uri->getHost(),
                'HostOnly' => true,
                'Secure' => $uri->getScheme() === 'https',
                'Discard' => true,
            ]));
            PHP);
    }

    /**
     * Preserve the distinction between a wire object and a list.
     */
    private function members(ClassType $class): void
    {
        $method = $class->addMethod('members')->setPrivate()->setStatic()->setReturnType('?array')
            ->addComment('Read the members of a wire collection, or null for a scalar.')
            ->addComment('@return array<array-key, mixed>|null');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('pointer')->setType('string');
        $method->setBody(<<<'PHP'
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
            PHP);
    }

    /**
     * Flatten one collection level while keeping delimiters separate from values.
     *
     * RFC 6570 section 3.2.1 omits the equals sign for an empty exploded member outside form-style queries.
     */
    private function join(ClassType $class): void
    {
        $method = $class->addMethod('join')->setPrivate()->setStatic()->setReturnType('string')
            ->addComment('Join scalar members using the selected style delimiters.')
            ->addComment('@param array<array-key, mixed>|null $members');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('members')->setType('?array');
        $method->addParameter('explode')->setType('bool');
        $method->addParameter('pointer')->setType('string');
        $method->addParameter('separator')->setType('string');
        $method->addParameter('encoding')->setType('string');
        $method->addParameter('allowReserved')->setType('bool');
        $method->setBody(<<<'PHP'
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
            PHP);
    }

    /**
     * Use native encoding on the ordinary path and preserve reserved percent triples.
     */
    private function encode(ClassType $class): void
    {
        $method = $class->addMethod('encode')->setPrivate()->setStatic()->setReturnType('string')
            ->addComment('Encode data without changing already encoded reserved expansions.');
        $method->addParameter('value')->setType('string');
        $method->addParameter('encoding')->setType('string');
        $method->addParameter('allowReserved')->setType('bool');
        $method->addParameter('pointer')->setType('string');
        $method->setBody(<<<'PHP'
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
            PHP);
    }

    /**
     * Format wire primitives without PHP's boolean or container string casts.
     */
    private function scalar(ClassType $class): void
    {
        $method = $class->addMethod('scalar')->setStatic()->setReturnType('string')
            ->addComment('Format a scalar parameter value, retaining explicit null as empty.');
        $method->addParameter('value')->setType('mixed');
        $method->addParameter('pointer')->setType('string');
        $method->setBody(<<<'PHP'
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
            PHP);
    }
}
