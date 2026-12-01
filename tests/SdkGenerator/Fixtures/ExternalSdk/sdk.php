<?php

declare(strict_types=1);

use Hypervel\SdkGenerator\SdkDefinition;

return SdkDefinition::make(__DIR__ . '/openapi.json', 'Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk');
