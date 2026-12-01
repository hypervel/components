<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Generator;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Events\WatchNodes;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class EventsResource extends BaseResource
{
    /**
     * Send the watchNodes request.
     *
     * @return Response<Generator<int, NodeData|null, void, void>>
     */
    public function watchNodes(): Response
    {
        return $this->connector->send(new WatchNodes());
    }
}
