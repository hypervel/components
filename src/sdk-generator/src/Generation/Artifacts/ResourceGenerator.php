<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Deprecated;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\Rendering\BodyRenderer;
use Hypervel\SdkGenerator\Rendering\Description;
use Hypervel\SdkGenerator\Rendering\Imports;
use Hypervel\SdkGenerator\Rendering\MethodParameters;
use Hypervel\SdkGenerator\Rendering\ParameterRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\Parameter;
use Nette\PhpGenerator\PhpNamespace;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function is_string;
use function strrpos;
use function substr;

class ResourceGenerator
{
    /**
     * Share the request signature and result rules with resource methods.
     */
    public function __construct(private readonly GenerationContext $context)
    {
    }

    /**
     * Emit one resource with operation methods and optional child resources.
     *
     * @param array<string, array{operation: CompiledOperation, className: string}> $requests
     * @param array<string, GeneratedType> $children
     */
    public function generate(string $className, string $path, SourceNode $source, array $requests, array $children = []): GeneratedType
    {
        $position = strrpos($className, '\\');
        $scope = new PhpNamespace(substr($className, 0, $position));
        $class = $scope->addClass(substr($className, $position + 1))->setExtends(BaseResource::class);
        $connector = $this->context->model->definition->package->namespace . '\\' . $this->context->model->definition->connector->name;
        $class->addComment('@extends ' . Imports::add($scope, BaseResource::class) . '<' . Imports::add($scope, $connector) . '>');
        $methods = [];

        foreach ($requests as $name => $request) {
            $operation = $request['operation'];
            $this->ensureMethodAvailable($methods, $class, $name, $operation->source->rawSource->node);
            $method = $class->addMethod($name)->setReturnType(Response::class);
            $node = $operation->source->rawSource->node;
            $description = $node->get('summary')->value ?? $node->get('description')?->value;
            $method->addComment(Description::normalize(is_string($description) ? $description : null) ?? 'Send the ' . $operation->source->id() . ' request.');
            $values = new ValueRenderer($this->context, $scope, $class);
            (new ParameterRenderer($this->context, $scope, $values, $operation))->addParameters($method, promoted: false);

            if ($operation->body !== null) {
                (new BodyRenderer($this->context, $scope, $values, $operation->body))->addParameter($method, promoted: false);
            }

            MethodParameters::sort($method);
            $parameters = array_values($method->getParameters());
            $arguments = array_map(static fn (Parameter $parameter): string => '$' . $parameter->getName(), $parameters);
            $method->setBody('return $this->connector->send(new ' . Imports::add($scope, $request['className']) . '(' . implode(', ', $arguments) . '));');
            $method->addComment('@return ' . Imports::add($scope, Response::class) . '<' . $this->context->types->response($operation->responses)->document($scope) . '>');

            if ($operation->source->deprecated) {
                Imports::add($scope, Deprecated::class);
                $method->addAttribute(Deprecated::class)->addComment('@deprecated');
            }
        }

        $this->addAccessors($class, $scope, $children, '$this->connector');

        return new GeneratedType(ArtifactKind::Resource, $className, $path, $scope, $class, $source);
    }

    /**
     * Add lightweight resource accessors to a connector or parent resource.
     *
     * @param array<string, GeneratedType> $resources
     */
    public function addAccessors(ClassType $class, PhpNamespace $scope, array $resources, string $connector): void
    {
        $methods = array_fill_keys(array_map(strtolower(...), array_keys($class->getMethods())), true);

        foreach ($resources as $name => $resource) {
            $this->ensureMethodAvailable($methods, $class, $name, $resource->source());
            $class->addMethod($name)->setReturnType($resource->className())
                ->addComment('Access the ' . $name . ' resource.')
                ->setBody('return new ' . Imports::add($scope, $resource->className()) . '(' . $connector . ');');
        }
    }

    /**
     * Report method collisions with their source location.
     *
     * @param array<string, true> $methods
     */
    private function ensureMethodAvailable(array &$methods, ClassType $class, string $name, SourceNode $source): void
    {
        $key = \strtolower($name);

        if (isset($methods[$key])) {
            throw new GenerationException("Resource method [{$name}] on [{$class->getName()}] collides at [{$source->location}]. Configure distinct operation or resource names.");
        }

        $methods[$key] = true;
    }
}
