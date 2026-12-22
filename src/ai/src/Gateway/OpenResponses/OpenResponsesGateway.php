<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenResponses;

use Generator;
use Hypervel\Ai\Contracts\Gateway\StepTextGateway;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Exceptions\ProviderResponseException;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Files\ProviderDocument;
use Hypervel\Ai\Files\ProviderImage;
use Hypervel\Ai\Gateway\Concerns\HandlesFailoverErrors;
use Hypervel\Ai\Gateway\Concerns\ParsesServerSentEvents;
use Hypervel\Ai\Gateway\OpenAi\Concerns as OpenAi;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Streaming\Events\ReasoningDelta;
use Hypervel\Ai\Streaming\Events\StreamEvent;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Collection;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

use function array_filter;
use function array_map;
use function array_values;
use function filter_var;
use function is_array;
use function sprintf;
use function str_contains;

class OpenResponsesGateway implements StepTextGateway
{
    use Concerns\CreatesOpenResponsesClient;
    use HandlesFailoverErrors;
    use OpenAi\BuildsTextRequests;
    use OpenAi\HandlesTextGeneration {
        processTextStream as protected processOpenAiTextStream;
    }
    use OpenAi\HandlesTextSteps;
    use OpenAi\MapsAttachments {
        mapAttachments as protected mapOpenAiAttachments;
    }
    use OpenAi\MapsMessages {
        mapMessagesToInput as protected mapOpenAiMessagesToInput;
    }
    use OpenAi\MapsTools;
    use OpenAi\ParsesTextResponses {
        extractFinishReason as parseFinishReason;
    }
    use ParsesServerSentEvents {
        parseServerSentEvents as protected parseRawServerSentEvents;
    }

    /**
     * Create the Open Responses gateway.
     */
    public function __construct(protected Dispatcher $events)
    {
    }

    /**
     * Determine if the server should receive full conversation history, which is the default unless store is enabled.
     */
    protected function isStateless(Provider $provider): bool
    {
        return filter_var(
            $provider->additionalConfiguration()['store'] ?? false,
            FILTER_VALIDATE_BOOL,
            FILTER_NULL_ON_FAILURE,
        ) !== true;
    }

    /**
     * Resolve the explicit store flag to include on the request body.
     */
    protected function storeRequestValue(Provider $provider): ?bool
    {
        return ! $this->isStateless($provider);
    }

    /**
     * Determine if the model supports encrypted reasoning content.
     */
    protected function isReasoningModel(string $model): bool
    {
        return false;
    }

    /**
     * Resolve the provider options the agent and prompt set for this provider.
     *
     * @return null|array<string, mixed>
     */
    protected function resolveProviderOptions(?TextGenerationOptions $options, Provider $provider): ?array
    {
        return $options?->providerOptions($provider->name());
    }

    /**
     * Map the given Hypervel messages to Open Responses input items with required message item types.
     *
     * @param array<int, Message> $messages
     * @return list<array<string, mixed>>
     */
    protected function mapMessagesToInput(array $messages, ?string $instructions, Provider $provider): array
    {
        return array_map(
            fn (array $item): array => ! isset($item['type']) && isset($item['role'])
                ? ['type' => 'message', ...$item]
                : $item,
            $this->mapOpenAiMessagesToInput($messages, $instructions, $provider),
        );
    }

    /**
     * Map the given Hypervel attachments to Open Responses content parts.
     *
     * @param Collection<array-key, File|UploadedFile> $attachments
     * @return list<array<string, mixed>>
     */
    protected function mapAttachments(Collection $attachments, Provider $provider): array
    {
        foreach ($attachments as $attachment) {
            if ($attachment instanceof ProviderImage || $attachment instanceof ProviderDocument) {
                throw new InvalidArgumentException(
                    'Open Responses does not support provider-hosted file IDs [' . $attachment::class . '].'
                );
            }
        }

        return $this->mapOpenAiAttachments($attachments, $provider);
    }

    /**
     * Resolve the provider key passed to attachment provider options callbacks.
     */
    protected function attachmentProviderKey(Provider $provider): Lab|string
    {
        return Lab::tryFrom($provider->name()) ?? $provider->name();
    }

