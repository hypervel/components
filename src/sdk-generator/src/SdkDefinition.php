<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;
use Hypervel\SdkGenerator\Definition\DefinitionConfiguration;
use Hypervel\SdkGenerator\Definition\Grouping;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\OperationSelection;
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\PaginationConfiguration;
use Hypervel\SdkGenerator\Definition\ParameterConfiguration;
use Hypervel\SdkGenerator\Definition\ParameterMapping;
use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\SourceConfiguration;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Definition\VariantConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use InvalidArgumentException;
use Nette\PhpGenerator\Helpers as PhpHelpers;

use function array_key_first;
use function array_keys;
use function array_values;
use function is_string;
use function ksort;
use function serialize;

class SdkDefinition
{
    /** @var non-empty-list<OpenApiSource> */
    private array $sources;

    private string $output = 'generated';

    private ?string $connectorName = null;

    private readonly ConnectorConfiguration $connector;

    private readonly OperationSelection $operations;

    private readonly Grouping $grouping;

    private readonly Naming $naming;

    private readonly TypeMapping $types;

    private readonly Authentication $authentication;

    private ?ResponseMapping $defaultResponse = null;

    /** @var list<array{operation: string, source: ?string, value: ResponseMapping}> */
    private array $responses = [];

    /** @var list<array{operation: string, source: ?string, value: ParameterMapping}> */
    private array $parameters = [];

    /** @var list<array{operation: string, source: ?string, value: Pagination}> */
    private array $pagination = [];

    /** @var list<array{operation: string, source: ?string, value: OperationVariant}> */
    private array $variants = [];

    /** @var list<array{operation: string, source: ?string, value: Transport}> */
    private array $transports = [];

    /** @var list<array{operation: string, types: list<string>}> */
    private array $requestMedia = [];

    private bool $bracketedArrays = false;

    private bool $rackForms = false;

    /** @var list<Closure(GeneratedType): void> */
    private array $customizers = [];

    /**
     * Create generation-owned builders without reading provider files.
     */
    private function __construct(string|OpenApiSource $source, private readonly string $namespace)
    {
        $this->sources = [is_string($source) ? OpenApiSource::file($source) : $source];
        $this->connector = new ConnectorConfiguration;
        $this->operations = new OperationSelection;
        $this->grouping = new Grouping;
        $this->naming = new Naming;
        $this->types = new TypeMapping;
        $this->authentication = new Authentication;
    }

    /**
     * Define an SDK from a local source and its PHP namespace.
     */
    public static function make(string|OpenApiSource $source, string $namespace): self
    {
        return new self($source, $namespace);
    }

    /**
     * Add a separately named source to this SDK.
     */
    public function source(string|OpenApiSource $source): static
    {
        $this->sources[] = is_string($source) ? OpenApiSource::file($source) : $source;

        return $this;
    }

    /**
     * Choose the generator-owned directory beside this definition.
     */
    public function output(string $path): static
    {
        $this->output = $path;

        return $this;
    }

    /**
     * Name the API connector and configure its static defaults.
     *
     * @param null|Closure(ConnectorConfiguration): void $configure
     */
    public function connector(string $name, ?Closure $configure = null): static
    {
        $this->connectorName = $name;
        $configure?->__invoke($this->connector);

        return $this;
    }

    /**
     * Select which source operations belong to this SDK.
     *
     * @param Closure(OperationSelection): void $configure
     */
    public function operations(Closure $configure): static
    {
        $configure($this->operations);

        return $this;
    }

    /**
     * Arrange selected operations into resource hierarchies.
     *
     * @param Closure(Grouping): void $configure
     */
    public function grouping(Closure $configure): static
    {
        $configure($this->grouping);

        return $this;
    }

    /**
     * Customize PHP names without changing wire names.
     *
     * @param Closure(Naming): void $configure
     */
    public function naming(Closure $configure): static
    {
        $configure($this->naming);

        return $this;
    }

    /**
     * Configure native, DTO, enum and external type policies.
     *
     * @param Closure(TypeMapping): void $configure
     */
    public function types(Closure $configure): static
    {
        $configure($this->types);

        return $this;
    }

    /**
     * Configure authentication requirements and acquisition helpers.
     *
     * @param Closure(Authentication): void $configure
     */
    public function authentication(Closure $configure): static
    {
        $configure($this->authentication);

        return $this;
    }

    /**
     * Apply a shared response policy unless an operation replaces it.
     */
    public function defaultResponse(ResponseMapping $mapping): static
    {
        $this->defaultResponse = $mapping;

        return $this;
    }

    /**
     * Replace one operation's response policy.
     */
    public function response(string $operation, ResponseMapping $mapping, ?string $source = null): static
    {
        $this->responses[] = ['operation' => $operation, 'source' => $source, 'value' => $mapping];

        return $this;
    }

    /**
     * Configure fixed, omitted or required inputs for an operation.
     */
    public function parameters(string $operation, ParameterMapping $mapping, ?string $source = null): static
    {
        $this->parameters[] = ['operation' => $operation, 'source' => $source, 'value' => $mapping];

        return $this;
    }

    /**
     * Map an operation or operation-ID pattern to its pagination protocol.
     */
    public function pagination(string $operation, Pagination $pagination, ?string $source = null): static
    {
        $this->pagination[] = ['operation' => $operation, 'source' => $source, 'value' => $pagination];

        return $this;
    }

    /**
     * Add a named variant while retaining the ordinary operation.
     */
    public function variant(string $operation, OperationVariant $variant, ?string $source = null): static
    {
        $this->variants[] = ['operation' => $operation, 'source' => $source, 'value' => $variant];

        return $this;
    }

