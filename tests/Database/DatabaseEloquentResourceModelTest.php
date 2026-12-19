<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentResourceModelTest;

use Hypervel\Database\Eloquent\Attributes\UseResource;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModel;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModelWithGuessableResource;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModelWithInheritedUseResourceAttribute;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModelWithUseResourceAttribute;
use Hypervel\Tests\Database\Fixtures\Resources\EloquentResourceCollectionTestResource;
use Hypervel\Tests\Database\Fixtures\Resources\EloquentResourceTestJsonResource;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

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

    #[RunInSeparateProcess]
    public function testGuessedResourceTakesPrecedenceOverInheritedUseResourceAttribute(): void
    {
        class_alias(EloquentResourceCollectionTestResource::class, 'Hypervel\Tests\Database\Fixtures\Http\Resources\EloquentResourceTestResourceModelWithInheritedUseResourceAttributeResource');

        $model = new EloquentResourceTestResourceModelWithInheritedUseResourceAttribute;

        $resource = $model->toResource();

        $this->assertSame(EloquentResourceCollectionTestResource::class, $resource::class);
        $this->assertSame($model, $resource->resource);
    }

    public function testItCanTransformToResourceViaInheritedUseResourceAttribute(): void
    {
        $model = new class extends EloquentResourceTestResourceModelWithUseResourceAttribute {
        };

        $resource = $model->toResource();

        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }

    public function testItCanTransformToResourceViaUseResourceAttributeOnGrandparent(): void
    {
        $model = new class extends EloquentResourceTestChildModel {
        };

        $resource = $model->toResource();

        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }

    public function testItCanOverrideInheritedUseResourceAttribute(): void
    {
        $model = new #[UseResource(JsonResource::class)] class extends EloquentResourceTestResourceModelWithUseResourceAttribute {
        };

        $resource = $model->toResource();

        $this->assertSame(JsonResource::class, $resource::class);
        $this->assertSame($model, $resource->resource);
    }

    public function testExplicitResourceOverridesInheritedUseResourceAttribute(): void
    {
        $model = new class extends EloquentResourceTestResourceModelWithUseResourceAttribute {
        };

        $resource = $model->toResource(JsonResource::class);

        $this->assertSame(JsonResource::class, $resource::class);
        $this->assertSame($model, $resource->resource);
    }

    public function testItCreatesFreshResourcesForModelsWithTheSameInheritedAttribute(): void
    {
        $first = new EloquentResourceTestChildModel;
        $second = new EloquentResourceTestChildModel;

        $firstResource = $first->toResource();
        $secondResource = $second->toResource();

        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $firstResource);
        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $secondResource);
        $this->assertNotSame($firstResource, $secondResource);
        $this->assertSame($first, $firstResource->resource);
        $this->assertSame($second, $secondResource->resource);
    }
}

class EloquentResourceTestChildModel extends EloquentResourceTestResourceModelWithUseResourceAttribute
{
}
