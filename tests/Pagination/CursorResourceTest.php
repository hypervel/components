<?php

declare(strict_types=1);

namespace Hypervel\Tests\Pagination;

use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Tests\Pagination\Fixtures\Models\CursorResourceTestModel;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function class_alias;

class CursorResourceTest extends TestCase
{
    public function testItCanTransformToExplicitResource(): void
    {
        $paginator = new CursorResourceTestPaginator([
            new CursorResourceTestModel,
        ], 1);

        $resource = $paginator->toResourceCollection(CursorResourceTestResource::class);

        $this->assertInstanceOf(JsonResource::class, $resource);
    }

    public function testItThrowsExceptionWhenResourceCannotBeFound(): void
    {
        $this->expectExceptionObject(new LogicException('Failed to find resource class for model [Hypervel\Tests\Pagination\Fixtures\Models\CursorResourceTestModel].'));

        $paginator = new CursorResourceTestPaginator([
            new CursorResourceTestModel,
        ], 1);

        $paginator->toResourceCollection();
    }

    #[RunInSeparateProcess]
    public function testItCanGuessResourceWhenNotProvided(): void
    {
        $paginator = new CursorResourceTestPaginator([
            new CursorResourceTestModel,
        ], 1);

        class_alias(CursorResourceTestResource::class, 'Hypervel\Tests\Pagination\Fixtures\Http\Resources\CursorResourceTestModelResource');

        $resource = $paginator->toResourceCollection();

        $this->assertInstanceOf(JsonResource::class, $resource);

        $keyedPaginator = new CursorResourceTestPaginator([
            'model-key' => new CursorResourceTestModel,
        ], 1);

        $keyedResource = $keyedPaginator->toResourceCollection();

        $this->assertInstanceOf(JsonResource::class, $keyedResource);
    }
}

class CursorResourceTestResource extends JsonResource
{
}

class CursorResourceTestPaginator extends CursorPaginator
{
}
