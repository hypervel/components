<?php

declare(strict_types=1);

namespace Hypervel\Ai\AgentUserInteraction;

use Hypervel\Ai\Approvals\Decision;
use Hypervel\Ai\Approvals\Decisions;
use Hypervel\Ai\Approvals\PendingApproval;
use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Files\Audio;
use Hypervel\Ai\Files\Base64Audio;
use Hypervel\Ai\Files\Base64Document;
use Hypervel\Ai\Files\Base64Image;
use Hypervel\Ai\Files\Base64Video;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Files\Image;
use Hypervel\Ai\Files\RemoteAudio;
use Hypervel\Ai\Files\RemoteDocument;
use Hypervel\Ai\Files\RemoteImage;
use Hypervel\Ai\Files\RemoteVideo;
use Hypervel\Ai\Files\Video;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\ToolResultMessage;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Models\ConversationMessage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\Data\ToolResult;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function base64_encode;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function json_decode;
use function json_encode;
use function method_exists;
use function strtolower;

/**
 * The Agent User Interaction (AG-UI) protocol's input side.
 *
 * See: https://docs.ag-ui.com/concepts/messages
 */
class AgentUserInteraction
{
    /**
     * Create a chat instance from a RunAgentInput request or its array representation.
     *
     * @param array<string, mixed>|Request $input
     */
    public static function chat(Request|array $input): Chat
    {
        return new Chat($input instanceof Request ? $input->all() : $input);
    }

    /**
     * Create messages from a list of AG-UI messages.
     *
     * @param iterable<int, mixed> $messages
     * @return list<Message>
     */
    public static function fromMessages(iterable $messages): array
    {
        $result = [];
        $calls = [];
        $toolResults = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }

            $role = $message['role'] ?? null;

            // Tool results are buffered so parallel calls settle within a single tool result message...
            if ($role === 'tool') {
                if (($toolResult = static::toolResultFrom($message, $calls)) !== null) {
                    $toolResults[] = $toolResult;
                }

                continue;
            }

            $result = static::flushToolResults($result, $toolResults);
            $toolResults = [];

            // System and developer messages are skipped since agent instructions are not client supplied...
            if (! in_array($role, ['user', 'assistant'], true)) {
                continue;
            }

            $result[] = $converted = static::fromMessage($message);

