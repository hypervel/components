#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Author;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Chirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ObservedChirp;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

use function Hypervel\Coroutine\run;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$databasePath = tempnam(sys_get_temp_dir(), 'hypervel-eloquent-benchmark-');

if ($databasePath === false) {
    throw new RuntimeException('Cannot create the benchmark database.');
}

$application = null;

try {
    $application = Application::create(options: ['load_environment_variables' => false]);
    $application->make('config')->set('database.connections.benchmark', [
        'driver' => 'sqlite',
        'database' => $databasePath,
        'prefix' => '',
        'foreign_key_constraints' => true,
        'pool' => [
            'testing_enabled' => true,
            'min_retained_connections' => 0,
            'max_connections' => 2,
            'heartbeat_interval' => null,
            'idle_check_interval' => null,
        ],
    ]);

    // The same data as the public chirps workload: 10 authors and 200 chirps with stored UTC timestamps.
    run(function () use ($application): void {
        $schema = $application->make(DatabaseManager::class)->connection('benchmark')->getSchemaBuilder();

        $schema->create('authors', function (Blueprint $table): void {
            $table->id();
            $table->string('username');
            $table->timestamps();
        });

        $schema->create('chirps', function (Blueprint $table): void {
            $table->id();
            $table->string('text');
            $table->foreignId('author_id')->constrained();
            $table->timestamps();
        });

        $timestamp = '2026-01-01 00:00:00';

        for ($id = 1; $id <= 10; ++$id) {
            Author::query()->insert(['id' => $id, 'username' => "author{$id}", 'created_at' => $timestamp, 'updated_at' => $timestamp]);
        }

        for ($id = 1; $id <= 200; ++$id) {
            Chirp::query()->insert(['id' => $id, 'text' => "Chirp {$id}", 'author_id' => ($id - 1) % 10 + 1, 'created_at' => $timestamp, 'updated_at' => $timestamp]);
        }
    });

    // Fixtures are read on a scenario's first call, which the harness does not time.
    $fixtures = [];
    $chirps = static function (int $count, bool $withAuthor) use (&$fixtures): Collection {
        return $fixtures[$count . ($withAuthor ? '-author' : '')] ??= Chirp::query()
            ->when($withAuthor, fn ($query) => $query->with('author'))
            ->orderByDesc('id')
            ->limit($count)
            ->get();
    };

    $toArray = static fn (int $count, bool $withAuthor): Closure => static function (int $operations) use ($chirps, $count, $withAuthor): void {
        $collection = $chirps($count, $withAuthor);

        for ($index = 0; $index < $operations; ++$index) {
            $collection->toArray();
        }
    };

    $json = static fn (int $count): Closure => static function (int $operations) use ($chirps, $count): void {
        $collection = $chirps($count, true);

        for ($index = 0; $index < $operations; ++$index) {
            json_encode($collection, JSON_THROW_ON_ERROR);
        }
    };

    // Rows as the query builder returns them, hydrated through one builder as a query does.
    $hydrate = static function (string $model, int $count) use (&$fixtures): Closure {
        return static function (int $operations) use (&$fixtures, $model, $count): void {
            [$query, $rows] = $fixtures["rows-{$model}-{$count}"] ??= [$model::query(), array_map(
                static fn (int $id): object => (object) ['id' => $id, 'text' => "Chirp {$id}", 'author_id' => ($id - 1) % 10 + 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
                range(1, $count),
            )];

            for ($index = 0; $index < $operations; ++$index) {
                $query->hydrate($rows);
            }
        };
    };

    ObservedChirp::retrieved(static function (ObservedChirp $chirp): void {
    });

    MicroBenchmark::run([
        // One row is built on its own, as find() and first() do.
        'hydrate-1' => $hydrate(Chirp::class, 1),
        'hydrate-15' => $hydrate(Chirp::class, 15),
        'hydrate-100' => $hydrate(Chirp::class, 100),
        'hydrate-1000' => $hydrate(Chirp::class, 1000),
        'hydrate-listener-100' => $hydrate(ObservedChirp::class, 100),
        'collection-to-array-15' => $toArray(15, true),
        'collection-to-array-100' => $toArray(100, true),
        'collection-to-array-plain-100' => $toArray(100, false),
        // Every chirp holds its own author instance, as a hasOne relation gives.
        'collection-to-array-unshared-100' => static function (int $operations) use (&$fixtures): void {
            $collection = $fixtures['unshared'] ??= Chirp::query()->orderByDesc('id')->limit(100)->get()
                ->each(fn (Chirp $chirp) => $chirp->setRelation('author', Author::query()->find($chirp->author_id)));

            for ($index = 0; $index < $operations; ++$index) {
                $collection->toArray();
            }
        },
        // Ten authors, each with a collection of twenty chirps.
        'collection-to-array-nested' => static function (int $operations) use (&$fixtures): void {
            $collection = $fixtures['nested'] ??= Author::query()->with('chirps')->get();

            for ($index = 0; $index < $operations; ++$index) {
                $collection->toArray();
            }
        },
        // Every chirp holds an empty child collection, as a hasMany relation without rows gives.
        'collection-to-array-empty-children-100' => static function (int $operations) use (&$fixtures): void {
            $collection = $fixtures['empty-children'] ??= Chirp::query()->orderByDesc('id')->limit(100)->get()
                ->each(fn (Chirp $chirp) => $chirp->setRelation('replies', new Collection));

            for ($index = 0; $index < $operations; ++$index) {
                $collection->toArray();
            }
        },
        // Resources without a toArray() of their own return their model's array.
        'resource-collection-100' => static function (int $operations) use ($chirps, &$fixtures): void {
            [$resources, $request] = $fixtures['resources'] ??= [JsonResource::collection($chirps(100, true)), Request::create('/')];

            for ($index = 0; $index < $operations; ++$index) {
                $resources->resolve($request);
            }
        },
        'collection-json-15' => $json(15),
        'collection-json-100' => $json(100),
        'model-to-array' => static function (int $operations) use ($chirps): void {
            $chirp = $chirps(15, true)->first();

            for ($index = 0; $index < $operations; ++$index) {
                $chirp->toArray();
            }
        },
        'model-to-array-plain' => static function (int $operations) use ($chirps): void {
            $chirp = $chirps(15, false)->first();

            for ($index = 0; $index < $operations; ++$index) {
                $chirp->toArray();
            }
        },
    ]);
} finally {
    try {
        $application?->make(PoolManager::class)->purgeAll();
        $application?->terminate();
    } finally {
        unlink($databasePath);
    }
}
