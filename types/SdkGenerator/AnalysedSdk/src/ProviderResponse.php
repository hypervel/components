<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk;

use Hypervel\Saloon\Exceptions\Request\RequestException;
use Hypervel\Saloon\Exceptions\Request\ServerException;
use Hypervel\Saloon\Http\Response;

/** @extends Response<mixed> */
class ProviderResponse extends Response
{
    /**
     * Recognize a provider failure even when its HTTP status indicates success.
     */
    public function failed(): bool
    {
        return $this->header('X-Provider-Error') === 'true' || parent::failed();
    }

    /**
     * Classify provider failures independently of their HTTP status.
     */
    protected function newRequestException(): RequestException
    {
        return new ServerException($this);
    }
}
