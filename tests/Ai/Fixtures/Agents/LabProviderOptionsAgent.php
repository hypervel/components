<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Agents;

use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\HasProviderOptions;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Promptable;

class LabProviderOptionsAgent implements Agent, HasProviderOptions
{
    use Promptable;

    /**
     * Create an agent with provider-specific options.
     *
     * @param array<string, array<string, mixed>> $options the options keyed by provider name
     */
    public function __construct(public array $options = [])
    {
    }

    /**
     * Get the agent instructions.
     */
    public function instructions(): string
    {
        return 'You are a helpful assistant.';
    }

    /**
     * Get the options for the requested provider.
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $this->options[$provider instanceof Lab ? $provider->value : $provider] ?? [];
    }
}
