<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Generator;
use Hypervel\SdkGenerator\Definition\AuthenticationConfiguration;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\DefinitionConfiguration;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\ApiModel;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledSecurityScheme;
use Hypervel\SdkGenerator\OpenApi\Model\Header;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Parameter;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\DiscriminatorNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\EncodingNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\InfoNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\RequestBodyNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ResponseNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecurityNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecuritySchemeNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ServerNormalizer;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\SourceStructure;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Support\Str;

use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function ksort;
use function sort;

class ModelCompiler
{
    /**
     * Share the source loader while keeping each generation's policies local.
     */
    public function __construct(private readonly DocumentLoader $loader)
    {
    }

    /**
     * Compile selected source contracts before naming and rendering their PHP artifacts.
     */
    public function compile(DefinitionConfiguration $definition, TypeSelector $types, ?string $only = null): SdkModel
    {
        $contexts = [];
        $operations = [];
        $errors = [];
        $info = new InfoNormalizer;
        $discovery = new OperationDiscovery;

        foreach ($definition->sources as $key => $configuration) {
            try {
                $repository = new SourceRepository($configuration, $this->loader);
                $references = new ReferenceResolver($repository, new SourceStructure);
                $metadata = $info->normalize($references->entry());
                array_push($operations, ...$discovery->discover($references));
                $contexts[$key] = [
                    'repository' => $repository,
                    'references' => $references,
                    'info' => $metadata,
                    'servers' => new ServerNormalizer($references, $definition->connector, $definition->primarySource),
                ];
            } catch (GenerationException $exception) {
                $errors[] = [$configuration->entry, $exception];
            }
        }

        $this->throwErrors($errors);
        $selected = (new OperationSelector)->select($operations, $definition->operations);
        $groups = (new OperationGrouper)->group($selected, $definition->grouping);

        if ($only !== null) {
            $available = array_map(static fn (OperationMetadata $operation): string => $operation->id(), $selected);
            $selected = array_values(array_filter($selected, static fn (OperationMetadata $operation): bool => Str::is($only, $operation->id())));

            if ($selected === []) {
                throw InvalidDefinitionException::withSuggestions("The --only pattern [{$only}] matches no selected operation.", $only, $available);
            }

            $groups = array_intersect_key($groups, array_fill_keys(array_map(static fn (OperationMetadata $operation): string => $operation->key(), $selected), true));
        }

        $bySource = [];

        foreach ($selected as $operation) {
            $bySource[$operation->source][] = $operation;
        }

        $primaryServer = $contexts[$definition->primarySource]['servers']->root();
        $media = new MediaNormalizer;
        $mediaSelector = new MediaSelector;
        $requestMedia = new RequestMediaSelector($definition->package->definition, $definition->requestMedia, $mediaSelector);
        $responsePolicies = new ResponseSelector($definition->package->definition, $definition->defaultResponse, $definition->responses);
        $parameterPolicies = new ParameterSelector($definition->package->definition, $definition->parameters);
        $variants = new VariantSelector($definition->package->definition, $definition->variants);
        $transports = new TransportSelector($definition->package->definition, $definition->transports);
        $authentication = new AuthenticationSelector($definition->authentication);
        $pagination = new PaginationSelector($definition->package->definition, $definition->pagination);
        $models = [];
        $warnings = [];

        foreach ($contexts as $key => ['repository' => $repository, 'references' => $references, 'info' => $metadata, 'servers' => $servers]) {
            try {
                $source = $references->entry()->node->location->source;
                $entryFile = $references->entry()->address->file;
                $types->rejectNonSchema($references->entry(), $entryFile);
                $schemas = new SchemaResolver($references, new SchemaNormalizer);
                $ancestry = new SchemaAncestry($references, $schemas);
                $typeResolver = new TypeResolver;
                $compositions = new SchemaCompositionResolver($references, $schemas, $types, $typeResolver, $ancestry);
                $objects = new ObjectNormalizer;
                $arrays = new ArrayNormalizer;
                $headers = new HeaderNormalizer($media);
                $paths = new SchemaPathCompiler($schemas, $objects, $arrays);
                $raw = new RawBodyResolver($references);
                $forms = new FormCompiler(
                    new FormSchemaCompiler($references, $schemas, $objects, new EncodingNormalizer($references, $headers)),
                    new FormContentTypeResolver($references, $schemas),
                    $schemas,
                    $compositions,
                    $definition->rackForms,
                );
                $security = new SecurityNormalizer($references, new SecuritySchemeNormalizer);
                $parameterValues = new ParameterCompiler($references, $compositions);
                $compiler = new OperationCompiler(
                    $references,
                    new ParameterNormalizer($media),
                    $parameterValues,
                    $parameterPolicies,
                    new RequestBodyNormalizer($media),
                    new RequestBodyCompiler($references, $mediaSelector, $media, $raw, $compositions, $forms),
                    new ResponseCompiler($references, new ResponseNormalizer($headers, $media), $responsePolicies, $mediaSelector, $media, new ResponseValueCompiler($raw, $schemas, $compositions, $paths, $typeResolver)),
                    $servers,
                    $security,
                    $requestMedia,
                    $responsePolicies,
                    $variants,
                    $transports,
                    $authentication,
                    $pagination,
                    new PaginationCompiler($paths, $schemas, $compositions, $arrays),
                );
                $compiled = [];

                foreach ($bySource[$key] ?? [] as $operation) {
                    try {
                        array_push($compiled, ...$compiler->compile($operation, $primaryServer, $definition->authentication->defaultRequirement));
                    } catch (GenerationException $exception) {
                        $errors[] = [$operation->occurrence->node->location, $exception];
                    }
                }

                $helperNames = $this->helperNames($compiled, $definition->authentication, $security, $source);
                $helpers = [];

                foreach ($security->schemes() as $name => $scheme) {
                    $types->rejectNonSchema($scheme->rawSource, $entryFile);
                    $types->rejectNonSchema($scheme->declaration, $entryFile);

                    if (! isset($helperNames[$name])) {
                        continue;
                    }

                    $flows = $authentication->flows($scheme, $source);
                    $helpers[$name] = new CompiledSecurityScheme(
                        $scheme,
                        $authentication->schemeName($scheme, $source),
                        $flows,
                        $authentication->usesBasicClientCredentials($scheme, $source, $flows),
                    );

                    if ($helpers[$name]->authenticator === null) {
                        $warnings[] = "Security scheme [{$name}] at [{$scheme->rawSource->node->location}] uses HTTP authentication [{$scheme->httpScheme}]; supply a handwritten Saloon authenticator.";
                    }
                }

                $graph = new SchemaGraph(
                    $compositions,
                    $schemas,
                    new DiscriminatorCaseResolver($ancestry, $references->registry(), $types, $compositions),
                    new DiscriminatorResolver($references, new DiscriminatorNormalizer, $types),
                    new ExternalCompositionResolver($ancestry, $types, $references),
                    $objects,
                    $arrays,
                    new EnumResolver($types, $references),
                );
                $roots = [];

                foreach ($compiled as $operation) {
                    foreach ($this->nonSchemaTargets($operation, $references) as $target) {
                        $types->rejectNonSchema($target, $entryFile);
                    }

                    foreach ($operation->schemaUses() as $use) {
                        $roots[$use->key()] = $use;
                    }
                }

                $nodes = $graph->build($roots);

                foreach ($compiled as $operation) {
                    array_push($warnings, ...$operation->responses->warnings);

                    foreach ($operation->fixedParameters as ['parameter' => $parameter, 'value' => $value]) {
                        if ($parameter->schema !== null) {
                            $parameterValues->validateFixedMembership($parameter, $value, $nodes[$parameter->schema->key()]);
                        }
                    }

                    if ($operation->body?->form !== null) {
                        $forms->validate($operation->body->form, $nodes);
                        array_push($warnings, ...$operation->body->form->warnings);
                    }
                }

                foreach ($nodes as $node) {
                    array_push($warnings, ...($node->object->warnings ?? []));
                }

                $inputs = [];

                foreach ($repository->documents() as $file => $document) {
                    $definition->package->ensureInputOutsideOutput($file);
                    $inputs[$file] = $document->hash;
                }

                ksort($inputs, SORT_STRING);
                $entry = $references->entry();
                $models[$key] = new ApiModel(
                    $entry,
                    $references->version($entry),
                    $metadata,
                    $source === $definition->primarySource || $compiled !== [] || $helpers !== [] ? $servers->root() : null,
                    $references->registry(),
                    $compiled,
                    $nodes,
                    $helpers,
                    $inputs,
                );
            } catch (GenerationException $exception) {
                $errors[] = [$references->entry()->node->location, $exception];
            }
        }

        $this->throwErrors($errors);

        if ($only === null) {
            foreach ([$requestMedia, $responsePolicies, $parameterPolicies, $variants, $transports, $authentication, $pagination] as $selector) {
                $selector->validate();
            }
        }

        array_push($warnings, ...$pagination->warnings());
        $warnings = array_values(array_unique($warnings));
        sort($warnings, SORT_STRING);
        ksort($models, SORT_STRING);

        return new SdkModel($definition, $models, $primaryServer, $groups, $warnings, $only, count($operations) - count($selected));
    }

