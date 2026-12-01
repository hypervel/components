<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Offsets;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Contracts\Paginatable;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Offsets\ListOffsetsPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Parameters;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * @implements HasRequestPagination<string>
 * @extends Request<list<string>>
 */
class ListOffsets extends Request implements Paginatable, HasRequestPagination
{
    use RequiresAuth;

    protected Method $method = Method::GET;
    private ?int $paginationOffset = null;
    private ?int $paginationLimit = null;

    /** @var class-string<Response<mixed>> */
    protected ?string $response = ProviderResponse::class;

    /**
     * Create the request with its wire inputs.
     */
    public function __construct(
        protected int|Optional $offset = new Optional,
        protected int|Optional $limit = new Optional,
    ) {
    }

    /**
     * Create the paginator for this request.
     *
     * @param Connector<mixed> $connector
     */
    public function paginate(Connector $connector): ListOffsetsPaginator
    {
        return new ListOffsetsPaginator($connector, $this);
    }

    /**
     * Set pagination values before parameter encoding.
     */
    public function withPagination(?int $offset = null, ?int $limit = null): static
    {
        $this->paginationOffset = $offset;
        $this->paginationLimit = $limit;

        return $this;
    }

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        $endpoint = '/offsets';

        $query = [];

        if ($this->paginationOffset !== null) {
            $query[] = Parameters::query('offset', $this->paginationOffset, true, '/query/offset');
        } elseif (! $this->offset instanceof Optional) {
            $query[] = Parameters::query('offset', $this->offset, true, '/query/offset');
        }

        if ($this->paginationLimit !== null) {
            $query[] = Parameters::query('limit', $this->paginationLimit, true, '/query/limit');
        } elseif (! $this->limit instanceof Optional) {
            $query[] = Parameters::query('limit', $this->limit, true, '/query/limit');
        }

        $query = implode('&', array_filter($query, static fn (string $part): bool => $part !== ''));

        if ($query !== '') {
            $endpoint .= '?' . $query;
        }

        return $endpoint;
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
     * Convert the selected response representation.
     *
     * @param Response<mixed> $response
     * @return list<string>
     */
    public function createDtoFromResponse(Response $response): array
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
