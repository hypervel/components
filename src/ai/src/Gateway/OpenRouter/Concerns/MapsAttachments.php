<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenRouter\Concerns;

use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Files\Audio;
use Hypervel\Ai\Files\Base64Audio;
use Hypervel\Ai\Files\Base64Document;
use Hypervel\Ai\Files\Base64Image;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Files\LocalDocument;
use Hypervel\Ai\Files\LocalImage;
use Hypervel\Ai\Files\ProviderDocument;
use Hypervel\Ai\Files\ProviderImage;
use Hypervel\Ai\Files\RemoteDocument;
use Hypervel\Ai\Files\RemoteImage;
use Hypervel\Ai\Files\StoredDocument;
use Hypervel\Ai\Files\StoredImage;
use Hypervel\Ai\Gateway\Concerns\ResolvesDocumentFilenames;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Storage;
use InvalidArgumentException;

use function array_filter;
use function array_map;
use function array_values;
use function base64_encode;
use function in_array;
use function str_starts_with;
use function strtolower;
use function trim;

trait MapsAttachments
{
    use ResolvesDocumentFilenames;

    /**
     * Map the given Hypervel attachments to Chat Completions content parts.
     *
     * @param Collection<array-key, File|UploadedFile> $attachments
     * @return list<array<string, mixed>>
     */
    protected function mapAttachments(Collection $attachments): array
    {
        return array_map(function (mixed $attachment): array {
            if (! $attachment instanceof File && ! $attachment instanceof UploadedFile) {
                throw new InvalidArgumentException(
                    'Unsupported attachment type [' . $attachment::class . ']'
                );
            }

            return match (true) {
                $attachment instanceof Base64Image => [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . $attachment->mime . ';base64,' . $attachment->base64],
                ],
                $attachment instanceof RemoteImage => [
                    'type' => 'image_url',
                    'image_url' => ['url' => $attachment->url],
                ],
                $attachment instanceof LocalImage => [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . ($attachment->mimeType() ?? 'image/png') . ';base64,' . base64_encode(file_get_contents($attachment->path))],
                ],
                $attachment instanceof StoredImage => [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . ($attachment->mimeType() ?? 'image/png') . ';base64,' . base64_encode(
                        (string) Storage::disk($attachment->disk)->get($attachment->path)
                    )],
                ],
                $attachment instanceof Base64Document => [
                    'type' => 'file',
                    'file' => [
                        'filename' => $attachment->name() ?? $this->fallbackFilename($attachment->mime),
                        'file_data' => 'data:' . $attachment->mime . ';base64,' . $attachment->base64,
                    ],
                ],
                $attachment instanceof LocalDocument => [
                    'type' => 'file',
                    'file' => [
                        'filename' => $attachment->name(),
                        'file_data' => 'data:' . ($attachment->mimeType() ?? 'application/octet-stream') . ';base64,' . base64_encode(file_get_contents($attachment->path)),
                    ],
                ],
                $attachment instanceof RemoteDocument => [
                    'type' => 'file',
                    'file' => array_filter([
                        'filename' => $attachment->name(),
                        'file_data' => $attachment->url,
                    ]),
                ],
                $attachment instanceof StoredDocument => [
                    'type' => 'file',
                    'file' => [
                        'filename' => $attachment->name(),
                        'file_data' => 'data:' . ($attachment->mimeType() ?? 'application/octet-stream') . ';base64,' . base64_encode(
                            (string) Storage::disk($attachment->disk)->get($attachment->path)
                        ),
                    ],
                ],
                $attachment instanceof Audio && $attachment instanceof StorableFile => $this->mapAudioAttachment($attachment),
                $attachment instanceof UploadedFile && $this->isImage($attachment) => [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . $attachment->getClientMimeType() . ';base64,' . base64_encode($attachment->get())],
                ],
                $attachment instanceof UploadedFile && $this->isAudio($attachment) => [
                    'type' => 'input_audio',
                    'input_audio' => [
                        'format' => $this->audioFormat($attachment->getClientMimeType()),
                        'data' => base64_encode($attachment->get()),
                    ],
                ],
                $attachment instanceof UploadedFile => [
                    'type' => 'file',
                    'file' => [
                        'filename' => $attachment->getClientOriginalName(),
                        'file_data' => 'data:' . $attachment->getClientMimeType() . ';base64,' . base64_encode($attachment->get()),
                    ],
                ],
                $attachment instanceof ProviderDocument,
                $attachment instanceof ProviderImage => throw new InvalidArgumentException(
                    'Provider-stored attachments are not supported by OpenRouter; uploaded files may only be loaded into a sandbox container by the shell tool.'
                ),
                default => throw new InvalidArgumentException('Unsupported attachment type [' . $attachment::class . ']'),
            };
        }, array_values($attachments->all()));
    }

    /**
     * Map a typed audio attachment to an OpenRouter input_audio content part.
     *
     * @return array{type: 'input_audio', input_audio: array{format: string, data: string}}
     */
    protected function mapAudioAttachment(Audio&StorableFile $attachment): array
    {
        $mimeType = $attachment->mimeType();
        $content = null;

        if ($this->shouldSniffAudioMimeType($mimeType)) {
            $content = $attachment->content();
            $mimeType = $this->sniffAudioMimeType($content);
        }

        $format = $this->audioFormat($mimeType);

        return [
            'type' => 'input_audio',
            'input_audio' => [
                'format' => $format,
                'data' => $attachment instanceof Base64Audio
                    ? $attachment->base64
                    : base64_encode($content ?? $attachment->content()),
            ],
        ];
    }

    /**
     * Determine if the given uploaded file is an image.
     */
    protected function isImage(UploadedFile $attachment): bool
    {
        return in_array(
            $attachment->getClientMimeType(),
            [
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
            ],
            true
        );
    }

    /**
     * Determine if the given uploaded file is an audio file.
     */
    protected function isAudio(UploadedFile $attachment): bool
    {
        return str_starts_with(strtolower(trim($attachment->getClientMimeType())), 'audio/');
    }
}
