<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Payload\CreatePayload;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class PayloadResource extends BaseResource
{
    /**
     * Send the createPayload request.
     *
     * @param list<string>|Optional $tags
     * @return Response<PayloadData>
     */
    public function createPayload(
        int $id,
        PayloadInput $body,
        array|Optional $tags = new Optional,
        string|Optional $xClient = new Optional,
        string|Optional $preference = new Optional,
    ): Response {
        return $this->connector->send(new CreatePayload($id, $body, $tags, $xClient, $preference));
    }
}
