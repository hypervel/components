<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\AuthenticationConfiguration;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\OAuthFlow;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\Concerns\SelectsQualifiedRules;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\SecurityScheme;

use function array_filter;
use function array_keys;
use function array_values;
use function in_array;

class AuthenticationSelector
{
    use SelectsQualifiedRules;

    /**
     * Track exact authentication policies for one generation run.
     */
    public function __construct(private readonly AuthenticationConfiguration $configuration)
    {
    }

    /**
     * Select an operation override without replacing root-inheritance behavior.
     */
    public function operationRequirement(OperationMetadata $operation): ?AuthRequirement
    {
        return $this->selectRule('operation', $this->configuration->operations, $operation->id(), $operation->source)['requirement'] ?? null;
    }

    /**
     * Select a scheme helper name, retaining the naming default when unset.
     */
    public function schemeName(SecurityScheme $scheme, string $source): ?string
    {
        return $this->selectRule('scheme', $this->configuration->schemes, $scheme->name, $source)['name'] ?? null;
    }

    /**
     * Select declared acquisition flows supported by Saloon's existing traits.
     *
     * @return list<OAuthFlow>
     */
    public function flows(SecurityScheme $scheme, string $source): array
    {
        $rule = $this->selectRule('OAuth flow', $this->configuration->oauthFlows, $scheme->name, $source);

        if ($rule === null) {
            return array_values(array_filter(
                OAuthFlow::cases(),
                static fn (OAuthFlow $flow): bool => isset($scheme->flows[$flow->value]),
            ));
        }

        if ($scheme->type !== 'oauth2') {
            throw new InvalidDefinitionException("OAuth policy for [{$scheme->name}] in [{$this->configuration->definition}] targets a [{$scheme->type}] security scheme.");
        }

        foreach ($rule['flows'] as $flow) {
            if (! isset($scheme->flows[$flow->value])) {
                throw InvalidDefinitionException::withSuggestions(
                    "OAuth flow [{$flow->value}] for [{$scheme->name}] in [{$this->configuration->definition}] is not declared at [{$scheme->declaration->node->location}].",
                    $flow->value,
                    array_keys($scheme->flows),
                );
            }
        }

        return $rule['flows'];
    }

    /**
     * Choose Basic authentication only for a generated client-credentials flow.
     *
     * @param list<OAuthFlow> $flows
     */
    public function usesBasicClientCredentials(SecurityScheme $scheme, string $source, array $flows): bool
    {
        $rule = $this->selectRule('client-credentials authentication', $this->configuration->basicClientCredentials, $scheme->name, $source);

        if ($rule === null) {
            return false;
        }

        if (! in_array(OAuthFlow::ClientCredentials, $flows, true)) {
            throw new InvalidDefinitionException("Client-credentials Basic authentication for [{$scheme->name}] in [{$this->configuration->definition}] requires a selected, declared client-credentials flow.");
        }

        return true;
    }

    /**
     * Reject stale policies after selected security and explicit helpers are visited.
     */
    public function validate(): void
    {
        foreach ([
            'operation' => $this->configuration->operations,
            'scheme' => $this->configuration->schemes,
            'OAuth flow' => $this->configuration->oauthFlows,
            'client-credentials authentication' => $this->configuration->basicClientCredentials,
        ] as $kind => $rules) {
            foreach ($rules as $index => $rule) {
                if (isset($this->matched[$kind][$index])) {
                    continue;
                }

                $name = $rule['operation'] ?? $rule['scheme'];
                $qualification = $rule['source'] === null ? '' : " for source [{$rule['source']}]";

                throw InvalidDefinitionException::withSuggestions(
                    "Authentication {$kind} rule [{$name}]{$qualification} in [{$this->configuration->definition}] matches no eligible target.",
                    $name,
                    $this->availableNames($kind),
                );
            }
        }
    }
}
