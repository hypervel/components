<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Upload;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Contracts\Body\BodyRepository;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Repositories\Body\MultipartBodyRepository;
use Hypervel\Saloon\Traits\Auth\RequiresAuth;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\UploadMultipartForm;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;

/**
 * @extends Request<null>
 */
class Upload extends Request
{
    use RequiresAuth;

    protected Method $method = Method::POST;

    /** @var class-string<Response<mixed>> */
    protected ?string $response = ProviderResponse::class;

    /**
     * Create the request with its wire inputs.
     */
    public function __construct(
        protected UploadMultipartForm|Optional $body = new Optional,
    ) {
    }

    /**
     * Create a multipart repository only when the form is present.
     */
    protected function defaultBodyRepository(): ?BodyRepository
    {
        if ($this->body instanceof Optional) {
            return null;
        }

        return new MultipartBodyRepository($this->body->toParts('/body'));
    }

    /**
     * Resolve the path and encoded query parameters.
     */
    public function resolveEndpoint(): string
    {
        return '/upload';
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
}
