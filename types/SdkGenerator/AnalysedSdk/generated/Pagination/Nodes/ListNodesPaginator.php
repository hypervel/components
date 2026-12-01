<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Nodes;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\CursorPaginator;
use Hypervel\Saloon\Pagination\Exceptions\PaginationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Nodes\ListNodes;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

/**
 * @extends CursorPaginator<NodeData|null>
 */
class ListNodesPaginator extends CursorPaginator
{
    /** @var null|array{response: Response<mixed>, nextCursor: bool|float|int|string|Optional|null} */
    private ?array $pageControls = null;

    /**
     * Create a paginator for the matching request.
     *
     * @param Connector<mixed> $connector
     */
    public function __construct(Connector $connector, ListNodes $request)
    {
        parent::__construct($connector, $request);
    }

    /**
     * Extract and hydrate the selected response value.
     *
     * @return list<NodeData|null>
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
     * @return list<NodeData|null>
     */
    private static function hydrateValue2(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new HydrationException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = self::hydrateValue3($value[$index], $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Hydrate a nested wire value.
     */
    private static function hydrateValue3(mixed $value, string $pointer): ?NodeData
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
     * Read the pagination nextCursor.
     *
     * @param array{branch: int, value: mixed} $page
     */
    private static function readNextCursor(array $page): bool|float|int|string|Optional|null
    {
        $value = $page['value'];
        $pointer = '';

        $value = Wire::object($value, $pointer);
        $pointer = $pointer . '/next';

        if (! property_exists($value, 'next')) {
            return new Optional;
        }

        $value = $value->next;

        if (in_array($value, ['done'], true)) {
            return new Optional;
        }

        return Wire::scalar($value, $pointer);
    }

    /**
     * Snapshot control values before item conversion can change the decoded objects.
     *
     * @param Response<mixed> $response
     * @param array{branch: int, value: mixed} $page
     * @return array{response: Response<mixed>, nextCursor: bool|float|int|string|Optional|null}
     */
    private function readControls(Response $response, array $page): array
    {
        return $this->pageControls = [
            'response' => $response,
            'nextCursor' => self::readNextCursor($page),
        ];
    }

    /**
     * Reuse the response controls without retaining its decoded body.
     *
     * @param Response<mixed> $response
     * @return array{response: Response<mixed>, nextCursor: bool|float|int|string|Optional|null}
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
     * @return list<NodeData|null>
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
     * @return ListNodes
     */
    protected function applyPagination(Request $request): Request
    {
        /** @var ListNodes $request */
        return $request->withPagination(cursor: $this->currentResponse === null ? new Optional : $this->getNextCursor($this->currentResponse));
    }

    /**
     * Determine whether the provider has another page.
     *
     * @param Response<mixed> $response
     */
    protected function isLastPage(Response $response): bool
    {
        return $this->controls($response)['nextCursor'] instanceof Optional;
    }

    /**
     * Read the next nonterminal cursor.
     *
     * @param Response<mixed> $response
     */
    protected function getNextCursor(Response $response): bool|float|int|string|null
    {
        $cursor = $this->controls($response)['nextCursor'];

        return $cursor instanceof Optional
            ? throw new PaginationException('The response has no next cursor.')
            : $cursor;
    }
}
