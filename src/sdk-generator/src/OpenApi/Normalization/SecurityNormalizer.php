<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\SecurityRequirements;
use Hypervel\SdkGenerator\OpenApi\Model\SecurityScheme;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function ksort;

class SecurityNormalizer
{
    private readonly SourceTarget $entry;

    private ?SecurityRequirements $rootRequirements = null;

    /** @var array<array-key, SecurityScheme> */
    private array $schemes = [];

    /**
     * Own consumed security models for one configured source and generation.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SecuritySchemeNormalizer $normalizer,
    ) {
        $this->entry = $references->entry();
    }

    /**
     * Apply root inheritance before explicit operation and definition policies.
     */
    public function forOperation(
        OperationMetadata $operation,
        ?AuthRequirement $defaultRequirement = null,
        ?AuthRequirement $operationRequirement = null,
    ): SecurityRequirements {
        $source = $operation->rawSource->get('security');

        if ($source !== null) {
            $requirements = $this->requirements($source);
            $requirement = $operationRequirement ?? $requirements->requirement;
        } else {
            $requirements = $this->rootRequirements ??= $this->requirements($this->entry->get('security'));
            $requirement = $operationRequirement ?? $defaultRequirement ?? $requirements->requirement;
        }

        return $requirement === $requirements->requirement
            ? $requirements
            : new SecurityRequirements($requirements->alternatives, $requirement, $requirements->rawSource);
    }

    /**
     * Resolve an implicit scheme name from the entry document, including for split operations.
     */
    public function scheme(string $name, ?SourcePointer $location = null): SecurityScheme
    {
        if (($scheme = $this->findScheme($name)) !== null) {
            return $scheme;
        }

        $reason = $this->references->version($this->entry) === OpenApiVersion::OpenApi32
            ? "Security scheme [{$name}] is not declared in the entry document; OpenAPI 3.2 URI-keyed security requirements are not supported."
            : "Security scheme [{$name}] is not declared in the entry document.";

        throw new InvalidOpenApiException($reason, $location ?? $this->entry->node->location);
    }

    /**
     * Find an explicit helper target without treating an absent declaration as a source error.
     */
    public function findScheme(string $name): ?SecurityScheme
    {
        if (isset($this->schemes[$name])) {
            return $this->schemes[$name];
        }

        if ($this->references->version($this->entry) === OpenApiVersion::Swagger20) {
            $container = $this->entry->get('securityDefinitions');
        } else {
            $components = $this->entry->get('components');

            if ($components !== null && $components->node->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('Components must be an object.', $components->node->location);
            }

            $container = $components?->get('securitySchemes');
        }

        if ($container !== null && $container->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Security schemes must be an object.', $container->node->location);
        }

        $target = $container?->get($name);

        if ($target === null) {
            return null;
        }

        return $this->schemes[$name] = $this->normalizer->normalize($name, $target, $this->references);
    }

    /**
     * Return only declarations consumed by selected security and helper policies.
     *
     * @return array<array-key, SecurityScheme>
     */
    public function schemes(): array
    {
        $schemes = $this->schemes;
        ksort($schemes, SORT_STRING);

        return $schemes;
    }

    /**
     * Preserve security alternatives without choosing an authentication method.
     */
    private function requirements(?SourceTarget $source): SecurityRequirements
    {
        if ($source === null) {
            return new SecurityRequirements([], AuthRequirement::Public, null);
        }

        if ($source->node->kind !== SourceKind::Array) {
            throw new InvalidOpenApiException('Security requirements must be an array.', $source->node->location);
        }

        $alternatives = [];
        $optional = false;

        foreach ($source->node->items() as $alternative) {
            if ($alternative->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('A security requirement must be an object.', $alternative->location);
            }

            $requirements = [];

            foreach ($alternative->members() as $name => $scopes) {
                $this->scheme((string) $name, $scopes->location);

                if ($scopes->kind !== SourceKind::Array) {
                    throw new InvalidOpenApiException('Security scopes or roles must be an array of strings.', $scopes->location);
                }

                $values = [];

                foreach ($scopes->items() as $scope) {
                    if ($scope->kind !== SourceKind::String) {
                        throw new InvalidOpenApiException('A required scope or role must be a string.', $scope->location);
                    }

                    $values[] = $scope->string();
                }

                $requirements[$name] = $values;
            }

            ksort($requirements, SORT_STRING);
            $alternatives[] = $requirements;
            $optional = $optional || $requirements === [];
        }

        $requirement = $alternatives === [] ? AuthRequirement::Public : ($optional ? AuthRequirement::Optional : AuthRequirement::Required);

        return new SecurityRequirements($alternatives, $requirement, $source);
    }
}
