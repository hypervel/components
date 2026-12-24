<?php

declare(strict_types=1);

namespace Hypervel\Ai\Approvals;

use Hypervel\Contracts\Support\Arrayable;

use function array_key_exists;

class PendingApproval implements Arrayable
{
    /**
     * Create a pending tool approval.
     *
     * @param array<string, mixed> $arguments
     * @param null|array<string, mixed> $inputSchema
     * @param null|array<string, mixed> $data
     */
    public function __construct(
        public readonly string $id,
        public readonly string $tool,
        public readonly array $arguments,
        public readonly ?string $reason = null,
        public readonly ?array $inputSchema = null,
        public readonly ?array $data = null,
    ) {
    }

    /**
     * Determine whether the pause is waiting on values rather than a decision.
     */
    public function requiresInput(): bool
    {
        return $this->inputSchema !== null;
    }

    /**
     * Determine whether a stored tool call is still awaiting an approval decision.
     *
     * @param array<string, mixed> $toolCall
     */
    public static function isPending(array $toolCall): bool
    {
        return array_key_exists('approval_reason', $toolCall) && ! static::isAnswered($toolCall);
    }

    /**
     * Determine whether a stored tool call has been answered by its tool.
     *
     * @param array<string, mixed> $toolCall
     */
    public static function isAnswered(array $toolCall): bool
    {
        return array_key_exists('result', $toolCall);
    }

    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tool' => $this->tool,
            'arguments' => $this->arguments,
            'reason' => $this->reason,
            ...($this->inputSchema === null ? [] : ['input_schema' => $this->inputSchema]),
            ...($this->data === null ? [] : ['data' => $this->data]),
        ];
    }
}
