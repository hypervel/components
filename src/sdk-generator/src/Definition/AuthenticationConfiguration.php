<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

readonly class AuthenticationConfiguration
{
    /**
     * Hold authentication policies without credentials or transport state.
     *
     * @param list<array{operation: string, requirement: AuthRequirement, source: ?string}> $operations
     * @param list<array{scheme: string, name: ?string, source: ?string}> $schemes
     * @param list<array{scheme: string, flows: list<OAuthFlow>, source: ?string}> $oauthFlows
     * @param list<array{scheme: string, source: ?string}> $basicClientCredentials
     */
    public function __construct(
        public string $definition,
        public ?AuthRequirement $defaultRequirement,
        public array $operations,
        public array $schemes,
        public array $oauthFlows,
        public array $basicClientCredentials,
    ) {
    }
}
