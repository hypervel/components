<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Resources;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\UploadMultipartForm;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Upload\Upload;

/**
 * @extends BaseResource<AnalysedSdkConnector>
 */
class UploadResource extends BaseResource
{
    /**
     * Send the upload request.
     *
     * @return Response<null>
     */
    public function upload(UploadMultipartForm|Optional $body = new Optional): Response
    {
        return $this->connector->send(new Upload($body));
    }
}
