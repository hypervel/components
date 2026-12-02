<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Status;

use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\OffsetPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Status\ListStatusHoles;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use LogicException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * @extends OffsetPaginator<string>
 */
class ListStatusHolesPaginator extends OffsetPaginator
{
    protected ?int $perPageLimit = 10;

    /** @var null|array{response: Response<mixed>, totalResults: int} */
    private ?array $pageControls = null;

    /**
     * Create a paginator for the matching request.
     *
     * @param Connector<mixed> $connector
     */
    public function __construct(Connector $connector, ListStatusHoles $request)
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

        if (($status >= 200 && $status < 300) && ! ($status === 201) && ! in_array($status, [204, 205], true)) {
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

            return ['branch' => 1, 'value' => Wire::decode($response->body(), '')];
        }

        if ($status >= 300 && ! in_array($status, [304], true)) {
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

            return ['branch' => 2, 'value' => Wire::decode($response->body(), '')];
        }

        throw new HydrationException('Unexpected pagination response status [' . $status . '].');
    }

    /**
     * Read the pagination totalResults.
     *
     * @param Response<mixed> $response
     * @param array{branch: int, value: mixed} $page
     */
    private static function readTotalResults(Response $response, array $page): int
    {
        if ($page['branch'] === 0) {
            $pointer = '/headers/X-Total';

            if (! $response->toPsrResponse()->hasHeader('X-Total')) {
                throw new HydrationException('Missing pagination value at [' . $pointer . '].');
            }

            $value = $response->header('X-Total');

            $value = filter_var($value, FILTER_VALIDATE_INT);

            if ($value === false) {
                throw new HydrationException('Expected integer at [' . $pointer . '].');
            }

            return $value;
        }

        if ($page['branch'] === 1) {
            $pointer = '/headers/X-Total';

            if (! $response->toPsrResponse()->hasHeader('X-Total')) {
                throw new HydrationException('Missing pagination value at [' . $pointer . '].');
            }

            $value = $response->header('X-Total');

            $value = filter_var($value, FILTER_VALIDATE_INT);

            if ($value === false) {
                throw new HydrationException('Expected integer at [' . $pointer . '].');
            }

            return $value;
        }

        $pointer = '/headers/X-Total';

        if (! $response->toPsrResponse()->hasHeader('X-Total')) {
            throw new HydrationException('Missing pagination value at [' . $pointer . '].');
        }

        $value = $response->header('X-Total');

        $value = filter_var($value, FILTER_VALIDATE_INT);

        if ($value === false) {
            throw new HydrationException('Expected integer at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Snapshot control values before item conversion can change the decoded objects.
     *
     * @param Response<mixed> $response
     * @param array{branch: int, value: mixed} $page
     * @return array{response: Response<mixed>, totalResults: int}
     */
    private function readControls(Response $response, array $page): array
    {
        return $this->pageControls = [
            'response' => $response,
            'totalResults' => self::readTotalResults($response, $page),
        ];
    }

    /**
     * Reuse the response controls without retaining its decoded body.
     *
     * @param Response<mixed> $response
     * @return array{response: Response<mixed>, totalResults: int}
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

        if ($page['branch'] === 0) {
            return self::hydrateValue1($page['value'], '');
        }

        if ($page['branch'] === 1) {
            return self::hydrateValue1($page['value'], '');
        }

        return self::hydrateValue1($page['value'], '');
    }

    /**
     * Apply pagination values through the request wire encoders.
     *
     * @param Request<mixed> $request
     * @return ListStatusHoles
     */
    protected function applyPagination(Request $request): Request
    {
        /** @var ListStatusHoles $request */
        if ($this->perPageLimit === null) {
            throw new LogicException('Define a per-page limit before using offset pagination.');
        }

        return $request->withPagination(offset: $this->getOffset(), limit: $this->perPageLimit);
    }

    /**
     * Determine whether the provider has another page.
     *
     * @param Response<mixed> $response
     */
    protected function isLastPage(Response $response): bool
    {
        return $this->getOffset() + ($this->currentPageLoaded ? $this->perPageLimit : 0) >= $this->controls($response)['totalResults'];
    }

    /**
     * Resolve the last independently addressable page.
     *
     * @param Response<mixed> $response
     */
    protected function getTotalPages(Response $response): int
    {
        return (int) ceil($this->controls($response)['totalResults'] / $this->perPageLimit);
    }
}
