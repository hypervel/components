<?php

declare(strict_types=1);

namespace Hypervel\Ai\Storage;

use Carbon\CarbonInterface;
use Hypervel\Ai\Enums\MessageStatus;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Date;
use JsonSerializable;

use function array_column;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_values;
use function is_array;
use function json_decode;

/**
 * A conversation message as it was persisted, with its JSON columns decoded.
 *
 * `Message` is what the model sees; this is what was stored, and it keeps the
 * identity and timestamps a rendered transcript needs.
 *
 * @phpstan-type RecordedStep array{tool_calls?: list<array<string, mixed>>, provider_tool_calls?: array<int, array<string, mixed>>, ...}
 */
class StoredMessage implements Arrayable, JsonSerializable
{
    /**
     * Create a stored conversation message.
     *
     * @param array<string, mixed> $usage
     * @param array<string, mixed> $meta
     * @param list<RecordedStep> $steps
     * @param list<array<string, mixed>> $attachments
     */
    public function __construct(
        public string $id,
        public string $role,
        public string $content,
        public ?CarbonInterface $createdAt = null,
        public array $usage = [],
        public array $meta = [],
        public array $steps = [],
        public MessageStatus $status = MessageStatus::Completed,
        public array $attachments = [],
    ) {
    }

    /**
     * Reconstruct an instance from a stored row, decoding its JSON columns.
     *
     * @param array<string, mixed> $record
     */
    public static function fromArray(array $record): self
    {
        return new self(
            id: (string) ($record['id'] ?? ''),
            role: (string) ($record['role'] ?? ''),
            content: (string) ($record['content'] ?? ''),
            createdAt: blank($record['created_at'] ?? null) ? null : Date::parse($record['created_at']),
            usage: static::decoded($record['usage'] ?? null),
            meta: static::decoded($record['meta'] ?? null),
            steps: array_values(static::decoded($record['steps'] ?? null)),
            status: MessageStatus::from($record['status'] ?? MessageStatus::Completed->value),
            attachments: array_values(static::decoded($record['attachments'] ?? null)),
        );
    }

    /**
     * Get the instance as an array, in the shape it was stored in.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'content' => $this->content,
            'created_at' => $this->createdAt?->toJSON(),
            'usage' => $this->usage,
            'meta' => $this->meta,
            'steps' => $this->steps,
            'status' => $this->status->value,
            'attachments' => $this->attachments,
        ];
    }

    /**
     * Get the JSON serializable representation of the message.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * The tool calls made across every step of the turn, in step order.
     *
     * @return list<array<string, mixed>>
     */
    public function toolCalls(): array
    {
        return array_merge(...array_column($this->steps, 'tool_calls'));
    }

    /**
     * The provider-hosted tool calls made across every step of the turn, in step order.
     *
     * @return list<array<string, mixed>>
     */
    public function providerToolCalls(): array
    {
        return array_merge(...array_column($this->steps, 'provider_tool_calls'));
    }

    /**
     * The tool results recorded across every step of the turn, in step order.
     *
     * @return list<array<string, mixed>>
     */
    public function toolResults(): array
    {
        return array_values(array_map(
            fn (array $toolCall): array => Arr::only($toolCall, ['id', 'name', 'arguments', 'result', 'result_id', 'denied', 'failed', 'data']),
            array_filter($this->toolCalls(), fn (array $toolCall): bool => array_key_exists('result', $toolCall)),
        ));
    }

    /**
     * Decode a JSON column, tolerating null and malformed values.
     *
     * @return array<mixed>
     */
    protected static function decoded(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode((string) ($value ?: '[]'), true);

        return is_array($decoded) ? $decoded : [];
    }
}