    /**
     * Classify the transport required by an operation.
     */
    public function transport(string $operation, Transport $transport, ?string $source = null): static
    {
        $this->transports[] = ['operation' => $operation, 'source' => $source, 'value' => $transport];

        return $this;
    }

    /**
     * Prefer request media for an operation or operation-ID pattern.
     */
    public function requestMedia(string $operation, string ...$types): static
    {
        $this->requestMedia[] = ['operation' => $operation, 'types' => array_values($types)];

        return $this;
    }

    /**
     * Append [] to exploded array names in query strings and repeated form fields.
     */
    public function bracketedArrays(bool $enabled = true): static
    {
        $this->bracketedArrays = $enabled;

        return $this;
    }

    /**
     * Use Rack bracket notation for form fields without an explicit encoding.
     */
    public function rackForms(bool $enabled = true): static
    {
        $this->rackForms = $enabled;

        return $this;
    }

    /**
     * Customize structured PHP after generation and before output validation.
     *
     * @param Closure(GeneratedType): void $customize
     */
    public function customizeClasses(Closure $customize): static
    {
        $this->customizers[] = $customize;

        return $this;
    }

    /**
     * Freeze all policies and component ownership before provider decoding.
     */
    public function freeze(string $definition, Filesystem $files): DefinitionConfiguration
    {
        $package = PackageLayout::fromDefinition($definition, $this->namespace, $this->output, $files);
        $definition = $package->definition;
        $sources = [];

        foreach ($this->sources as $source) {
            $configuration = $source->freeze($definition);
            $key = $configuration->entry->source;

            if (isset($sources[$key])) {
                throw new InvalidDefinitionException("Duplicate source key [{$key}] in [{$definition}].");
            }

            foreach ([$configuration->entry->file, ...array_values($configuration->aliases), ...array_keys($configuration->patches)] as $input) {
                $package->ensureInputOutsideOutput($input);
            }

            $sources[$key] = $configuration;
        }

        $primarySource = $sources[array_key_first($sources)]->entry->source;
        ksort($sources, SORT_STRING);
        $connector = $this->connector->freeze($definition, $this->connectorName ?? PhpHelpers::extractShortName($package->namespace) . 'Connector');
        $responses = $this->freezeRules(
            $this->responses,
            'response',
            $package,
            $sources,
            static fn (ResponseMapping $value): ResponseConfiguration => $value->freeze($package)
        );
        $parameters = $this->freezeRules(
            $this->parameters,
            'parameters',
            $package,
            $sources,
            static fn (ParameterMapping $value): ParameterConfiguration => $value->freeze($definition)
        );
        $pagination = $this->freezeRules(
            $this->pagination,
            'pagination',
            $package,
            $sources,
            static fn (Pagination $value): PaginationConfiguration => $value->freeze($definition)
        );
        $variants = $this->freezeRules(
            $this->variants,
            'variant',
            $package,
            $sources,
            static fn (OperationVariant $value): VariantConfiguration => $value->freeze($package)
        );
        $transports = $this->freezeRules(
            $this->transports,
            'transport',
            $package,
            $sources,
            static fn (Transport $value): Transport => $value
        );
        $defaultResponse = $this->defaultResponse?->freeze($package);

        $media = [];

        foreach ($this->requestMedia as $rule) {
            if (isset($media[$rule['operation']]) || $rule['types'] === []) {
                throw new InvalidDefinitionException("Request media for [{$rule['operation']}] in [{$definition}] must be configured once with at least one media type.");
            }

            $types = [];

            foreach ($rule['types'] as $value) {
                try {
                    $type = MediaType::parse($value);
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidDefinitionException("Request media in [{$definition}]: {$exception->getMessage()}", previous: $exception);
                }

                $types[$type->key()] ??= $type;
            }

            $media[$rule['operation']] = array_values($types);
        }

        ksort($media, SORT_STRING);

        return new DefinitionConfiguration(
            $package,
            $primarySource,
            $sources,
            $connector,
            $this->operations->freeze($definition),
            $this->grouping->freeze($definition),
            $this->naming->freeze($definition, $sources),
            $this->types->freeze($package, $sources),
            $this->authentication->freeze($definition, $sources),
            $defaultResponse,
            $responses,
            $pagination,
            $variants,
            $transports,
            $media,
            $this->customizers,
            $this->bracketedArrays,
            $parameters,
            $this->rackForms,
        );
    }

    /**
     * Freeze source-qualified operation policies without loading operation metadata.
     *
     * @template T of object
     * @template TFrozen of object
     * @param list<array{operation: string, source: ?string, value: T}> $rules
     * @param array<string, SourceConfiguration> $sources
     * @param Closure(T): TFrozen $freeze
     * @return list<array{operation: string, source: ?string, value: TFrozen}>
     */
    private function freezeRules(array $rules, string $kind, PackageLayout $package, array $sources, Closure $freeze): array
    {
        $registered = [];
        $frozen = [];

        foreach ($rules as $rule) {
            if ($rule['source'] !== null && ! isset($sources[$rule['source']])) {
                throw new InvalidDefinitionException("{$kind} source [{$rule['source']}] in [{$package->definition}] is not configured.");
            }

            $value = $freeze($rule['value']);
            $key = serialize([$rule['operation'], $rule['source'], $value instanceof VariantConfiguration ? $value->name : null]);

            if (isset($registered[$key])) {
                throw new InvalidDefinitionException("Duplicate {$kind} rule for [{$rule['operation']}] in [{$package->definition}].");
            }

            $registered[$key] = true;
            $frozen[] = ['operation' => $rule['operation'], 'source' => $rule['source'], 'value' => $value];
        }

        return $frozen;
    }
}
