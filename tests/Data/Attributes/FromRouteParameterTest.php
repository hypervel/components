<?php

declare(strict_types=1);

namespace Hypervel\Tests\Data\Attributes\FromRouteParameterTest;

use Hypervel\Container\Attributes\RouteParameter;
use Hypervel\Data\Data;
use Hypervel\Tests\Data\Fixtures\Concerns\BindsRouteParameters;
use Hypervel\Tests\Data\TestCase;

class FromRouteParameterTest extends TestCase
{
    use BindsRouteParameters;

    public function testItCanGetARouteParameter(): void
    {
        $request = $this->bindRouteParameters(['parameter' => 'test']);

        $dataClass = new class('') extends Data {
            /**
             * Create the data object from a route parameter.
             */
            public function __construct(
                #[RouteParameter('parameter')]
                public string $property,
            ) {
            }
        };

        $this->assertSame('test', $dataClass::from($request)->property);
    }

    public function testReadsTheCurrentRouteWhenThePayloadIsNotARequest(): void
    {
        // Route values come from the current request even when the payload is an array.
        $this->bindRouteParameters(['parameter' => 'route']);

        $dataClass = new class('') extends Data {
            /**
             * Create the data object from a route parameter.
             */
            public function __construct(
                #[RouteParameter('parameter')]
                public string $property,
            ) {
            }
        };

        $this->assertSame('route', $dataClass::from(['property' => 'payload'])->property);
    }
}
