<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;

class ResourcePathTest extends TestCase
{
    public function testLabelsRemainLiteralUntilPhpNaming(): void
    {
        $this->assertSame(['Apps', 'V1', 'Deployments'], ResourcePath::make('Apps', 'V1', 'Deployments')->segments);
        $this->assertSame(['Compute / Droplets'], ResourcePath::make('Compute / Droplets')->segments);
        $this->assertSame([''], ResourcePath::make('')->segments);
    }

    public function testAResourcePathMustHaveALeafResource(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least one segment');

        ResourcePath::make();
    }
}
