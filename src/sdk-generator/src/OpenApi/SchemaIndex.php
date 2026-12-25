<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use GuzzleHttp\Psr7\UriNormalizer;
use GuzzleHttp\Psr7\UriResolver;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use InvalidArgumentException;
use Psr\Http\Message\UriInterface;

use function in_array;
use function preg_match;
use function strrpos;
use function substr;

class SchemaIndex
{
    /** @var array<string, SourceTarget> */
    private array $identifiers = [];

    /** @var array<string, SourceTarget> */
    private array $documents = [];

    /** @var array<string, SchemaScope> */
    private array $defaults = [];

    /** @var array<string, array<string, SchemaScope>> */
    private array $scopes = [];

    /** @var array<string, true> */
    private array $visited = [];

    /**
     * Own identifier discovery for one source graph, without loading references.
     *
     * @param array<string, string> $aliases
     */
    public function __construct(
        private readonly SourceStructure $structure,
        private readonly array $aliases = [],
    ) {
    }

    /**
     * Associate a loaded document with its stable local retrieval URI.
     */
    public function registerDocument(SourceTarget $root, ?SourceNode $dialect = null): void
    {
        if ($dialect !== null) {
            try {
                if ($dialect->kind !== SourceKind::String
                    || SourceUri::parse($dialect->string(), 'jsonSchemaDialect must use valid URI escaping.')->getScheme() === '') {
                    throw new InvalidArgumentException('jsonSchemaDialect must be an absolute URI string with valid escaping.');
                }
            } catch (InvalidArgumentException $exception) {
                throw new InvalidOpenApiException($exception->getMessage(), $dialect->location, previous: $exception);
            }
        }

        $uri = $root->address->uri();
        $key = (string) UriNormalizer::normalize($uri);
        $this->validateIdentity($key, $root, $root->node->location);
        $this->documents[$key] = $root;
        $this->defaults[$root->address->file] = new SchemaScope($uri, $dialect);
        $this->scopes[$root->address->file][''] ??= new SchemaScope($uri);

        foreach ($this->aliases as $alias => $file) {
            if ($file === $root->address->file) {
                $this->validateIdentity($alias, $root, $root->node->location);
            }
        }
    }

    /**
     * Find bases and anchors only where the feature line defines them.
     */
    public function discover(SourceTarget $target, ReferenceKind $kind, OpenApiVersion $version): void
    {
        if ($version->hasSchemaIdentifiers()) {
            $this->walk($target, $kind, $this->scope($target), $version);
        }
    }

    /**
     * Find the nearest known schema base or opaque dialect boundary.
     */
    public function scope(SourceTarget $target): SchemaScope
    {
        $scopes = $this->scopes[$target->address->file];
        $pointer = $target->address->pointer;

        while (! isset($scopes[$pointer])) {
            // @phpstan-ignore argument.type (every document registers its root scope)
            $pointer = substr($pointer, 0, strrpos($pointer, '/'));
        }

        return $scopes[$pointer];
    }

    /**
     * Locate a declared URI without fetching or expanding its target.
     */
    public function find(UriInterface $uri): ?SourceTarget
    {
        return $this->identifiers[(string) UriNormalizer::normalize($uri)] ?? null;
    }

    /**
     * Register each declaration once while retaining only changed schema scopes.
     */
    private function walk(SourceTarget $target, ReferenceKind $kind, SchemaScope $scope, OpenApiVersion $version): void
    {
        $key = $target->address->key() . "\0" . $kind->name;

        if (isset($this->visited[$key])) {
            return;
        }

        if ($kind === ReferenceKind::Schema) {
            if (! $scope->isSupported() || ! in_array($target->node->kind, [SourceKind::Object, SourceKind::Boolean], true)) {
                return;
            }

            $dialect = $target->node->get('$schema');

            if ($dialect !== null) {
                $scope = new SchemaScope($scope->base, $dialect);
                $this->scopes[$target->address->file][$target->address->pointer] = $scope;

                if (! $scope->isSupported()) {
                    return;
                }
            } elseif ($scope->dialect === null && ! ($default = $this->defaults[$target->address->file])->isSupported()) {
                $this->scopes[$target->address->file][$target->address->pointer] = new SchemaScope($scope->base, $default->dialect);

                return;
            }

            if (($identifier = $target->node->get('$id')) !== null) {
                if ($identifier->kind !== SourceKind::String) {
                    throw new InvalidOpenApiException('Schema $id must be a URI string.', $identifier->location);
                }

                try {
                    $uri = SourceUri::parse($identifier->string(), 'Schema $id must use valid URI escaping.');

                    if ($uri->getFragment() !== '') {
                        throw new InvalidArgumentException('Schema $id cannot contain a nonempty fragment.');
                    }

                    $base = UriNormalizer::normalize(UriResolver::resolve($scope->base, $uri)->withFragment(''));
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidOpenApiException($exception->getMessage(), $identifier->location, previous: $exception);
                }

                $scope = new SchemaScope($base, $scope->dialect);
                $this->scopes[$target->address->file][$target->address->pointer] = $scope;
                $this->register($base, $target, $identifier->location);
            }

            foreach (['$anchor', '$dynamicAnchor'] as $keyword) {
                if (($anchor = $target->node->get($keyword)) === null) {
                    continue;
                }

                if ($anchor->kind !== SourceKind::String || ! preg_match('/\A[A-Za-z_][-A-Za-z0-9._]*\z/', $anchor->string())) {
                    throw new InvalidOpenApiException("Schema {$keyword} must be a valid plain-name identifier.", $anchor->location);
                }

                $this->register($scope->base->withFragment($anchor->string()), $target, $anchor->location);
            }
        }

        foreach ($this->structure->children($target, $kind, $version) as [$child, $childKind]) {
            $this->walk($child, $childKind, $scope, $version);
        }

        $this->visited[$key] = true;
    }

    /**
     * Reject two different graph addresses claiming the same identifier.
     */
    private function register(UriInterface $uri, SourceTarget $target, SourcePointer $location): void
    {
        $key = (string) UriNormalizer::normalize($uri);
        $this->validateIdentity($key, $target, $location);
        $this->identifiers[$key] = $target;
    }

    /**
     * Keep declarations, retrieval locations and configured aliases consistent.
     */
    private function validateIdentity(string $key, SourceTarget $target, SourcePointer $location): void
    {
        $existing = $this->identifiers[$key] ?? $this->documents[$key] ?? null;

        if (isset($this->aliases[$key]) && ($this->aliases[$key] !== $target->address->file || $target->address->pointer !== '')) {
            throw new InvalidOpenApiException("Source identifier [{$key}] conflicts with the configured document alias for [{$this->aliases[$key]}].", $location);
        }

        if ($existing !== null && $existing->address->key() !== $target->address->key()) {
            throw new InvalidOpenApiException("Source identifier [{$key}] also identifies [{$existing->node->location}].", $location);
        }
    }
}
