<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Nette\PhpGenerator\Helpers as PhpHelpers;

use function array_change_key_case;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_values;
use function implode;
use function ksort;
use function serialize;
use function strtolower;

class Authentication
{
    private ?AuthRequirement $defaultRequirement = null;

    /** @var list<array{operation: string, requirement: AuthRequirement, source: ?string}> */
    private array $operations = [];

    /** @var list<array{scheme: string, name: ?string, source: ?string}> */
    private array $schemes = [];

    /** @var list<array{scheme: string, flows: list<OAuthFlow>, source: ?string}> */
    private array $oauthFlows = [];

    /** @var list<array{scheme: string, source: ?string}> */
    private array $basicClientCredentials = [];

    /**
     * Replace the root authentication requirement, retaining operation overrides.
     */
    public function defaultRequirement(AuthRequirement $requirement): static
    {
        $this->defaultRequirement = $requirement;

        return $this;
    }

    /**
     * Set an exact operation's authentication requirement.
     */
    public function operation(string $operation, AuthRequirement $requirement, ?string $source = null): static
    {
        $this->operations[] = ['operation' => $operation, 'requirement' => $requirement, 'source' => $source];

        return $this;
    }

    /**
     * Include a declared scheme's helpers, optionally choosing their PHP name.
     */
    public function scheme(string $scheme, ?string $name = null, ?string $source = null): static
    {
        $this->schemes[] = ['scheme' => $scheme, 'name' => $name, 'source' => $source];

        return $this;
    }

    /**
     * Select supported acquisition flows, using an empty list to omit helpers.
     *
     * @param list<OAuthFlow> $flows
     */
    public function oauth(string $scheme, array $flows, ?string $source = null): static
    {
        $this->oauthFlows[] = ['scheme' => $scheme, 'flows' => $flows, 'source' => $source];

        return $this;
    }

    /**
     * Send a scheme's client credentials through HTTP Basic authentication.
     */
    public function clientCredentialsBasicAuth(string $scheme, ?string $source = null): static
    {
        $this->basicClientCredentials[] = ['scheme' => $scheme, 'source' => $source];

        return $this;
    }

    /**
     * Validate policy registrations before loading security declarations.
     *
     * @param array<string, SourceConfiguration> $sources
     */
    public function freeze(string $definition, array $sources): AuthenticationConfiguration
    {
        foreach ([
            'operation' => $this->operations,
            'scheme' => $this->schemes,
            'OAuth flow' => $this->oauthFlows,
            'client-credentials authentication' => $this->basicClientCredentials,
        ] as $kind => $rules) {
            $registered = [];

            foreach ($rules as $rule) {
                $source = $rule['source'];
                $name = $rule['operation'] ?? $rule['scheme'];

                if ($source !== null && ! array_key_exists($source, $sources)) {
                    throw new InvalidDefinitionException("Authentication source [{$source}] in [{$definition}] is not configured. Available sources: " . implode(', ', array_keys($sources)) . '.');
                }

                $key = serialize([$name, $source]);

                if (isset($registered[$key])) {
                    throw new InvalidDefinitionException("Duplicate {$kind} authentication rule for [{$name}] in [{$definition}].");
                }

                $registered[$key] = true;
            }
        }

        $keywords = array_change_key_case(PhpHelpers::Keywords);

        foreach ($this->schemes as $rule) {
            $name = $rule['name'];

            if ($name !== null && (! PhpHelpers::isIdentifier($name) || isset($keywords[strtolower($name)]))) {
                throw new InvalidDefinitionException("Invalid authentication helper PHP name [{$name}] in [{$definition}].");
            }
        }

        $oauthFlows = [];

        foreach ($this->oauthFlows as $rule) {
            if (! array_is_list($rule['flows'])) {
                throw new InvalidDefinitionException("OAuth flows for [{$rule['scheme']}] in [{$definition}] must be a list.");
            }

            $flows = [];

            foreach ($rule['flows'] as $flow) {
                if (! $flow instanceof OAuthFlow) {
                    throw new InvalidDefinitionException("OAuth flows for [{$rule['scheme']}] in [{$definition}] must use OAuthFlow cases.");
                }

                $flows[$flow->value] = $flow;
            }

            ksort($flows, SORT_STRING);
            $rule['flows'] = array_values($flows);
            $oauthFlows[] = $rule;
        }

        return new AuthenticationConfiguration(
            $definition,
            $this->defaultRequirement,
            $this->operations,
            $this->schemes,
            $oauthFlows,
            $this->basicClientCredentials,
        );
    }
}
