<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Links;

use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\LinkHeaderPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Links\ListLinks;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use Psr\Http\Message\UriInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * @extends LinkHeaderPaginator<string>
 */
class ListLinksPaginator extends LinkHeaderPaginator
{
    /**
     * Create a paginator for the matching request.
     *
     * @param Connector<mixed> $connector
     */
    public function __construct(Connector $connector, ListLinks $request)
    {
        parent::__construct($connector, $request);
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return list<string>
     */
    private static function hydrateValue1(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = Wire::string($value[$index], $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Select and decode one response for item and control readers.
     *
     * @param Response<mixed> $response
     * @return array{branch: int, value: mixed}
     */
    private function decodePage(Response $response): array
    {
        $status = $response->status();

        if ($status === 200) {
            /** @var list<array{0: string, 1?: string}> $parts */
            $parts = HeaderUtils::split($response->header('Content-Type'), ';=');
            $media = strtolower(trim(array_shift($parts)[0] ?? ''));
            $parameters = [];

            foreach ($parts as $part) {
                if (count($part) >= 2) {
                    $name = strtolower($part[0]);
                    $parameters[$name] = $name === 'charset' ? strtolower($part[1]) : $part[1];
                }
            }

            if (! (($media === 'application/json') && (! (($parameters['stream'] ?? null) === 'watch')))) {
                throw new HydrationException('Unexpected response media [' . $response->header('Content-Type') . '].');
            }

            return ['branch' => 0, 'value' => Wire::decode($response->body(), '')];
        }

        throw new HydrationException('Unexpected pagination response status [' . $status . '].');
    }

    /**
     * Hydrate the provider items.
     *
     * @param Response<mixed> $response
     * @param Request<mixed> $request
     * @return list<string>
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        if (in_array($response->status(), [204], true)) {
            return [];
        }

        $page = $this->decodePage($response);

        return self::hydrateValue1($page['value'], '');
    }

    /**
     * Apply pagination values through the request wire encoders.
     *
     * @param Request<mixed> $request
     * @return ListLinks
     */
    protected function applyPagination(Request $request): Request
    {
        /** @var ListLinks $request */
        if ($this->currentResponse !== null && ! $this->pooling) {
            return $this->applyNextLink($request);
        }

        return $request;
    }

    /**
     * Keep an unnumbered continuation protocol sequential.
     */
    protected function pageFromUri(UriInterface $uri): ?int
    {
        return null;
    }

    /**
     * Resolve continuation links unless the response ends pagination.
     *
     * @param Response<mixed> $response
     * @return array{next?: UriInterface, last?: UriInterface}
     */
    protected function getLinks(Response $response, UriInterface $currentUri): array
    {
        if (in_array($response->status(), [204], true)) {
            return [];
        }

        return parent::getLinks($response, $currentUri);
    }
}
