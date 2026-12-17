<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Concerns;

use Hypervel\Database\Eloquent\Attributes\UseResource;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Resources\Exceptions\ResourceClassNotFoundException;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Database\Fixtures\Models\Administration\Billing\TransformsToResourceTestNestedModel;
use Hypervel\Tests\Database\Fixtures\Models\TransformsToResourceTestModelInModelsNamespace;

class TransformsToResourceTest extends TestCase
{
    public function testToResourceWithExplicitClass(): void
    {
        $model = new TransformsToResourceTestModel;
        $resource = $model->toResource(TransformsToResourceTestResource::class);

        $this->assertInstanceOf(TransformsToResourceTestResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }

    public function testToResourceThrowsExceptionWhenResourceCannotBeFound(): void
    {
        $this->expectException(ResourceClassNotFoundException::class);
        $this->expectExceptionMessageIs('Failed to find resource class for model [Hypervel\Tests\Database\Eloquent\Concerns\TransformsToResourceTestModel].');

        $model = new TransformsToResourceTestModel;
        $model->toResource();
    }

    public function testToResourceUsesUseResourceAttribute(): void
    {
        $model = new TransformsToResourceTestModelWithAttribute;
        $resource = $model->toResource();

        $this->assertInstanceOf(TransformsToResourceTestResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }

    public function testGuessedResourceIsRememberedForTheModelClass(): void
    {
        TransformsToResourceTestCountingModel::$guesses = 0;

        $first = (new TransformsToResourceTestCountingModel)->toResource();
        $second = (new TransformsToResourceTestCountingModel)->toResource();

        $this->assertInstanceOf(TransformsToResourceTestResource::class, $first);
        $this->assertInstanceOf(TransformsToResourceTestResource::class, $second);
        $this->assertSame(1, TransformsToResourceTestCountingModel::$guesses);

        Model::flushState();
        (new TransformsToResourceTestCountingModel)->toResource();

        $this->assertSame(2, TransformsToResourceTestCountingModel::$guesses);
    }

    public function testMissingResourceIsRememberedAndStillReportsTheModel(): void
    {
        TransformsToResourceTestUnmappedCountingModel::$guesses = 0;

        foreach ([new TransformsToResourceTestUnmappedCountingModel, new TransformsToResourceTestUnmappedCountingModel] as $model) {
            try {
                $model->toResource();
                $this->fail('Expected the resource guess to fail.');
            } catch (ResourceClassNotFoundException $exception) {
                $this->assertSame($model, $exception->getModel());
            }
        }

        $this->assertSame(1, TransformsToResourceTestUnmappedCountingModel::$guesses);
    }

    public function testGuessResourceNameReturnsEmptyArrayForNonModelsNamespace(): void
    {
        // Model not in a \Models\ namespace
        $result = TransformsToResourceTestModel::guessResourceName();

        $this->assertSame([], $result);
    }

    public function testGuessResourceNameReturnsCorrectNamesForModelsNamespace(): void
    {
        // This model is in a \Models\ namespace
        $result = TransformsToResourceTestModelInModelsNamespace::guessResourceName();

        $this->assertSame([
            'Hypervel\Tests\Database\Fixtures\Http\Resources\TransformsToResourceTestModelInModelsNamespaceResource',
            'Hypervel\Tests\Database\Fixtures\Http\Resources\TransformsToResourceTestModelInModelsNamespace',
        ], $result);
    }

    public function testGuessResourceNamePreservesTheFullNestedModelNamespace(): void
    {
        $result = TransformsToResourceTestNestedModel::guessResourceName();

        $this->assertSame([
            'Hypervel\Tests\Database\Fixtures\Http\Resources\Administration\Billing\TransformsToResourceTestNestedModelResource',
            'Hypervel\Tests\Database\Fixtures\Http\Resources\Administration\Billing\TransformsToResourceTestNestedModel',
        ], $result);
    }

    public function testExplicitResourceTakesPrecedenceOverAttribute(): void
    {
        $model = new TransformsToResourceTestModelWithAttribute;
        $resource = $model->toResource(TransformsToResourceTestAlternativeResource::class);

        // Explicit class should be used, not the attribute
        $this->assertInstanceOf(TransformsToResourceTestAlternativeResource::class, $resource);
        $this->assertSame($model, $resource->resource);
    }
}

// Test fixtures

class TransformsToResourceTestModel extends Model
{
    protected ?string $table = 'test_models';
}

#[UseResource(TransformsToResourceTestResource::class)]
class TransformsToResourceTestModelWithAttribute extends Model
{
    protected ?string $table = 'test_models';
}

class TransformsToResourceTestCountingModel extends Model
{
    public static int $guesses = 0;

    public static function guessResourceName(): array
    {
        ++static::$guesses;

        return [TransformsToResourceTestResource::class];
    }
}

class TransformsToResourceTestUnmappedCountingModel extends Model
{
    public static int $guesses = 0;

    public static function guessResourceName(): array
    {
        ++static::$guesses;

        return [];
    }
}

class TransformsToResourceTestResource extends JsonResource
{
}

class TransformsToResourceTestAlternativeResource extends JsonResource
{
}
