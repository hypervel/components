<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Auth\NullAuthenticator;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\Rendering\BodyRenderer;
use Hypervel\SdkGenerator\Rendering\Description;
use Hypervel\SdkGenerator\Rendering\Imports;
use Hypervel\SdkGenerator\Rendering\MethodParameters;
use Hypervel\SdkGenerator\Rendering\ParameterRenderer;
use Hypervel\SdkGenerator\Rendering\ResponseRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\PhpNamespace;

use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_push;
use function implode;
use function is_string;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;

class RequestGenerator
{
    /** @var array<string, true> */
    private array $helpers = [];

    /** @var array<string, true> */
    private array $parameterHelpers = [];

    /** @var list<GeneratedType> */
    private array $paginators = [];

    /**
     * Share generation metadata without creating a runtime request.
     */
    public function __construct(private readonly GenerationContext $context)
    {
    }

    /**
     * Emit one operation's constructor, wire methods and Saloon behavior.
     */
    public function generate(CompiledOperation $operation, string $className, string $path): GeneratedType
    {
        $position = strrpos($className, '\\');
        $scope = new PhpNamespace(substr($className, 0, $position));
        $class = $scope->addClass(substr($className, $position + 1))->setExtends(Request::class);
        $request = Imports::add($scope, Request::class);
        $method = Imports::add($scope, Method::class);
        $class->addProperty('method', new Literal($method . '::' . $operation->source->method))->setProtected()->setType(Method::class);
        $source = $operation->source->rawSource->node;
        $description = $source->get('description')->value ?? $source->get('summary')?->value;
        $description = Description::normalize(is_string($description) ? $description : null);

        if ($description !== null) {
            $class->addComment($description);
        }

        if ($operation->source->deprecated) {
            $class->addComment('@deprecated');
        }

        $values = new ValueRenderer($this->context, $scope, $class);
        $parameters = new ParameterRenderer($this->context, $scope, $values, $operation);
        $constructor = $class->addMethod('__construct')->addComment('Create the request with its wire inputs.');
        $parameters->addParameters($constructor);
        $overrides = ['resolveEndpoint', 'createDtoFromResponse'];
        $properties = ['method'];
        $body = null;

        if ($operation->body !== null) {
            $body = new BodyRenderer($this->context, $scope, $values, $operation->body);
            array_push($overrides, ...$body->render($class, $constructor));
        }

        $arguments = $constructor->getParameters();

        if ($arguments === []) {
            $class->removeMethod('__construct');
        } else {
            MethodParameters::sort($constructor);
        }

        $paginationValues = [];

        if ($operation->pagination !== null) {
            $pagination = new PaginationGenerator($this->context, $operation);
            $definition = $this->context->model->definition;
            $sourceKey = $operation->source->source;
            $requests = $definition->sourcePath($sourceKey, 'Requests/');
            $relative = str_starts_with($path, $requests) ? substr($path, strlen($requests)) : $path;
            $paginationPath = $definition->sourcePath($sourceKey, 'Pagination/' . substr($relative, 0, -4) . 'Paginator.php');
            $paginationClass = $definition->package->classForPath($paginationPath);
            $paginationValues = $pagination->decorate($class, $scope, $paginationClass);
            $this->paginators[] = $pagination->generate($className, $paginationClass, $paginationPath);
            $this->helpers += array_fill_keys($pagination->helpers(), true);
        }

        $class->addMethod('resolveEndpoint')->setReturnType('string')->addComment('Resolve the path and encoded query parameters.')
            ->setBody($parameters->endpoint($paginationValues));
        $responses = new ResponseRenderer($this->context, $scope, $class, $values, $operation);
        $type = $responses->render();
        $class->addComment('@extends ' . $request . '<' . $type->document($scope) . '>');
        $headers = implode("\n\n", array_filter([$parameters->headers(), $body?->headers() ?? ''], static fn (string $headers): bool => $headers !== ''));

        if (($accept = $responses->accept()) !== null) {
            $headers .= ($headers === '' ? '' : "\n\n") . "\$headers['Accept'] = " . ValueRenderer::literal($accept) . ';';
        }

        if ($headers !== '') {
            $class->addMethod('defaultHeaders')->setProtected()->setReturnType('array')->addComment('Define request headers for the selected representations.')
                ->addComment('@return array<string, string>')->setBody("\$headers = [];\n\n" . $headers . "\n\nreturn \$headers;");
            $overrides[] = 'defaultHeaders';
        }

        if (($cookies = $parameters->cookies()) !== '') {
            $pending = Imports::add($scope, PendingRequest::class);
            $class->addMethod('boot')->setReturnType('void')->addComment('Apply parameter cookies to this request attempt.')
                ->addComment('@param ' . $pending . '<mixed> $pendingRequest')
                ->addParameter('pendingRequest')->setType(PendingRequest::class);
            $class->getMethod('boot')->setBody($cookies);
            $overrides[] = 'boot';
        }

        if ($operation->security->requirement === AuthRequirement::Required) {
            $scope->addUse(RequiresAuth::class);
            $class->addTrait(RequiresAuth::class);
        } elseif ($operation->security->requirement === AuthRequirement::Public) {
            $scope->addUse(Authenticator::class);
            $authenticator = Imports::add($scope, NullAuthenticator::class);
            $class->addMethod('defaultAuth')->setProtected()->setReturnType('?' . Authenticator::class)
                ->addComment('Keep connector credentials off this public operation.')->setBody('return new ' . $authenticator . ';');
            $overrides[] = 'defaultAuth';
        }

        if ($operation->server !== null) {
            $class->addMethod('allowsBaseUrlOverride')->setReturnType('?bool')->addComment('Use the operation-specific server.')
                ->setBody('return true;');
            $overrides[] = 'allowsBaseUrlOverride';
        }

        if ($operation->responsePolicy?->responseClass !== null) {
            $response = Imports::add($scope, $operation->responsePolicy->responseClass);
            $scope->addUse(Response::class);
            $class->addProperty('response', new Literal($response . '::class'))->setProtected()->setType('?string')
                ->addComment('@var class-string<' . Imports::add($scope, Response::class) . '<mixed>>');
            $properties[] = 'response';
        }

        if ($operation->transport === Transport::StreamingResponse) {
            $class->addMethod('defaultOptions')->setProtected()->setReturnType('array')->addComment('Read the response incrementally.')
                ->addComment('@return array<string, mixed>')->setBody("return ['stream' => true];");
            $class->addMethod('cachingEnabled')->setReturnType('bool')->addComment('Keep live responses out of the connector cache.')
                ->setBody('return false;');
            array_push($overrides, 'defaultOptions', 'cachingEnabled');
        }

        $this->helpers += array_fill_keys([...$values->helpers(), ...$responses->helpers()], true);
        $this->parameterHelpers += array_fill_keys($parameters->helpers(), true);

        return new GeneratedType(
            ArtifactKind::Request,
            $className,
            $path,
            $scope,
            $class,
            $source,
            operationId: $operation->source->id(),
            variant: $operation->variant,
            methodOverrides: $overrides,
            propertyOverrides: $properties
        );
    }

    /**
     * Return wire helpers referenced by the generated requests.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_keys($this->helpers);
    }

    /**
     * Return parameter serializers referenced by the generated requests.
     *
     * @return list<string>
     */
    public function parameterHelpers(): array
    {
        return array_keys($this->parameterHelpers);
    }

    /**
     * Return the request-specific paginator artifacts rendered alongside requests.
     *
     * @return list<GeneratedType>
     */
    public function paginators(): array
    {
        return $this->paginators;
    }
}
