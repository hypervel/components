<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\ParameterConfiguration;
use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledParameter;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Parameter;
use Hypervel\SdkGenerator\OpenApi\Model\Server;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\RequestBodyNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecurityNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ServerNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

use function array_filter;
use function array_values;
use function in_array;
use function is_string;
use function spl_object_id;

class OperationCompiler
{
    /**
     * Combine source-owned normalization with generation-wide policy selectors.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly ParameterNormalizer $parameters,
        private readonly ParameterCompiler $parameterValues,
        private readonly ParameterSelector $parameterPolicies,
        private readonly RequestBodyNormalizer $bodies,
        private readonly RequestBodyCompiler $requestBodies,
        private readonly ResponseCompiler $responses,
        private readonly ServerNormalizer $servers,
        private readonly SecurityNormalizer $security,
        private readonly RequestMediaSelector $requestMedia,
        private readonly ResponseSelector $responsePolicies,
        private readonly VariantSelector $variants,
        private readonly TransportSelector $transports,
        private readonly AuthenticationSelector $authentication,
        private readonly PaginationSelector $pagination,
        private readonly PaginationCompiler $paginators,
    ) {
    }

    /**
     * Compile the ordinary operation and its overlays while retaining shared source values.
     *
     * @return non-empty-list<CompiledOperation>
     */
    public function compile(OperationMetadata $operation, Server $primaryServer, ?AuthRequirement $defaultAuth = null): array
    {
        if ($operation->additional) {
            throw new InvalidOpenApiException('Selected OpenAPI 3.2 additionalOperations entries are not supported.', $operation->occurrence->node->location);
        }

        $transport = $this->transports->select($operation);
        $variants = $this->variants->select($operation);
        $parameters = $this->parameters->forOperation($operation, $this->references);
        $body = $this->bodies->forOperation($operation, $this->references, $parameters);
        $wireParameters = array_values(array_filter($parameters, static fn (Parameter $parameter): bool => ! in_array($parameter->location, ['body', 'formData'], true)));
        $parameterPolicy = $this->parameterPolicies->select($operation);
        $compiledParameters = [];
        [$values, $fixedParameters] = $this->compileParameters($operation, $parameterPolicy, $wireParameters, $compiledParameters);
        $media = $this->requestMedia->select($operation, $body->content ?? []);
        $request = $this->requestBodies->compile($operation, $body, $media === null ? [] : [$media]);
        $selectedPolicy = $this->responsePolicies->select($operation);
        $policy = $this->transports->responsePolicy($operation, $transport, $selectedPolicy);
        $responses = $this->responses->compile($operation, $policy);
        $security = $this->security->forOperation($operation, $defaultAuth, $this->authentication->operationRequirement($operation));
        $server = $this->servers->forOperation($operation, $primaryServer);
        $compiled = [new CompiledOperation(
            $operation,
            null,
            $values,
            $fixedParameters,
            $request,
            $responses,
            $policy,
            $security,
            $server,
            $this->transports->resolve($operation, $transport, $policy, $responses),
        )];

        foreach ($variants as $variant) {
            $variantTransport = $this->transports->select($operation, $variant->transport);
            [$variantValues, $variantFixed] = $variant->parameters === null
                ? [$values, $fixedParameters]
                : $this->compileParameters($operation, $variant->parameters, $wireParameters, $compiledParameters);

            $variantPolicy = $variant->response ?? $selectedPolicy;

            if ($variant->accept !== []) {
                $variantPolicy = ($variantPolicy ?? new ResponseConfiguration)->withMedia($variant->accept);
            }

            $variantPolicy = $this->transports->responsePolicy($operation, $variantTransport, $variantPolicy);
            $variantResponses = $variantPolicy === $policy ? $responses : $this->responses->compile($operation, $variantPolicy);
            $variantRequest = $variant->requestMedia === [] ? $request : $this->requestBodies->compile($operation, $body, $variant->requestMedia);
            $compiled[] = new CompiledOperation(
                $operation,
                $variant->name,
                $variantValues,
                $variantFixed,
                $variantRequest,
                $variantResponses,
                $variantPolicy,
                $security,
                $server,
                $this->transports->resolve($operation, $variantTransport, $variantPolicy, $variantResponses),
                $variant->paginate,
            );
        }

        $pagination = $this->pagination->select($compiled[0], $this->paginators);

        if ($pagination !== null) {
            $compiled[0] = $compiled[0]->withPagination($pagination);

            foreach ($compiled as $index => $variant) {
                if ($index === 0 || ! $variant->inheritPagination) {
                    continue;
                }

                $inherited = $this->paginators->probe($variant, $pagination->configuration);

                if (is_string($inherited)) {
                    throw new InvalidDefinitionException("Pagination for variant [{$variant->variant}] of [{$operation->id()}] at [{$operation->rawSource->node->location}] is incompatible: {$inherited} Use withoutPagination() when the variant does not paginate.");
                }

                $this->paginators->validate($variant, $inherited);
                $compiled[$index] = $variant->withPagination($inherited);
            }
        }

        return $compiled;
    }

    /**
     * Reuse unchanged value compilation across one operation's parameter policies.
     *
     * @param list<Parameter> $parameters
     * @param array<int, CompiledParameter> $compiled
     * @return array{list<CompiledParameter>, list<array{parameter: CompiledParameter, value: SourceNode}>}
     */
    private function compileParameters(OperationMetadata $operation, ?ParameterConfiguration $mapping, array $parameters, array &$compiled): array
    {
        [$parameters, $literals] = $this->parameterPolicies->apply($operation, $mapping, $parameters);
        $values = [];
        $fixed = [];

        foreach ($parameters as $index => $parameter) {
            $value = $compiled[spl_object_id($parameter)] ??= $this->parameterValues->compile($parameter);
            $values[] = $value;

            if (isset($literals[$index])) {
                $this->parameterValues->validateFixed($value, $literals[$index]);
                $fixed[] = ['parameter' => $value, 'value' => $literals[$index]];
            }
        }

        return [$values, $fixed];
    }
}
