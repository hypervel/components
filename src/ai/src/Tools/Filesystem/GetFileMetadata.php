<?php

declare(strict_types=1);

namespace Hypervel\Ai\Tools\Filesystem;

use Hypervel\Ai\Attributes\Strict;
use Hypervel\Ai\Tools\Request;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Coroutine\Coroutine;
use Throwable;

use function json_encode;

#[Strict]
class GetFileMetadata extends FilesystemTool
{
    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Get metadata for a file (size in bytes, last modified time, MIME type, visibility) without reading its contents. Use ReadFile to read the contents.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): string
    {
        $disk = $this->disk();

        $path = (string) $request->string('path');

        try {
            $size = $disk->size($path);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            // Unlike upstream, a failed lookup of an existing file is reported instead of described as missing.
            // Missing files and other failures throw the same exception, so only a failure checks existence...
            if (! $this->fileExists($disk, $path)) {
                return "File [{$path}] does not exist.";
            }

            report($exception);

            return "Unable to get metadata for [{$path}].";
        }

        return (string) json_encode([
            'path' => $path,
            'size' => $size,
            'last_modified' => rescue(fn (): int => $disk->lastModified($path), report: false),
            // @phpstan-ignore method.notFound (the contract omits adapter metadata methods, which every shipped disk provides)
            'mime_type' => rescue(fn (): false|string => $disk->mimeType($path), report: false),
            'visibility' => rescue(fn (): string => $disk->getVisibility($path), report: false),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()
                ->description('The file path to inspect, relative to the disk root.')
                ->required(),
        ];
    }
}
