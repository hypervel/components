<?php

declare(strict_types=1);

namespace Hypervel\Ai\Exceptions;

use Hypervel\Ai\Approvals\PendingApproval;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use Hypervel\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class InvalidToolInputException extends ValidationException
{
    /**
     * The pauses the caller must answer again.
     *
     * @var null|Collection<int, PendingApproval>
     */
    public ?Collection $pendingApprovals = null;

    /**
     * Create an exception for the given errors, carrying the pauses the caller must answer again.
     *
     * @param array<string, array<int, string>> $errors
     * @param Collection<int, PendingApproval> $pendingApprovals
     */
    public static function withPendingApprovals(array $errors, Collection $pendingApprovals): static
    {
        $exception = static::withMessages($errors);

        $exception->pendingApprovals = $pendingApprovals;

        return $exception;
    }

    /**
     * Render the exception as JSON for clients that re-render the pause, deferring to the exception handler otherwise.
     */
    public function render(Request $request): ?Response
    {
        if (! $request->expectsJson()) {
            return null;
        }

        return response()->json([
            'message' => $this->getMessage(),
            'errors' => $this->errors(),
            'approvals' => $this->pendingApprovals?->values()->toArray() ?? [],
        ], $this->status);
    }
}
