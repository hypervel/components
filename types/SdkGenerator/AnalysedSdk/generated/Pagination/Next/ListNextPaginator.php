<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Next;

use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\LinkPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Next\ListNext;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use Psr\Http\Message\UriInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * @extends LinkPaginator<string>
 */
class ListNextPaginator extends LinkPaginator
{
    /** @var null|array{response: Response<mixed>, nextLink: string|null, lastLink: string|null} */
    private ?array $pageControls = null;

    /**
     * Create a paginator for the matching request.
     *
     * @param Connector<mixed> $connector
     */
    public function __construct(Connector $connector, ListNext $request)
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
     * Read the pagination nextLink.
     *
     * @param Response<mixed> $response
     */
    private static function readNextLink(Response $response): ?string
    {
        $pointer = '/headers/X-Next';

        if (! $response->toPsrResponse()->hasHeader('X-Next')) {
            return null;
        }

        $value = $response->header('X-Next');

        return Wire::string($value, $pointer);
    }

    /**
     * Read the pagination lastLink.
     *
     * @param Response<mixed> $response
     */
    private static function readLastLink(Response $response): ?string
    {
        $pointer = '/headers/X-Last';

        if (! $response->toPsrResponse()->hasHeader('X-Last')) {
            return null;
        }

        $value = $response->header('X-Last');

        return Wire::string($value, $pointer);
    }

    /**
     * Snapshot control values before item conversion can change the decoded objects.
     *
     * @param Response<mixed> $response
     * @param array{branch: int, value: mixed} $page
     * @return array{response: Response<mixed>, nextLink: string|null, lastLink: string|null}
     */
    private function readControls(Response $response, array $page): array
    {
        return $this->pageControls = [
            'response' => $response,
            'nextLink' => self::readNextLink($response),
            'lastLink' => self::readLastLink($response),
        ];
    }

    /**
     * Reuse the response controls without retaining its decoded body.
     *
     * @param Response<mixed> $response
     * @return array{response: Response<mixed>, nextLink: string|null, lastLink: string|null}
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
     * @return ListNext
     */
    protected function applyPagination(Request $request): Request
    {
        /** @var ListNext $request */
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
        $controls = $this->controls($response);
        $next = $controls['nextLink'];

        if ($next !== null) {
            $links['next'] = $this->resolveLink($next, $currentUri);
        }

        $last = $controls['lastLink'];

        if ($last !== null) {
            $links['last'] = $this->resolveLink($last, $currentUri);
        }

        return $links;
    }
}
