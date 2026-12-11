#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Account;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Author;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Chirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\DefaultedChirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\GeneralAccount;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ObservedChirp;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Swoole\Runtime;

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

    // Accounts as a query returns them: a hidden password, a scalar and a date cast, and an accessor
    // for a value that is not stored. The settings column has a cast that only the general methods apply.
    $accounts = static fn (string $name, bool $withSettings = false, ?Closure $change = null, string $class = Account::class): Closure => static function (int $operations) use (&$fixtures, $name, $withSettings, $change, $class): void {
        $collection = $fixtures["accounts-{$name}"] ?? null;

        if ($collection === null) {
            $collection = $fixtures["accounts-{$name}"] = $class::hydrate(array_map(
                static fn (int $id): array => [
                    'id' => $id,
                    'name' => "Account {$id}",
                    'email' => "account{$id}@example.com",
                    'password' => 'secret',
                    'is_admin' => $id % 2,
                    'email_verified_at' => '2026-01-01 00:00:00',
                    'created_at' => '2026-01-01 00:00:00',
                    'updated_at' => '2026-01-01 00:00:00',
                ] + ($withSettings ? ['settings' => '{"theme":"dark","digest":true}'] : []),
                range(1, 100),
            ));

            if ($change !== null) {
                $change($collection);
            }
        }

        for ($index = 0; $index < $operations; ++$index) {
            $collection->toArray();
        }
    };

    // Authors as a belongsToMany relation returns them: each holds a pivot model of its own.
    $pivots = static fn (bool $hidden): Closure => static function (int $operations) use (&$fixtures, $hidden): void {
        $collection = $fixtures['pivots' . ($hidden ? '-hidden' : '')] ??= Author::hydrate(array_map(
            static fn (int $id): array => ['id' => $id, 'username' => "author{$id}", 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
            range(1, 100),
        ))->each(static function (Author $author) use ($hidden): void {
            $author->setRelation('pivot', Pivot::fromRawAttributes(new Chirp, ['chirp_id' => 1, 'author_id' => $author->id], 'author_chirp', true));
            $author->setHidden($hidden ? ['pivot'] : []);
        });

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

    // Whole queries. Inside a coroutine Swoole runs each SQLite step on its thread pool, about 9 µs a row,
    // which would bury what the framework itself costs, so that hook is off while these run.
    $query = static fn (int $count): Closure => static function (int $operations) use ($count): void {
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags($flags & ~SWOOLE_HOOK_PDO_SQLITE);

        try {
            for ($index = 0; $index < $operations; ++$index) {
                Chirp::query()->orderByDesc('id')->limit($count)->get();
            }
        } finally {
            Runtime::setHookFlags($flags);
        }
    };

    // The keys a hasMany eager load asks for: one per parent, in the order a page sorted by newest first gives.
    $relationKeys = static fn (string $key, int $count): Closure => static function (int $operations) use (&$fixtures, $key, $count): void {
        [$gather, $authors] = $fixtures["keys-{$key}-{$count}"] ??= [
            Closure::bind(fn (array $models): array => $this->getKeys($models, $key), (new Author)->chirps(), Relation::class),
            array_map(
                static fn (int $id): Author => (new Author)->forceFill(['id' => $id, 'uuid' => substr_replace(md5((string) $id), '-', 8, 0)]),
                range($count, 1),
            ),
        ];

        for ($index = 0; $index < $operations; ++$index) {
            $gather($authors);
        }
    };

    // The keys a belongsTo eager load asks for: one foreign key per child, spread over the given number of parents.
    $foreignKeys = static fn (int $count, int $parents, string $prefix = ''): Closure => static function (int $operations) use (&$fixtures, $count, $parents, $prefix): void {
        [$gather, $chirps] = $fixtures["foreign-keys-{$count}-{$parents}-{$prefix}"] ??= [
            Closure::bind(fn (array $models): array => $this->getEagerModelKeys($models), (new Chirp)->author(), BelongsTo::class),
            array_map(
                static fn (int $id): Chirp => (new Chirp)->forceFill(['id' => $id, 'author_id' => $prefix === '' ? ($id - 1) % $parents + 1 : $prefix . (($id - 1) % $parents + 1)]),
                range($count, 1),
            ),
        ];

        for ($index = 0; $index < $operations; ++$index) {
            $gather($chirps);
        }
    };

    MicroBenchmark::run([
        'query-1' => $query(1),
        'query-15' => $query(15),
        'query-100' => $query(100),
        'query-200' => $query(200),
        // One row is built on its own, as find() and first() do.
        'hydrate-1' => $hydrate(Chirp::class, 1),
        'hydrate-2' => $hydrate(Chirp::class, 2),
        'hydrate-15' => $hydrate(Chirp::class, 15),
        'hydrate-100' => $hydrate(Chirp::class, 100),
        'hydrate-1000' => $hydrate(Chirp::class, 1000),
        'hydrate-listener-100' => $hydrate(ObservedChirp::class, 100),
        'relation-keys-15' => $relationKeys('id', 15),
        'relation-keys-100' => $relationKeys('id', 100),
        'relation-keys-1000' => $relationKeys('id', 1000),
        'relation-keys-10000' => $relationKeys('id', 10000),
        'relation-keys-string-15' => $relationKeys('uuid', 15),
        'relation-keys-string-100' => $relationKeys('uuid', 100),
        'relation-keys-string-1000' => $relationKeys('uuid', 1000),
        'relation-keys-string-10000' => $relationKeys('uuid', 10000),
        'belongs-to-keys-15' => $foreignKeys(15, 10),
        'belongs-to-keys-50' => $foreignKeys(50, 10),
        'belongs-to-keys-100' => $foreignKeys(100, 10),
        'belongs-to-keys-1000' => $foreignKeys(1000, 10),
        'belongs-to-keys-distinct-100' => $foreignKeys(100, 100),
        'belongs-to-keys-distinct-1000' => $foreignKeys(1000, 1000),
        'belongs-to-keys-string-100' => $foreignKeys(100, 10, 'author-'),
        'belongs-to-keys-string-distinct-1000' => $foreignKeys(1000, 1000, 'author-'),
        'collection-to-array-2' => $toArray(2, true),
        'collection-to-array-15' => $toArray(15, true),
        'collection-to-array-100' => $toArray(100, true),
        'collection-to-array-plain-100' => $toArray(100, false),
        'collection-to-array-casts-100' => $accounts('casts'),
        'collection-to-array-general-100' => $accounts('general', withSettings: true),
        // Every account has a cast its class does not, as withCasts() and withExists() give each model of a query.
        'collection-to-array-merged-casts-100' => $accounts('merged-casts', change: static fn (Collection $accounts) => $accounts->each->mergeCasts(['name' => 'string'])),
        'collection-to-array-made-hidden-100' => $accounts('made-hidden', change: static fn (Collection $accounts) => $accounts->makeHidden('email')),
        // In a zone other than UTC no stored date serializes directly, so every date takes the date parser.
        'collection-to-array-zone-100' => static function (int $operations) use ($accounts): void {
            $timezone = date_default_timezone_get();
            date_default_timezone_set('Asia/Tokyo');

            try {
                $accounts('zone')($operations);
            } finally {
                date_default_timezone_set($timezone);
            }
        },
        // The class overrides a method the serialization shortcuts skip, so the general methods convert its models.
        'collection-to-array-refused-100' => $accounts('refused', class: GeneralAccount::class),
        // Every chirp holds its own author instance, as a hasOne relation gives.
        'collection-to-array-unshared-100' => static function (int $operations) use (&$fixtures): void {
            $collection = $fixtures['unshared'] ??= Chirp::query()->orderByDesc('id')->limit(100)->get()
                ->each(fn (Chirp $chirp) => $chirp->setRelation('author', Author::query()->find($chirp->author_id)));

            for ($index = 0; $index < $operations; ++$index) {
                $collection->toArray();
            }
        },
        'collection-to-array-pivot-100' => $pivots(hidden: false),
        // The pivot is left out of the array, as `$hidden = ['pivot']` on the model leaves it.
        'collection-to-array-hidden-pivot-100' => $pivots(hidden: true),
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
        'model-new' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                new Chirp;
            }
        },
        'model-new-defaults' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                new DefaultedChirp;
            }
        },
        'model-new-instance' => static function (int $operations): void {
            $account = new Account;

            for ($index = 0; $index < $operations; ++$index) {
                $account->newInstance([], true);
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
