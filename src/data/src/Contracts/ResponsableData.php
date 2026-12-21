<?php

declare(strict_types=1);

namespace Hypervel\Data\Contracts;

use Hypervel\Contracts\Support\Responsable;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface ResponsableData extends Responsable
{
    /**
     * Set the HTTP status code for the outgoing response.
     */
    public function withResponseStatus(int $statusCode): static;

    /**
     * Create an HTTP response that represents the data object.
     */
    public function toResponse(Request $request): Response;

    /**
     * Get the JSON serialization options for the resource response.
     */
    public static function jsonOptions(): int;

    /**
     * Customize the outgoing resource response.
     */
    public function withResponse(Request $request, JsonResponse $response): void;

    /**
     * Get the request properties that may be included.
     *
     * @return null|array<int, string>
     */
    public static function allowedRequestIncludes(): ?array;

    /**
     * Get the request properties that may be excluded.
     *
     * @return null|array<int, string>
     */
    public static function allowedRequestExcludes(): ?array;

    /**
     * Get the request properties allowed by an only selection.
     *
     * @return null|array<int, string>
     */
    public static function allowedRequestOnly(): ?array;

    /**
     * Get the request properties allowed by an except selection.
     *
     * @return null|array<int, string>
     */
    public static function allowedRequestExcept(): ?array;
}
