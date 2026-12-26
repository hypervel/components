<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Hypervel\SdkGenerator\Definition\ConnectorSettings;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Server;
use Hypervel\SdkGenerator\OpenApi\Model\ServerVariable;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\OpenApi\SourceUri;
use InvalidArgumentException;
use Psr\Http\Message\UriInterface;

use function array_filter;
use function array_key_exists;
use function current;
use function in_array;
use function parse_url;
use function preg_match_all;
use function str_starts_with;
use function strpbrk;
use function strtr;
use function substr;

class ServerNormalizer
{
    private readonly SourceTarget $entry;

    private ?Server $root = null;

    /**
     * Own server selection for one configured source and generation.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly ConnectorSettings $settings,
        private readonly string $primarySource,
    ) {
        $this->entry = $references->entry();
    }

    /**
     * Select the source root independently of a replacement connector base URL.
     */
    public function root(): Server
    {
        if ($this->root !== null) {
            return $this->root;
        }

        $primary = $this->entry->node->location->source === $this->primarySource;

        return $this->root = $this->references->version($this->entry) === OpenApiVersion::Swagger20
            ? $this->swagger($this->entry->get('schemes'), $primary)
            : $this->select($this->entry->get('servers'), $this->entry, $primary, root: true);
    }

    /**
     * Return an explicit operation base, or null when the connector supplies it.
     */
    public function forOperation(OperationMetadata $operation, Server $primaryServer): ?Server
    {
        if ($this->references->version($this->entry) === OpenApiVersion::Swagger20) {
            $schemes = $operation->rawSource->get('schemes');
            $override = $schemes === null ? null : $this->swagger($schemes, primary: false);
        } else {
            $list = $operation->rawSource->get('servers') ?? $operation->pathItem->fields['servers'] ?? null;
            $override = $list === null ? null : $this->select($list, $operation->rawSource, primary: false, root: false);
        }

        if ($override === null) {
            if ($operation->source === $this->primarySource || $this->root()->sharesRootWith($primaryServer)) {
                return null;
            }

            $override = $this->root();
        }

        if (! $override->isAbsolute()) {
            throw new InvalidOpenApiException('This server override needs a configured origin or an asserted patch to an absolute HTTP(S) URL.', $override->rawSource->node->location);
        }

        if (! $this->settings->allowBaseUrlOverride) {
            throw new InvalidOpenApiException('This server overrides the connector base URL; enable allowBaseUrlOverride() in the SDK definition.', $override->rawSource->node->location);
        }

        return $override;
    }

    /**
     * Select the first usable server without applying primary policy to nested lists.
     */
    private function select(?SourceTarget $list, SourceTarget $owner, bool $primary, bool $root): Server
    {
        if ($list !== null && $list->node->kind !== SourceKind::Array) {
            throw new InvalidOpenApiException('Servers must be an array.', $list->node->location);
        }

        $index = $primary ? $this->settings->serverIndex : null;
        $values = $primary ? $this->settings->serverVariables : [];

        if ($list !== null && ! $root && $list->node->value === []) {
            throw new InvalidOpenApiException('An empty nested servers array has ambiguous routing; remove the field or supply servers with an asserted patch.', $list->node->location);
        }

        if ($list === null || $list->node->value === []) {
            if (($index !== null && $index !== 0) || $values !== []) {
                throw new InvalidDefinitionException('The implicit root server has index 0 and no variables in [' . $owner->node->location->definition . '].');
            }

            return new Server('/', $this->settings->origin === null ? null : $this->resolve('/', $owner), $this->settings->origin === null ? '/' : null, [], null, $owner);
        }

        if ($index !== null) {
            $target = $list->get($index);

            if ($target === null) {
                throw new InvalidDefinitionException("Server index [{$index}] does not exist in [{$list->node->location->definition}].");
            }

            return $this->server($target, $values)
                ?? throw new InvalidOpenApiException('The selected server must use HTTP or HTTPS.', $target->node->location->child('url'));
        }

        $relative = null;

        foreach ($list->node->items() as $key => $node) {
            $server = $this->server(new SourceTarget($node, $list->address->child($key)), []);

            if ($server === null) {
                continue;
            }

            if ($server->isAbsolute()) {
                return $server;
            }

            $relative ??= $server;
        }

        if ($relative !== null) {
            return $relative;
        }

        throw new InvalidOpenApiException('No server in this list uses HTTP or HTTPS.', $list->node->location);
    }

