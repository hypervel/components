<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\JsonEncodingException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\AnonymousResourceCollection;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Http\Resources\MissingValue;
use Hypervel\Support\ClassInvoker;
use Hypervel\Support\UndefinedValue;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function json_decode;
use function json_last_error;

class JsonResourceTest extends TestCase
{
    public function testPlainResourceRejectsJsonApiFieldLists(): void
    {
        $resource = new class(['name' => 'Ada', 'internal_note' => 'private']) extends JsonResource {
            public array $attributes = ['name'];
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('toArray()');
        $resource->resolve(Request::create('/'));
    }

    public function testJsonResourceNullAttributes(): void
    {
        $model = new class extends Model {
        };

        $model->setAttribute('relation_sum_column', null);
        $model->setAttribute('relation_count', null);
        $model->setAttribute('relation_exists', null);

        $resource = new JsonResource($model);

        $this->assertNotInstanceOf(MissingValue::class, $resource->whenAggregated('relation', 'column', 'sum'));
        $this->assertNotInstanceOf(MissingValue::class, $resource->whenCounted('relation'));
        $this->assertNotInstanceOf(MissingValue::class, $resource->whenExistsLoaded('relation'));

        $this->assertNull($resource->whenAggregated('relation', 'column', 'sum'));
        $this->assertNull($resource->whenCounted('relation'));
        $this->assertNull($resource->whenExistsLoaded('relation'));
    }

    public function testConditionalAttributeHelpersDistinguishOmittedValueFromExplicitPayloads(): void
    {
        $model = new class extends Model {
            protected array $appends = ['preview'];

            /**
             * Return the appended preview flag.
             */
            public function getPreviewAttribute(): bool
            {
                return false;
            }
        };

        $model->setRawAttributes([
            'flag' => false,
            'posts_exists' => false,
        ]);

        $resource = new JsonResource($model);
        $invoker = new ClassInvoker($resource);

        $missing = new MissingValue;
        $undefined = new UndefinedValue;

        $this->assertFalse($resource->whenHas('flag', default: 'absent'));
        $this->assertSame('lazy', $resource->whenHas('missing', default: fn (): string => 'lazy'));
        $this->assertNull($resource->whenHas('flag', null, 'absent'));
        $this->assertSame($missing, $resource->whenHas('flag', $missing, 'absent'));
        $this->assertSame($undefined, $resource->whenHas('flag', $undefined, 'absent'));
        $this->assertSame('no', $resource->whenHas('flag', fn (bool $value): string => $value ? 'yes' : 'no', 'absent'));

        $this->assertFalse($invoker->whenAppended('preview', default: 'missing'));
        $this->assertSame('lazy', $invoker->whenAppended('other', default: fn (): string => 'lazy'));
        $this->assertNull($invoker->whenAppended('preview', null, 'missing'));
        $this->assertSame($missing, $invoker->whenAppended('preview', $missing, 'missing'));
        $this->assertSame($undefined, $invoker->whenAppended('preview', $undefined, 'missing'));
        $this->assertSame('custom', $invoker->whenAppended('preview', fn (): string => 'custom', 'missing'));

        $this->assertFalse($resource->whenExistsLoaded('posts', default: 'missing'));
        $this->assertSame('lazy', $resource->whenExistsLoaded('comments', default: fn (): string => 'lazy'));
        $this->assertNull($resource->whenExistsLoaded('posts', null, 'missing'));
        $this->assertSame($missing, $resource->whenExistsLoaded('posts', $missing, 'missing'));
        $this->assertSame($undefined, $resource->whenExistsLoaded('posts', $undefined, 'missing'));
        $this->assertSame('no', $resource->whenExistsLoaded('posts', fn (bool $exists): string => $exists ? 'yes' : 'no', 'missing'));
    }

    public function testTransformedRelationshipAggregateHelpersReadAttributeOnce(): void
    {
        $model = new class extends Model {
            /** @var array<string, int> */
            public array $reads = [];

            /**
             * Count attribute reads on the model.
             */
            public function getAttribute(string $key): mixed
            {
                $this->reads[$key] = ($this->reads[$key] ?? 0) + 1;

                return parent::getAttribute($key);
            }
        };

        $model->setRawAttributes([
            'posts_count' => 0,
            'posts_sum_votes' => 0,
            'posts_exists' => false,
        ]);

        $resource = new JsonResource($model);

        $this->assertSame('0', $resource->whenCounted('posts', fn (int $count): string => (string) $count, 'missing'));
        $this->assertSame('0', $resource->whenAggregated('posts', 'votes', 'sum', fn (int $sum): string => (string) $sum, 'missing'));
        $this->assertSame('no', $resource->whenExistsLoaded('posts', fn (bool $exists): string => $exists ? 'yes' : 'no', 'missing'));

        $this->assertSame([
            'posts_count' => 1,
            'posts_sum_votes' => 1,
            'posts_exists' => 1,
        ], $model->reads);
    }

    public function testJsonResourceToJsonSucceedsWithPriorErrors(): void
    {
        Container::getInstance()->instance('request', Request::create('/'));

        $resource = new JsonResource(['foo' => 'bar']);

        // Simulate a JSON error
        json_decode('{');
        $this->assertNotSame(JSON_ERROR_NONE, json_last_error());

        $this->assertSame('{"foo":"bar"}', $resource->toJson(JSON_THROW_ON_ERROR));
    }

    #[DataProvider('nonModelInvalidJsonPayloads')]
    public function testJsonResourceToJsonThrowsEncodingExceptionForNonModelPayloads(JsonResource $resource, string $resourceClass): void
    {
        Container::getInstance()->instance('request', Request::create('/'));

        $this->expectException(JsonEncodingException::class);
        $this->expectExceptionMessageIs(
            'Error encoding resource [' . $resourceClass . '] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded'
        );

        $resource->toJson();
    }

    /**
     * Provide array and collection resources with invalid UTF-8.
     */
    public static function nonModelInvalidJsonPayloads(): array
    {
        return [
            'array' => [new JsonResource(['invalid' => "\xff"]), JsonResource::class],
            'collection' => [JsonResource::collection([['invalid' => "\xff"]]), AnonymousResourceCollection::class],
        ];
    }

    public function testJsonResourceToJsonThrowsEncodingExceptionWithModelDetails(): void
    {
        Container::getInstance()->instance('request', Request::create('/'));

        $model = new class extends Model {
        };
        $model->setRawAttributes(['id' => 42, 'invalid' => "\xff"]);

        $this->expectException(JsonEncodingException::class);
        $this->expectExceptionMessageIs(
            'Error encoding resource [' . JsonResource::class . '] with model [' . $model::class . '] with ID [42] to JSON: Malformed UTF-8 characters, possibly incorrectly encoded'
        );

        (new JsonResource($model))->toJson();
    }

    public function testJsonResourceToPrettyPrint(): void
    {
        Container::getInstance()->instance('request', Request::create('/'));

        $resource = new JsonResource(['foo' => 'bar', 'bar' => 'foo', 'number' => 123]);

        $results = $resource->toPrettyJson();
        $expected = $resource->toJson(JSON_PRETTY_PRINT);

        $this->assertJsonStringEqualsJsonString($expected, $results);
        $this->assertSame($expected, $results);
        $this->assertStringContainsString("\n", $results);
        $this->assertStringContainsString('    ', $results);

        $results = $resource->toPrettyJson(JSON_NUMERIC_CHECK);
        $this->assertStringContainsString("\n", $results);
        $this->assertStringContainsString('    ', $results);
        $this->assertStringContainsString('"number": 123', $results);
    }

    public function testResourceCollectionConvertsASharedRelatedModelOnce(): void
    {
        $author = new class extends Model {
            public int $conversions = 0;

            public function attributesToArray(): array
            {
                ++$this->conversions;

                return parent::attributesToArray();
            }
        };
        $author->setRawAttributes(['name' => 'Taylor']);
        $posts = new Collection;

        foreach ([1, 2, 3] as $id) {
            $posts->push((new class extends Model {
            })->setRawAttributes(['id' => $id])->setRelation('author', $author));
        }

        $this->assertSame([
            ['id' => 1, 'author' => ['name' => 'Taylor']],
            ['id' => 2, 'author' => ['name' => 'Taylor']],
            ['id' => 3, 'author' => ['name' => 'Taylor']],
        ], JsonResource::collection($posts)->resolve(Request::create('/')));
        $this->assertSame(1, $author->conversions);
    }
}
