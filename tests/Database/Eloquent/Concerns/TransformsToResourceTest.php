<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Concerns;

use Hypervel\Context\RequestContext;
use Hypervel\Database\Eloquent\Attributes\UseResource;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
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

    public function testCustomResourceGuessesFollowTheCurrentRequestAfterMissesAndHits(): void
    {
        $model = new TransformsToResourceTestVersionedModel;
        RequestContext::set(Request::create('/'));

        try {
            $model->toResource();
            $this->fail('Expected the resource guess to fail.');
        } catch (ResourceClassNotFoundException $exception) {
            $this->assertSame($model, $exception->getModel());
        }

        RequestContext::set(Request::create('/v1'));
        $this->assertInstanceOf(TransformsToResourceTestResource::class, $model->toResource());
        RequestContext::set(Request::create('/v2'));
        $this->assertInstanceOf(TransformsToResourceTestAlternativeResource::class, $model->toResource());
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

class TransformsToResourceTestVersionedModel extends Model
{
    public static function guessResourceName(): array
    {
        return match (RequestContext::get()->path()) {
            'v1' => [TransformsToResourceTestResource::class],
            'v2' => [TransformsToResourceTestAlternativeResource::class],
            default => [],
        };
    }
}

class TransformsToResourceTestResource extends JsonResource
{
}

class TransformsToResourceTestAlternativeResource extends JsonResource
{
}
