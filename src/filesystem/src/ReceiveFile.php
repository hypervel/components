<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Support\Facades\Storage;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\PathTraversalDetected;

use function filter_var;

class ReceiveFile
{
    /**
     * Create a new invokable controller to receive files.
     */
    public function __construct(
        protected string $disk,
        protected bool $isProduction,
    ) {
    }

    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, string $path): Response
    {
        abort_unless(
            $this->hasValidSignature($request),
            $this->isProduction ? 404 : 403
        );

        try {
            // Swoole already buffered the body. getContent(true) would copy it to a temporary stream.
            abort_unless(
                Storage::disk($this->disk)->put($path, $request->getContent()),
                500,
            );

            return response()->noContent();
        } catch (PathTraversalDetected|CorruptedPathDetected) {
            abort(404);
        }
    }

    /**
     * Determine if the request has a valid signature if applicable.
     */
    protected function hasValidSignature(Request $request): bool
    {
        // The upload flag belongs to the signed query, not the request body.
        return filter_var($request->query('upload'), FILTER_VALIDATE_BOOLEAN) && $request->hasValidRelativeSignature();
    }
}
