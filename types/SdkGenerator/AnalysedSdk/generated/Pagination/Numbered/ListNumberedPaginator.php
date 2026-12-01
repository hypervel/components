<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Numbered;

use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\PagedPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Numbered\ListNumbered;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;

/**
 * @extends PagedPaginator<string>
 */
class ListNumberedPaginator extends PagedPaginator
{
    /** @var null|array{response: Response<mixed>, hasNextLink: bool} */
    private ?array $pageControls = null;

    /**
     * Create a paginator for the matching request.
     *
     * @param Connector<mixed> $connector
     */
    public function __construct(Connector $connector, ListNumbered $request)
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
            return [];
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
     * Determine whether the provider returned a next relation.
     *
     * @param array{branch: int, value: mixed} $page
     */
    private static function readHasNextLink(array $page): bool
    {
        $value = $page['value'];
        $pointer = '';

        $value = Wire::object($value, $pointer);
        $pointer = $pointer . '/links';

        if (! property_exists($value, 'links')) {
            return false;
        }

        $value = $value->links;

        foreach (Wire::list($value, $pointer) as $index => $item) {
            $location = $pointer . '/' . $index;
            $link = Wire::object($item, $location);

            if (($link->rel ?? null) === 'next') {
                return true;
            }
        }

        return false;
    }

    /**
     * Snapshot control values before item conversion can change the decoded objects.
     *
     * @param Response<mixed> $response
     * @param array{branch: int, value: mixed} $page
     * @return array{response: Response<mixed>, hasNextLink: bool}
     */
    private function readControls(Response $response, array $page): array
    {
        return $this->pageControls = [
            'response' => $response,
            'hasNextLink' => self::readHasNextLink($page),
        ];
    }

    /**
     * Reuse the response controls without retaining its decoded body.
     *
     * @param Response<mixed> $response
     * @return array{response: Response<mixed>, hasNextLink: bool}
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
     * @return ListNumbered
     */
    protected function applyPagination(Request $request): Request
    {
        /** @var ListNumbered $request */
        return $request->withPagination(page: $this->pageNumber);
    }

    /**
     * Determine whether the provider has another page.
     *
     * @param Response<mixed> $response
     */
    protected function isLastPage(Response $response): bool
    {
        return ! $this->controls($response)['hasNextLink'];
    }
}
