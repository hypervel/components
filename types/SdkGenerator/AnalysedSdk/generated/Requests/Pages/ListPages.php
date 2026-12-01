<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Pages;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Contracts\Paginatable;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Pagination\Pages\ListPagesPaginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Parameters;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * @implements HasRequestPagination<string>
 * @extends Request<list<string>|null>
 */
class ListPages extends Request implements Paginatable, HasRequestPagination
{
    use RequiresAuth;

    protected Method $method = Method::GET;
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
    public function paginate(Connector $connector): ListPagesPaginator
    {
        return new ListPagesPaginator($connector, $this);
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
        $endpoint = '/pages';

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
     * @return list<string>|null
     */
    public function createDtoFromResponse(Response $response): ?array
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

        if ($status === 204) {
            return null;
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
