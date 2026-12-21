<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\OpenApi\MediaType;

readonly class ResponseConfiguration
{
    /**
     * Retain response selection, wire conversion and custom-response settings.
     *
     * @param list<string> $statuses
     * @param list<MediaType> $media
     * @param list<int|string> $path
     * @param null|class-string<Response<*>> $responseClass
     * @param list<MediaType> $servedAs
     */
    public function __construct(
        public array $statuses = [],
        public array $media = [],
        public array $path = [],
        public string|ExternalTypeMapping|null $type = null,
        public ResponseMode $mode = ResponseMode::Automatic,
        public ?string $responseClass = null,
        public array $servedAs = [],
        public bool $bigIntegersAsStrings = false,
    ) {
    }

    /**
     * Replace media preferences without changing the selected value contract.
     *
     * @param list<MediaType> $media
     */
    public function withMedia(array $media): self
    {
        return new self($this->statuses, $media, $this->path, $this->type, $this->mode, $this->responseClass, $this->servedAs, $this->bigIntegersAsStrings);
    }

    /**
     * Replace the decoding mode while retaining selection and response customization.
     */
    public function withMode(ResponseMode $mode): self
    {
        return new self($this->statuses, $this->media, $this->path, $this->type, $mode, $this->responseClass, $this->servedAs, $this->bigIntegersAsStrings);
    }
}
