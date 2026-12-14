<?php

declare(strict_types=1);

namespace Hypervel\Ai\Tools\Filesystem;

use Hypervel\Ai\Attributes\Strict;
use Hypervel\Ai\Tools\Request;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Coroutine\Coroutine;
use Throwable;

#[Strict]
class GetFileUrl extends FilesystemTool
{
    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Generate a URL for accessing a file on the filesystem disk. Disks that do not support URLs return an explanatory message instead of a URL.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): string
    {
        $disk = $this->disk();

        $path = (string) $request->string('path');

        $minutes = $request->integer('expires_in_minutes');

        try {
            if (! $this->fileExists($disk, $path)) {
                return "File [{$path}] does not exist.";
            }

            if (! $disk instanceof Cloud) {
                return 'This disk does not support generating URLs.';
            }

            if ($minutes > 0) {
                if (! $disk->providesTemporaryUrls()) {
                    return 'This disk does not support generating temporary URLs.';
                }

                return $disk->temporaryUrl($path, now()->addMinutes($minutes));
            }

            return $disk->url($path);
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            // Unlike upstream, the failure is reported, since the tool's result keeps it from the exception handler.
            report($throwable);

            // Unlike upstream, the exception message is only included in debug mode, since it can carry server paths...
            return config()->boolean('app.debug')
                ? "Unable to generate a URL for [{$path}]: {$throwable->getMessage()}"
                : "Unable to generate a URL for [{$path}].";
        }
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()
                ->description('The file path, relative to the disk root.')
                ->required(),
            'expires_in_minutes' => $schema->integer()
                ->description("Number of minutes a temporary signed URL stays valid, or null for the disk's standard (non-expiring) URL.")
                ->nullable()
                ->required(),
        ];
    }
}
