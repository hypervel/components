<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\ListNumberedResponseData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Numbered\ListNumbered;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class NumberedResource extends BaseResource
{
    /**
     * Send the listNumbered request.
     *
     * @return Response<ListNumberedResponseData>
     */
    public function listNumbered(int|Optional $page = new Optional): Response
    {
        return $this->connector->send(new ListNumbered($page));
    }
}
