<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Status\ListStatusHoles;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Status\ReadExactStatus;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Status\ReadRangeStatus;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class StatusResource extends BaseResource
{
    /**
     * Send the readExactStatus request.
     *
     * @return Response<list<string>|null>
     */
    public function readExactStatus(): Response
    {
        return $this->connector->send(new ReadExactStatus());
    }

    /**
     * Send the listStatusHoles request.
     *
     * @return Response<list<string>|null>
     */
    public function listStatusHoles(int|Optional $offset = new Optional, int|Optional $limit = new Optional): Response
    {
        return $this->connector->send(new ListStatusHoles($offset, $limit));
    }

    /**
     * Send the readRangeStatus request.
     *
     * @return Response<list<string>|null>
     */
    public function readRangeStatus(): Response
    {
        return $this->connector->send(new ReadRangeStatus());
    }
}
