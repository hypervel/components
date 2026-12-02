<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\ListNumberedResponseData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Relations\ListRelations;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class RelationsResource extends BaseResource
{
    /**
     * Send the listRelations request.
     *
     * @return Response<ListNumberedResponseData>
     */
    public function listRelations(): Response
    {
        return $this->connector->send(new ListRelations());
    }
}
