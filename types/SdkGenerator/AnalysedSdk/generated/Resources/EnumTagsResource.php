<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\SubmitEnumTagsBodyInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\EnumTags\SubmitEnumTags;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class EnumTagsResource extends BaseResource
{
    /**
     * Send the submitEnumTags request.
     *
     * @return Response<null>
     */
    public function submitEnumTags(SubmitEnumTagsBodyInput|Optional $body = new Optional): Response
    {
        return $this->connector->send(new SubmitEnumTags($body));
    }
}
