<?php

declare(strict_types=1);

namespace Hypervel\Ai\Vercel;

use Hypervel\Ai\Approvals\PendingApproval;
use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Files\Base64Audio;
use Hypervel\Ai\Files\Base64Document;
use Hypervel\Ai\Files\Base64Image;
use Hypervel\Ai\Files\Base64Video;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Files\RemoteAudio;
use Hypervel\Ai\Files\RemoteDocument;
use Hypervel\Ai\Files\RemoteImage;
use Hypervel\Ai\Files\RemoteVideo;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\ToolResultMessage;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Models\ConversationMessage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\Data\ToolResult;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;

use function array_is_list;
use function array_values;
use function base64_encode;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_iterable;
use function is_string;
use function method_exists;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strstr;
use function strtolower;
use function substr;

class Vercel
{
    /**
     * Create a chat instance from a useChat request or its UI message list.
     *
     * @param iterable<int, array<string, mixed>>|Request $input
     */
    public static function chat(Request|iterable $input): Chat
    {
        $messages = $input instanceof Request ? $input->input('messages', []) : $input;

        return new Chat(is_iterable($messages) ? array_values([...$messages]) : []);
    }

    /**
     * Convert messages or conversation message models into UI message arrays for hydrating useChat.
     *
     * @param iterable<int, ConversationMessage|Message> $messages
     * @return list<array<string, mixed>>
     */
    public static function toUiMessages(iterable $messages): array
    {
        $result = [];

        $partRefs = [];

        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $toolResult) {
                    self::applyUiToolResult($result, $partRefs, $toolResult->toArray());
                }

