<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Pagination\Contracts\HasPagination;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Paginator;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Rendering\Imports;
use Hypervel\SdkGenerator\Rendering\MethodParameters;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use InvalidArgumentException;
use Nette\PhpGenerator\PhpNamespace;

class ConnectorGenerator
{
    /**
     * Bind connector defaults to the selected API without retaining runtime state.
     */
    public function __construct(private readonly GenerationContext $context)
    {
    }

    /**
     * Emit runtime URL and authentication inputs, resource accessors and pagination dispatch.
     *
     * @param array<string, GeneratedType> $resources
     */
    public function generate(array $resources): GeneratedType
    {
        $model = $this->context->model;
        $configuration = $model->definition->connector;
        $scope = new PhpNamespace($model->definition->package->namespace);
        $class = $scope->addClass($configuration->name)->setExtends(Connector::class);
        $class->addComment('@extends ' . Imports::add($scope, Connector::class) . '<mixed>');
        $constructor = $class->addMethod('__construct')->addComment('Create the connector with caller-owned connection details.');
        $baseUrl = $configuration->baseUrl ?? ($configuration->useSourceServer && $model->server->uri !== null ? (string) $model->server->uri : null);
        $base = $constructor->addPromotedParameter('baseUrl')->setPrivate()->setReadOnly()->setType('string');

        if ($baseUrl !== null) {
            $base->setDefaultValue($baseUrl);
        }

        $authenticated = false;
        $required = true;
        $paginated = false;

        foreach ($model->sources as $api) {
            foreach ($api->operations as $operation) {
                $authenticated = $authenticated || $operation->security->requirement !== AuthRequirement::Public;
                $required = $required && $operation->security->requirement === AuthRequirement::Required;
                $paginated = $paginated || $operation->pagination !== null;
            }
        }

        $overrides = ['resolveBaseUrl'];

        if ($authenticated) {
            Imports::add($scope, Authenticator::class);
            $authenticator = $constructor->addPromotedParameter('authenticator')->setPrivate()->setReadOnly()
                ->setType(($required ? '' : '?') . Authenticator::class);

            if (! $required) {
                $authenticator->setDefaultValue(null);
            }

            $class->addMethod('defaultAuth')->setProtected()->setReturnType('?' . Authenticator::class)
                ->addComment('Use the authenticator supplied for this connector.')
                ->setBody('return $this->authenticator;');
            $overrides[] = 'defaultAuth';
        }

        MethodParameters::sort($constructor);
        $class->addMethod('resolveBaseUrl')->setReturnType('string')->addComment('Resolve the API base URL.')
            ->setBody('return $this->baseUrl;');

        foreach (['headers' => 'defaultHeaders', 'query' => 'defaultQuery', 'options' => 'defaultOptions'] as $property => $method) {
            if ($configuration->{$property} !== []) {
                $class->addMethod($method)->setProtected()->setReturnType('array')->addComment('Define the connector ' . $property . '.')
                    ->addComment('@return array<string, mixed>')->setBody('return ' . ValueRenderer::literal($configuration->{$property}) . ';');
                $overrides[] = $method;
            }
        }

        if ($configuration->connection !== null) {
            $class->addMethod('resolveHttpConnection')->setReturnType('?string')->addComment('Select the configured Hypervel HTTP connection.')
                ->setBody('return ' . ValueRenderer::literal($configuration->connection) . ';');
            $overrides[] = 'resolveHttpConnection';
        }

        if ($configuration->query !== []) {
            $class->addMethod('prefersUrlQuery')->setReturnType('bool')->addComment('Keep query values encoded by the request ahead of connector defaults.')
                ->setBody('return true;');
            $overrides[] = 'prefersUrlQuery';
        }

        if ($configuration->allowBaseUrlOverride) {
            $class->addMethod('allowsBaseUrlOverride')->setReturnType('bool')->addComment('Allow explicitly selected operation servers.')
                ->setBody('return true;');
            $overrides[] = 'allowsBaseUrlOverride';
        }

        if ($paginated) {
            $class->addImplement(HasPagination::class);
            $class->addComment('@implements ' . Imports::add($scope, HasPagination::class) . '<mixed>');
            $request = Imports::add($scope, Request::class);
            $contract = Imports::add($scope, HasRequestPagination::class);
            $paginator = Imports::add($scope, Paginator::class);
            $exception = Imports::add($scope, InvalidArgumentException::class);
            $class->addMethod('paginate')->setReturnType(Paginator::class)->addComment('Use the pagination protocol declared by the request.')
                ->addComment('@param ' . $request . '<mixed> $request')->addComment('@return ' . $paginator . '<mixed>')
                ->setBody("if (! \$request instanceof {$contract}) {\n    throw new {$exception}('The request does not define a pagination protocol.');\n}\n\nreturn \$request->paginate(\$this);")
                ->addParameter('request')->setType(Request::class);
        }

        (new ResourceGenerator($this->context))->addAccessors($class, $scope, $resources, '$this');

        return new GeneratedType(
            ArtifactKind::Connector,
            $scope->getName() . '\\' . $configuration->name,
            $configuration->name . '.php',
            $scope,
            $class,
            $model->sources[$model->definition->primarySource]->entry->node,
            methodOverrides: $overrides,
        );
    }
}
