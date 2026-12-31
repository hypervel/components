<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use ArrayAccess;
use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Horizon\Contracts\Silenced;
use Hypervel\Mail\SendQueuedMailable;
use Hypervel\Notifications\SendQueuedNotifications;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Queue;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\Sensitive;
use JsonException;
use SensitiveParameter;

use function array_intersect;
use function array_key_exists;
use function array_merge;
use function count;
use function in_array;
use function is_a;
use function is_array;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function str_replace;

/**
 * @implements ArrayAccess<string, mixed>
 */
class JobPayload implements ArrayAccess
{
    /**
     * The decoded payload array.
     *
     * @var array<string, mixed>
     */
    #[Sensitive]
    public array $decoded;

    /**
     * Create a new raw job payload instance.
     *
     * @param string $value the raw payload string
     */
    public function __construct(
        #[SensitiveParameter]
        public string $value
    ) {
        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidPayloadException(
                'Unable to decode the Horizon job payload: ' . $e->getMessage(),
                $value,
            );
        }

        $id = is_array($decoded) ? ($decoded['uuid'] ?? $decoded['id'] ?? null) : null;

        if (! is_array($decoded) || ! is_string($id)) {
            throw new InvalidPayloadException(
                'The Horizon job payload does not contain a valid string identifier.',
                $value,
            );
        }

        $this->decoded = $decoded;
    }

    /**
     * Get the job ID from the payload.
     */
    public function id(): string
    {
        return $this->decoded['uuid'] ?? $this->decoded['id'];
    }

    /**
     * Get the job tags from the payload.
     *
     * @return array<int, string>
     */
    public function tags(): array
    {
        return Arr::get($this->decoded, 'tags', []);
    }

    /**
     * Determine if the job is a retry of a previous job.
     */
    public function isRetry(): bool
    {
        return isset($this->decoded['retry_of']);
    }

    /**
     * Get the ID of the job this job is a retry of.
     */
    public function retryOf(): ?string
    {
        return $this->decoded['retry_of'] ?? null;
    }

    /**
     * Determine if the job has been silenced.
     */
    public function isSilenced(): bool
    {
        return $this->decoded['silenced'] ?? false;
    }

    /**
     * Prepare the payload for storage on the queue by adding tags, etc.
     *
     * @return $this
     */
    public function prepare(mixed $job): static
    {
        return $this->set([
            ...$this->queueingMetadata($job),
            'pushedAt' => str_replace(',', '.', (string) microtime(true)),
        ]);
    }

    /**
     * Prepare the payload metadata while the original job is available.
     *
     * @return $this
     */
    public function prepareForQueueing(mixed $job): static
    {
        $metadata = $this->queueingMetadata($job);

        return $metadata === [] ? $this : $this->set($metadata);
    }

    /**
     * Determine classification metadata without replacing it on raw retries.
     *
     * @return array{type: string, tags: array<int, string>, silenced: bool}|array{}
     */
    protected function queueingMetadata(mixed $job): array
    {
        if ($job === null && isset($this->decoded['type'])) {
            return [];
        }

        $tags = $this->determineTags($job);

        return [
            'type' => $this->determineType($job),
            'tags' => $tags,
            'silenced' => $this->shouldBeSilenced($job, $tags),
        ];
    }

    /**
     * Mark the payload as published to Redis.
     *
     * @return $this
     */
    public function markAsPushed(): static
    {
        return $this->set([
            'pushedAt' => str_replace(',', '.', (string) microtime(true)),
        ]);
    }

    /**
     * Get the "type" of job being queued.
     */
    protected function determineType(mixed $job): string
    {
        return match (true) {
            $job instanceof BroadcastEvent => 'broadcast',
            $job instanceof CallQueuedListener => 'event',
            $job instanceof SendQueuedMailable => 'mail',
            $job instanceof SendQueuedNotifications => 'notification',
            default => 'job',
        };
    }

    /**
     * Get the appropriate tags for the job.
     *
     * @return array<int, string>
     */
    protected function determineTags(mixed $job): array
    {
        $tags = $this->decoded['tags'] ?? [];

        if (is_object($job) && ! Queue::jobShouldBeEncrypted($job)) {
            $tags = array_merge($tags, Tags::for($job));
        }

        if (($tenancy = Horizon::tenancyIntegration()) !== null) {
            return $tenancy->appendTag($tags, $this->decoded);
        }

        return $tags;
    }

    /**
     * Determine if the underlying job class should be silenced.
     *
     * @param array<int, string> $tags
     */
    protected function shouldBeSilenced(mixed $job, array $tags): bool
    {
        if (! $job) {
            return false;
        }

        $underlyingJob = $this->underlyingJob($job);

        $jobClass = is_string($underlyingJob) ? $underlyingJob : $underlyingJob::class;

        return in_array($jobClass, config()->array('horizon.silenced', []), true)
            || is_a($jobClass, Silenced::class, true)
            || count(array_intersect($tags, config()->array('horizon.silenced_tags', []))) > 0;
    }

    /**
     * Get the underlying queued job.
     */
    protected function underlyingJob(mixed $job): mixed
    {
        return match (true) {
            $job instanceof BroadcastEvent => $job->event,
            $job instanceof CallQueuedListener => $job->class,
            $job instanceof SendQueuedMailable => $job->mailable,
            $job instanceof SendQueuedNotifications => $job->notification,
            default => $job,
        };
    }

    /**
     * Set the given key / value pairs on the payload.
     *
     * @param array<string, mixed> $values
     * @return $this
     */
    public function set(array $values): static
    {
        $this->decoded = array_merge($this->decoded, $values);

        $this->value = json_encode($this->decoded, JSON_THROW_ON_ERROR);

        return $this;
    }

    /**
     * Get the "command name" for the job.
     */
    public function commandName(): ?string
    {
        return Arr::get($this->decoded, 'data.commandName');
    }

    /**
     * Get the "display name" for the job.
     */
    public function displayName(): string
    {
        return $this->decoded['displayName'];
    }

    /**
     * Determine if the given offset exists.
     */
    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->decoded);
    }

    /**
     * Get the value at the current offset.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->decoded[$offset];
    }

    /**
     * Set the value at the current offset.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        // @phpstan-ignore offsetAccess.invalidOffset (a payload is not appended to)
        $this->decoded[$offset] = $value;
    }

    /**
     * Unset the value at the current offset.
     */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->decoded[$offset]);
    }
}
