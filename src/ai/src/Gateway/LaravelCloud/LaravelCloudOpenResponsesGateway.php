<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\LaravelCloud;

use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Files\ProviderDocument;
use Hypervel\Ai\Files\ProviderImage;
use Hypervel\Ai\Files\RemoteDocument;
use Hypervel\Ai\Files\RemoteImage;
use Hypervel\Ai\Gateway\OpenResponses\OpenResponsesGateway;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Support\Collection;
use InvalidArgumentException;
use Override;

class LaravelCloudOpenResponsesGateway extends OpenResponsesGateway
{
    use Concerns\HandlesLaravelCloudErrors;
    use Concerns\ResolvesLaravelCloudUrl;

    /**
     * Get the base URL for the gateway's Open Responses endpoint.
     */
    #[Override]
    protected function baseUrl(Provider $provider): string
    {
        return $this->gatewayUrl($provider) . '/v1/openai/v1';
    }

    /**
     * Determine if the gateway should receive full conversation history, which it always does since it does not store responses.
     */
    #[Override]
    protected function isStateless(Provider $provider): bool
    {
        return true;
    }

    /**
     * Resolve the Open Responses options, overridden by the options set for the Laravel provider itself.
     *
     * @return null|array<string, mixed>
     */
    #[Override]
    protected function resolveProviderOptions(?TextGenerationOptions $options, Provider $provider): ?array
    {
        if (! $options instanceof TextGenerationOptions) {
            return null;
        }

        return [
            ...($options->providerOptions(Lab::OpenResponses) ?? []),
            ...($options->providerOptions(Lab::LaravelCloud) ?? []),
        ];
    }

    /**
     * Map the given attachments, rejecting provider files and remote URLs.
     */
    #[Override]
    protected function mapAttachments(Collection $attachments, Provider $provider): array
    {
        $attachments->each(function (mixed $attachment): void {
            if ($attachment instanceof ProviderImage || $attachment instanceof ProviderDocument) {
                throw new InvalidArgumentException('The Laravel Cloud AI gateway does not support provider file IDs. Attach the file contents instead.');
            }

            if ($attachment instanceof RemoteImage || $attachment instanceof RemoteDocument) {
                throw new InvalidArgumentException('The Laravel Cloud AI gateway does not support remote file URLs. Attach the file contents instead.');
            }
        });

        return parent::mapAttachments($attachments, $provider);
    }

    /**
     * Map an assistant message, replaying only the state an Open Responses model produced.
     */
    #[Override]
    protected function mapAssistantMessage(AssistantMessage|Message $message, array &$input, Provider $provider): void
    {
        if ($message instanceof AssistantMessage
            && filled($message->replayBlocks)
            && ! LaravelCloudGateway::hasOnlyOpenResponsesItems($message->replayBlocks)) {
            $message = new AssistantMessage($message->content, $message->toolCalls);
        }

        parent::mapAssistantMessage($message, $input, $provider);
    }
}
