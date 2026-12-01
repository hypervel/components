<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Payload;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Saloon\Traits\Body\HasStringBody;
use Hypervel\Support\Json;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Parameters;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support\Wire;
use InvalidArgumentException;

/**
 * @extends Request<PayloadData>
 */
class CreatePayload extends Request
{
    use HasStringBody;
    use RequiresAuth;

    protected Method $method = Method::POST;

    /** @var class-string<Response<mixed>> */
    protected ?string $response = ProviderResponse::class;

    /**
     * Create the request with its wire inputs.
     *
     * @param list<string>|Optional $tags
     */
    public function __construct(
        protected int $id,
        protected PayloadInput $body,
        protected array|Optional $tags = new Optional,
        protected string|Optional $xClient = new Optional,
        protected string|Optional $preference = new Optional,
    ) {
    }

    /**
     * Encode the supplied body without applying presentation transforms.
     */
    protected function defaultBody(): ?string
    {
        return Json::encode($this->body->toWire('/body'));
    }

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        $endpoint = strtr('/payload/{id}', [
            '{id}' => Parameters::path('id', $this->id, 'simple', false, '/path/id', ','),
        ]);

        $query = [];

        if (! $this->tags instanceof Optional) {
            $query[] = Parameters::query('tags', self::serializeValue1($this->tags, '/query/tags'), true, '/query/tags');
        }

        $query = implode('&', array_filter($query, static fn (string $part): bool => $part !== ''));

        if ($query !== '') {
            $endpoint .= '?' . $query;
        }

        return $endpoint;
    }

    /**
     * Serialize a nested input value.
     *
     * @return list<mixed>
     */
    private static function serializeValue1(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
        }

        $result = [];

        for ($index = 0, $count = count($value); $index < $count; ++$index) {
            $result[] = self::serializeValue2($value[$index], $pointer . '/' . $index);
        }

        return $result;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue2(mixed $value, string $pointer): string
    {
        if (is_string($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Unexpected wire kind at [' . $pointer . '].');
    }

    /**
     * Convert the selected response representation.
     *
     * @param Response<mixed> $response
     */
    public function createDtoFromResponse(Response $response): PayloadData
    {
        $status = $response->status();

        if ($status === 200) {
            $media = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));

            if (! ($media === 'application/json')) {
                throw new HydrationException('Unexpected response media [' . $response->header('Content-Type') . '].');
            }

            return PayloadData::fromWire(get_object_vars(Wire::object(Wire::decode($response->body(), ''), '')), '');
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

        if (! $this->xClient instanceof Optional) {
            $header = Parameters::header($this->xClient, false, '/header/X-Client', ',');

            if ($header !== null) {
                $headers['X-Client'] = $header;
            }
        }

        $headers['Content-Type'] = 'application/json';

        $headers['Accept'] = 'application/json';

        return $headers;
    }

    /**
     * Apply parameter cookies to this request attempt.
     *
     * @param PendingRequest<mixed> $pendingRequest
     */
    public function boot(PendingRequest $pendingRequest): void
    {
        if (! $this->preference instanceof Optional) {
            $cookie = Parameters::cookie($this->preference, true, '/cookie/preference');

            if ($cookie !== null) {
                Parameters::applyCookie($pendingRequest, 'preference', $cookie);
            }
        }
    }
}
