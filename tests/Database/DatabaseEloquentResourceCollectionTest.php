<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentResourceCollectionTest;

use Hypervel\Database\Eloquent\Collection;
use Hypervel\Http\Resources\Json\AnonymousResourceCollection;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceCollectionTestModel;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModelWithUseResourceAttribute;
use Hypervel\Tests\Database\Fixtures\Models\EloquentResourceTestResourceModelWithUseResourceCollectionAttribute;
use Hypervel\Tests\Database\Fixtures\Resources\EloquentResourceCollectionTestResource;
use Hypervel\Tests\Database\Fixtures\Resources\EloquentResourceTestJsonResource;
use Hypervel\Tests\Database\Fixtures\Resources\EloquentResourceTestJsonResourceCollection;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function class_alias;
use function spl_object_id;

class DatabaseEloquentResourceCollectionTest extends TestCase
{
    public function testItCanTransformToExplicitResource(): void
    {
        $collection = new Collection([
            new EloquentResourceCollectionTestModel,
        ]);

        $resource = $collection->toResourceCollection(EloquentResourceCollectionTestResource::class);

        $this->assertInstanceOf(JsonResource::class, $resource);
    }

    public function testItThrowsExceptionWhenResourceCannotBeFound(): void
    {
        $this->expectExceptionObject(new LogicException('Failed to find resource class for model [Hypervel\Tests\Database\Fixtures\Models\EloquentResourceCollectionTestModel].'));

        $collection = new Collection([
            new EloquentResourceCollectionTestModel,
        ]);
        $collection->toResourceCollection();
    }

    #[RunInSeparateProcess]
    public function testItCanGuessResourceWhenNotProvided(): void
    {
        $collection = new Collection([
            new EloquentResourceCollectionTestModel,
        ]);

        class_alias(EloquentResourceCollectionTestResource::class, 'Hypervel\Tests\Database\Fixtures\Http\Resources\EloquentResourceCollectionTestModelResource');

        $resource = $collection->toResourceCollection();

        $this->assertInstanceOf(JsonResource::class, $resource);
    }

    public function testItCanTransformToResourceViaUseResourceAttribute(): void
    {
        $collection = new Collection([
            new EloquentResourceTestResourceModelWithUseResourceCollectionAttribute,
        ]);

        $resource = $collection->toResourceCollection();

        $this->assertInstanceOf(EloquentResourceTestJsonResourceCollection::class, $resource);
    }

    public function testItCanTransformToResourceViaUseResourceCollectionAttribute(): void
    {
        $collection = new Collection([
            new EloquentResourceTestResourceModelWithUseResourceAttribute,
        ]);

        $resource = $collection->toResourceCollection();

        $this->assertInstanceOf(AnonymousResourceCollection::class, $resource);
        $this->assertInstanceOf(EloquentResourceTestJsonResource::class, $resource[0]);
    }

    public function testItCanGuessResourceForCollectionWithoutZeroKey(): void
    {
        $first = new EloquentResourceTestResourceModelWithUseResourceAttribute;
        $second = new EloquentResourceTestResourceModelWithUseResourceAttribute;

        $filtered = (new Collection([$first, $second]))->filter(fn ($model) => $model === $second);
        $resource = $filtered->toResourceCollection();

        $this->assertInstanceOf(AnonymousResourceCollection::class, $resource);
        $this->assertCount(1, $resource->collection);

        $keyed = (new Collection([$first, $second]))->keyBy(fn ($model) => spl_object_id($model));
        $resource = $keyed->toResourceCollection();

        $this->assertInstanceOf(AnonymousResourceCollection::class, $resource);
        $this->assertCount(2, $resource->collection);
    }
}
