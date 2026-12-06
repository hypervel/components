<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Raw\ReadRaw;
use Psr\Http\Message\StreamInterface;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class RawResource extends BaseResource
{
    /**
     * Send the readRaw request.
     *
     * @return Response<StreamInterface>
     */
    public function readRaw(): Response
    {
        return $this->connector->send(new ReadRaw());
    }
}
