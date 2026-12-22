<?php

declare(strict_types=1);

namespace Hypervel\Ai\Messages;

use Hypervel\Ai\Files\File;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Collection;

class UserMessage extends Message
{
    /**
     * The message's attachments.
     *
     * @var Collection<array-key, File|UploadedFile>
     */
    public Collection $attachments;

    /**
     * Create a new text conversation message instance.
     *
     * @param array<array-key, File|UploadedFile>|Collection<array-key, File|UploadedFile> $attachments
     */
    public function __construct(string $content, Collection|array $attachments = [])
    {
        parent::__construct('user', $content);

        $this->attachments = Collection::wrap($attachments);
    }
}
