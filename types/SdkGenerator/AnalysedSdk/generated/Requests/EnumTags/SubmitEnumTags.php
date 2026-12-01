<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\EnumTags;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Saloon\Traits\Body\HasStringBody;
use Hypervel\Support\Json;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\SubmitEnumTagsBodyInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;

/**
 * @extends Request<null>
 */
class SubmitEnumTags extends Request
{
    use HasStringBody;
    use RequiresAuth;

    protected Method $method = Method::POST;

    /** @var class-string<Response<mixed>> */
    protected ?string $response = ProviderResponse::class;

    /**
     * Create the request with its wire inputs.
     */
    public function __construct(
        protected SubmitEnumTagsBodyInput|Optional $body = new Optional,
    ) {
    }

    /**
     * Encode the supplied body without applying presentation transforms.
     */
    protected function defaultBody(): ?string
    {
        if ($this->body instanceof Optional) {
            return null;
        }

        return Json::encode($this->body->toWire('/body'));
    }

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        return '/enum-tags';
    }

    /**
     * Convert the selected response representation.
     *
     * @param Response<mixed> $response
     */
    public function createDtoFromResponse(Response $response): null
    {
        $status = $response->status();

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

        if (! $this->body instanceof Optional) {
            $headers['Content-Type'] = 'application/json';
        }

        return $headers;
    }
}
