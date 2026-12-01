<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\UploadUrlEncodedForm;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Submit\Submit;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class SubmitResource extends BaseResource
{
    /**
     * Send the submit request.
     *
     * @return Response<null>
     */
    public function submit(UploadUrlEncodedForm|Optional $body = new Optional): Response
    {
        return $this->connector->send(new Submit($body));
    }
}
