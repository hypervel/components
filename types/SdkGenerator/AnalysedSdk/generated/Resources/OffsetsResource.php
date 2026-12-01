<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Offsets\ListOffsets;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class OffsetsResource extends BaseResource
{
    /**
     * Send the listOffsets request.
     *
     * @return Response<list<string>>
     */
    public function listOffsets(int|Optional $offset = new Optional, int|Optional $limit = new Optional): Response
    {
        return $this->connector->send(new ListOffsets($offset, $limit));
    }
}
