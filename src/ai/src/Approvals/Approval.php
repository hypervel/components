<?php

declare(strict_types=1);

namespace Hypervel\Ai\Approvals;

class Approval
{
    /**
     * Create a new approval requirement.
     *
     * @param null|array<string, mixed> $inputSchema
     * @param null|array<string, mixed> $data
     */
    public function __construct(
        public readonly ?string $reason = null,
        public readonly ?array $inputSchema = null,
        public readonly ?array $data = null,
    ) {
    }

    /**
     * Create a required approval, optionally carrying a payload for the client to render.
     *
     * @param null|array<string, mixed> $data
     */
    public static function required(?string $reason = null, ?array $data = null): self
    {
        return new self($reason, data: $data);
    }
}