    /**
     * Validate and expand one OpenAPI Server Object.
     *
     * @param array<array-key, string> $values
     */
    private function server(SourceTarget $target, array $values): ?Server
    {
        if ($target->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('A server must be an object.', $target->node->location);
        }

        $urlTarget = $this->stringTarget($target, 'url', required: true);
        $url = $urlTarget->node->string();
        $variables = $this->variables($target->get('variables'));
        $substitutions = [];
        preg_match_all('/\{([^{}]+)\}/', $url, $matches);

        foreach ($matches[1] as $name) {
            $variable = $variables[$name] ?? null;

            if ($variable === null) {
                throw new InvalidOpenApiException("Server variable [{$name}] has no declaration.", $urlTarget->node->location);
            }

            $value = $values[$name] ?? $variable->default;

            if ($variable->enum !== null && ! in_array($value, $variable->enum, true)) {
                throw new InvalidDefinitionException("Server variable [{$name}] is not one of its declared choices in [{$target->node->location->definition}].");
            }

            $substitutions['{' . $name . '}'] = $value;
        }

        foreach ($values as $name => $value) {
            if (! array_key_exists('{' . $name . '}', $substitutions)) {
                throw new InvalidDefinitionException("Server variable [{$name}] is not used by the selected URL in [{$target->node->location->definition}].");
            }
        }

        $expanded = strtr($url, $substitutions);

        if (strpbrk($expanded, '{}') !== false) {
            throw new InvalidOpenApiException('A server URL contains unmatched or unsubstituted variable braces.', $urlTarget->node->location);
        }

        if ($this->references->version($target) !== OpenApiVersion::OpenApi30 && strpbrk($expanded, '?#') !== false) {
            throw new InvalidOpenApiException('A server URL must not contain a query or fragment in this OpenAPI version.', $urlTarget->node->location);
        }

        $uri = $this->resolve($expanded, $urlTarget);
        $description = $this->stringTarget($target, 'description')?->node->string();

        if (! in_array($uri->getScheme(), ['', 'http', 'https'], true)) {
            return null;
        }

        if ($uri->getScheme() !== '' && $uri->getHost() === '') {
            throw new InvalidOpenApiException('An absolute HTTP(S) server URL must include a host.', $urlTarget->node->location);
        }

        $rootPath = $uri->getScheme() === '' && $uri->getHost() === '' && $uri->getQuery() === '' && $uri->getFragment() === '' && str_starts_with($uri->getPath(), '/')
            ? $uri->getPath()
            : null;

        return new Server($url, $uri->getScheme() === '' ? null : $uri, $rootPath, $variables, $description, $target);
    }

    /**
     * Normalize variable defaults and allowed values without inserting schema defaults.
     *
     * @return array<array-key, ServerVariable>
     */
    private function variables(?SourceTarget $target): array
    {
        if ($target === null) {
            return [];
        }

        if ($target->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Server variables must be an object.', $target->node->location);
        }

        $variables = [];

        foreach ($target->node->members() as $name => $node) {
            $variable = new SourceTarget($node, $target->address->child($name));

            if ($node->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('A server variable must be an object.', $node->location);
            }

            $defaultTarget = $this->stringTarget($variable, 'default', required: true);
            $default = $defaultTarget->node->string();
            $enum = $variable->get('enum');
            $choices = null;

            if ($enum !== null) {
                if ($enum->node->kind !== SourceKind::Array || $enum->node->value === []) {
                    throw new InvalidOpenApiException('A server variable enum must be a non-empty array of strings.', $enum->node->location);
                }

                $choices = [];

                foreach ($enum->node->items() as $choice) {
                    if ($choice->kind !== SourceKind::String) {
                        throw new InvalidOpenApiException('A server variable choice must be a string.', $choice->location);
                    }

                    $choices[] = $choice->string();
                }

                if (! in_array($default, $choices, true)) {
                    throw new InvalidOpenApiException('The server variable default is not one of its declared choices.', $defaultTarget->node->location);
                }
            }

            $variables[$name] = new ServerVariable((string) $name, $default, $choices, $this->stringTarget($variable, 'description')?->node->string(), $variable);
        }

        return $variables;
    }