            if ($converted instanceof AssistantMessage) {
                foreach ($converted->toolCalls as $call) {
                    $calls[$call->id] = $call;
                }
            }
        }

        return static::flushToolResults($result, $toolResults);
    }

    /**
     * Create a message from a single AG-UI message.
     *
     * @param array<string, mixed> $message
     */
    public static function fromMessage(array $message): Message
    {
        $content = $message['content'] ?? null;

        return match ($message['role'] ?? null) {
            'user' => new UserMessage(static::textFrom($content), static::attachmentsFrom($content)),
            'assistant' => new AssistantMessage(static::textFrom($content), static::toolCallsFrom($message)),
            'tool' => new ToolResultMessage(new Collection(array_filter([static::toolResultFrom($message)]))),
            default => throw new InvalidArgumentException('Invalid message role.'),
        };
    }

    /**
     * Create approval decisions from a RunAgentInput's resume entries.
     *
     * @param iterable<int, mixed> $resume
     */
    public static function decisionsFrom(iterable $resume): ?Decisions
    {
        $decisions = [];

        // Malformed entries are skipped, and repeated interrupt IDs collapse so a replayed resume is idempotent...
        foreach ($resume as $entry) {
            if (! is_array($entry) || ! is_string($id = $entry['interruptId'] ?? null) || blank($id)) {
                continue;
            }

            $status = $entry['status'] ?? null;

            if ($status === 'cancelled') {
                $decisions[$id] = Decision::reject();

                continue;
            }

            if ($status !== 'resolved' || ! is_array($payload = $entry['payload'] ?? null)) {
                continue;
            }

            if (array_keys($payload) === ['approved'] && is_bool($payload['approved'])) {
                $decisions[$id] = $payload['approved'];
            } else {
                $decisions[$id] = Decision::submit($payload);
            }
        }

        return $decisions === [] ? null : Decisions::from($decisions);
    }

    /**
     * Convert messages or conversation message models into state for hydrating an AG-UI client.
     *
     * @param iterable<int, ConversationMessage|Message> $messages
     * @return array{messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>}
     */
    public static function toClientState(iterable $messages): array
    {
        $messages = [...$messages];

        return [
            'messages' => static::uiMessagesFrom($messages),
            'interrupts' => static::toInterrupts($messages),
        ];
    }

    /**
     * Convert conversation history into AG-UI messages.
     *
     * @param iterable<int, ConversationMessage|Message> $messages
     * @return list<array<string, mixed>>
     */
    protected static function uiMessagesFrom(iterable $messages): array
    {
        $result = [];

        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    $result[] = static::toolMessageFrom($toolResult->toArray());
                }

                continue;
            }

            $role = $message instanceof Message ? $message->role->value : $message->role;

            if (! in_array($role, ['user', 'assistant'], true)) {
                continue;
            }

            $id = $message instanceof ConversationMessage ? $message->id : (string) Str::ulid();

            if ($role === 'user') {
                $result[] = ['id' => $id, 'role' => 'user', 'content' => static::hydratedContent($message)];

                continue;
            }

            $toolCalls = static::hydratedToolCalls($message);
            $ownResults = $message instanceof ConversationMessage ? $message->tool_results : [];

            if (filled($message->content) || $toolCalls !== []) {
                $result[] = [
                    'id' => $id,
                    'role' => 'assistant',
                    ...(filled($message->content) ? ['content' => $message->content] : []),
                    ...($toolCalls !== [] ? ['toolCalls' => $toolCalls] : []),
                ];
            }

            foreach ($ownResults as $toolResult) {
                $result[] = static::toolMessageFrom($toolResult, $id);
            }
        }

        return $result;
    }

    /**
     * Get the open interrupts held by stored conversation messages.
     *
     * @param iterable<int, ConversationMessage|Message> $messages
     * @return list<array<string, mixed>>
     */
    public static function toInterrupts(iterable $messages): array
    {
        $interrupts = [];

        foreach ($messages as $message) {
            if (! $message instanceof ConversationMessage || ! $message->canResumeApprovals()) {
                continue;
            }

            foreach ($message->tool_calls ?? [] as $call) {
                if (! is_array($call) || ! isset($call['id']) || ! PendingApproval::isPending($call)) {
                    continue;
                }

                $interrupts[] = static::interrupt(
                    (string) $call['id'],
                    is_string($call['approval_reason']) ? $call['approval_reason'] : null,
                    is_string($call['name'] ?? null) ? $call['name'] : null,
                    is_array($call['arguments'] ?? null) ? $call['arguments'] : [],
                    is_array($call['approval_input_schema'] ?? null) ? $call['approval_input_schema'] : null,
                    is_array($call['approval_data'] ?? null) ? $call['approval_data'] : null,
                );
            }
        }

        return $interrupts;
    }

    /**
     * Get the interrupt that represents a pending tool approval, or the values a paused tool waits on.
     *
     * @param array<string, mixed> $arguments
     * @param null|array<string, mixed> $inputSchema
     * @param null|array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function interrupt(string $id, ?string $reason = null, ?string $tool = null, array $arguments = [], ?array $inputSchema = null, ?array $data = null): array
    {
        return [
            'id' => $id,
            'reason' => $inputSchema === null ? 'tool_call' : 'input_required',
            ...(filled($reason) ? ['message' => $reason] : []),
            'toolCallId' => $id,
            'metadata' => [
                'kind' => $inputSchema === null ? 'approval' : 'input',
                'toolName' => (string) $tool,
                'input' => (object) $arguments,
                ...($data === null ? [] : ['data' => $data]),
            ],
            'responseSchema' => $inputSchema ?? [
                'type' => 'object',
                'properties' => ['approved' => ['type' => 'boolean']],
                'required' => ['approved'],
            ],
        ];
    }

    /**
     * Get the AG-UI tool message that represents a stored tool result.
     *
     * @param array<string, mixed> $toolResult
     * @return array<string, mixed>
     */
    protected static function toolMessageFrom(array $toolResult, ?string $messageId = null): array
    {
        $denied = ($toolResult['denied'] ?? false) === true;
        $failed = ($toolResult['failed'] ?? false) === true;

        $content = match (true) {
            $denied => 'The tool call was denied.',
            is_string($toolResult['result'] ?? null) => $toolResult['result'],
            default => static::json($toolResult['result'] ?? null),
        };

        return [
            'id' => $toolResult['result_id'] ?? $messageId . '-' . $toolResult['id'],
            'role' => 'tool',
            'toolCallId' => $toolResult['id'],
            'content' => $content,
            ...($denied || $failed ? ['error' => $content] : []),
            ...($denied ? ['metadata' => ['denied' => true]] : []),
            // Unlike upstream, the data a tool returned for the client is sent to AG-UI clients too...
            ...(! $denied && isset($toolResult['data']) ? ['metadata' => ['data' => $toolResult['data']]] : []),
        ];
    }

    /**
     * Get the AG-UI content that represents a stored message's text and attachments.
     *
     * @return list<array<string, mixed>>|string
     */
    protected static function hydratedContent(Message|ConversationMessage $message): string|array
    {
        $parts = static::attachmentPartsFrom($message);

        if ($parts === []) {
            return (string) $message->content;
        }

        return [
            ...(filled($message->content) ? [['type' => 'text', 'text' => $message->content]] : []),
            ...$parts,
        ];
    }

    /**
     * Get the AG-UI content parts that represent a stored message's attachments.
     *
     * @return list<array<string, mixed>>
     */
    protected static function attachmentPartsFrom(Message|ConversationMessage $message): array
    {
        $attachments = match (true) {
            $message instanceof UserMessage => $message->attachments->whereInstanceOf(File::class),
            $message instanceof ConversationMessage => (new Collection($message->attachments ?? []))
                ->map(fn (mixed $attachment): ?File => is_array($attachment) ? File::fromArray($attachment) : null)
                ->filter(),
            default => new Collection,
        };

        return $attachments
            ->map(fn (File $file): ?array => static::contentPartFrom($file))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Get the AG-UI content part that represents the given file.
     *
     * @return null|array<string, mixed>
     */
    protected static function contentPartFrom(File $file): ?array
    {
        $mime = rescue(fn (): ?string => method_exists($file, 'declaredMimeType')
            ? $file->declaredMimeType()
            : $file->mimeType(), report: false);

        $source = rescue(fn (): ?array => match (true) {
            isset($file->url) => ['type' => 'url', 'value' => $file->url],
            isset($file->base64) => ['type' => 'data', 'value' => $file->base64],
            $file instanceof StorableFile => ['type' => 'data', 'value' => base64_encode($file->content())],
            default => null,
        }, report: false);

        if ($source === null || ($source['type'] === 'data' && blank($mime))) {
            return null;
        }

        return [
            'type' => match (true) {
                $file instanceof Image => 'image',
                $file instanceof Audio => 'audio',
                $file instanceof Video => 'video',
                default => 'document',
            },
            'source' => [...$source, ...(filled($mime) ? ['mimeType' => $mime] : [])],
            ...(filled($file->name()) ? ['metadata' => ['filename' => $file->name()]] : []),
        ];
    }

    /**
     * Get the AG-UI tool calls that represent a stored message's tool calls.
     *
     * @return list<array<string, mixed>>
     */
    protected static function hydratedToolCalls(Message|ConversationMessage $message): array
    {
        $calls = match (true) {
            $message instanceof AssistantMessage => $message->toolCalls->map(fn (ToolCall $call): array => $call->toArray())->all(),
            $message instanceof ConversationMessage => $message->tool_calls ?? [],
            default => [],
        };

        return array_values(array_map(fn (array $call): array => [
            'id' => $call['id'],
            'type' => 'function',
            'function' => [
                'name' => $call['name'],
                'arguments' => static::json((object) ($call['arguments'] ?? [])),
            ],
            ...(is_string($call['reasoning_encrypted_content'] ?? null)
                ? ['encryptedValue' => $call['reasoning_encrypted_content']]
                : []),
        ], $calls));
    }

    /**
     * Append a tool result message for the given buffered tool results.
     *
     * @param list<Message> $messages
     * @param list<ToolResult> $toolResults
     * @return list<Message>
     */
    protected static function flushToolResults(array $messages, array $toolResults): array
    {
        return $toolResults === []
            ? $messages
            : [...$messages, new ToolResultMessage(new Collection($toolResults))];
    }

    /**
     * Create a tool result from an AG-UI tool message, naming it from the tool call it settles.
     *
     * @param array<string, mixed> $message
     * @param array<string, ToolCall> $calls
     */
    protected static function toolResultFrom(array $message, array $calls = []): ?ToolResult
    {
        if (! is_string($id = $message['toolCallId'] ?? null) || blank($id)) {
            return null;
        }

        $call = $calls[$id] ?? null;

        $content = $message['content'] ?? null;
        // Clients merge a streamed result's metadata into the tool message, so its failure arrives there instead...
        $error = $message['error'] ?? $message['metadata']['error'] ?? null;
        $denied = ($message['metadata']['denied'] ?? false) === true;

        // Unlike upstream, the tool message id is not used as the result id: clients assign message ids and hydration composes them, so calls and results pair on toolCallId instead.
        return new ToolResult(
            id: $id,
            name: $call->name ?? '',
            arguments: $call->arguments ?? [],
            result: is_string($error) ? $error : $content,
            denied: $denied,
            failed: ! $denied && is_string($error),
        );
    }

    /**
     * Get the tool calls declared on an AG-UI assistant message.
     *
     * @param array<string, mixed> $message
     * @return Collection<int, ToolCall>
     */
    protected static function toolCallsFrom(array $message): Collection
    {
        return (new Collection($message['toolCalls'] ?? []))
            ->filter(fn (mixed $call): bool => is_array($call) && is_string($call['id'] ?? null) && is_string($call['function']['name'] ?? null))
            ->map(fn (array $call): ToolCall => new ToolCall(
                id: $call['id'],
                name: $call['function']['name'],
                arguments: static::arguments($call['function']['arguments'] ?? null),
                reasoningEncryptedContent: is_string($call['encryptedValue'] ?? null) ? $call['encryptedValue'] : null,
            ))
            ->values();
    }

    /**
     * Decode an AG-UI tool call's JSON encoded arguments.
     *
     * @return array<string, mixed>
     */
    protected static function arguments(mixed $arguments): array
    {
        if (is_array($arguments)) {
            return $arguments;
        }

        return is_string($arguments) ? (array) json_decode($arguments, true) : [];
    }

    /**
     * Get the text held by AG-UI message content.
     */
    protected static function textFrom(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        return (new Collection(is_array($content) ? $content : []))
            ->filter(fn (mixed $part): bool => is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null))
            ->pluck('text')
            ->implode(PHP_EOL . PHP_EOL);
    }

    /**
     * Get the attachments held by AG-UI message content.
     *
     * @return Collection<int, File>
     */
    protected static function attachmentsFrom(mixed $content): Collection
    {
        return (new Collection(is_array($content) ? $content : []))
            ->filter(fn (mixed $part): bool => is_array($part) && in_array($part['type'] ?? null, ['image', 'audio', 'video', 'document'], true))
            ->map(fn (array $part): ?File => static::fileFrom($part))
            ->filter()
            ->values();
    }

    /**
     * Create a file instance from an AG-UI multimodal content part.
     *
     * @param array<string, mixed> $part
     */
    protected static function fileFrom(array $part): ?File
    {
        $source = $part['source'] ?? [];
        $value = is_array($source) ? $source['value'] ?? null : null;
        $mime = is_array($source) ? $source['mimeType'] ?? null : null;

        // Malformed client parts are skipped rather than failing the request...
        if (! is_string($value) || blank($value) || ! (is_string($mime) || $mime === null)) {
            return null;
        }

        $mime = $mime === null ? null : strtolower($mime);
        $sourceType = $source['type'] ?? null;

        if (! in_array($sourceType, ['url', 'data'], true) || ($sourceType === 'data' && blank($mime))) {
            return null;
        }

        $remote = $sourceType === 'url';

        $file = match ($part['type']) {
            'image' => $remote ? new RemoteImage($value, $mime) : new Base64Image($value, $mime),
            'audio' => $remote ? new RemoteAudio($value, $mime) : new Base64Audio($value, $mime),
            'video' => $remote ? new RemoteVideo($value, $mime) : new Base64Video($value, $mime),
            default => $remote ? new RemoteDocument($value, $mime) : new Base64Document($value, $mime),
        };

        $filename = $part['metadata']['filename'] ?? null;

        return $file->as(is_string($filename) ? $filename : null);
    }

    /**
     * Encode the given value as JSON, substituting bytes a provider streamed as invalid UTF-8.
     */
    protected static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
