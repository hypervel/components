<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\SourceConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use InvalidArgumentException;

use function array_keys;
use function sort;

class SourceRepository
{
    /** @var array<string, SourceDocument> */
    private array $documents = [];

    /**
     * Own consumed documents and patches for one configured source in one run.
     */
    public function __construct(
        public readonly SourceConfiguration $configuration,
        private readonly DocumentLoader $loader,
    ) {
    }

    /**
     * Load the entry and explicitly patched documents before normalizing operations.
     */
    public function loadInputs(): SourceDocument
    {
        $entry = $this->load($this->configuration->entry->file);
        $patched = array_keys($this->configuration->patches);
        sort($patched, SORT_STRING);

        foreach ($patched as $file) {
            $this->load($file);
        }

        return $entry;
    }

    /**
     * Read a local document once and apply its frozen corrections in order.
     */
    public function load(string $file): SourceDocument
    {
        if (isset($this->documents[$file])) {
            return $this->documents[$file];
        }

        $entry = $this->configuration->entry;

        try {
            $file = $this->configuration->files->file($file);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidOpenApiException(
                $exception->getMessage(),
                new SourcePointer($entry->definition, $entry->source, $file),
                previous: $exception,
            );
        }

        if (isset($this->documents[$file])) {
            return $this->documents[$file];
        }

        $document = $this->loader->load(new SourcePointer($entry->definition, $entry->source, $file));
        $root = $document->root;

        foreach ($this->configuration->patches[$file] ?? [] as $patch) {
            $root = $patch->apply($root);
        }

        return $this->documents[$file] = $root === $document->root ? $document : new SourceDocument($root, $document->hash);
    }

    /**
     * Return only successfully consumed documents for provenance and graph identity.
     *
     * @return array<string, SourceDocument>
     */
    public function documents(): array
    {
        return $this->documents;
    }
}
