<?php

declare(strict_types=1);

namespace Hypervel\Ai\Providers;

use Hypervel\Ai\Contracts\Gateway\ClassificationGateway;
use Hypervel\Ai\Contracts\Providers\ClassificationProvider;
use Hypervel\Ai\Gateway\TypeSafeGateway;
use Hypervel\Ai\Providers\Concerns\Classifies;
use Hypervel\Ai\Providers\Concerns\HasClassificationGateway;
use Hypervel\Contracts\Events\Dispatcher;
use SensitiveParameter;

class TypeSafeProvider extends Provider implements ClassificationProvider
{
    use Classifies;
    use HasClassificationGateway;

    /**
     * Create a TypeSafe provider instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        #[SensitiveParameter]
        protected array $config,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Get the name of the default classification model.
     */
    public function defaultClassificationModel(): string
    {
        return $this->config['models']['classification']['default'] ?? 'jev-latest';
    }

    /**
     * Determine if the provider can classify attachments alongside the state.
     */
    public function supportsClassificationAttachments(): bool
    {
        return true;
    }

    /**
     * Get the provider's classification gateway.
     */
    public function classificationGateway(): ClassificationGateway
    {
        return $this->classificationGateway ??= new TypeSafeGateway;
    }
}
