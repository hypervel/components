#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Console\View\TaskResult;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Http\Resources\JsonApi\JsonApiRequest;
use Hypervel\Http\Resources\MergeValue;
use Hypervel\Pagination\Cursor;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Account;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\AsAccountName;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Author;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\AuthorResource;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\CastInstantChirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Chirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ChirpFieldsResource;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ChirpResource;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ChirpsDatabase;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\CustomizedInstantChirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\DefaultedChirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\GeneralAccount;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\InstantChirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\InstantConnection;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ObservedChirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\UuidInstantChirp;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$databasePath = tempnam(sys_get_temp_dir(), 'hypervel-eloquent-benchmark-');

if ($databasePath === false) {
    throw new RuntimeException('Cannot create the benchmark database.');
}

$application = null;

try {
    $application = Application::create(options: ['load_environment_variables' => false]);
    ChirpsDatabase::create($application, $databasePath);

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
    // for a value that is not stored. The optional settings column holds JSON cast to an array.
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

    // Pivot hydration removes columns from the related models, so each pass needs fresh copies.
    $hydratePivots = static fn (int $count, int $extraColumns = 0): Closure => static function (int $operations) use (&$fixtures, $count, $extraColumns): void {
        $key = "hydrate-pivots-{$count}-{$extraColumns}";

        if (! isset($fixtures[$key])) {
            $relation = (new Author)->belongsToMany(Chirp::class, 'bookmarks', relation: 'bookmarks')->withTimestamps();
            $extra = [];

            for ($column = 0; $column < $extraColumns; ++$column) {
                $extra["field_{$column}"] = 'text';
            }

            $fixtures[$key] = [
                Closure::bind(fn (array $models) => $this->hydratePivotRelation($models), $relation, BelongsToMany::class),
                Chirp::hydrate(array_map(static fn (int $id): array => ['id' => $id, 'text' => "Chirp {$id}"] + $extra + [
                    'pivot_author_id' => 1, 'pivot_chirp_id' => $id,
                    'pivot_created_at' => '2026-01-01 00:00:00', 'pivot_updated_at' => '2026-01-01 00:00:00',
                ], range(1, $count)))->all(),
            ];
        }

        [$hydrate, $chirps] = $fixtures[$key];

        for ($index = 0; $index < $operations; ++$index) {
            $models = [];

            foreach ($chirps as $chirp) {
                $models[] = clone $chirp;
            }

            $hydrate($models);
        }
    };

    ObservedChirp::retrieved(static function (ObservedChirp $chirp): void {
    });

    // Inside a coroutine Swoole runs each SQLite step on its thread pool, about 9 µs a row, which would
    // bury what the framework itself costs, so that hook is off while a scenario that queries runs.
    $withoutSqliteHook = static fn (Closure $scenario): Closure => static function (int $operations) use ($scenario): void {
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags($flags & ~SWOOLE_HOOK_PDO_SQLITE);

        try {
            $scenario($operations);
        } finally {
            Runtime::setHookFlags($flags);
        }
    };

    $query = static fn (int $count): Closure => $withoutSqliteHook(static function (int $operations) use ($count): void {
        for ($index = 0; $index < $operations; ++$index) {
            Chirp::query()->orderByDesc('id')->limit($count)->get();
        }
    });

    $withAuthor = static fn (bool $joined, int $count, int $offset = 0): Closure => $withoutSqliteHook(static function (int $operations) use ($joined, $count, $offset): void {
        for ($index = 0; $index < $operations; ++$index) {
            $query = $joined ? Chirp::withJoined('author:id,username') : Chirp::with('author:id,username');
            $query->orderByDesc('id')->offset($offset)->limit($count)->get();
        }
    });

    $reads = [];

    foreach (['plain', 'author', 'listener'] as $shape) {
        foreach ($shape === 'listener' ? [50] : [1, 50, 200] as $count) {
            $queryForRead = static function () use ($shape, $count): Builder {
                $query = $shape === 'listener' ? ObservedChirp::query() : Chirp::query();

                if ($shape === 'author') {
                    $query->with('author');
                }

                return $query->orderByDesc('id')->limit($count);
            };

            $reads["query-model-{$shape}-{$count}"] = $withoutSqliteHook(static function (int $operations) use ($queryForRead): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $queryForRead()->get()->toArray();
                }
            });
            $reads["query-array-{$shape}-{$count}"] = $withoutSqliteHook(static function (int $operations) use ($queryForRead): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $queryForRead()->asArray()->get()->all();
                }
            });
        }
    }

    $cursor = static fn (bool $callback): Closure => $withoutSqliteHook(static function (int $operations) use ($callback): void {
        for ($index = 0; $index < $operations; ++$index) {
            $builder = Chirp::query()->limit(100);

            if ($callback) {
                $builder->afterQuery(static fn (Collection $models) => $models);
            }

            $builder->cursor()->all();
        }
    });

    // A middle cursor page of 15, so it has a previous and a next page. Reading the cursors is what a response does.
    $cursorPage = static fn (bool $pivot, bool $read): Closure => $withoutSqliteHook(static function (int $operations) use (&$fixtures, $pivot, $read): void {
        $author = $fixtures['liking-author'] ??= Author::query()->findOrFail(1);
        $cursor = new Cursor(['chirps.id' => 20]);

        for ($index = 0; $index < $operations; ++$index) {
            $page = ($pivot ? $author->likedChirps() : Chirp::query())
                ->orderBy('chirps.id')
                ->cursorPaginate(15, cursor: $cursor);

            if ($read) {
                $page->nextCursor();
                $page->previousCursor();
            }
        }
    });

    $parseLoads = static fn (array|string $relations): Closure => static function (int $operations) use (&$fixtures, $relations): void {
        $builder = $fixtures['parse-loads'] ??= Chirp::query();

        for ($index = 0; $index < $operations; ++$index) {
            (clone $builder)->with($relations);
        }
    };
    $names = array_map(static fn (int $index): string => "relation{$index}", range(1, 100));

    // One relation loaded onto models that are already in memory: the constraints, the query and the match.
    $eagerLoad = static fn (string $model, string $relation, int $count): Closure => $withoutSqliteHook(static function (int $operations) use (&$fixtures, $model, $relation, $count): void {
        [$builder, $models] = $fixtures["eager-load-{$model}-{$relation}-{$count}"] ??= [
            $model::query()->with($relation),
            $model::query()->orderByDesc('id')->limit($count)->get()->all(),
        ];

        for ($index = 0; $index < $operations; ++$index) {
            $builder->eagerLoadRelations($models);
        }
    });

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

    // A write runs on a connection that answers every statement at once, so the model's own work
    // around the statement is timed and the database is not.
    $application->make('config')->set('database.connections.instant', ['driver' => 'sqlite', 'database' => 'instant', 'prefix' => '']);
    $application->make(DatabaseManager::class)->extend('instant', static fn (array $config): InstantConnection => new InstantConnection(
        static fn () => throw new LogicException('Running a statement must not open a database connection.'),
        $config['database'],
        $config['prefix'],
        $config,
    ));

    $storedChirp = ['id' => 1, 'text' => 'Chirp 1', 'author_id' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'];

    // Each write starts from the row as a query read it: a loop that saved one model again and again
    // would find its update timestamp already current, which a request's first save never does.
    $writeStored = static fn (Closure $write, string $model = InstantChirp::class, array $stored = []): Closure => static function (int $operations) use ($storedChirp, $write, $model, $stored): void {
        $stored += $storedChirp;
        $chirp = (new $model)->newFromBuilder($stored);

        for ($index = 0; $index < $operations; ++$index) {
            $chirp->setRawAttributes($stored, true);
            $chirp->exists = true;
            $write($chirp);
        }
    };

    $saveChanged = static function (InstantChirp $chirp): void {
        $chirp->text = 'Another text';
        $chirp->save();
    };

    $observed = new class extends InstantChirp {
    };
    $observed::observe(new class {
        /**
         * Receive the saved model.
         */
        public function saved(InstantChirp $chirp): void
        {
        }
    });

    $uuidChirp = ['id' => '0198c7a2-6f3e-7c1a-9d2b-3f4e5a6b7c8d', 'pinned' => 0];

    $upsert = static fn (int $count): Closure => static function (int $operations) use (&$fixtures, $count): void {
        $rows = $fixtures["upsert-{$count}"] ??= array_map(static fn (int $id): array => ['id' => $id, 'text' => "Chirp {$id}"], range(1, $count));

        for ($index = 0; $index < $operations; ++$index) {
            InstantChirp::query()->upsert($rows, ['id'], ['text']);
        }
    };

    $account = (new Account)->newFromBuilder(['id' => 1, 'name' => 'Taylor']);
    $account->setRelation('author', (new Author)->newFromBuilder(['id' => 1]));

    $customAccount = new class extends Account {
        /**
         * Read casts through a model's own conversion method.
         */
        protected function castAttribute(string $key, mixed $value): mixed
        {
            return parent::castAttribute($key, $value);
        }
    };

    $castChecks = [];

    foreach (['' => $account, '-override' => $customAccount] as $variant => $model) {
        foreach (['' => false, '-first' => true] as $suffix => $fresh) {
            $template = $model->newFromBuilder(['id' => 1, 'name' => 'Taylor'])
                ->mergeCasts(['result' => TaskResult::class, 'label' => AsAccountName::class]);

            $castChecks["model-isset-missing-cast{$variant}{$suffix}"] = static function (int $operations) use ($template, $fresh): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $item = $fresh ? clone $template : $template;
                    isset($item->is_admin);
                    isset($item->result);
                }
            };
            $castChecks["model-isset-virtual-cast{$variant}{$suffix}"] = static function (int $operations) use ($template, $fresh): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $item = $fresh ? clone $template : $template;
                    isset($item->label);
                }
            };
            $castChecks["model-read-virtual-cast{$variant}{$suffix}"] = static function (int $operations) use ($template, $fresh): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $item = $fresh ? clone $template : $template;
                    $item->label;
                }
            };
        }
    }

    $readCasts = static fn (bool $fresh): Closure => static function (int $operations) use (&$fixtures, $fresh): void {
        $template = $fixtures['read-casts'] ??= (new InstantChirp)->mergeCasts(['settings' => 'object', 'tags' => 'collection', 'sent' => 'timestamp'])
            ->setRawAttributes(['settings' => '{"public":true}', 'tags' => '["one","two"]', 'sent' => '2026-01-01 00:00:00'], true);

        for ($index = 0; $index < $operations; ++$index) {
            $chirp = $fresh ? clone $template : $template;
            $chirp->settings;
            $chirp->tags;
            $chirp->sent;
        }
    };

    $readStored = static fn (string $model, array $stored = []): Closure => static function (int $operations) use ($storedChirp, $model, $stored): void {
        $chirp = (new $model)->newFromBuilder($stored + $storedChirp);

        for ($index = 0; $index < $operations; ++$index) {
            $chirp->id;
            $chirp->text;
            $chirp->pinned;
        }
    };

    $resource = static function (JsonResource $resource): Closure {
        $request = Request::create('/');

        return static function (int $operations) use ($resource, $request): void {
            for ($index = 0; $index < $operations; ++$index) {
                $resource->resolve($request);
            }
        };
    };

    $jsonApi = static function (int $count, string $url = '/') use ($chirps): Closure {
        $request = JsonApiRequest::create($url);

        return static function (int $operations) use ($request, $chirps, $count): void {
            $models = $chirps($count, true);

            for ($index = 0; $index < $operations; ++$index) {
                ChirpResource::collection($models)->resolve($request);
            }
        };
    };

    // The included resources are resolved before the data, as a response resolves them.
    $jsonApiIncluded = static fn (string $resource, Closure $models, string $url): Closure => static function (int $operations) use ($resource, $models, $url): void {
        $request = JsonApiRequest::create($url);
        $models = $models();

        for ($index = 0; $index < $operations; ++$index) {
            $collection = $resource::collection($models);
            $collection->with($request);
            $collection->resolve($request);
        }
    };

    $named = ['id' => 1];
    $list = ['a'];

    for ($index = 0; $index < 20; ++$index) {
        $named[] = new MergeValue(["field{$index}" => $index, "label{$index}" => "L{$index}"]);
        $list[] = new MergeValue([$index, "L{$index}"]);
    }

    MicroBenchmark::run([
        'query-1' => $query(1),
        'query-15' => $query(15),
        'query-100' => $query(100),
        'query-200' => $query(200),
        'query-author-1' => $withAuthor(false, 1),
        'query-author-50' => $withAuthor(false, 50),
        'query-author-offset' => $withAuthor(false, 50, 50),
        'query-joined-1' => $withAuthor(true, 1),
        'query-joined-50' => $withAuthor(true, 50),
        'query-joined-offset' => $withAuthor(true, 50, 50),
        ...$reads,
        'cursor-100' => $cursor(false),
        'cursor-callback-100' => $cursor(true),
        'cursor-page-15' => $cursorPage(false, false),
        'cursor-page-read-15' => $cursorPage(false, true),
        'cursor-page-pivot-15' => $cursorPage(true, false),
        'cursor-page-pivot-read-15' => $cursorPage(true, true),
        // One row is built on its own, as find() and first() do.
        'hydrate-1' => $hydrate(Chirp::class, 1),
        'hydrate-2' => $hydrate(Chirp::class, 2),
        'hydrate-15' => $hydrate(Chirp::class, 15),
        'hydrate-100' => $hydrate(Chirp::class, 100),
        'hydrate-1000' => $hydrate(Chirp::class, 1000),
        'hydrate-defaults-15' => $hydrate(DefaultedChirp::class, 15),
        'hydrate-listener-100' => $hydrate(ObservedChirp::class, 100),
        'hydrate-pivots-2' => $hydratePivots(2),
        'hydrate-pivots-100' => $hydratePivots(100),
        'hydrate-pivots-wide-100' => $hydratePivots(100, 40),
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
        'belongs-to-match-50' => static function (int $operations) use (&$fixtures): void {
            [$relation, $chirps, $authors] = $fixtures['belongs-to-match'] ??= [
                Chirp::query()->getRelation('author'),
                Chirp::query()->orderByDesc('id')->limit(50)->get()->all(),
                Author::query()->get(),
            ];

            for ($index = 0; $index < $operations; ++$index) {
                $relation->match($chirps, $authors, 'author');
            }
        },
        'eager-parse-one' => $parseLoads('author'),
        'eager-parse-nested' => $parseLoads('author.chirps.author'),
        'eager-parse-wide' => $parseLoads($names),
        'eager-parse-parents' => $parseLoads(array_fill_keys($names, ['contacts'])),
        'eager-load-belongs-to-50' => $eagerLoad(Chirp::class, 'author', 50),
        // The steps of a hasMany eager load around its query, for 100 parents with two children each.
        'eager-steps-has-many-100' => static function (int $operations) use (&$fixtures): void {
            [$builder, $authors, $chirps] = $fixtures['eager-steps-has-many'] ??= [
                Author::query(),
                array_map(static fn (int $id): Author => (new Author)->forceFill(['id' => $id]), range(100, 1)),
                new Collection(array_map(
                    static fn (int $id): Chirp => (new Chirp)->forceFill(['id' => $id, 'author_id' => ($id - 1) % 100 + 1]),
                    range(1, 200),
                )),
            ];

            for ($index = 0; $index < $operations; ++$index) {
                $relation = $builder->getRelation('chirps');
                $relation->addEagerConstraints($authors);
                $relation->match($relation->initRelation($authors, 'chirps'), $chirps, 'chirps');
            }
        },
        'collection-to-array-2' => $toArray(2, true),
        'collection-to-array-15' => $toArray(15, true),
        'collection-to-array-100' => $toArray(100, true),
        'collection-to-array-pairs-100' => static function (int $operations) use (&$fixtures): void {
            if (! isset($fixtures['pairs'])) {
                $collection = Chirp::query()->orderBy('author_id')->limit(100)->get();

                // Each pair shares one author instance. Later pairs get their own, even for the same author ID.
                foreach ($collection->chunk(2) as $pair) {
                    $pair->load('author');
                }

                $fixtures['pairs'] = $collection;
            }

            $collection = $fixtures['pairs'];

            for ($index = 0; $index < $operations; ++$index) {
                $collection->toArray();
            }
        },
        'collection-to-array-plain-100' => $toArray(100, false),
        'collection-to-array-casts-100' => $accounts('casts'),
        'collection-to-array-general-100' => $accounts('general', withSettings: true),
        // Every account has a cast its class does not, as withCasts() and withExists() give each model of a query.
        'collection-to-array-merged-casts-100' => $accounts('merged-casts', change: static fn (Collection $accounts) => $accounts->each->mergeCasts(['name' => 'string'])),
        'collection-to-array-made-hidden-100' => $accounts('made-hidden', change: static fn (Collection $accounts) => $accounts->makeHidden('email')),
        // In a zone other than UTC every stored date is converted to UTC.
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
        'resource-fields' => $resource(new JsonResource(['id' => 1, 'name' => 'Taylor', 'author' => ['id' => 5], 'pending' => false])),
        'resource-merge-named-20' => $resource(new JsonResource($named)),
        'resource-merge-list-20' => $resource(new JsonResource($list)),
        'resource-rows-1' => $resource(JsonResource::collection([['id' => 1, 'text' => 'Chirp 1']])),
        'resource-rows-100' => $resource(JsonResource::collection(array_map(
            static fn (int $id): array => ['id' => $id, 'text' => "Chirp {$id}"],
            range(1, 100)
        ))),
        'json-api-1' => $jsonApi(1),
        'json-api-100' => $jsonApi(100),
        'json-api-sparse-100' => $jsonApi(100, '/?fields[chirps]=text'),
        'json-api-author-100' => $jsonApi(100, '/?include=author'),
        'json-api-included-authors-100' => $jsonApiIncluded(ChirpResource::class, static fn () => $chirps(100, true), '/?include=author'),
        'json-api-included-chirps-200' => $jsonApiIncluded(
            AuthorResource::class,
            static function () use (&$fixtures): Collection {
                return $fixtures['nested'] ??= Author::query()->with('chirps')->get();
            },
            '/?include=chirps'
        ),
        'resource-wrap-100' => static function (int $operations) use ($chirps): void {
            $models = $chirps(100, true);

            for ($index = 0; $index < $operations; ++$index) {
                JsonResource::collection($models);
            }
        },
        // Resources without a toArray() of their own return their model's array.
        'resource-collection-100' => static function (int $operations) use ($chirps, &$fixtures): void {
            [$resources, $request] = $fixtures['resources'] ??= [JsonResource::collection($chirps(100, true)), Request::create('/')];

            for ($index = 0; $index < $operations; ++$index) {
                $resources->resolve($request);
            }
        },
        // Most resources name their fields, so each one reads its model's attributes.
        'resource-model-fields-100' => static function (int $operations) use ($chirps, &$fixtures): void {
            [$resources, $request] = $fixtures['field-resources'] ??= [ChirpFieldsResource::collection($chirps(100, true)), Request::create('/')];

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
        'model-to-array-null-casts' => static function (int $operations) use ($customAccount): void {
            $item = $customAccount->newFromBuilder(['id' => 1, 'is_admin' => null, 'settings' => null, 'email_verified_at' => null]);

            for ($index = 0; $index < $operations; ++$index) {
                $item->toArray();
            }
        },
        'model-read' => $readStored(CastInstantChirp::class, ['pinned' => 0]),
        'model-read-uuid' => $readStored(UuidInstantChirp::class, $uuidChirp),
        'model-isset' => static function (int $operations) use ($account): void {
            for ($index = 0; $index < $operations; ++$index) {
                isset($account->name);
            }
        },
        'model-isset-relation' => static function (int $operations) use ($account): void {
            for ($index = 0; $index < $operations; ++$index) {
                isset($account->author);
            }
        },
        'model-isset-accessor' => static function (int $operations) use ($account): void {
            for ($index = 0; $index < $operations; ++$index) {
                isset($account->display_name);
            }
        },
        'model-isset-missing' => static function (int $operations) use ($account): void {
            for ($index = 0; $index < $operations; ++$index) {
                isset($account->missing);
            }
        },
        'model-data-get-missing' => static function (int $operations) use ($account): void {
            for ($index = 0; $index < $operations; ++$index) {
                data_get($account, 'missing');
            }
        },
        ...$castChecks,
        'model-read-casts-first' => $readCasts(true),
        'model-read-casts-repeat' => $readCasts(false),
        'model-read-timestamp' => static function (int $operations) use ($chirps): void {
            $chirp = $chirps(15, false)->first();

            for ($index = 0; $index < $operations; ++$index) {
                $chirp->created_at;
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
        'model-new-filled' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                new InstantChirp(['text' => 'A new chirp', 'author_id' => 1]);
            }
        },
        'model-new-filled-casts' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                new CastInstantChirp(['text' => 'A new chirp', 'author_id' => 1, 'pinned' => true, 'published_at' => '2026-01-01 00:00:00', 'tags' => ['first', 'second']]);
            }
        },
        'model-new-filled-decimal' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                new CastInstantChirp(['rating' => '4.5']);
            }
        },
        'model-new-filled-customized' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                new CustomizedInstantChirp(['text' => 'A new chirp', 'author_id' => 1]);
            }
        },
        'save-insert' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                $chirp = new InstantChirp;
                $chirp->text = 'A new chirp';
                $chirp->author_id = 1;
                $chirp->save();
            }
        },
        'create' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                InstantChirp::create(['text' => 'A new chirp', 'author_id' => 1]);
            }
        },
        'save-update' => $writeStored($saveChanged),
        'save-update-observer' => $writeStored($saveChanged, $observed::class),
        'save-update-customized' => $writeStored($saveChanged, CustomizedInstantChirp::class),
        'save-update-casts' => $writeStored(static function (InstantChirp $chirp): void {
            $chirp->pinned = true;
            $chirp->author_id = 2;
            $chirp->save();
        }, CastInstantChirp::class, ['pinned' => 0]),
        'save-update-uuid' => $writeStored($saveChanged, UuidInstantChirp::class, $uuidChirp),
        'save-update-zone' => static function (int $operations) use ($writeStored, $saveChanged): void {
            $zone = date_default_timezone_get();
            date_default_timezone_set('America/New_York');

            try {
                $writeStored($saveChanged)($operations);
            } finally {
                date_default_timezone_set($zone);
            }
        },
        'save-unchanged' => $writeStored(static fn (InstantChirp $chirp) => $chirp->save()),
        'model-update' => $writeStored(static fn (InstantChirp $chirp) => $chirp->update(['text' => 'Another text'])),
        'model-delete' => $writeStored(static fn (InstantChirp $chirp) => $chirp->delete()),
        'upsert-1' => $upsert(1),
        'upsert-100' => $upsert(100),
        'builder-update' => static function (int $operations): void {
            for ($index = 0; $index < $operations; ++$index) {
                InstantChirp::query()->whereKey(1)->update(['text' => 'Another text']);
            }
        },
    ]);
} finally {
    try {
        $application?->make(PoolManager::class)->purgeAll();
        $application?->terminate();
    } finally {
        if ($application !== null) {
            HandleExceptions::release($application);
        }

        unlink($databasePath);
    }
}
