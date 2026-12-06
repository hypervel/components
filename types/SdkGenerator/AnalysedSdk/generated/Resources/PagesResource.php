<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Pages\ListPages;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class PagesResource extends BaseResource
{
    /**
     * Send the listPages request.
     *
     * @return Response<list<string>|null>
     */
    public function listPages(int|Optional $page = new Optional): Response
    {
        return $this->connector->send(new ListPages($page));
    }
}
