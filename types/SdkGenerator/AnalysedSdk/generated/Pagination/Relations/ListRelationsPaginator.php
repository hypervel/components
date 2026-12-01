<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Relations;

use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\LinkPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Relations\ListRelations;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use Psr\Http\Message\UriInterface;

/**
 * @extends LinkPaginator<string>
 */
class ListRelationsPaginator extends LinkPaginator
{
    /** @var null|array{response: Response<mixed>, links: array{next?: string, last?: string}} */
    private ?array $pageControls = null;

    /**
     * Create a paginator for the matching request.
     *
     * @param Connector<mixed> $connector
     */
    public function __construct(Connector $connector, ListRelations $request)
    {
        parent::__construct($connector, $request);
    }

    /**
     * Extract and hydrate the selected response value.
     *
     * @return list<string>
     */
    private static function hydrateValue1(mixed $value, string $pointer): array
    {
        $value = Wire::object($value, $pointer);
        $pointer = $pointer . '/items';

        if (! property_exists($value, 'items')) {
            throw new HydrationException('Missing required value at [' . $pointer . '].');
        }

        $value = $value->items;

        return self::hydrateValue2($value, $pointer);
    }

    /**
     * Hydrate a nested wire value.
     *
     * @return list<string>
     */
    private static function hydrateValue2(mixed $value, string $pointer): array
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
            $media = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));

            if (! ($media === 'application/json')) {
                throw new HydrationException('Unexpected response media [' . $response->header('Content-Type') . '].');
            }

            return ['branch' => 0, 'value' => Wire::decode($response->body(), '')];
        }

        throw new HydrationException('Unexpected pagination response status [' . $status . '].');
    }

    /**
     * Read the next and last continuation relations.
     *
     * @param array{branch: int, value: mixed} $page
     * @return array{next?: string, last?: string}
     */
    private static function readLinks(array $page): array
    {
        $value = $page['value'];
        $pointer = '';

        $value = Wire::object($value, $pointer);
        $pointer = $pointer . '/links';

        if (! property_exists($value, 'links')) {
            return [];
        }

        $value = $value->links;

        $links = [];

        foreach (Wire::list($value, $pointer) as $index => $item) {
            $location = $pointer . '/' . $index;
            $link = Wire::object($item, $location);

            $relation = match ($link->rel ?? null) {
                'next' => 'next',
                'last' => 'last',
                default => null,
            };

            if ($relation === null) {
                continue;
            }

            $target = Wire::string($link->href ?? null, $location . '/href');

            if (isset($links[$relation]) && $links[$relation] !== $target) {
                throw new HydrationException('Conflicting pagination links at [' . $pointer . '].');
            }

            $links[$relation] = $target;
        }

        return $links;
    }

    /**
     * Snapshot control values before item conversion can change the decoded objects.
     *
     * @param Response<mixed> $response
     * @param array{branch: int, value: mixed} $page
     * @return array{response: Response<mixed>, links: array{next?: string, last?: string}}
     */
    private function readControls(Response $response, array $page): array
    {
        return $this->pageControls = [
            'response' => $response,
            'links' => self::readLinks($page),
        ];
    }

    /**
     * Reuse the response controls without retaining its decoded body.
     *
     * @param Response<mixed> $response
     * @return array{response: Response<mixed>, links: array{next?: string, last?: string}}
     */
    private function controls(Response $response): array
    {
        if ($this->pageControls !== null && $this->pageControls['response'] === $response) {
            return $this->pageControls;
        }

        $this->pageControls = null;

        return $this->readControls($response, $this->decodePage($response));
    }

    /**
     * Release the pagination controls when iteration restarts.
     */
    protected function onRewind(): void
    {
        parent::onRewind();
        $this->pageControls = null;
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
        $page = $this->decodePage($response);

        if (! $this->pooling || $this->currentResponse === null) {
            $this->readControls($response, $page);
        }

        return self::hydrateValue1($page['value'], '');
    }

    /**
     * Apply pagination values through the request wire encoders.
     *
     * @param Request<mixed> $request
     * @return ListRelations
     */
    protected function applyPagination(Request $request): Request
    {
        /** @var ListRelations $request */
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
     * Resolve the provider continuation URLs against the current request.
     *
     * @param Response<mixed> $response
     * @return array{next?: UriInterface, last?: UriInterface}
     */
    protected function getLinks(Response $response, UriInterface $currentUri): array
    {
        $links = [];

        foreach ($this->controls($response)['links'] as $relation => $target) {
            $links[$relation] = $this->resolveLink($target, $currentUri);
        }

        return $links;
    }
}