    /**
     * Extract the text of every output text part, since Open Responses servers may split a reply across several message items.
     *
     * @param array<int, array<string, mixed>> $output
     */
    protected function extractText(array $output): string
    {
        return (new Collection($output))
            ->filter(fn ($item): bool => is_array($item) && ($item['type'] ?? 'message') === 'message')
            ->flatMap(fn (array $item): array => is_array($item['content'] ?? null) ? $item['content'] : [])
            ->filter(fn ($part): bool => is_array($part) && ($part['type'] ?? 'output_text') === 'output_text')
            ->map(fn (array $part): string => (string) ($part['text'] ?? ''))
            ->implode('');
    }

    /**
     * Extract and map the finish reason, ignoring trailing extension items such as "acme:trace".
     *
     * @param array<string, mixed> $data
     */
    protected function extractFinishReason(array $data): FinishReason
    {
        $data['output'] = array_values(array_filter(
            $data['output'] ?? [],
            fn ($item): bool => ! is_array($item) || ! str_contains((string) ($item['type'] ?? ''), ':'),
        ));

        return $this->parseFinishReason($data);
    }

    /**
     * Process the Open Responses stream, using the completed response's reasoning only when no reasoning deltas were streamed.
     *
     * @return Generator<int, StreamEvent, mixed, null|StepResponse>
     */
    protected function processTextStream(string $invocationId, Provider $provider, string $model, StreamInterface $streamBody): Generator
    {
        $streamedReasoning = false;
        $stream = $this->processOpenAiTextStream($invocationId, $provider, $model, $streamBody);

        foreach ($stream as $event) {
            $streamedReasoning = $streamedReasoning || $event instanceof ReasoningDelta;

            yield $event;
        }

        $response = $stream->getReturn();

        if ($response instanceof StepResponse && ! $streamedReasoning) {
            $response->reasoning = $this->extractReasoning($response->replayBlocks);
        }

        return $response;
    }

    /**
     * Parse the stream, normalizing Open Responses events to the shapes the OpenAI stream handling expects.
     */
    protected function parseServerSentEvents(StreamInterface $streamBody): Generator
    {
        foreach ($this->parseRawServerSentEvents($streamBody) as $data) {
            $type = $data['type'] ?? '';

            if ($type === 'response.reasoning.delta') {
                $data['type'] = 'response.reasoning_text.delta';
            }

            if ($type === 'response.failed') {
                $data['response']['error'] = $this->normalizeStreamError($data);
            } elseif ($type === 'error') {
                $data['error'] = $this->normalizeStreamError($data);
            }

            yield $data;
        }
    }

    /**
     * Normalize a stream error event's error object.
     *
     * @param array<string, mixed> $data
     * @return array{code: string, message: string}
     */
    protected function normalizeStreamError(array $data): array
    {
        $error = $data['response']['error'] ?? $data['error'] ?? [];
        $code = ($error['code'] ?? null) ?: ($error['type'] ?? null) ?: ($data['code'] ?? '');
        $message = ($error['message'] ?? null) ?: ($data['message'] ?? '');

        return [
            'code' => $code === '' ? 'unknown_error' : $code,
            'message' => $message === '' ? 'Unknown error' : $message,
        ];
    }

    /**
     * Validate the Open Responses response data.
     *
     * @throws ProviderResponseException
     */
    protected function validateTextResponse(mixed $data): void
    {
        if (! is_array($data) || ! $data || isset($data['error'])) {
            $error = is_array($data) ? ($data['error'] ?? null) : null;

            $code = is_array($error)
                ? (($error['code'] ?? null) ?: ($error['type'] ?? null) ?: 'unknown')
                : 'unknown';

            $message = is_array($error)
                ? ($error['message'] ?? 'Unknown Open Responses error.')
                : 'Unknown Open Responses error.';

            throw new ProviderResponseException(
                sprintf('Open Responses Error: [%s] %s', $code, $message),
                usage: is_array($data) && isset($data['usage']) ? $this->extractUsage($data) : null,
            );
        }

        if (($data['status'] ?? '') === 'failed') {
            throw new ProviderResponseException(
                'Open Responses Error: [unknown] The response failed without an error message.',
                usage: isset($data['usage']) ? $this->extractUsage($data) : null,
            );
        }
    }
}
