<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use GuzzleHttp\Psr7\UriNormalizer;
use GuzzleHttp\Psr7\UriResolver;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use InvalidArgumentException;
use Psr\Http\Message\UriInterface;

use function explode;
use function preg_match;
use function rawurldecode;
use function rawurlencode;
use function str_starts_with;
use function strtr;
use function substr;

class ReferenceResolver
{
    private readonly SchemaIndex $schemas;

    private readonly OpenApiVersion $sourceVersion;

    private ?SchemaRegistry $registry = null;

    /** @var array<string, OpenApiVersion> */
    private array $versions = [];

    /**
     * Resolve references within one configured source and generation run.
     */
    public function __construct(
        private readonly SourceRepository $sources,
        SourceStructure $structure,
    ) {
        $this->schemas = new SchemaIndex($structure, $sources->configuration->aliases);
        $this->sourceVersion = OpenApiVersion::fromDocument($sources->loadInputs()->root);

        foreach ($sources->documents() as $document) {
            $this->registerDocument($document);
        }
    }

    /**
     * Load and discover the entry document before operation selection.
     */
    public function entry(): SourceTarget
    {
        return $this->load($this->sources->configuration->entry->file, ReferenceKind::OpenApi);
    }

    /**
     * Share entry-component names without interpreting unused schemas.
     */
    public function registry(): SchemaRegistry
    {
        return $this->registry ??= new SchemaRegistry($this->entry(), $this->sourceVersion);
    }

    /**
     * Resolve one URI-valued source node without expanding recursive references.
     *
     * The node belongs to a document already discovered by this resolver.
     */
    public function resolve(SourceTarget $reference, ReferenceKind $kind): SourceTarget
    {
        return $this->resolveReference($reference, $kind, load: true);
    }

    /**
     * Find a reference in consumed documents without reading an unknown target.
     */
    public function find(SourceTarget $reference, ReferenceKind $kind): ?SourceTarget
    {
        return $this->resolveReference($reference, $kind, load: false);
    }

    /**
     * Resolve a definition-supplied URI in the selected source's addressing context.
     */
    public function resolveUri(string $uri, SourceTarget $context, ReferenceKind $kind): SourceTarget
    {
        return $this->resolveReference($context, $kind, load: true, value: $uri);
    }

    /**
     * Share reference semantics and authorization between lookup and retrieval.
     *
     * @return ($load is true ? SourceTarget : null|SourceTarget)
     */
    private function resolveReference(SourceTarget $reference, ReferenceKind $kind, bool $load, ?string $value = null): ?SourceTarget
    {
        $location = $reference->node->location;

        if ($value === null) {
            if ($reference->node->kind !== SourceKind::String) {
                throw new InvalidOpenApiException('A reference must be a URI string.', $location);
            }

            $value = $reference->node->string();
        }

        $base = $kind === ReferenceKind::Schema && $this->version($reference)->hasSchemaIdentifiers()
            ? $this->schemas->scope($reference)->base
            : (new SourceAddress($reference->address->file))->uri();

        try {
            $relative = SourceUri::parse($value, 'A reference must use valid URI escaping.');
            $uri = UriNormalizer::normalize(UriResolver::resolve($base, $relative));
        } catch (InvalidArgumentException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $location, previous: $exception);
        }

        if (($target = $this->schemas->find($uri)) !== null) {
            return $this->discover($target, $kind);
        }

        $resource = $this->schemas->find($uri->withFragment(''));

        if ($resource === null) {
            $file = $this->referenceFile($uri, $relative, $reference, requireFile: $load);

            if (! $load && ! isset($this->sources->documents()[$file])) {
                return null;
            }

            $resource = $this->load($file, $kind);

            if (($target = $this->schemas->find($uri)) !== null) {
                return $this->discover($target, $kind);
            }

            $resource = $this->schemas->find($uri->withFragment('')) ?? $resource;
        }

        $fragment = rawurldecode($uri->getFragment());

        if ($fragment === '' || str_starts_with($fragment, '/')) {
            return $this->discover($this->pointer($resource, $fragment, $location), $kind);
        }

        $scope = $this->schemas->scope($resource);
        $target = $scope->isSupported() ? $this->schemas->find($scope->base->withFragment(rawurlencode($fragment))) : null;

        if ($target === null) {
            throw new InvalidOpenApiException("Anchor [{$fragment}] was not found. Use a JSON pointer for a target in an unrecognized bundle structure.", $location);
        }

