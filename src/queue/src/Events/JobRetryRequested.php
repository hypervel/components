<?php

declare(strict_types=1);

namespace Hypervel\Queue\Events;

use Hypervel\Support\Attributes\Sensitive;
use JsonException;
use SensitiveParameter;
use stdClass;

use function json_decode;

class JobRetryRequested
{
    /**
     * The decoded job payload.
     *
     * @var null|array<string, mixed>
     */
    #[Sensitive]
    protected ?array $payload = null;

    /**
     * Create a new event instance.
     */
    public function __construct(
        #[SensitiveParameter]
        public stdClass $job
    ) {
    }

    /**
     * Get the job payload.
     *
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function payload(): array
    {
        return $this->payload ??= json_decode($this->job->payload, true, flags: JSON_THROW_ON_ERROR);
    }
}
