<?php

declare(strict_types=1);

namespace Hypervel\Ai\Jobs;

use Hypervel\Ai\Approvals\Decisions;
use Hypervel\Ai\Attributes\WithoutBroadcasting;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Jobs\Concerns\InvokesQueuedResponseCallbacks;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\StreamedAgentResponse;
use Hypervel\Ai\Streaming\Events\Error;
use Hypervel\Broadcasting\Channel;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Str;
use Throwable;

use function Hypervel\Ai\ulid;
use function time;

class BroadcastAgent implements ShouldQueue
{
    use InvokesQueuedResponseCallbacks {
        failed as protected invokeCatchCallbacks;
    }
    use Queueable;

    // @phpstan-ignore hypervel.legacyQueueProperty (public property; removing it would leave assignments to it without declared storage)
    public int $tries = 1;

    public string $invocationId;

    /**
     * Create a new job instance.
     *
     * @param array<array-key, Channel|string>|Channel $channels
     * @param array<array-key, File|UploadedFile> $attachments
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     */
    public function __construct(
        public Agent $agent,
        public Decisions|string $prompt,
        public Channel|array $channels,
        public array $attachments = [],
        public Provider|Lab|array|string|null $provider = null,
        public ?string $model = null,
    ) {
        $this->invocationId = (string) Str::uuid7();
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $streamedResponse = null;

        $without = WithoutBroadcasting::eventsFor($this->agent);

        $this->agent->stream($this->prompt, $this->attachments, $this->provider, $this->model)
            ->broadcast($this->channels, except: $without, invocationId: $this->invocationId)
            ->then(function (StreamedAgentResponse $response) use (&$streamedResponse): void {
                $streamedResponse = $response;
            });

        $this->withCallbacks(fn (): ?StreamedAgentResponse => $streamedResponse);
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        try {
            (new Error(
                id: ulid(),
                type: 'stream_failed',
                message: 'The stream failed.',
                recoverable: false,
                timestamp: time(),
            ))->withInvocationId($this->invocationId)
                ->broadcastNow($this->channels);
        } finally {
            $this->invokeCatchCallbacks($exception);
        }
    }

    /**
     * Get the display name for the queued job.
     */
    public function displayName(): string
    {
        return $this->agent::class;
    }
}
