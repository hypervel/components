<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\Artifacts\AuthenticationGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\ConnectorGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\DataGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\EnumGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\FormGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\OAuthGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\ParameterGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\RequestGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\ResourceGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\WireGenerator;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

use function array_map;
use function array_values;
use function count;
use function str_ends_with;
use function strcasecmp;
use function strcmp;
use function substr;
use function uasort;

class ArtifactGenerator
{
    /**
     * Assemble all artifacts in dependency order from one generation's resolved context.
     *
     * @return list<GeneratedType>
     */
    public function generate(GenerationContext $context): array
    {
        $model = $context->model;
        $definition = $model->definition;
        $names = $context->names;
        $classes = $context->classes;
        $generator = new DataGenerator($context);
        $forms = new FormGenerator($context);
        $requests = new RequestGenerator($context);
        $enums = new EnumGenerator($names);
        $data = [];

        foreach ($classes->all() as $schema) {
            $data[] = $schema->kind === ArtifactKind::Data ? $generator->generate($schema)
                // @phpstan-ignore argument.type (a class of the enum kind has an enum shape)
                : $enums->generate($schema->className, $schema->path, $schema->node->enum, $schema->primary, $schema->documentation->description, $schema->documentation->deprecated);
        }

        foreach ($classes->forms() as $form) {
            $data[] = $forms->generate($form);
        }

        $tree = [];
        $roots = [];
        $requestArtifacts = [];

        foreach ($model->sources as $api) {
            foreach ($api->operations as $operation) {
                $groups = [];
                $source = $operation->source->rawSource->node;

                foreach ($model->groups[$operation->source->key()] as $group) {
                    $groups[] = $this->resource($context, $tree, $roots, $group, $source, $operation->source->source);
                }

                $name = $operation->variant === null ? $names->operation($operation->source)
                    : $names->resolve($operation->variant, NameKind::Operation, $source);
                $method = $names->resolve($name, NameKind::Method, $source);
                $path = $definition->sourcePath($operation->source->source, 'Requests/' . $tree[$groups[0]]->directory . '/' . $name . '.php');
                $class = $definition->package->classForPath($path);
                $requestArtifacts[] = $requests->generate($operation, $class, $path);

                foreach ($groups as $group) {
                    foreach ($tree[$group]->requests as $existing => $request) {
                        if (strcasecmp($existing, $method) === 0) {
                            throw new GenerationException("Resource method [{$method}] collides at [{$source->location}] and [{$request['operation']->source->rawSource->node->location}]. Configure distinct operation names.");
                        }
                    }

                    $tree[$group]->requests[$method] = ['operation' => $operation, 'className' => $class];
                }
            }
        }

        $resources = new ResourceGenerator($context);
        $resourceArtifacts = [];
        uasort($tree, static fn (ResourceClass $left, ResourceClass $right): int => count($right->segments) <=> count($left->segments) ?: strcmp($left->path, $right->path));

        foreach ($tree as $class => $resource) {
            $children = array_map(static fn (string $child): GeneratedType => $resourceArtifacts[$child], $resource->children);
            $resourceArtifacts[$class] = $resources->generate($class, $resource->path, $resource->source, $resource->requests, $children);
        }

        $connector = (new ConnectorGenerator($context))->generate(array_map(static fn (string $class): GeneratedType => $resourceArtifacts[$class], $roots));
        $authentication = (new AuthenticationGenerator($context))->generate();
        $source = $model->sources[$definition->primarySource]->entry->node;
        // @phpstan-ignore argument.type (the helper names are recorded from literal calls in the renderers), argument.type (the helper names are recorded from literal calls in the renderers)
        $parameters = (new ParameterGenerator($definition->bracketedArrays))->generate($definition->package->namespace, $source, ...$forms->parameterHelpers(), ...$requests->parameterHelpers());
        $registry = new ArtifactRegistry;

        foreach ([
            // @phpstan-ignore argument.type (the helper names are recorded from literal calls in the renderers), argument.type (the helper names are recorded from literal calls in the renderers), argument.type (the helper names are recorded from literal calls in the renderers)
            ...(new WireGenerator)->generate($definition->package->namespace, $source, ...$generator->helpers(), ...$forms->helpers(), ...$requests->helpers()),
            ...($parameters === null ? [] : [$parameters]),
            ...$data,
            ...($authentication === null ? [] : [$authentication]),
            ...(new OAuthGenerator($context))->generate(),
            ...$requests->paginators(),
            ...$requestArtifacts,
            ...array_values($resourceArtifacts),
            $connector,
        ] as $artifact) {
            // @phpstan-ignore argument.type (only a backed enum has a class, and the enum generator returns an artifact for one)
            $registry->add($artifact);
        }

        return $registry->all();
    }

    /**
     * Register resource prefixes once while retaining their literal label identity.
     *
     * @param array<string, ResourceClass> $tree
     * @param array<string, string> $roots
     */
    private function resource(GenerationContext $context, array &$tree, array &$roots, ResourcePath $path, SourceNode $source, string $sourceKey): string
    {
        $segments = [];
        $directory = '';
        $parent = null;

        foreach ($path->segments as $segment) {
            $segments[] = $segment;
            $name = $context->names->resource(ResourcePath::make(...$segments), $source);
            $label = str_ends_with($name, 'Resource') && $name !== 'Resource' ? substr($name, 0, -8) : $name;
            $method = $context->names->resolve($label, NameKind::Method, $source);
            $relative = $context->model->definition->sourcePath($sourceKey, 'Resources/' . ($directory === '' ? '' : $directory . '/') . $name . '.php');
            $class = $context->model->definition->package->classForPath($relative);
            $directory .= ($directory === '' ? '' : '/') . $label;

            if (isset($tree[$class]) && $tree[$class]->segments !== $segments) {
                throw new GenerationException("Resource [{$class}] collides at [{$source->location}] and [{$tree[$class]->source->location}]. Configure distinct resource names.");
            }

            $tree[$class] ??= new ResourceClass($segments, $directory, $relative, $source);
            $siblings = $parent === null ? $roots : $tree[$parent]->children;

            foreach ($siblings as $existing => $sibling) {
                if (strcasecmp($existing, $method) === 0 && $sibling !== $class) {
                    throw new GenerationException("Resource accessor [{$method}] collides at [{$source->location}] and [{$tree[$sibling]->source->location}]. Configure distinct resource names.");
                }
            }

            if ($parent === null) {
                $roots[$method] = $class;
            } else {
                $tree[$parent]->children[$method] = $class;
            }

            $parent = $class;
        }

        return $parent;
    }
}
