<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Nodes\ListNodes;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class NodesResource extends BaseResource
{
    /**
     * Send the listNodes request.
     *
     * @return Response<list<NodeData|null>>
     */
    public function listNodes(bool|int|string|Optional|null $cursor = new Optional): Response
    {
        return $this->connector->send(new ListNodes($cursor));
    }
}
