<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Raw;

use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Psr\Http\Message\StreamInterface;

/**
 * @extends Request<StreamInterface>
 */
class ReadRaw extends Request
{
    use RequiresAuth;

    protected Method $method = Method::GET;

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        return '/raw';
    }

    /**
     * Convert the selected response representation.
     *
     * @param Response<mixed> $response
     */
    public function createDtoFromResponse(Response $response): StreamInterface
    {
        $status = $response->status();

        if ($status === 200) {
            $media = strtolower(trim(explode(';', $response->toPsrResponse()->hasHeader('Content-Type') ? $response->header('Content-Type') : 'application/octet-stream', 2)[0]));

            if (! ($media === 'application/json')) {
                throw new HydrationException('Unexpected response media [' . $response->header('Content-Type') . '].');
            }

            return $response->stream();
        }

        throw new HydrationException('Unexpected response status [' . $status . '].');
    }

    /**
     * Define request headers for the selected representations.
     *
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        $headers = [];

        $headers['Accept'] = '*/*, application/*, application/json';

        return $headers;
    }

    /**
     * Read the response incrementally.
     *
     * @return array<string, mixed>
     */
    protected function defaultOptions(): array
    {
        return ['stream' => true];
    }

    /**
     * Keep live responses out of the connector cache.
     */
    public function cachingEnabled(): bool
    {
        return false;
    }
}
