<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentResourceModelTest;

use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModel;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModelWithGuessableResource;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModelWithUseResourceAttribute;
use Hypervel\Tests\Database\Fixtures\Resources\EloquentResourceTestJsonResource;
use Hypervel\Tests\TestCase;
use LogicException;

use function class_alias;

class DatabaseEloquentResourceModelTest extends TestCase
{
    public function testItCanTransformToExplicitResource(): void
    {
        $model = new EloquentResourceTestResourceModel;
        $resource = $model->toResource(EloquentResourceTestJsonResource::class);

        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }

    public function testItThrowsExceptionWhenResourceCannotBeFound(): void
    {
        $this->expectExceptionObject(new LogicException('Failed to find resource class for model [Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModel].'));

        $model = new EloquentResourceTestResourceModel;
        $model->toResource();
    }

    public function testItCanGuessResourceWhenNotProvided(): void
    {
        $model = new EloquentResourceTestResourceModelWithGuessableResource;

        class_alias(EloquentResourceTestJsonResource::class, 'Hypervel\Tests\Database\Fixtures\Http\Resources\EloquentResourceTestResourceModelWithGuessableResourceResource');

        $resource = $model->toResource();

        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }

    public function testItCanGuessResourceWhenNotProvidedWithNonResourceSuffix(): void
    {
        $model = new EloquentResourceTestResourceModelWithGuessableResource;

        class_alias(EloquentResourceTestJsonResource::class, 'Hypervel\Tests\Database\Fixtures\Http\Resources\EloquentResourceTestResourceModelWithGuessableResource');

        $resource = $model->toResource();

        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }

    public function testItCanGuessResourceName(): void
    {
        $model = new EloquentResourceTestResourceModel;
        $this->assertEquals([
            'Hypervel\Tests\Database\Fixtures\Http\Resources\EloquentResourceTestResourceModelResource',
            'Hypervel\Tests\Database\Fixtures\Http\Resources\EloquentResourceTestResourceModel',
        ], $model::guessResourceName());
    }

    public function testItCanTransformToResourceViaUseResourceAttribute(): void
    {
        $model = new EloquentResourceTestResourceModelWithUseResourceAttribute;

        $resource = $model->toResource();

        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }
}
