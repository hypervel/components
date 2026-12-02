<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Nodes;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Contracts\Paginatable;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Support\Json;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Nodes\ListNodesPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use stdClass;

/**
 * @implements HasRequestPagination<NodeData|null>
 * @extends Request<list<NodeData|null>>
 */
class ListNodes extends Request implements Paginatable, HasRequestPagination
{
    use RequiresAuth;

    protected Method $method = Method::GET;
    private bool|float|int|string|Optional|null $paginationCursor;

    /**
     * Create the request with its wire inputs.
     */
    public function __construct(
        protected bool|int|string|Optional|null $cursor = new Optional,
    ) {
        $this->paginationCursor = new Optional;
    }

    /**
     * Create the paginator for this request.
     *
     * @param Connector<mixed> $connector
     */
    public function paginate(Connector $connector): ListNodesPaginator
    {
        return new ListNodesPaginator($connector, $this);
    }

    /**
     * Set pagination values before parameter encoding.
     */
    public function withPagination(bool|float|int|string|Optional|null $cursor = new Optional): static
    {
        $this->paginationCursor = $cursor;

        return $this;
    }

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        $endpoint = '/nodes';

        $query = [];

        if (! ($this->paginationCursor instanceof Optional)) {
            $query[] = 'cursor=' . rawurlencode(Json::encode($this->paginationCursor));
        } elseif (! $this->cursor instanceof Optional) {
            $query[] = 'cursor=' . rawurlencode(Json::encode($this->cursor));
        }

        $query = implode('&', $query);

        if ($query !== '') {
            $endpoint .= '?' . $query;
        }

        return $endpoint;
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
     * Convert the selected response representation.
     *
     * @param Response<mixed> $response
     * @return list<NodeData|null>
     */
    public function createDtoFromResponse(Response $response): array
    {
        $status = $response->status();

        if ($status === 200) {
            $media = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));

            if (! ($media === 'application/json')) {
                throw new HydrationException('Unexpected response media [' . $response->header('Content-Type') . '].');
            }

            return self::hydrateValue1(Wire::decode($response->body(), ''), '');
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

        $headers['Accept'] = 'application/json';

        return $headers;
    }
}
