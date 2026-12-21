<?php

declare(strict_types=1);

namespace Hypervel\Ai\Contracts\Gateway;

use Hypervel\Ai\Contracts\Providers\ImageProvider;
use Hypervel\Ai\Files\Image;
use Hypervel\Ai\Responses\ImageResponse;
use Hypervel\Http\UploadedFile;

interface ImageGateway
{
    /**
     * Generate an image.
     *
     * @param array<array-key, Image|UploadedFile> $attachments
     * @param null|'high'|'low'|'medium' $quality
     * @param array<string, mixed> $providerOptions
     */
    public function generateImage(
        ImageProvider $provider,
        string $model,
        string $prompt,
        array $attachments = [],
        ?string $size = null,
        ?string $quality = null,
        ?int $timeout = null,
        array $providerOptions = [],
    ): ImageResponse;
}
