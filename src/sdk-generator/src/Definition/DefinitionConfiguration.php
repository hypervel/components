<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Closure;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\OpenApi\MediaType;

use function str_replace;

readonly class DefinitionConfiguration
{
    /**
     * Hold one fully frozen SDK definition for the generation pipeline.
     *
     * @param array<array-key, SourceConfiguration> $sources
     * @param list<array{operation: string, source: ?string, value: ResponseConfiguration}> $responses
     * @param list<array{operation: string, source: ?string, value: PaginationConfiguration}> $pagination
     * @param list<array{operation: string, source: ?string, value: VariantConfiguration}> $variants
     * @param list<array{operation: string, source: ?string, value: Transport}> $transports
     * @param array<array-key, non-empty-list<MediaType>> $requestMedia
     * @param list<Closure(GeneratedType): void> $customizers
     * @param list<array{operation: string, source: ?string, value: ParameterConfiguration}> $parameters
     */
    public function __construct(
        public PackageLayout $package,
        public string $primarySource,
        public array $sources,
        public ConnectorSettings $connector,
        public SelectionConfiguration $operations,
        public GroupingConfiguration $grouping,
        public NamingConfiguration $naming,
        public TypeConfiguration $types,
        public AuthenticationConfiguration $authentication,
        public ?ResponseConfiguration $defaultResponse,
        public array $responses,
        public array $pagination,
        public array $variants,
        public array $transports,
        public array $requestMedia,
        public array $customizers,
        public bool $bracketedArrays = false,
        public array $parameters = [],
        public bool $rackForms = false,
    ) {
    }

    /**
     * Place a source-owned artifact beneath its configured namespace.
     */
    public function sourcePath(string $source, string $path): string
    {
        $namespace = $this->sources[$source]->namespace;

        return $namespace === null ? $path : str_replace('\\', '/', $namespace) . '/' . $path;
    }
}