                continue;
            }

            $role = $message instanceof Message ? $message->role->value : $message->role;

            if (! in_array($role, ['user', 'assistant'], true)) {
                continue;
            }

            $parts = static::uiPartsFrom($message);

            foreach ($parts as $index => $part) {
                if (isset($part['toolCallId'])) {
                    $partRefs[$part['toolCallId']] = [count($result), $index];
                }
            }

            $result[] = [
                'id' => $message instanceof ConversationMessage ? $message->id : (string) Str::ulid(),
                'role' => $role,
                'parts' => $parts,
            ];

            if ($message instanceof ConversationMessage) {
                foreach ($message->tool_results ?? [] as $toolResult) {
                    self::applyUiToolResult($result, $partRefs, $toolResult);
                }
            }
        }

        return $result;
    }

    /**
     * Create the UI message parts for a single message.
     *
     * @return list<array<string, mixed>>
     */
    protected static function uiPartsFrom(Message|ConversationMessage $message): array
    {
        $parts = [];
        $provider = $message instanceof ConversationMessage ? (string) (($message->meta ?? [])['provider'] ?? '') : '';

        foreach ($message instanceof ConversationMessage ? $message->steps ?? [] : [] as $step) {
            if (filled($step['reasoning'] ?? null)) {
                $parts[] = ['type' => 'reasoning', 'text' => $step['reasoning']];
            }

            foreach ($step['provider_tool_calls'] ?? [] as $call) {
                $parts[] = [
                    'type' => 'custom',
                    'kind' => $provider . '.' . $call['type'],
                    'providerMetadata' => [$provider => ['itemId' => $call['id'], 'status' => 'completed', 'data' => $call['data']]],
                ];
            }
        }

        if (filled($message->content)) {
            $parts[] = ['type' => 'text', 'text' => $message->content];
        }

        foreach (static::attachmentsFrom($message) as $attachment) {
            if ($part = static::uiFilePartFrom($attachment)) {
                $parts[] = $part;
            }
        }

        foreach (static::toolCallArraysFrom($message) as $toolCall) {
            $isPending = PendingApproval::isPending($toolCall)
                && (! $message instanceof ConversationMessage || $message->canResumeApprovals());
            $descriptor = Arr::whereNotNull([
                'inputSchema' => $toolCall['approval_input_schema'] ?? null,
                'data' => $toolCall['approval_data'] ?? null,
            ]);

            $parts[] = [
                'type' => 'tool-' . $toolCall['name'],
                'toolCallId' => $toolCall['id'],
                'state' => $isPending ? 'approval-requested' : 'input-available',
                'input' => array_is_list($toolCall['arguments']) ? (object) $toolCall['arguments'] : $toolCall['arguments'],
                ...($isPending
                    ? ['approval' => [
                        'id' => $toolCall['id'],
                        ...($toolCall['approval_reason'] !== null ? ['requestReason' => $toolCall['approval_reason']] : []),
                        ...($descriptor === [] ? [] : ['descriptor' => $descriptor]),
                    ]]
                    : []),
            ];
        }

        return $parts;
    }

    /**
     * Settle a hydrated tool part with its outcome, adding the data its tool returned for the client.
     *
     * @param list<array<string, mixed>> $result
     * @param array<string, array{int, int}> $partRefs
     * @param array<string, mixed> $toolResult
     */
    private static function applyUiToolResult(array &$result, array $partRefs, array $toolResult): void
    {
        $id = $toolResult['id'];
        $denied = $toolResult['denied'] ?? false;

        if (($toolResult['failed'] ?? false) && ! $denied) {
            static::applyUiToolError($result, $partRefs, $id, $toolResult['result'] ?? null);

            return;
        }

        static::applyUiToolOutput($result, $partRefs, $id, $toolResult['result'] ?? null, $denied);

        if (! $denied && isset($toolResult['data'], $partRefs[$id])) {
            $result[$partRefs[$id][0]]['parts'][] = static::toolDataPart($id, $toolResult['data']);
        }
    }

    /**
     * Settle a hydrated tool part with its result, wherever the call was rendered.
     *
     * @param list<array<string, mixed>> $result
     * @param array<string, array{int, int}> $partRefs
     */
    protected static function applyUiToolOutput(array &$result, array $partRefs, string $id, mixed $output, bool $denied): void
    {
        if (! isset($partRefs[$id])) {
            return;
        }

        [$message, $part] = $partRefs[$id];

        $result[$message]['parts'][$part]['state'] = $denied ? 'output-denied' : 'output-available';

        unset($result[$message]['parts'][$part]['approval'], $result[$message]['parts'][$part]['output'], $result[$message]['parts'][$part]['errorText']);

        if ($denied) {
            $result[$message]['parts'][$part]['approval'] = ['id' => $id, 'approved' => false];
        } else {
            $result[$message]['parts'][$part]['output'] = $output;
        }
    }

    /**
     * Settle a hydrated tool part with its failure text.
     *
     * @param list<array<string, mixed>> $result
     * @param array<string, array{int, int}> $partRefs
     */
    protected static function applyUiToolError(array &$result, array $partRefs, string $id, mixed $error): void
    {
        if (! isset($partRefs[$id])) {
            return;
        }

        [$message, $part] = $partRefs[$id];
        $result[$message]['parts'][$part]['state'] = 'output-error';
        $result[$message]['parts'][$part]['errorText'] = is_string($error) ? $error : 'The tool call failed.';

        unset($result[$message]['parts'][$part]['approval'], $result[$message]['parts'][$part]['output']);
    }

    /**
     * Get the data part that carries what a tool returned for the client, keyed by its tool call id.
     *
     * @return array{type: string, id: string, data: mixed}
     */
    public static function toolDataPart(string $toolCallId, mixed $data): array
    {
        return ['type' => 'data-tool-output', 'id' => $toolCallId, 'data' => $data];
    }

    /**
     * Get a message's attachments as file instances.
     *
     * @return Collection<int, File>
     */
    protected static function attachmentsFrom(Message|ConversationMessage $message): Collection
    {
        return match (true) {
            $message instanceof UserMessage => $message->attachments->whereInstanceOf(File::class)->values(),
            $message instanceof ConversationMessage => (new Collection($message->attachments ?? []))
                ->map(fn (mixed $attachment): ?File => is_array($attachment) ? File::fromArray($attachment) : null)
                ->filter()
                ->values(),
            default => new Collection,
        };
    }

    /**
     * Get a message's tool calls as their array representations.
     *
     * @return iterable<int, array<string, mixed>>
     */
    protected static function toolCallArraysFrom(Message|ConversationMessage $message): iterable
    {
        return match (true) {
            $message instanceof AssistantMessage => $message->toolCalls->map(fn (ToolCall $toolCall): array => $toolCall->toArray()),
            $message instanceof ConversationMessage => $message->tool_calls ?? [],
            default => [],
        };
    }

    /**
     * Create a UI message file part from a file instance.
     *
     * @return null|array<string, mixed>
     */
    protected static function uiFilePartFrom(File $file): ?array
    {
        $mime = rescue(fn (): ?string => method_exists($file, 'declaredMimeType')
            ? $file->declaredMimeType()
            : $file->mimeType(), report: false) ?? 'application/octet-stream';

        $url = rescue(fn (): ?string => match (true) {
            isset($file->url) => $file->url,
            isset($file->base64) => 'data:' . $mime . ';base64,' . $file->base64,
            $file instanceof StorableFile => 'data:' . $mime . ';base64,' . base64_encode($file->content()),
            default => null,
        }, report: false);

        if (blank($url)) {
            return null;
        }

        return [
            'type' => 'file',
            'mediaType' => $mime,
            'url' => $url,
            ...(filled($file->name()) ? ['filename' => $file->name()] : []),
        ];
    }

    /**
     * Create messages from a list of Vercel AI SDK UI messages (a useChat request body).
     *
     * @param iterable<int, array<string, mixed>> $messages
     * @return list<Message>
     */
    public static function fromUiMessages(iterable $messages): array
    {
        $result = [];

        // Unknown roles are skipped so a client-supplied payload cannot fail the history path...
        foreach ($messages as $message) {
            if (! in_array($message['role'] ?? null, ['user', 'assistant'], true)) {
                continue;
            }

            $result[] = $converted = static::fromUiMessage($message);

            if ($converted instanceof AssistantMessage
                && ($toolResults = static::toolResultsFrom($message))->isNotEmpty()) {
                $result[] = new ToolResultMessage($toolResults);
            }
        }

        return $result;
    }

    /**
     * Create a message from a single Vercel AI SDK UI message (parts-based) array.
     *
     * @param array<string, mixed> $message
     */
    public static function fromUiMessage(array $message): Message
    {
        $parts = new Collection($message['parts'] ?? []);

        $text = $parts->where('type', 'text')->pluck('text')->implode(PHP_EOL . PHP_EOL);

        return match ($message['role'] ?? null) {
            'user' => new UserMessage($text, $parts
                ->where('type', 'file')
                ->map(fn (array $part): ?File => static::fileFrom($part))
                ->filter()
                ->values()),
            'assistant' => new AssistantMessage($text, static::toolParts($parts)
                ->map(fn (array $part): ToolCall => new ToolCall(
                    id: $part['toolCallId'],
                    name: static::toolName($part),
                    arguments: is_array($part['input'] ?? null) ? $part['input'] : [],
                ))
                ->values()),
            default => throw new InvalidArgumentException('Invalid message role.'),
        };
    }

    /**
     * Create tool results from a UI message's settled tool parts.
     *
     * @param array<string, mixed> $message
     * @return Collection<int, ToolResult>
     */
    protected static function toolResultsFrom(array $message): Collection
    {
        return static::toolParts($message['parts'] ?? [])
            ->filter(fn (array $part): bool => in_array($part['state'] ?? null, ['output-available', 'output-error', 'output-denied'], true))
            ->map(fn (array $part): ToolResult => new ToolResult(
                id: $part['toolCallId'],
                name: static::toolName($part),
                arguments: is_array($part['input'] ?? null) ? $part['input'] : [],
                result: ($part['state'] ?? null) === 'output-error' ? ($part['errorText'] ?? null) : ($part['output'] ?? null),
                denied: ($part['state'] ?? null) === 'output-denied',
                failed: ($part['state'] ?? null) === 'output-error',
            ))
            ->values();
    }

    /**
     * Get the tool approval responses awaiting execution on a UI message, keyed by tool call id.
     *
     * @param array<string, mixed> $message
     * @return array<string, bool>
     */
    public static function approvalResponsesFrom(array $message): array
    {
        // Settled parts may still carry stale approval responses, so only pending states count...
        return static::toolParts($message['parts'] ?? [])
            ->filter(fn (array $part): bool => in_array($part['state'] ?? null, ['approval-requested', 'approval-responded'], true)
                && is_bool($part['approval']['approved'] ?? null))
            ->mapWithKeys(fn (array $part): array => [$part['toolCallId'] => $part['approval']['approved']])
            ->all();
    }

    /**
     * Filter the given parts down to the tool parts.
     *
     * @param iterable<int, mixed> $parts
     * @return Collection<int, non-empty-array<array-key, mixed>>
     */
    protected static function toolParts(iterable $parts): Collection
    {
        return (new Collection($parts))->filter(fn (mixed $part): bool => is_array($part)
            && is_string($part['type'] ?? null)
            && str_starts_with($part['type'], 'tool-')
            && is_string($part['toolCallId'] ?? null));
    }

    /**
     * Get the tool name encoded in a UI tool part's type.
     *
     * @param array<string, mixed> $part
     */
    protected static function toolName(array $part): string
    {
        return substr($part['type'], strlen('tool-'));
    }

    /**
     * Create a file instance from a Vercel AI SDK UI message file part.
     *
     * @param array<string, mixed> $part
     */
    protected static function fileFrom(array $part): ?File
    {
        $url = $part['url'] ?? '';
        $mime = $part['mediaType'] ?? '';

        // Malformed client parts are skipped rather than failing the request...
        if (! is_string($url) || ! is_string($mime)) {
            return null;
        }

        $mime = strtolower($mime);

        $file = match (true) {
            blank($url) => null,
            str_starts_with($url, 'data:') => static::fileFromDataUrl($url, $mime),
            str_starts_with($mime, 'image/') => new RemoteImage($url, $mime),
            str_starts_with($mime, 'audio/') => new RemoteAudio($url, $mime),
            str_starts_with($mime, 'video/') => new RemoteVideo($url, $mime),
            default => new RemoteDocument($url, $mime ?: null),
        };

        $filename = $part['filename'] ?? null;

        return $file?->as(is_string($filename) ? $filename : null);
    }

    /**
     * Create a base64 file instance from a data URL.
     */
    protected static function fileFromDataUrl(string $url, string $mime): ?File
    {
        $mime = $mime ?: strtolower(str_replace('data:', '', strstr($url, ';', true) ?: ''));

        $base64 = str_contains($url, 'base64,') ? substr($url, strpos($url, 'base64,') + 7) : '';

        return match (true) {
            blank($base64) => null,
            str_starts_with($mime, 'image/') => new Base64Image($base64, $mime),
            str_starts_with($mime, 'audio/') => new Base64Audio($base64, $mime),
            str_starts_with($mime, 'video/') => new Base64Video($base64, $mime),
            default => new Base64Document($base64, $mime ?: null),
        };
    }
}
