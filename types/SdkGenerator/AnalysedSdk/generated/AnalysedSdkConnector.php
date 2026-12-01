<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk;

use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Pagination\Contracts\HasPagination;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Paginator;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\EnumTagsResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\EventsResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\LinksResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\NextResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\NodesResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\NumberedResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\OffsetsResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\PagesResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\PayloadResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\RawResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\RelationsResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\StatusResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\SubmitResource;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources\UploadResource;
use InvalidArgumentException;

/**
 * @extends Connector<mixed>
 * @implements HasPagination<mixed>
 */
class AnalysedSdkConnector extends Connector implements HasPagination
{
    /**
     * Create the connector with caller-owned connection details.
     */
    public function __construct(
        private readonly Authenticator $authenticator,
        private readonly string $baseUrl = 'https://api.example.test',
    ) {
    }

    /**
     * Use the authenticator supplied for this connector.
     */
    protected function defaultAuth(): ?Authenticator
    {
        return $this->authenticator;
    }

    /**
     * Resolve the API base URL.
     */
    public function resolveBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Use the pagination protocol declared by the request.
     *
     * @param Request<mixed> $request
     * @return Paginator<mixed>
     */
    public function paginate(Request $request): Paginator
    {
        if (! $request instanceof HasRequestPagination) {
            throw new InvalidArgumentException('The request does not define a pagination protocol.');
        }

        return $request->paginate($this);
    }

    /**
     * Access the enumTags resource.
     */
    public function enumTags(): EnumTagsResource
    {
        return new EnumTagsResource($this);
    }

    /**
     * Access the events resource.
     */
    public function events(): EventsResource
    {
        return new EventsResource($this);
    }

    /**
     * Access the links resource.
     */
    public function links(): LinksResource
    {
        return new LinksResource($this);
    }

    /**
     * Access the next resource.
     */
    public function next(): NextResource
    {
        return new NextResource($this);
    }

    /**
     * Access the nodes resource.
     */
    public function nodes(): NodesResource
    {
        return new NodesResource($this);
    }

    /**
     * Access the numbered resource.
     */
    public function numbered(): NumberedResource
    {
        return new NumberedResource($this);
    }

    /**
     * Access the offsets resource.
     */
    public function offsets(): OffsetsResource
    {
        return new OffsetsResource($this);
    }

    /**
     * Access the pages resource.
     */
    public function pages(): PagesResource
    {
        return new PagesResource($this);
    }

    /**
     * Access the payload resource.
     */
    public function payload(): PayloadResource
    {
        return new PayloadResource($this);
    }

    /**
     * Access the raw resource.
     */
    public function raw(): RawResource
    {
        return new RawResource($this);
    }

    /**
     * Access the relations resource.
     */
    public function relations(): RelationsResource
    {
        return new RelationsResource($this);
    }

    /**
     * Access the status resource.
     */
    public function status(): StatusResource
    {
        return new StatusResource($this);
    }

    /**
     * Access the submit resource.
     */
    public function submit(): SubmitResource
    {
        return new SubmitResource($this);
    }

    /**
     * Access the upload resource.
     */
    public function upload(): UploadResource
    {
        return new UploadResource($this);
    }
}
