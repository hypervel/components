<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Events;

use Generator;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

/**
 * @extends Request<Generator<int, NodeData|null, void, void>>
 */
class WatchNodes extends Request
{
    use RequiresAuth;

    protected Method $method = Method::GET;

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        return '/events';
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue1(mixed $value, string $pointer): ?NodeData
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof stdClass) {
            return NodeData::fromWire(get_object_vars($value), $pointer);
        }

        throw new HydrationException('Unexpected value type at [' . $pointer . '].');
    }

    /**
     * Hydrate each nonempty record without buffering the response.
     *
     * @param Response<mixed> $response
     * @return Generator<int, NodeData|null, void, void>
     */
    private static function hydrateLines1(Response $response): Generator
    {
        foreach ($response->lines() as $line) {
            if (trim($line, " \t\r\n") !== '') {
                yield self::hydrateValue1(Wire::decode($line, ''), '');
            }
        }
    }

    /**
     * Convert the selected response representation.
     *
     * @param Response<mixed> $response
     * @return Generator<int, NodeData|null, void, void>
     */
    public function createDtoFromResponse(Response $response): Generator
    {
        $status = $response->status();

        if ($status === 200) {
            $media = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));

            if (! ($media === 'application/x-ndjson')) {
                throw new HydrationException('Unexpected response media [' . $response->header('Content-Type') . '].');
            }

            return self::hydrateLines1($response);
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

        $headers['Accept'] = 'application/x-ndjson';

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
