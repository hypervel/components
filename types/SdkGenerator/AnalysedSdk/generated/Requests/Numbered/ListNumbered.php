<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Numbered;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Contracts\Paginatable;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\ListNumberedResponseData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Numbered\ListNumberedPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Parameters;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;

/**
 * @implements HasRequestPagination<string>
 * @extends Request<ListNumberedResponseData>
 */
class ListNumbered extends Request implements Paginatable, HasRequestPagination
{
    use RequiresAuth;

    protected Method $method = Method::POST;
    private ?int $paginationPage = null;

    /** @var class-string<Response<mixed>> */
    protected ?string $response = ProviderResponse::class;

    /**
     * Create the request with its wire inputs.
     */
    public function __construct(
        protected int|Optional $page = new Optional,
    ) {
    }

    /**
     * Create the paginator for this request.
     *
     * @param Connector<mixed> $connector
     */
    public function paginate(Connector $connector): ListNumberedPaginator
    {
        return new ListNumberedPaginator($connector, $this);
    }

    /**
     * Set pagination values before parameter encoding.
     */
    public function withPagination(?int $page = null): static
    {
        $this->paginationPage = $page;

        return $this;
    }

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        $endpoint = '/numbered';

        $query = [];

        if ($this->paginationPage !== null) {
            $query[] = Parameters::query('page', $this->paginationPage, true, '/query/page');
        } elseif (! $this->page instanceof Optional) {
            $query[] = Parameters::query('page', $this->page, true, '/query/page');
        }

        $query = implode('&', array_filter($query, static fn (string $part): bool => $part !== ''));

        if ($query !== '') {
            $endpoint .= '?' . $query;
        }

        return $endpoint;
    }

    /**
     * Convert the selected response representation.
     *
     * @param Response<mixed> $response
     */
    public function createDtoFromResponse(Response $response): ListNumberedResponseData
    {
        $status = $response->status();

        if ($status === 200) {
            $media = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));

            if (! ($media === 'application/json')) {
                throw new HydrationException('Unexpected response media [' . $response->header('Content-Type') . '].');
            }

            return ListNumberedResponseData::fromWire(get_object_vars(Wire::object(Wire::decode($response->body(), ''), '')), '');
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