        return $this->discover($target, $kind);
    }

    /**
     * Locate an explicit current address for normalization or definition policies.
     */
    public function at(SourceAddress $address, ReferenceKind $kind): SourceTarget
    {
        $root = $this->load($address->file, $kind);
        $entry = $this->sources->configuration->entry;
        $location = new SourcePointer($entry->definition, $entry->source, $root->address->file, $address->pointer);

        return $this->discover($this->pointer($root, $address->pointer, $location), $kind);
    }

    /**
     * Return the containing document's feature line for version-aware normalization.
     */
    public function version(SourceTarget $target): OpenApiVersion
    {
        return $this->versions[$target->address->file];
    }

    /**
     * Expose the applicable dialect and base to schema normalization.
     */
    public function scope(SourceTarget $target): SchemaScope
    {
        return $this->schemas->scope($target);
    }

    /**
     * Discover complete document context before interpreting a referenced fragment.
     *
     * @phpstan-impure
     */
    private function load(string $file, ReferenceKind $kind): SourceTarget
    {
        $root = $this->registerDocument($this->sources->load($file));
        $isOpenApi = $root->node->get('openapi') !== null || $root->node->get('swagger') !== null;
        $this->schemas->discover($root, $isOpenApi ? ReferenceKind::OpenApi : $kind, $this->version($root));

        return $root;
    }

    /**
     * Reserve loaded inputs before any schema declaration can claim their URI.
     */
    private function registerDocument(SourceDocument $document): SourceTarget
    {
        $root = new SourceTarget($document->root, new SourceAddress($document->root->location->file));

        if (! isset($this->versions[$root->address->file])) {
            $isOpenApi = $root->node->get('openapi') !== null || $root->node->get('swagger') !== null;
            $version = $isOpenApi ? OpenApiVersion::fromDocument($root->node) : $this->sourceVersion;
            $this->schemas->registerDocument($root, $isOpenApi && $version->hasSchemaIdentifiers() ? $root->node->get('jsonSchemaDialect') : null);
            $this->versions[$root->address->file] = $version;
        }

        return $root;
    }

    /**
     * Discover an explicitly typed target not already covered by its document walk.
     */
    private function discover(SourceTarget $target, ReferenceKind $kind): SourceTarget
    {
        $this->schemas->discover($target, $kind, $this->version($target));

        return $target;
    }

    /**
     * Map a URI to an authorized local file without making network requests.
     */
    private function referenceFile(UriInterface $uri, UriInterface $relative, SourceTarget $reference, bool $requireFile): string
    {
        $configuration = $this->sources->configuration;
        $location = $reference->node->location;
        $identity = (string) $uri->withFragment('');

        if ($relative->getScheme() === '' && $relative->getAuthority() === '' && ! str_starts_with($relative->getPath(), '/')
            && $identity === (string) $reference->address->uri()->withFragment('')) {
            return $reference->address->file;
        }

        if (isset($configuration->aliases[$identity])) {
            return $configuration->aliases[$identity];
        }

        if ($uri->getScheme() !== 'file' || $uri->getAuthority() !== '' || $uri->getQuery() !== ''
            || $relative->getScheme() !== '' || $relative->getAuthority() !== '' || str_starts_with($relative->getPath(), '/')) {
            throw new InvalidOpenApiException("Reference [{$identity}] requires an explicit local source alias; network and absolute filesystem retrieval are disabled.", $location);
        }

        try {
            $file = $requireFile
                ? $configuration->files->file(rawurldecode($uri->getPath()))
                : $configuration->files->path(rawurldecode($uri->getPath()));
        } catch (InvalidArgumentException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $location, previous: $exception);
        }

        if (! str_starts_with($file, $configuration->root . '/')) {
            throw new InvalidOpenApiException("Reference target [{$file}] is outside the configured source root [{$configuration->root}].", $location);
        }

        return $file;
    }

    /**
     * Walk a JSON pointer against current children while retaining node provenance.
     */
    private function pointer(SourceTarget $target, string $pointer, SourcePointer $location): SourceTarget
    {
        if ($pointer === '') {
            return $target;
        }

        if (! str_starts_with($pointer, '/') || preg_match('/~(?:[^01]|$)/', $pointer)) {
            throw new InvalidOpenApiException("Invalid JSON pointer [{$pointer}].", $location);
        }

        foreach (explode('/', substr($pointer, 1)) as $token) {
            $key = strtr($token, ['~1' => '/', '~0' => '~']);

            if ($target->node->kind === SourceKind::Array && ! preg_match('/\A(?:0|[1-9][0-9]*)\z/', $key)) {
                throw new InvalidOpenApiException("Invalid array index [{$key}] in JSON pointer [{$pointer}].", $location);
            }

            $target = $target->get($key);

            if ($target === null) {
                throw new InvalidOpenApiException("JSON pointer [{$pointer}] does not identify an existing value.", $location);
            }
        }

        return $target;
    }
}