    /**
     * Select helpers for effective authentication and explicitly requested workflows.
     *
     * @param list<CompiledOperation> $operations
     * @return array<array-key, true>
     */
    private function helperNames(array $operations, AuthenticationConfiguration $configuration, SecurityNormalizer $security, string $source): array
    {
        $names = [];

        foreach ($operations as $operation) {
            if ($operation->security->requirement === AuthRequirement::Public) {
                continue;
            }

            foreach ($operation->security->alternatives as $alternative) {
                foreach ($alternative as $name => $scopes) {
                    $names[$name] = true;
                }
            }
        }

        foreach ([$configuration->schemes, $configuration->oauthFlows, $configuration->basicClientCredentials] as $rules) {
            foreach ($rules as $rule) {
                if (($rule['source'] === null || $rule['source'] === $source)
                    && $security->findScheme($rule['scheme']) !== null) {
                    $names[$rule['scheme']] = true;
                }
            }
        }

        return $names;
    }

    /**
     * Identify consumed containers without traversing their unused schema children.
     *
     * @return Generator<int, SourceTarget>
     */
    private function nonSchemaTargets(CompiledOperation $operation, ReferenceResolver $references): Generator
    {
        yield $operation->source->pathItem->rawSource;
        yield $operation->source->occurrence;
        yield $operation->source->rawSource;

        foreach ($operation->parameters as $parameter) {
            yield from $this->valueContainers($parameter->source, $references);
        }

        if ($operation->body !== null) {
            yield $operation->body->source->rawSource;
            yield $operation->body->source->declaration;
            // @phpstan-ignore property.nonObject (a request body's media is selected with its content)
            yield $operation->body->media->content->rawSource;

            foreach ($operation->body->form->fields ?? [] as $field) {
                foreach ($field->headers as $header) {
                    yield from $this->valueContainers($header, $references);
                }
            }
        }

        foreach ($operation->responses->branches as $response) {
            if ($response->source === null) {
                continue;
            }

            yield $response->source->rawSource;
            yield $response->source->declaration;

            foreach ($response->media as $media) {
                if ($media->content !== null) {
                    yield $media->content->rawSource;
                }
            }

            foreach ($response->source->headers as $header) {
                yield from $this->valueContainers($header, $references);
            }
        }
    }

    /**
     * Keep Swagger inline values eligible while rejecting modern value containers.
     *
     * @return Generator<int, SourceTarget>
     */
    private function valueContainers(Parameter|Header $value, ReferenceResolver $references): Generator
    {
        if ($references->version($value->declaration) === OpenApiVersion::Swagger20) {
            return;
        }

        yield $value->rawSource;
        yield $value->declaration;

        if (($content = $value->declaration->get('content')) !== null) {
            yield $content;

            foreach ($content->node->members() as $name => $node) {
                yield new SourceTarget($node, $content->address->child($name));
            }
        }
    }

    /**
     * Report independent source failures together while preserving a single exception's type.
     *
     * @param list<array{SourcePointer, GenerationException}> $errors
     */
    private function throwErrors(array $errors): void
    {
        if ($errors === []) {
            return;
        }

        if (count($errors) === 1) {
            throw $errors[0][1];
        }

        $messages = [];

        foreach ($errors as [$location, $exception]) {
            $location = $exception instanceof InvalidOpenApiException ? $exception->location : $location;
            $messages[(string) $location . "\0" . $exception->getMessage()] = $exception->getMessage();
        }

        ksort($messages, SORT_STRING);

        throw new GenerationException(implode("\n", $messages));
    }
}
