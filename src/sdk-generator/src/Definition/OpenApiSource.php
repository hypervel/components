<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriNormalizer;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceFiles;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use InvalidArgumentException;
use Nette\PhpGenerator\Helpers as PhpHelpers;

use function dirname;
use function str_starts_with;
use function trim;

class OpenApiSource
{
    private string $sourceKey = 'default';

    private ?string $sourceRoot = null;

    private ?string $sourceRevision = null;

    private ?string $sourceNamespace = null;

    /** @var list<array{uri: string, file: string}> */
    private array $aliases = [];

    /** @var list<array{patch: SpecPatch, file: null|string}> */
    private array $patches = [];

    /**
     * Start a local source definition without reading the provider document.
     */
    private function __construct(private readonly string $path)
    {
    }

    /**
     * Use a committed JSON or YAML entry document.
     */
    public static function file(string $path): self
    {
        return new self($path);
    }

    /**
     * Assign the stable source name used by policies and diagnostics.
     */
    public function key(string $key): static
    {
        $this->sourceKey = $key;

        return $this;
    }

    /**
     * Set the directory within which relative source references may resolve.
     */
    public function root(string $path): static
    {
        $this->sourceRoot = $path;

        return $this;
    }

    /**
     * Record the provider tag, commit or snapshot revision.
     */
    public function revision(string $revision): static
    {
        $this->sourceRevision = $revision;

        return $this;
    }

    /**
     * Place this source's generated types beneath an SDK namespace segment.
     */
    public function namespace(string $namespace): static
    {
        $this->sourceNamespace = $namespace;

        return $this;
    }

    /**
     * Map an absolute provider document URI to a committed local file.
     */
    public function alias(string $uri, string $file): static
    {
        $this->aliases[] = ['uri' => $uri, 'file' => $file];

        return $this;
    }

    /**
     * Correct the entry document or an explicitly named local document.
     */
    public function patch(SpecPatch $patch, ?string $file = null): static
    {
        $this->patches[] = ['patch' => $patch, 'file' => $file];

        return $this;
    }

    /**
     * Validate component-local inputs and freeze the source configuration.
     */
    public function freeze(string $definition): SourceConfiguration
    {
        if (trim($this->sourceKey) === '') {
            throw new InvalidDefinitionException("The source key in [{$definition}] must not be empty.");
        }

        if ($this->sourceNamespace !== null && ! PhpHelpers::isNamespaceIdentifier($this->sourceNamespace)) {
            throw new InvalidDefinitionException("Invalid source namespace [{$this->sourceNamespace}] in [{$definition}].");
        }

        try {
            $files = new SourceFiles(dirname($definition));
            $entry = $files->file($this->path);
            $root = $files->directory($this->sourceRoot ?? dirname($entry));

            if (! str_starts_with($entry, $root . '/')) {
                throw new InvalidArgumentException("Entry [{$entry}] is outside its source root [{$root}].");
            }

            $aliases = [];

            foreach ($this->aliases as $alias) {
                $uri = new Uri($alias['uri']);

                if ($uri->getScheme() === '' || $uri->getFragment() !== '') {
                    throw new InvalidArgumentException("Source alias [{$alias['uri']}] must be an absolute document URI without a fragment.");
                }

                $identity = (string) UriNormalizer::normalize($uri);
                $file = $files->file($alias['file']);

                if (isset($aliases[$identity]) && $aliases[$identity] !== $file) {
                    throw new InvalidArgumentException("Source alias [{$identity}] identifies different local files.");
                }

                $aliases[$identity] = $file;
            }

            $patches = [];

            foreach ($this->patches as $patch) {
                $file = $patch['file'] === null ? $entry : $files->file($patch['file']);
                $patches[$file][] = $patch['patch']->freeze(new SourcePointer($definition, $this->sourceKey, $file));
            }
        } catch (InvalidArgumentException $exception) {
            throw new InvalidDefinitionException("Source [{$this->sourceKey}] in [{$definition}]: {$exception->getMessage()}", previous: $exception);
        }

        return new SourceConfiguration(
            new SourcePointer($definition, $this->sourceKey, $entry),
            $files,
            $root,
            $this->sourceRevision,
            $this->sourceNamespace,
            $aliases,
            $patches,
        );
    }
}
