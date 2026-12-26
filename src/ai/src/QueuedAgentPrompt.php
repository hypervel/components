<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Hypervel\Ai\Approvals\Decisions;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;

use function is_string;

class QueuedAgentPrompt
{
    public Agent $agent;

    public string $prompt;

    /** @var array<array-key, File|UploadedFile>|Collection<array-key, File|UploadedFile> */
    public Collection|array $attachments;

    /** @var null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string */
    public Provider|Lab|array|string|null $provider;

    public ?string $model;

    public ?Decisions $approvalDecisions;

    /**
     * Create a new queued agent prompt instance.
     *
     * @param array<array-key, File|UploadedFile>|Collection<array-key, File|UploadedFile> $attachments
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     */
    public function __construct(
        Agent $agent,
        Decisions|string $prompt,
        Collection|array $attachments,
        Provider|Lab|array|string|null $provider,
        ?string $model,
    ) {
        $this->agent = $agent;
        $this->prompt = is_string($prompt) ? $prompt : '';
        $this->attachments = $attachments;
        $this->provider = $provider;
        $this->model = $model;
        $this->approvalDecisions = $prompt instanceof Decisions ? $prompt : null;
    }

    /**
     * Determine if the prompt contains the given string.
     */
    public function contains(string $string): bool
    {
        return Str::contains($this->prompt, $string);
    }

    /**
     * Determine whether the prompt has tool approval decisions.
     *
     * @phpstan-assert-if-true !null $this->approvalDecisions
     */
    public function hasApprovalDecisions(): bool
    {
        return $this->approvalDecisions !== null;
    }
}
