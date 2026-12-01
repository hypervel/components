<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Links\ListLinks;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class LinksResource extends BaseResource
{
    /**
     * Send the listLinks request.
     *
     * @return Response<list<string>|null>
     */
    public function listLinks(): Response
    {
        return $this->connector->send(new ListLinks());
    }
}