    /**
     * Combine Swagger host, base path and effective schemes without guessing an origin.
     */
    private function swagger(?SourceTarget $schemes, bool $primary): Server
    {
        $hostTarget = $this->stringTarget($this->entry, 'host');
        $basePathTarget = $this->stringTarget($this->entry, 'basePath');
        $origin = $this->settings->origin === null ? null : new Uri($this->settings->origin);
        $path = '/';

        if ($basePathTarget !== null) {
            $path = $basePathTarget->node->string();

            if (! str_starts_with($path, '/') || strpbrk($path, '{}?#') !== false) {
                throw new InvalidOpenApiException('Swagger basePath must start with / and contain no query, fragment or template.', $basePathTarget->node->location);
            }

            // A Swagger basePath is a path even when it starts with two slashes.
            $path = substr($this->parse('.' . $path, $basePathTarget)->getPath(), 1);
        }

        $authority = null;

        if ($hostTarget !== null) {
            $host = $hostTarget->node->string();
            $authority = $this->parse('//' . $host, $hostTarget);

            if ($host === '' || $authority->getHost() === '' || $authority->getPath() !== '' || $authority->getUserInfo() !== '' || $authority->getQuery() !== '' || $authority->getFragment() !== '' || strpbrk($host, '{}/?#') !== false) {
                throw new InvalidOpenApiException('Swagger host must contain only a host and optional port.', $hostTarget->node->location);
            }
        }

        $choices = [];

        if ($schemes !== null) {
            if ($schemes->node->kind !== SourceKind::Array || $schemes->node->value === []) {
                throw new InvalidOpenApiException('Swagger schemes must be a non-empty array.', $schemes->node->location);
            }

            foreach ($schemes->node->items() as $scheme) {
                if ($scheme->kind !== SourceKind::String || ! in_array($scheme->value, ['http', 'https', 'ws', 'wss'], true)) {
                    throw new InvalidOpenApiException('A Swagger scheme must be http, https, ws or wss.', $scheme->location);
                }

                $choices[] = $scheme->value;
            }
        } else {
            $choices[] = $origin?->getScheme() ?? '';
        }

        $index = $primary ? $this->settings->serverIndex : null;

        if ($primary && $this->settings->serverVariables !== []) {
            throw new InvalidDefinitionException('Swagger servers do not declare variables in [' . $this->entry->node->location->definition . '].');
        }

        if ($index !== null && ! array_key_exists($index, $choices)) {
            throw new InvalidDefinitionException("Server index [{$index}] does not exist in [{$this->entry->node->location->definition}].");
        }

        $scheme = $index === null
            ? current(array_filter($choices, static fn (string $value): bool => in_array($value, ['', 'http', 'https'], true)))
            : $choices[$index];

        if ($scheme === false || ! in_array($scheme, ['', 'http', 'https'], true)) {
            throw new InvalidOpenApiException('The selected Swagger server must use HTTP or HTTPS.', ($schemes ?? $this->entry)->node->location);
        }

        $host = $authority?->getHost() ?? $origin?->getHost();
        $port = $authority !== null ? $authority->getPort() : ($this->settings->origin === null ? null : parse_url($this->settings->origin, PHP_URL_PORT));
        $uri = null;

        if ($host !== null && $scheme !== '') {
            // @phpstan-ignore argument.type (the origin was parsed as an absolute HTTP URI when the connector was frozen)
            $uri = (new Uri)->withHost($host)->withPort($port)->withScheme($scheme)->withPath($path);
        }

        $url = $uri === null ? $path : (string) $uri;

        return new Server($url, $uri, $host === null ? $path : null, [], null, $schemes ?? $this->entry);
    }

    /**
     * Resolve server references against only the explicitly configured document origin.
     */
    private function resolve(string $value, SourceTarget $target): UriInterface
    {
        $uri = $this->parse($value, $target);

        return $this->settings->origin === null || $uri->getScheme() !== ''
            ? $uri
            : UriResolver::resolve(new Uri($this->settings->origin), $uri);
    }

    /**
     * Parse a URL without discarding its source location on failure.
     */
    private function parse(string $value, SourceTarget $target): Uri
    {
        try {
            return SourceUri::parse($value, 'A server URL must use valid URI escaping.');
        } catch (InvalidArgumentException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $target->node->location, previous: $exception);
        }
    }

    /**
     * Read a consumed server string field with its source-located failure.
     *
     * @return ($required is true ? SourceTarget : null|SourceTarget)
     */
    private function stringTarget(SourceTarget $target, string $field, bool $required = false): ?SourceTarget
    {
        $value = $target->get($field);

        if ($value === null && ! $required) {
            return null;
        }

        if ($value?->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException("Server field [{$field}] must be a string.", $value?->node->location ?? $target->node->location->child($field));
        }

        return $value;
    }
}
