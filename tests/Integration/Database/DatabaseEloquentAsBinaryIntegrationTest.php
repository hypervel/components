<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\InvalidCursorException;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

use function array_push;
use function array_reverse;
use function array_values;
use function count;
use function ftell;
use function fwrite;
use function in_array;
use function is_resource;
use function mb_check_encoding;
use function rewind;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function stream_get_contents;

class DatabaseEloquentAsBinaryIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create the tables before the transaction to avoid implicit commits on MySQL.
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        Schema::create('binary_identifiers', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('counter')->default(0);
            $table->binary('uuid', length: 16, fixed: true)->unique();
            $table->binary('ulid', length: 16, fixed: true);
            $table->integer('parent_id')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('binary_primary_keys', function (Blueprint $table): void {
            $table->binary('id', length: 16, fixed: true)->primary();
            $table->string('name');
            $table->integer('counter')->default(0);
            $table->timestamp('deleted_at')->nullable();
            $table->integer('identifier_id')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('binary_touch_links', function (Blueprint $table): void {
            $table->integer('parent_id');
            $table->binary('related_uuid', length: 16, fixed: true);
        });
    }

    public function testBinaryIdentifiersRoundTripAcrossModelAndQueryBuilderWritePaths(): void
    {
        $nulAndInvalidUtf8Uuid = '00ff7f80-4048-43c2-b80b-40491d165946';
        $backslashUlid = '2WBHE5RQ2WBHE5RQ2WBHE5RQ2W';
        $nulAndInvalidUtf8UuidBytes = Uuid::fromString($nulAndInvalidUtf8Uuid)->toBinary();
        $backslashUlidBytes = Ulid::fromString($backslashUlid)->toBinary();

        $this->assertStringContainsString("\x00", $nulAndInvalidUtf8UuidBytes);
        $this->assertFalse(mb_check_encoding($nulAndInvalidUtf8UuidBytes, 'UTF-8'));
        $this->assertSame(str_repeat('\\', 16), $backslashUlidBytes);

        $model = AsBinaryIdentifierModel::create([
            'uuid' => $nulAndInvalidUtf8Uuid,
            'ulid' => $backslashUlid,
        ]);

        $this->assertSame($nulAndInvalidUtf8UuidBytes, $model->getAttributes()['uuid']);
        $this->assertSame($backslashUlidBytes, $model->getAttributes()['ulid']);
        $this->assertSame($nulAndInvalidUtf8UuidBytes, $model->getRawOriginal('uuid'));
        $this->assertSame($backslashUlidBytes, $model->getRawOriginal('ulid'));

        $created = AsBinaryIdentifierModel::query()->findOrFail($model->getKey());

        $this->assertSame($nulAndInvalidUtf8Uuid, $created->uuid);
        $this->assertSame($nulAndInvalidUtf8Uuid, $created->uuid);
        $this->assertSame($backslashUlid, $created->ulid);
        $this->assertSame($backslashUlid, $created->ulid);

        $structuralUuid = '21107c1e-6448-43c2-b80b-40491d165946';
        $structuralUuidBytes = Uuid::fromString($structuralUuid)->toBinary();
        $model->uuid = $structuralUuid;

        $this->assertTrue($model->save());
        $this->assertSame($structuralUuidBytes, $model->getAttributes()['uuid']);
        $this->assertSame($structuralUuidBytes, $model->getRawOriginal('uuid'));
        $this->assertSame($structuralUuidBytes, $model->getChanges()['uuid']);

        $updated = AsBinaryIdentifierModel::query()->findOrFail($model->getKey());

        $this->assertSame($structuralUuid, $updated->uuid);
        $this->assertSame($backslashUlid, $updated->ulid);

        $nilUuid = '00000000-0000-0000-0000-000000000000';
        $nilUlid = '00000000000000000000000000';
        $nil = AsBinaryIdentifierModel::create([
            'uuid' => $nilUuid,
            'ulid' => $nilUlid,
        ]);
        $hydratedNil = AsBinaryIdentifierModel::query()->findOrFail($nil->getKey());

        $this->assertSame($nilUuid, $hydratedNil->uuid);
        $this->assertSame($nilUlid, $hydratedNil->ulid);

        if (in_array($model->getConnection()->getDriverName(), ['mariadb', 'pgsql', 'sqlite'], true)) {
            $saveOrIgnoreUuid = '550e8400-e29b-41d4-a716-446655440000';
            $saveOrIgnoreUlid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
            $saveOrIgnoreUuidBytes = Uuid::fromString($saveOrIgnoreUuid)->toBinary();
            $saveOrIgnore = new AsBinaryIdentifierModel([
                'uuid' => $saveOrIgnoreUuid,
                'ulid' => $saveOrIgnoreUlid,
            ]);

            $this->assertTrue($saveOrIgnore->saveOrIgnore());
            $this->assertSame($saveOrIgnoreUuidBytes, $saveOrIgnore->getAttributes()['uuid']);
            $this->assertSame($saveOrIgnoreUuidBytes, $saveOrIgnore->getRawOriginal('uuid'));

            $hydratedSaveOrIgnore = AsBinaryIdentifierModel::query()
                ->where('uuid', new BinaryParameter($saveOrIgnoreUuidBytes))
                ->firstOrFail();

            $this->assertSame($saveOrIgnoreUuid, $hydratedSaveOrIgnore->uuid);
            $this->assertSame($saveOrIgnoreUlid, $hydratedSaveOrIgnore->ulid);
        }

        $found = AsBinaryIdentifierModel::query()
            ->where('uuid', new BinaryParameter($structuralUuidBytes))
            ->firstOrFail();

        $this->assertSame($structuralUuid, $found->uuid);
        $this->assertSame($backslashUlid, $found->ulid);

        $bulkUpdateUlid = '01BX5ZZKBKACTAV9WEVGEMMVRZ';
        $bulkUpdateUlidBytes = Ulid::fromString($bulkUpdateUlid)->toBinary();

        $this->assertSame(1, AsBinaryIdentifierModel::query()
            ->where('uuid', new BinaryParameter($structuralUuidBytes))
            ->update(['ulid' => new BinaryParameter($bulkUpdateUlidBytes)]));

        $bulkUpdated = AsBinaryIdentifierModel::query()->findOrFail($model->getKey());

        $this->assertSame($structuralUuid, $bulkUpdated->uuid);
        $this->assertSame($bulkUpdateUlid, $bulkUpdated->ulid);

        $upsertUuid = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';
        $upsertUlid = '01H00000000000000000000000';
        $upsertUuidBytes = Uuid::fromString($upsertUuid)->toBinary();
        $upsertUlidBytes = Ulid::fromString($upsertUlid)->toBinary();

        AsBinaryIdentifierModel::query()->upsert([
            [
                'uuid' => new BinaryParameter($upsertUuidBytes),
                'ulid' => new BinaryParameter($upsertUlidBytes),
            ],
        ], ['uuid'], ['ulid']);

        $upserted = AsBinaryIdentifierModel::query()
            ->where('uuid', new BinaryParameter($upsertUuidBytes))
            ->firstOrFail();

        $this->assertSame($upsertUuid, $upserted->uuid);
        $this->assertSame($upsertUlid, $upserted->ulid);
    }

    #[TestWith(['increment'])]
    #[TestWith(['decrement'])]
    #[TestWith(['incrementEach'])]
    #[TestWith(['decrementEach'])]
    public function testIncrementAndDecrementBindBinaryExtraAttributes(string $method): void
    {
        $model = AsBinaryIdentifierModel::create([
            'counter' => 10,
            'uuid' => '00000000-0000-0000-0000-000000000001',
            'ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        ]);
        $uuid = '00ff7f80-4048-43c2-b80b-40491d165946';
        $extra = ['uuid' => $uuid];

        str_ends_with($method, 'Each')
            ? $model->{$method}(['counter' => 1], $extra)
            : $model->{$method}('counter', 1, $extra);

        $this->assertTrue(AsBinaryIdentifierModel::query()
            ->where('uuid', new BinaryParameter(Uuid::fromString($uuid)->toBinary()))
            ->exists());
        $this->assertFalse($model->isDirty('uuid'));
        $this->assertSame($uuid, $model->fresh()->uuid);
    }

    #[TestWith(['through'])]
    #[TestWith(['pivot'])]
    public function testRelationTouchBindsFrameworkSelectedBinaryKeys(string $kind): void
    {
        $parent = AsBinaryIdentifierModel::create([
            'uuid' => '00000000-0000-0000-0000-000000000001',
            'ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        ]);
        $intermediate = TouchingAsBinaryIdentifierModel::create([
            'uuid' => '00ff7f80-4048-43c2-b80b-40491d165946',
            'ulid' => '2WBHE5RQ2WBHE5RQ2WBHE5RQ2W',
            'parent_id' => $parent->getKey(),
            'updated_at' => '2000-01-01 00:00:00',
        ]);

        if ($kind === 'through') {
            $related = TouchingAsBinaryPrimaryKeyModel::create([
                'id' => $intermediate->uuid,
                'name' => 'related',
                'identifier_id' => $intermediate->getKey(),
                'updated_at' => '2000-01-01 00:00:00',
            ]);
            $relation = $parent->hasManyThrough(TouchingAsBinaryPrimaryKeyModel::class, AsBinaryIdentifierModel::class, 'parent_id', 'identifier_id');
        } else {
            $related = $intermediate;
            $parent->getConnection()->table('binary_touch_links')->insert([
                'parent_id' => $parent->getKey(),
                'related_uuid' => new BinaryParameter($related->getRawOriginal('uuid')),
            ]);
            $relation = $parent->belongsToMany(TouchingAsBinaryIdentifierModel::class, 'binary_touch_links', 'parent_id', 'related_uuid', 'id', 'uuid');
        }

        $this->assertTrue($relation->sole()->is($related));

        $relation->touch();

        $this->assertNotSame('2000-01-01 00:00:00', $related->fresh()->getRawOriginal('updated_at'));
        $this->assertNull($parent->fresh()->getRawOriginal('updated_at'));
    }

    #[DataProvider('fillAndInsertMethods')]
    public function testBinaryIdentifiersRoundTripThroughFillAndInsert(string $method): void
    {
        $uuid = '00ff7f80-4048-43c2-b80b-40491d165946';
        $ulid = '2WBHE5RQ2WBHE5RQ2WBHE5RQ2W';
        $attributes = ['uuid' => $uuid, 'ulid' => $ulid];

        AsBinaryIdentifierModel::query()->{$method}(
            $method === 'fillAndInsertGetId' ? $attributes : [$attributes]
        );

        $model = AsBinaryIdentifierModel::query()
            ->where('uuid', new BinaryParameter(Uuid::fromString($uuid)->toBinary()))
            ->where('ulid', new BinaryParameter(Ulid::fromString($ulid)->toBinary()))
            ->sole();

        $this->assertSame($uuid, $model->uuid);
        $this->assertSame($ulid, $model->ulid);
    }

    /**
     * Provide the insert methods that prepare model attributes.
     */
    public static function fillAndInsertMethods(): array
    {
        return [
            'insert' => ['fillAndInsert'],
            'insert or ignore' => ['fillAndInsertOrIgnore'],
            'insert and get ID' => ['fillAndInsertGetId'],
        ];
    }

    public function testFillAndInsertGetIdReturnsTheDecodedBinaryKey(): void
    {
        $uuid = '00ff7f80-4048-43c2-b80b-40491d165946';
        $id = AsBinaryPrimaryKeyModel::query()->fillAndInsertGetId(['id' => $uuid, 'name' => 'test']);

        $this->assertSame($uuid, $id);
        $this->assertSame($id, AsBinaryPrimaryKeyModel::sole()->getKey());
    }

    public function testFactoryInsertPreparesGeneratedAndSuppliedBinaryPrimaryKeys(): void
    {
        $suppliedId = '00ff7f80-4048-43c2-b80b-40491d165946';

        (new AsBinaryPrimaryKeyFactory)->forEachSequence(
            ['name' => 'generated'],
            ['name' => 'supplied', 'id' => $suppliedId],
        )->insert();

        $models = AsBinaryFactoryPrimaryKeyModel::query()->get()->keyBy('name');

        $this->assertCount(2, $models);
        $this->assertTrue(Str::isUuid($models['generated']->id));
        $this->assertSame($suppliedId, $models['supplied']->id);

        foreach ($models as $name => $model) {
            $key = new BinaryParameter(Uuid::fromString($model->id)->toBinary());

            $this->assertSame($name, AsBinaryFactoryPrimaryKeyModel::query()->whereKey($key)->sole()->name);
        }
    }

    #[TestWith(['chunkById', false])]
    #[TestWith(['chunkByIdDesc', true])]
    #[TestWith(['lazyById', false])]
    #[TestWith(['lazyByIdDesc', true])]
    public function testBinaryPrimaryKeysCanBePaged(string $method, bool $descending): void
    {
        $ids = [
            '00000000-0000-0000-0000-000000000001',
            '00000000-0000-0000-0000-000000000002',
            '00000000-0000-0000-0000-000000000003',
        ];

        foreach ($ids as $id) {
            AsBinaryPrimaryKeyModel::create(['id' => $id, 'name' => $id]);
        }

        $query = AsBinaryPrimaryKeyModel::query();
        $actual = [];

        if (str_starts_with($method, 'lazy')) {
            $actual = $query->{$method}(2)->take(4)->pluck('id')->all();
        } else {
            $query->{$method}(2, function (Collection $models) use (&$actual): bool {
                array_push($actual, ...$models->pluck('id')->all());

                return count($actual) < 4;
            });
        }

        $this->assertSame($descending ? array_reverse($ids) : $ids, $actual);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBinaryPrimaryKeysCanBeCursorPaginatedInBothDirections(bool $aliased): void
    {
        $ids = [
            '00000000-0000-0000-0000-000000000001',
            '00000000-0000-0000-0000-000000000002',
            '00000000-0000-0000-0000-000000000003',
        ];

        foreach ($ids as $id) {
            AsBinaryPrimaryKeyModel::create(['id' => $id, 'name' => $id]);
        }

        if (! $aliased) {
            $bytes = Uuid::fromString($ids[1])->toBinary();
            $stream = fopen('php://memory', 'w+');

            try {
                fwrite($stream, $bytes);
                rewind($stream);

                foreach ([new BinaryParameter($bytes), $stream] as $parameter) {
                    $explicit = AsBinaryPrimaryKeyModel::query()->orderBy('id')
                        ->cursorPaginate(2, cursor: new Cursor(['id' => $parameter]));

                    $this->assertSame([$ids[2]], $explicit->pluck('id')->all());
                }
            } finally {
                fclose($stream);
            }
        }

        $query = fn () => $aliased
            ? AsBinaryPrimaryKeyModel::query()->from('binary_primary_keys as identifiers')->orderBy('identifiers.id')
            : AsBinaryPrimaryKeyModel::query();
        $first = $query()->cursorPaginate(2);
        $next = $query()->cursorPaginate(2, cursor: $first->nextCursor()->encode());

        $this->assertSame([$ids[2]], $next->pluck('id')->all());

        $previous = $query()->cursorPaginate(2, cursor: $next->previousCursor()->encode());

        $this->assertSame([$ids[0], $ids[1]], $previous->pluck('id')->all());
    }

    #[TestWith(['not-a-uuid'])]
    #[TestWith([''])]
    #[TestWith([123])]
    #[TestWith([true])]
    public function testClientCursorWithAnInvalidBinaryKeyIsRejected(mixed $value): void
    {
        $cursor = (new Cursor(['id' => $value]))->encode();

        $this->expectException(InvalidCursorException::class);
        $this->expectExceptionMessageIs('The cursor holds a value this page cannot use.');

        AsBinaryPrimaryKeyModel::query()->orderBy('id')->cursorPaginate(2, cursor: $cursor);
    }

    public function testCursorPaginationUsesBinaryCastsAddedByGlobalScopes(): void
    {
        $ids = [
            '00000000-0000-0000-0000-000000000001',
            '00000000-0000-0000-0000-000000000002',
        ];

        foreach ($ids as $id) {
            AsBinaryPrimaryKeyModel::create(['id' => $id, 'name' => $id]);
        }

        $query = fn () => ScopedAsBinaryPrimaryKeyModel::query()->withGlobalScope('binary-id', function (Builder $builder): void {
            $builder->withCasts(['id' => AsBinary::uuid()]);
        });

        $first = $query()->cursorPaginate(1);
        $nextQuery = $query();
        $second = $nextQuery->cursorPaginate(1, cursor: $first->nextCursor()->encode());

        $this->assertSame([$ids[0]], $first->pluck('id')->all());
        $this->assertSame([$ids[1]], $second->pluck('id')->all());
        $this->assertSame([$ids[1]], $nextQuery->get()->pluck('id')->all());
        $this->assertNull($second->nextCursor());
        $this->assertSame([$ids[0]], $query()->cursorPaginate(1, cursor: $second->previousCursor()->encode())->pluck('id')->all());
    }

    public function testCompoundCursorPaginationPreservesBinaryEqualityAcrossUnions(): void
    {
        foreach ([1, 2, 3] as $id) {
            AsBinaryIdentifierModel::create([
                'id' => $id,
                'uuid' => '00000000-0000-0000-0000-00000000000' . $id,
                'ulid' => $id < 3 ? '00000000000000000000000001' : '00000000000000000000000002',
            ]);
        }

        $actual = [];
        $cursor = null;

        for ($page = 0; $page < 4; ++$page) {
            $query = AsBinaryIdentifierModel::query()->where('id', 1)
                ->unionAll(AsBinaryIdentifierModel::query()->where('id', 2))
                ->unionAll(AsBinaryIdentifierModel::query()->where('id', 3))
                ->orderBy('ulid')
                ->orderBy('id');
            $results = $query->cursorPaginate(1, cursor: $cursor);
            array_push($actual, ...$results->pluck('id')->all());
            $cursor = $results->nextCursor()?->encode();

            if ($cursor === null) {
                break;
            }
        }

        $this->assertSame([1, 2, 3], $actual);
    }

    public function testExcludingABinaryKeyModelProtectsItFromDeletion(): void
    {
        $first = AsBinaryPrimaryKeyModel::create(['id' => '00ff7f80-4048-43c2-b80b-40491d165946', 'name' => 'first']);
        $second = AsBinaryPrimaryKeyModel::create(['id' => '11ff7f80-4048-43c2-b80b-40491d165946', 'name' => 'second']);

        $first->id = $second->id;
        $this->assertSame('second', AsBinaryPrimaryKeyModel::findOrFail($first)->name);
        $this->assertSame(['first'], AsBinaryPrimaryKeyModel::query()->except([$first])->pluck('name')->all());
        $this->assertSame(1, AsBinaryPrimaryKeyModel::whereKeyNot($first)->delete());
        $this->assertSame('second', AsBinaryPrimaryKeyModel::sole()->name);
    }

    public function testBinaryKeysInModelCollections(): void
    {
        $model = SoftDeletingAsBinaryPrimaryKeyModel::create(['id' => '00ff7f80-4048-43c2-b80b-40491d165946', 'name' => 'first']);
        $models = SoftDeletingAsBinaryPrimaryKeyModel::all();

        $this->assertSame([$model->id], SoftDeletingAsBinaryPrimaryKeyModel::findOrFail($models)->modelKeys());
        $this->assertSame(1, $models->toQuery()->update(['name' => 'updated']));
        $this->assertSame('updated', $models->fresh()->sole()->name);
        $this->assertSame(0, $models->loadCount('identifier')->sole()->identifier_count);
        $this->assertModelExists($model);
        $this->assertNotSoftDeleted($model);
        $this->assertSame(1, SoftDeletingAsBinaryPrimaryKeyModel::destroy($models));
        $this->assertSoftDeleted($model);
        $this->assertSame(1, SoftDeletingAsBinaryPrimaryKeyModel::forceDestroy($models));
        $this->assertModelMissing($model);
    }

    public function testMissingModelAssertionReportsAnExistingBinaryKey(): void
    {
        $model = AsBinaryPrimaryKeyModel::create(['id' => '00ff7f80-4048-43c2-b80b-40491d165946', 'name' => 'first']);

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('0x00ff7f80404843c2b80b40491d165946');
        $this->assertModelMissing($model);
    }

    public function testMissingBinaryKeysExcludeFoundRows(): void
    {
        $uuid = Uuid::fromString('00ff7f80-4048-43c2-b80b-40491d165946');
        AsBinaryPrimaryKeyModel::create(['id' => $uuid, 'name' => 'first']);
        $missing = new BinaryParameter(Uuid::fromString('11ff7f80-4048-43c2-b80b-40491d165946')->toBinary());

        foreach ([$missing, [new BinaryParameter($uuid->toBinary()), $missing]] as $ids) {
            try {
                AsBinaryPrimaryKeyModel::findOrFail($ids);
                $this->fail('Expected a missing model.');
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(['0x11ff7f80404843c2b80b40491d165946'], array_values($exception->getIds()));
            }
        }
    }

    public function testBinaryPrimaryKeysPreserveBindingIntentAcrossModelOperations(): void
    {
        $primaryId = '21107c1e-6448-43c2-b80b-40491d165946';
        $otherId = '550e8400-e29b-41d4-a716-446655440000';
        $softDeletedId = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';
        $primaryBytes = Uuid::fromString($primaryId)->toBinary();
        $otherBytes = Uuid::fromString($otherId)->toBinary();
        $softDeletedBytes = Uuid::fromString($softDeletedId)->toBinary();
        $primaryKey = new BinaryParameter($primaryBytes);
        $otherKey = new BinaryParameter($otherBytes);

        $model = AsBinaryPrimaryKeyModel::create([
            'id' => $primaryId,
            'name' => 'created',
        ]);
        AsBinaryPrimaryKeyModel::create([
            'id' => $otherId,
            'name' => 'other',
        ]);

        $this->assertSame($primaryBytes, $model->getAttributes()['id']);
        $this->assertSame($primaryBytes, $model->getRawOriginal('id'));
        $this->assertNotInstanceOf(BinaryParameter::class, $model->getAttributes()['id']);
        $this->assertSame('created', AsBinaryPrimaryKeyModel::query()->findOrFail($primaryKey)->name);
        $this->assertSame('created', AsBinaryPrimaryKeyModel::query()->whereKey($primaryKey)->value('name'));
        $this->assertSame(
            ['other'],
            AsBinaryPrimaryKeyModel::query()->whereKeyNot($primaryKey)->orderBy('name')->pluck('name')->all()
        );

        $model->name = 'updated';

        $this->assertTrue($model->save());
        $this->assertSame('updated', AsBinaryPrimaryKeyModel::query()->findOrFail($primaryKey)->name);

        $unsynced = new AsBinaryPrimaryKeyModel;
        $unsynced->setRawAttributes([
            'id' => $otherBytes,
            'name' => 'updated without an original',
            'counter' => 0,
        ]);
        $unsynced->exists = true;

        $this->assertTrue($unsynced->save());
        $this->assertSame('updated without an original', AsBinaryPrimaryKeyModel::query()->findOrFail($otherKey)->name);

        $hydrated = AsBinaryPrimaryKeyModel::query()->findOrFail($primaryKey);
        $hydrated->name = 'first hydrated update';
        $this->assertTrue($hydrated->save());
        $hydrated->name = 'second hydrated update';
        $this->assertTrue($hydrated->save());

        $originalKeyStream = $hydrated->getRawOriginal('id');

        if (is_resource($originalKeyStream)) {
            $this->assertSame(0, ftell($originalKeyStream));
        }

        $fresh = $hydrated->fresh();

        $this->assertNotNull($fresh);
        $this->assertSame('second hydrated update', $fresh->name);

        AsBinaryPrimaryKeyModel::query()->whereKey($primaryKey)->update(['name' => 'refreshed']);
        $hydrated->refresh();

        $this->assertSame('refreshed', $hydrated->name);
        $this->assertSame(1, $hydrated->increment('counter'));
        $this->assertSame(1, AsBinaryPrimaryKeyModel::query()->findOrFail($primaryKey)->counter);
        $this->assertSame(1, $hydrated->decrement('counter'));
        $this->assertSame(0, AsBinaryPrimaryKeyModel::query()->findOrFail($primaryKey)->counter);
        $this->assertNotInstanceOf(BinaryParameter::class, $hydrated->getAttributes()['id']);
        $this->assertNotInstanceOf(BinaryParameter::class, $hydrated->getRawOriginal('id'));

        $storedPrimaryKey = $model->getConnection()
            ->table('binary_primary_keys')
            ->where('id', $primaryKey)
            ->value('id');

        if (is_resource($storedPrimaryKey)) {
            $primaryKeyStream = $storedPrimaryKey;

            try {
                $storedPrimaryKey = stream_get_contents($primaryKeyStream, offset: 0);
            } finally {
                fclose($primaryKeyStream);
            }
        }

        $this->assertSame($primaryBytes, $storedPrimaryKey);
        $this->assertTrue($hydrated->delete());
        $this->assertNull(AsBinaryPrimaryKeyModel::query()->find($primaryKey));

        $softDeleted = SoftDeletingAsBinaryPrimaryKeyModel::create([
            'id' => $softDeletedId,
            'name' => 'soft deleted',
        ]);
        $softDeletedKey = new BinaryParameter($softDeletedBytes);

        $this->assertTrue($softDeleted->delete());
        $this->assertNotNull(SoftDeletingAsBinaryPrimaryKeyModel::withTrashed()->find($softDeletedKey));
        $this->assertTrue($softDeleted->forceDelete());
        $this->assertNull(SoftDeletingAsBinaryPrimaryKeyModel::withTrashed()->find($softDeletedKey));
    }
}

class AsBinaryIdentifierModel extends Model
{
    protected ?string $table = 'binary_identifiers';

    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'uuid' => AsBinary::uuid(),
            'ulid' => AsBinary::ulid(),
        ];
    }
}

class AsBinaryPrimaryKeyModel extends Model
{
    protected ?string $table = 'binary_primary_keys';

    protected array $guarded = [];

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public bool $timestamps = false;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'id' => AsBinary::uuid(),
        ];
    }
}

class TouchingAsBinaryIdentifierModel extends AsBinaryIdentifierModel
{
    public const ?string CREATED_AT = null;

    public bool $timestamps = true;
}

class TouchingAsBinaryPrimaryKeyModel extends AsBinaryPrimaryKeyModel
{
    public const ?string CREATED_AT = null;

    public bool $timestamps = true;
}

class ScopedAsBinaryPrimaryKeyModel extends AsBinaryPrimaryKeyModel
{
    /**
     * Leave cast selection to the query's global scope.
     */
    protected function casts(): array
    {
        return [];
    }
}

class AsBinaryFactoryPrimaryKeyModel extends AsBinaryPrimaryKeyModel
{
    use HasUuids;
}

class AsBinaryPrimaryKeyFactory extends Factory
{
    protected ?string $model = AsBinaryFactoryPrimaryKeyModel::class;

    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [];
    }
}

class SoftDeletingAsBinaryPrimaryKeyModel extends AsBinaryPrimaryKeyModel
{
    use SoftDeletes;

    /**
     * Get the identifier that owns this row.
     */
    public function identifier(): BelongsTo
    {
        return $this->belongsTo(AsBinaryIdentifierModel::class);
    }
}
