# Hypervel Scout

- [Introduction](#introduction)
- [Installation](#installation)
    - [Indexing Mode](#queueing)
- [Driver Prerequisites](#driver-prerequisites)
    - [Algolia](#algolia)
    - [Meilisearch](#meilisearch)
    - [Typesense](#typesense)
    - [Turbopuffer](#turbopuffer)
- [Configuration](#configuration)
    - [Configuring Searchable Data](#configuring-searchable-data)
    - [Customizing the Scout Builder](#customizing-the-scout-builder)
    - [Customizing Scout Lifecycles](#customizing-scout-lifecycles)
- [Database, Collection, and Null Engines](#database-and-collection-engines)
    - [Database Engine](#database-engine)
    - [Collection Engine](#collection-engine)
    - [Null Engine](#null-engine)
- [Third-Party Engine Configuration](#third-party-engine-configuration)
    - [Configuring Model Indexes](#configuring-model-indexes)
    - [Algolia](#algolia-configuration)
    - [Meilisearch](#meilisearch-configuration)
        - [Tenant Tokens](#meilisearch-tenant-tokens)
    - [Typesense](#typesense-configuration)
    - [Turbopuffer](#turbopuffer-configuration)
- [Third-Party Engine Indexing](#indexing)
    - [Batch Import](#batch-import)
    - [Adding Records](#adding-records)
    - [Updating Records](#updating-records)
    - [Removing Records](#removing-records)
    - [Pausing Indexing](#pausing-indexing)
    - [Conditionally Searchable Model Instances](#conditionally-searchable-model-instances)
- [Searching](#searching)
    - [Where Clauses](#where-clauses)
    - [Combining Raw and Builder Filters](#combining-raw-and-builder-filters)
    - [Semantic Search](#semantic-search)
    - [Pagination](#pagination)
    - [Soft Deleting](#soft-deleting)
    - [Customizing Engine Searches](#customizing-engine-searches)
- [Custom Engines](#custom-engines)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

[Hypervel Scout](https://github.com/hypervel/scout) provides a simple, driver-based solution for adding full-text search to your [Eloquent models](/docs/{{version}}/eloquent). Using model observers, Scout will automatically keep your search indexes in sync with your Eloquent records.

Scout ships with a built-in `database` engine that uses MySQL / PostgreSQL full-text indexes and `LIKE` clauses to search your existing database — no external service required. For most applications, this is all you need. For an overview of all search options available in Hypervel, consult the [search documentation](/docs/{{version}}/search).

Scout also includes drivers for [Algolia](https://www.algolia.com/), [Meilisearch](https://www.meilisearch.com), [Typesense](https://typesense.org), and [Turbopuffer](https://turbopuffer.com) when you need features like typo tolerance, faceted filtering, vector search, or geo-search at massive scale. A "collection" driver is also available for local development, and you are free to write [custom engines](#custom-engines) as well.

<a name="installation"></a>
## Installation

First, install Scout via the Composer package manager:

```shell
composer require hypervel/scout
```

On supported engines, `scout:delete-all-indexes` submits deletions for indexes matching `scout.prefix`. With an empty prefix, the command refuses to run unless you pass `--force`, which can delete other applications' indexes on a shared server.

On Algolia, include the primary of every selected replica or unlink the replica first. The command checks this before deleting anything. It waits only for primary deletions that release selected replicas. Checking those tasks requires `addObject` in addition to `listIndexes` and `deleteIndex`.

After installing Scout, you should publish the Scout configuration file using the `vendor:publish` Artisan command. This command will publish the `scout.php` configuration file to your application's `config` directory:

```shell
php artisan vendor:publish --tag=scout-config
```

Finally, add the `Hypervel\Scout\Searchable` trait to the model you would like to make searchable. The trait will register a model observer that will automatically keep the model in sync with your search driver:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;

class Post extends Model
{
    use Searchable;
}
```

<a name="queueing"></a>
### Indexing Mode

By default, Hypervel Scout defers indexing during HTTP requests until after the response has been sent to the user. Scout preserves the order of model updates and deletions while draining this work. Outside an active HTTP request, such as in a console command or queue job, Scout performs indexing immediately. This default mode works well for most applications and requires no queue worker or other infrastructure.

If you need indexing failures to be persistently tracked and retried, or to wait for a database transaction to commit, you can switch Scout to queue-based indexing by enabling the `queue.enabled` option in your `config/scout.php` configuration file:

```php
'queue' => [
    'enabled' => true,
],
```

Once enabled, Scout dispatches indexing as [queued jobs](/docs/{{version}}/queues). The connection and queue those jobs run on are controlled by the `SCOUT_QUEUE_CONNECTION` and `SCOUT_QUEUE_NAME` environment variables, or by setting the `connection` and `queue` values directly under `queue` in `config/scout.php`.

Of course, if you customize the connection and queue that Scout jobs utilize, you should run a queue worker to process jobs on that connection and queue:

```shell
php artisan queue:work redis --queue=scout
```

Each queue option may also be set via the `SCOUT_QUEUE`, `SCOUT_QUEUE_CONNECTION`, and `SCOUT_QUEUE_NAME` environment variables. If the nested `enabled` option is omitted, Scout keeps its default non-queued mode, deferring work during HTTP requests and running it immediately elsewhere.

#### Transaction-Safe Dispatch

If your indexing happens inside a database transaction, set `after_commit` so the queued job is only dispatched once the transaction commits:

```php
'after_commit' => true,
```

This option may also be set using the `SCOUT_AFTER_COMMIT` environment variable. It stops the queue worker from picking up an indexing job for a record that no longer exists because the transaction was rolled back.

#### Unique Jobs

In write-heavy applications, you may prevent Scout from queueing duplicate jobs for the same model records by registering the unique job classes in a service provider:

```php
use Hypervel\Scout\Jobs\MakeSearchableUniquely;
use Hypervel\Scout\Jobs\RemoveFromSearchUniquely;
use Hypervel\Scout\Scout;

Scout::makeSearchableUsing(MakeSearchableUniquely::class);
Scout::removeFromSearchUsing(RemoveFromSearchUniquely::class);
```

These jobs use [unique job locks](/docs/{{version}}/queues#unique-jobs) while a matching indexing operation is waiting to be processed.

<a name="job-attempts-and-backoff"></a>
#### Job Attempts and Backoff

Some search engines may occasionally be unavailable or slow to respond, causing Scout's indexing jobs to fail. To give your search engine time to recover, you may configure the [maximum attempts](/docs/{{version}}/queues#max-attempts), [backoff](/docs/{{version}}/queues#dealing-with-failed-jobs), and [maximum exceptions](/docs/{{version}}/queues#max-exceptions) of the `MakeSearchable` and `RemoveFromSearch` jobs by adding a `jobs` option to your `config/scout.php` configuration file:

```php
'jobs' => [
    'tries' => 3,
    'backoff' => [1, 5, 10],
    'max_exceptions' => 2,
],
```

If you have registered custom job classes using the `Scout::makeSearchableUsing` or `Scout::removeFromSearchUsing` methods, any `tries`, `backoff`, or `maxExceptions` values defined by those classes will take precedence over these options.

#### When to Use Each Mode

The default coroutine-backed mode is the right choice for most applications. Stick with it when:

- Best-effort indexing is acceptable. Transient failures are retried automatically at the HTTP layer, but if those retries are exhausted, the failure is logged and the change is dropped from the index until something else triggers a re-index — typically `php artisan scout:import` or a manual `$model->searchable()` call.
- You're not indexing inside a database transaction that needs to commit first.

Switch to queue mode when:

- You need failed indexing operations to be persistently tracked. Failed jobs land in the `failed_jobs` table and can be inspected and retried via `php artisan queue:retry`.
- You need indexing to wait for a database transaction to commit (use `after_commit` for this).

Regardless of the chosen mode, some Scout drivers like Algolia and Meilisearch index records asynchronously on the engine side, so even though the indexing call has completed within your Hypervel application, the search engine itself may not reflect the new and updated records immediately.

> [!NOTE]
> This section is about how Scout indexes models when your application saves or deletes them. It does not affect the `scout:import` and `scout:queue-import` Artisan commands — see [Batch Import](#batch-import) for those.

<a name="driver-prerequisites"></a>
## Driver Prerequisites

<a name="algolia"></a>
### Algolia

When using the Algolia driver, you should configure your Algolia `id` and `secret` credentials in your `config/scout.php` configuration file. Once your credentials have been configured, you will also need to install the Algolia PHP SDK via the Composer package manager:

```shell
composer require algolia/algoliasearch-client-php
```

<a name="meilisearch"></a>
### Meilisearch

[Meilisearch](https://www.meilisearch.com) is a fast, open source search engine that supports full-text, semantic, and hybrid search. You can [self-host](https://www.meilisearch.com/docs/learn/self_hosted/getting_started_with_self_hosted_meilisearch) Meilisearch or use [Meilisearch Cloud](https://www.meilisearch.com/cloud).

When using the Meilisearch driver you will need to install the Meilisearch PHP SDK via the Composer package manager:

```shell
composer require meilisearch/meilisearch-php
```

Then, set the `SCOUT_DRIVER` environment variable as well as your Meilisearch `host` and `key` credentials within your application's `.env` file:

```ini
SCOUT_DRIVER=meilisearch
MEILISEARCH_HOST=http://127.0.0.1:7700
MEILISEARCH_KEY=masterKey
```

The host defaults to `http://localhost:7700`. By default, Scout retries transient failures up to three times with an initial 100-millisecond delay.

In `config/scout.php`, set `meilisearch.connect_timeout` to limit how long Scout waits to connect and `meilisearch.timeout` to limit each attempt, including the connection. Specify both values in whole seconds. Omitting them or setting them to `null` allows 60 seconds to connect and leaves the total time unlimited. A server that stops responding can then hold the request indefinitely. Each retry starts a new timeout and may repeat a write.

For more information regarding Meilisearch, please consult the [Meilisearch documentation](https://www.meilisearch.com/docs/getting_started/overview).

<a name="typesense"></a>
### Typesense

[Typesense](https://typesense.org) is a lightning-fast, open source search engine and supports keyword search, semantic search, geo search, and vector search.

You can [self-host](https://typesense.org/docs/guide/install-typesense.html#option-2-local-machine-self-hosting) Typesense or use [Typesense Cloud](https://cloud.typesense.org).

To get started using Typesense with Scout, install the Typesense PHP SDK via the Composer package manager:

```shell
composer require typesense/typesense-php:^6.1.1
```

Then, set the `SCOUT_DRIVER` environment variable as well as your Typesense host and API key credentials within your application's .env file:

```ini
SCOUT_DRIVER=typesense
TYPESENSE_API_KEY=masterKey
TYPESENSE_HOST=localhost
```

If your Typesense instance is running in a container, you may need to adjust the `TYPESENSE_HOST` environment variable to match the container hostname or service name. You may also optionally specify your installation's port, path, and protocol:

```ini
TYPESENSE_PORT=8108
TYPESENSE_PATH=
TYPESENSE_PROTOCOL=http
```

Additional settings and schema definitions for your Typesense collections can be found within your application's `config/scout.php` configuration file. For more information regarding Typesense, please consult the [Typesense documentation](https://typesense.org/docs/guide/#quick-start).

<a name="turbopuffer"></a>
### Turbopuffer

[Turbopuffer](https://turbopuffer.com) is a search engine that supports full-text, semantic, and hybrid search. To use the Turbopuffer driver, set the `SCOUT_DRIVER` environment variable and provide your Turbopuffer API key:

```ini
SCOUT_DRIVER=turbopuffer
TURBOPUFFER_API_KEY=tpuf_...
TURBOPUFFER_REGION=gcp-us-central1
```

The `TURBOPUFFER_REGION` environment variable is optional and defaults to `gcp-us-central1`.

<a name="configuration"></a>
## Configuration

<a name="configuring-searchable-data"></a>
### Configuring Searchable Data

By default, the entire `toArray` form of a given model will be persisted to its search index. If you would like to customize the data that is synchronized to the search index, you may override the `toSearchableArray` method on the model:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;

class Post extends Model
{
    use Searchable;

    /**
     * Get the indexable data array for the model.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        $array = $this->toArray();

        // Customize the data array...

        return $array;
    }
}
```

Alternatively, you may list the model's searchable fields using the `SearchUsing` attribute. Scout will build the model's searchable array from these fields, so you do not need to define a `toSearchableArray` method. You may include the attributes of related models using "dot" notation, and values within JSON columns using the `->` operator:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Searchable;

#[SearchUsing(['title', 'body', 'meta->subtitle', 'author.name', 'tags.name'])]
class Post extends Model
{
    use Searchable;
}
```

The searchable array for this model will contain the post's `title` and `body`, the `subtitle` within its `meta` JSON column, the name of its author, and a list of its tags' names. Scout will eager load the `author` and `tags` relationships before the models are indexed. When using the [database engine](#database-engine), related fields are searched using a "where exists" query against the related model's table.

The `SearchUsing` attribute is inherited, so models extending `Post` will be searched using the same fields.

Related and JSON fields are indexed as nested objects, so the searchable array above contains an `author` object with a `name` key. If you would like to index a field under a flat name instead, give it an alias using a string key:

```php
#[SearchUsing(['title', 'body', 'subtitle' => 'meta->subtitle', 'author' => 'author.name', 'tags' => 'tags.name'])]
class Post extends Model
{
    use Searchable;
}
```

An aliased field is indexed under its alias, so the searchable array for this model contains `subtitle`, `author`, and `tags` keys. You may use the alias in [where clauses](#where-clauses) on every engine and in search strategy attributes such as `SearchUsingPrefix` and `SearchUsingFullText`. When ordering with the database or collection engines, pass a sortable database column (such as `meta->subtitle`) rather than an alias or relation path. When using the database or collection engines, Scout translates a where clause on an alias into a query against the related model or JSON column:

```php
$posts = Post::search('Hypervel')->where('author', 'John Doe')->get();
```

> [!NOTE]
> Third-party engines can only filter on the fields in a model's searchable array, so any field you filter by must be listed in the `SearchUsing` attribute.

<a name="configuring-search-engines-per-model"></a>
#### Configuring Model Engines

When searching, Scout will typically use the default search engine specified in your application's `scout` configuration file. However, the search engine for a particular model can be changed by overriding the `searchableUsing` method on the model:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Scout;
use Hypervel\Scout\Searchable;

class User extends Model
{
    use Searchable;

    /**
     * Get the engine used to index the model.
     */
    public function searchableUsing(): Engine
    {
        return Scout::engine('meilisearch');
    }
}
```

<a name="customizing-the-scout-builder"></a>
### Customizing the Scout Builder

To use a custom Scout query builder for a model, define the `$scoutBuilder` property on the model:

```php
use App\Scout\CustomScoutBuilder;

protected static string $scoutBuilder = CustomScoutBuilder::class;
```

The custom class should extend `Hypervel\Scout\Builder` and will be resolved through the service container for each search.

<a name="customizing-scout-lifecycles"></a>
### Customizing Scout Lifecycles

Packages may register callbacks that prepare Scout operations immediately before they reach a search engine. Register these callbacks from a service provider's `boot` method:

```php
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Scout;
use LogicException;

Scout::prepareBuilderUsing(function (Builder $builder, Engine $engine): void {
    $builder->where('account_id', currentAccountId());
});

Scout::prepareSearchableDocumentUsing(
    fn (array $document, Model $model, Engine $engine): array => [
        ...$document,
        'account_id' => $model->account_id,
    ]
);

Scout::prepareIndexSettingsUsing(
    fn (array $settings, ?Model $model, Engine $engine, string $index): array => $settings
);

Scout::guardModelFlushUsing(function (Model $model, Engine $engine, bool $force): void {
    if (! $force) {
        throw new LogicException('This index may only be flushed explicitly.');
    }
});
```

Registering a callback replaces the previously registered callback for that lifecycle. Builder preparation runs once before each terminal Scout search and before filtered deletion through `DeletesByFilter`, except during tenant purges, which skip the application builder callback while still enforcing framework tenant verification. Document preparation receives the final document, including Scout metadata, its engine key, and any embedding Scout adds. Settings preparation runs for `scout:index`, `scout:sync-index-settings`, lazy Typesense collection creation, and the `schema` and `distance_metric` settings Scout sends with each Turbopuffer write. When [Tenancy](/docs/{{version}}/tenancy#scout) is enabled, Scout runs your callbacks first and enforces tenant isolation on the final operation.

> [!WARNING]
> Lifecycle callbacks persist for the worker lifetime. Register them only during application boot and do not capture request-scoped state. Arbitrary direct engine and search SDK calls remain low-level operations and do not invoke these callbacks automatically; `DeletesByFilter::deleteByFilter` is an explicit prepared Builder terminal.

<a name="database-and-collection-engines"></a>
## Database, Collection, and Null Engines

<a name="database-engine"></a>
### Database Engine

> [!WARNING]
> Full-text searching requires MySQL, MariaDB, or PostgreSQL. SQLite supports the database engine's `LIKE` queries.

The `database` engine uses MySQL / PostgreSQL full-text indexes and `LIKE` clauses to search your existing database directly. For many applications, this is the simplest and most practical way to add search — no external service or additional infrastructure required.

To use the database engine, set the `SCOUT_DRIVER` environment variable to `database`:

```ini
SCOUT_DRIVER=database
```

Once configured, you may [define your searchable data](#configuring-searchable-data) and start [executing search queries](#searching) against your models. Unlike third-party engines, ordinary text searching with the database engine requires no separate indexing step — it searches your database tables directly.

<a name="database-semantic-and-hybrid-search"></a>
#### Semantic and Hybrid Search

The database engine supports semantic and hybrid search when using PostgreSQL with the `pgvector` extension. To get started, add a nullable vector column and a full-text index to your model's table. The vector column must be nullable because Scout stores the embedding after the model has been persisted:

```php
Schema::ensureVectorExtensionExists();

Schema::table('articles', function (Blueprint $table) {
    // ...

    $table->vector('embedding', dimensions: 1536)->nullable();
    $table->vectorIndex('embedding');
    $table->fullText(['title', 'body']);
});
```

Next, define a `toSearchableEmbedding` method on the model. This method may return the source text that Scout should embed or a precomputed embedding array. Scout stores embeddings in the `embedding` column by default; to use another column, define a `searchableEmbeddingColumn` method on the model. Configure the AI SDK's default embedding provider and model to produce vectors matching the column's dimensions. The database engine uses these defaults for both stored and search embeddings it generates.

> [!WARNING]
> Database hybrid search loads up to 1,000 text matches and 1,000 semantic matches before ranking and paginating them. Select only the columns you need, including the model's primary key, to avoid transferring large embedding values. The same projection also helps semantic searches. This reduces data transfer and model size; it does not reduce the number of candidate models or disable their eager-loaded relationships.

```php
use Hypervel\Database\Eloquent\Builder;

$articles = Article::search('renewable energy storage')
    ->hybrid()
    ->query(fn (Builder $query) => $query->select(['articles.id', 'articles.title']))
    ->paginate(20);
```

Hybrid pagination is limited to the first 1,000 ranked results. Semantic search supports pagination beyond this window, but approximate vector indexes can return fewer matches than requested. For HNSW indexes, pgvector 0.8 or later supports [iterative scanning](https://github.com/pgvector/pgvector#iterative-index-scans), which searches further when needed. You may enable it in your PostgreSQL connection's [server options](/docs/{{version}}/database#postgresql-server-options):

```php
'server_options' => [
    'hnsw.iterative_scan' => 'strict_order',
],
```

Searching further requires more database work and remains subject to pgvector's scan and memory limits; it does not guarantee that every matching row will be returned. Semantic `paginate()` also counts all rows satisfying the similarity filter, which can require scanning the table and can exceed the results available through an approximate index. Use `simplePaginate()` when you don't need a total count.

#### Customizing Database Searching Strategies

By default, the database engine will execute a `LIKE` query against every model attribute that you have [configured as searchable](#configuring-searchable-data). However, you can assign more efficient search strategies to specific columns. The `SearchUsingFullText` attribute will use your database's full-text index for that column, while `SearchUsingPrefix` will only match the beginning of strings (`example%`) instead of searching within the entire string (`%example%`).

To define this behavior, assign PHP attributes to your model's `toSearchableArray` method. Any columns without an attribute will continue to use the default `LIKE` strategy:

```php
use Hypervel\Scout\Attributes\SearchUsingFullText;
use Hypervel\Scout\Attributes\SearchUsingPrefix;

/**
 * Get the indexable data array for the model.
 *
 * @return array<string, mixed>
 */
#[SearchUsingPrefix(['email'])]
#[SearchUsingFullText(['bio'])]
public function toSearchableArray(): array
{
    return [
        'id' => $this->id,
        'name' => $this->name,
        'email' => $this->email,
        'bio' => $this->bio,
    ];
}
```

These attributes may also be assigned to the model class, alongside the [SearchUsing](#configuring-searchable-data) attribute. When the `toSearchableArray` method is assigned the same attribute, the attribute on the method takes precedence:

```php
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Attributes\SearchUsingFullText;
use Hypervel\Scout\Attributes\SearchUsingPrefix;

#[SearchUsing(['id', 'name', 'email', 'bio', 'company.name'])]
#[SearchUsingPrefix(['email', 'company.name'])]
#[SearchUsingFullText(['bio'])]
class User extends Model
{
    use Searchable;
}
```

When searching a related field, such as `company.name`, Scout uses the search strategies of the related model. For example, if the `Company` model assigns the `SearchUsingFullText` attribute to its `name` column, the `company.name` field will be searched using the full-text index. On MySQL and MariaDB, if the related model defines a composite full-text index across multiple columns, all of those columns must be included on the relationship for full-text search to apply; otherwise, Scout falls back to `LIKE` matching for that subset. You may also assign the `SearchUsingPrefix` attribute to a related field directly.

Integer primary keys and integer Scout keys are searched using exact equality and should not be listed in `SearchUsingPrefix` or `SearchUsingFullText`. String, UUID, and ULID keys may still use partial matching.

When using PostgreSQL, only include text-compatible columns in the default, prefix, and full-text searchable sets. Scout automatically handles the model's integer primary key and integer Scout key, but other numeric columns should be omitted unless they are searched through an explicit query constraint.

> [!WARNING]
> Before specifying that a column should use full text query constraints, ensure that the column has been assigned a [full text index](/docs/{{version}}/migrations#available-index-types).

<a name="postgresql-full-text-search"></a>
#### PostgreSQL Full-Text Search

When using PostgreSQL, Scout can search stored `tsvector` columns for indexed, weighted full-text search. To get started, use the `searchable` method in a migration to add a generated `search_vector` column and its GIN index:

```php
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;

Schema::table('posts', function (Blueprint $table) {
    $table->searchable(['title' => 'A', 'body' => 'D']);
});
```

Column weights range from `A` (highest) to `D` (lowest). You may also pass a list of column names without weights, such as `['title', 'body']`, to assign each column the default weight of `D`. PostgreSQL automatically updates the generated column when the source columns change.

Next, apply the `SearchUsingFullText` attribute to your model's `toSearchableArray` method, setting the `vector` option to `true`:

```php
use Hypervel\Scout\Attributes\SearchUsingFullText;

/**
 * Get the indexable data array for the model.
 *
 * @return array<string, mixed>
 */
#[SearchUsingFullText(['search_vector'], ['vector' => true])]
public function toSearchableArray(): array
{
    return ['search_vector' => null];
}
```

Only the column name is needed; Scout searches the stored value directly. Return only the vector column to avoid adding `LIKE` clauses for other attributes, which can prevent PostgreSQL from using the GIN index.

The `searchable` method also accepts a text search configuration, columns for trigram indexes, and a custom vector column name:

```php
$table->searchable(
    columns: ['title' => 'A', 'body' => 'D'],
    language: 'english',
    trigram: ['title'],
    tsvector: 'search_vector',
);
```

To remove the generated column and its indexes when rolling back a migration, use the `dropSearchable` method, passing the same trigram columns and vector column name:

```php
Schema::table('posts', function (Blueprint $table) {
    $table->dropSearchable(trigram: ['title'], tsvector: 'search_vector');
});
```

<a name="postgresql-search-options"></a>
#### PostgreSQL Search Options

You may customize PostgreSQL full-text search using the second argument to the `SearchUsingFullText` attribute:

| Option | Description | Default |
| --- | --- | --- |
| `vector` | Whether the full-text columns are stored `tsvector` columns. | `false` |
| `language` | The text search configuration, such as `english` or `public.english_unaccent`. | `english` |
| `mode` | The query syntax: `plain`, `phrase`, `websearch`, or `raw`. | `plain` |
| `rank` | The ranking function: `ts_rank` or `ts_rank_cd`. | `ts_rank` |
| `trigram` | A column name or array of columns for typo-tolerant matching. | None |
| `trigram_mode` | Whether trigram matching is used as a `fallback` or blended with full-text matches using `blend`. | `fallback` |

The `plain` mode searches for all query terms, while `phrase` matches terms in order. The `websearch` mode supports web search syntax, such as quoted phrases and excluded terms, and `raw` accepts PostgreSQL `tsquery` syntax. When searching a stored vector column, the `language` must match the text search configuration used to generate the column.

To enable typo tolerance, specify trigram columns in both the migration and the attribute options:

```php
#[SearchUsingFullText(['search_vector'], ['vector' => true, 'trigram' => ['title']])]
public function toSearchableArray(): array
{
    return ['search_vector' => null];
}
```

By default, Scout retries searches using trigram matching only when the initial search returns no results. Set `trigram_mode` to `blend` to include trigram matches alongside full-text matches and incorporate trigram similarity into relevance ranking.

> [!WARNING]
> Trigram matching requires the `pg_trgm` extension to be available on the connection's search path. When trigram columns are provided, the `searchable` migration method creates the extension, so the database user running migrations must have permission to create it.

You may override the `mode`, `language`, `rank`, `trigram`, and `trigram_mode` options for an individual search using the `options` method:

```php
$posts = Post::search('"hypervel scout"')->options(['mode' => 'websearch'])->get();
```

<a name="collection-engine"></a>
### Collection Engine

The "collection" engine is intended for quick prototypes, extremely small datasets (a few hundred records), or running tests. It retrieves all possible records from your database and uses Hypervel's `Str::is` helper to filter them in PHP, so it does not require any indexing or database-specific features. For anything beyond trivial use cases, you should use the [database engine](#database-engine) instead.

To use the collection engine, you may simply set the value of the `SCOUT_DRIVER` environment variable to `collection`, or specify the `collection` driver directly in your application's `scout` configuration file:

```ini
SCOUT_DRIVER=collection
```

Once you have specified the collection driver as your preferred driver, you may start [executing search queries](#searching) against your models. Search engine indexing, such as the indexing needed to seed Algolia, Meilisearch, or Typesense indexes, is unnecessary when using the collection engine.

#### Differences From Database Engine

While the database engine uses full-text indexes and `LIKE` clauses to find matching records efficiently, the collection engine pulls all records and filters them in PHP. The collection engine is the most portable option as it works across all relational databases supported by Hypervel (including SQLite); however, it is significantly less efficient than the database engine and should not be used with large datasets.

<a name="null-engine"></a>
### Null Engine

The "null" engine is a no-op driver useful for tests or any scenario where you want to disable search entirely without removing the `Searchable` trait from your models. All indexing and search calls return immediately without dispatching any work.

To use the null engine, set the `driver` value to `null` in your `config/scout.php` file:

```php
'driver' => 'null',
```

Scout also selects the null engine when the resolved `scout.driver` setting is absent or set to PHP `null`. Omitting the `SCOUT_DRIVER` environment variable does not do this because the shipped configuration defaults to the `collection` engine.

<a name="third-party-engine-configuration"></a>
## Third-Party Engine Configuration

The following configuration options are only relevant when using a third-party search engine such as Algolia, Meilisearch, or Typesense. If you are using the [database engine](#database-engine), you may skip this section.

<a name="configuring-model-indexes"></a>
### Configuring Model Indexes

When using a third-party engine, each Eloquent model is synced with a given search "index", which contains all of the searchable records for that model. By default, each model will be persisted to an index matching the model's typical "table" name. Typically, this is the plural form of the model name; however, you are free to customize the model's index by overriding the `searchableAs` method on the model:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;

class Post extends Model
{
    use Searchable;

    /**
     * Get the name of the index associated with the model.
     */
    public function searchableAs(): string
    {
        return 'posts_index';
    }
}
```

Alternatively, you may specify the model's index using the `SearchableAs` attribute. When using this attribute, the `prefix` defined in your application's `scout` configuration file will still be prepended to the index name, and child models inherit it:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Attributes\SearchableAs;
use Hypervel\Scout\Searchable;

#[SearchableAs('posts_index')]
class Post extends Model
{
    use Searchable;
}
```

> [!NOTE]
> The `searchableAs` method and `SearchableAs` attribute have no effect when using the database engine, which always searches the model's database table directly.

For more advanced use cases — such as zero-downtime index rebuilds via aliases — you may also override the `indexableAs` method to write to a different index name than the one used for searching. By default, `indexableAs` returns the same value as `searchableAs`:

```php
public function indexableAs(): string
{
    return 'posts_v2';
}
```

<a name="configuring-the-model-id"></a>
#### Configuring the Model ID

By default, Scout will use the primary key of the model as the model's unique ID / key that is stored in the search index. If you need to customize this behavior when using a third-party engine, you may override the `getScoutKey`, `getScoutKeyName`, and `getScoutKeyType` methods on the model. The `getScoutKeyType` method tells Scout how to query for the models matching your search results, so it should return `string` when your custom key is not an integer:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;

class User extends Model
{
    use Searchable;

    /**
     * Get the value used to index the model.
     */
    public function getScoutKey(): mixed
    {
        return $this->email;
    }

    /**
     * Get the key name used to index the model.
     */
    public function getScoutKeyName(): string
    {
        return 'email';
    }

    /**
     * Get the key type used to query the model.
     */
    public function getScoutKeyType(): string
    {
        return 'string';
    }
}
```

> [!WARNING]
> Meilisearch document identifiers may contain only letters, numbers, hyphens, and underscores, so custom Scout keys must follow that format when using Meilisearch.

<a name="algolia-configuration"></a>
### Algolia

<a name="algolia-index-settings"></a>
#### Index Settings

Sometimes you may want to configure additional settings on your Algolia indexes. While you can manage these settings via the Algolia UI, it is sometimes more efficient to manage the desired state of your index configuration directly from your application's `config/scout.php` configuration file.

This approach allows you to deploy these settings through your application's automated deployment pipeline, avoiding manual configuration and ensuring consistency across multiple environments. You may configure filterable attributes, ranking, faceting, or [any other supported settings](https://www.algolia.com/doc/rest-api/search/#tag/Indices/operation/setSettings).

To get started, add settings for each index in your application's `config/scout.php` configuration file:

```php
use App\Models\User;
use App\Models\Flight;

'algolia' => [
    'id' => env('ALGOLIA_APP_ID', ''),
    'secret' => env('ALGOLIA_SECRET', ''),
    'index-settings' => [
        User::class => [
            'searchableAttributes' => ['id', 'name', 'email'],
            'attributesForFaceting'=> ['filterOnly(email)'],
            // Other settings fields...
        ],
        Flight::class => [
            'searchableAttributes'=> ['id', 'destination'],
        ],
    ],
],
```

Entries may also be keyed by a literal index name string instead of a model class, which is useful when an index is not tied to a single model:

```php
'index-settings' => [
    'flights_v2' => [
        'searchableAttributes' => ['id', 'destination'],
    ],
],
```

If the model underlying a given index is soft deletable and is included in the `index-settings` array, Scout will automatically include support for faceting on soft deleted models on that index. If you have no other faceting attributes to define for a soft deletable model index, you may simply add an empty entry to the `index-settings` array for that model:

```php
'index-settings' => [
    Flight::class => []
],
```

After configuring your application's index settings, you must invoke the `scout:sync-index-settings` Artisan command. This command will inform Algolia of your currently configured index settings. For convenience, you may wish to make this command part of your deployment process:

```shell
php artisan scout:sync-index-settings
```

<a name="algolia-identifying-users"></a>
#### Identifying Users

Scout allows you to auto identify users when using Algolia. Associating the authenticated user with search operations may be helpful when viewing your search analytics within Algolia's dashboard. You can enable user identification by defining a `SCOUT_IDENTIFY` environment variable as `true` in your application's `.env` file:

```ini
SCOUT_IDENTIFY=true
```

Enabling this feature will also pass the request's IP address and your authenticated user's primary identifier to Algolia so this data is associated with any search request that is made by the user.

<a name="meilisearch-configuration"></a>
### Meilisearch

<a name="meilisearch-index-settings"></a>
#### Index Settings

Meilisearch requires you to pre-define index search settings such as filterable attributes, sortable attributes, and [other supported settings fields](https://docs.meilisearch.com/reference/api/settings.html).

Filterable attributes are any attributes you plan to filter on when invoking Scout's `where` method, while sortable attributes are any attributes you plan to sort by when invoking Scout's `orderBy` method. To define your index settings, adjust the `index-settings` portion of your `meilisearch` configuration entry in your application's `scout` configuration file:

```php
use App\Models\User;
use App\Models\Flight;

'meilisearch' => [
    'host' => env('MEILISEARCH_HOST', 'http://localhost:7700'),
    'key' => env('MEILISEARCH_KEY', null),
    'retries' => (int) env('MEILISEARCH_RETRIES', 3),
    'initial_retry_delay_ms' => (int) env('MEILISEARCH_INITIAL_RETRY_DELAY_MS', 100),
    'index-settings' => [
        User::class => [
            'filterableAttributes'=> ['id', 'name', 'email'],
            'sortableAttributes' => ['created_at'],
            // Other settings fields...
        ],
        Flight::class => [
            'filterableAttributes'=> ['id', 'destination'],
            'sortableAttributes' => ['updated_at'],
        ],
    ],
],
```

Entries may also be keyed by a literal index name string instead of a model class, which is useful when an index is not tied to a single model:

```php
'index-settings' => [
    'flights_v2' => [
        'filterableAttributes' => ['id', 'destination'],
        'sortableAttributes' => ['updated_at'],
    ],
],
```

If the model underlying a given index is soft deletable and is included in the `index-settings` array, Scout will automatically include support for filtering on soft deleted models on that index. If you have no other filterable or sortable attributes to define for a soft deletable model index, you may simply add an empty entry to the `index-settings` array for that model:

```php
'index-settings' => [
    Flight::class => []
],
```

After configuring your application's index settings, you must invoke the `scout:sync-index-settings` Artisan command. This command will inform Meilisearch of your currently configured index settings. For convenience, you may wish to make this command part of your deployment process:

```shell
php artisan scout:sync-index-settings
```

<a name="meilisearch-semantic-and-hybrid-search"></a>
#### Semantic and Hybrid Search

To use semantic or hybrid search with Meilisearch, configure an embedder in the index settings and embedding settings for each searchable model:

```php
'meilisearch' => [
    // ...
    'index-settings' => [
        Article::class => [
            'embedders' => [
                'default' => [
                    'source' => 'userProvided',
                    'dimensions' => 1536,
                ],
            ],
        ],
    ],
    'model-settings' => [
        Article::class => [
            'embedding' => [
                'embedder' => 'default',
                'dimensions' => 1536,
            ],
        ],
    ],
],
```

The model's `toSearchableEmbedding` method may return source text, which Scout embeds using the [Hypervel AI SDK](/docs/{{version}}/ai-sdk), or a precomputed embedding array. After updating the configuration, run the `scout:sync-index-settings` command.

Alternatively, you may use Meilisearch's native embeddings by setting the embedding `driver` to `meilisearch`. In this mode, Meilisearch generates document and query embeddings using the configured embedder, so the `dimensions` option and `toSearchableEmbedding` method are not required:

```php
'meilisearch' => [
    'index-settings' => [
        Article::class => [
            'embedders' => [
                'default' => [
                    'source' => 'openAi',
                    'apiKey' => env('OPENAI_API_KEY'),
                    'model' => 'text-embedding-3-small',
                    'documentTemplate' => 'An article titled {{ doc.title }}: {{ doc.body }}',
                ],
            ],
        ],
    ],
    'model-settings' => [
        Article::class => [
            'embedding' => [
                'embedder' => 'default',
                'driver' => 'meilisearch',
            ],
        ],
    ],
],
```

When using native embeddings, Scout will not generate or add vectors to indexed documents. You may still provide a precomputed query vector using the `vector` search option. As with other index settings, run the `scout:sync-index-settings` command after updating the embedder configuration.

For more information regarding the available embedder sources and their options, please consult the [Meilisearch hybrid search documentation](https://www.meilisearch.com/docs/capabilities/hybrid_search/getting_started).

<a name="meilisearch-data-types"></a>
#### Searchable Data Types

Meilisearch will only perform filter operations (`>`, `<`, etc.) on data of the correct type. When customizing your searchable data, you should ensure that numeric values are cast to their correct type:

```php
public function toSearchableArray()
{
    return [
        'id' => (int) $this->id,
        'name' => $this->name,
        'price' => (float) $this->price,
    ];
}
```

<a name="meilisearch-tenant-tokens"></a>
#### Tenant Tokens

Meilisearch tenant tokens let browser clients search with an enforced filter without exposing a parent API key. Scout signs these tokens locally when you provide the matching parent key UID and secret:

```php
use DateTimeImmutable;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Scout;
use LogicException;

$engine = Scout::engine('meilisearch');

if (! $engine instanceof MeilisearchEngine) {
    throw new LogicException('The Meilisearch engine is not configured.');
}

$token = $engine->generateTenantToken(
    searchRules: [
        'orders' => ['filter' => 'account_id = 42'],
    ],
    apiKeyUid: $parentKeyUid,
    apiKey: $parentKey,
    expiresAt: new DateTimeImmutable('+1 hour'),
);
```

The UID identifies the parent key while the key signs the token, so both values must describe the same Meilisearch key. Scout does not query the keys API while generating a token.

<a name="typesense-configuration"></a>
### Typesense

By default, the Typesense client retries a failed connection or a 5xx response up to three times, waiting one second between attempts. You may change `num_retries` and `retry_interval_seconds` under `typesense.client-settings` in your `config/scout.php` file.

The `connection_timeout_seconds` setting only limits how long Scout waits to connect. To limit each attempt, including the connection, set `typesense.timeout` in whole seconds. Each retry starts a new timeout. If you omit this setting or leave it at `null`, Scout's default HTTP client can wait indefinitely for a response.

If a write succeeds but the response is lost, the client may send the write again. For example, when using the `create` import action, the second attempt may report that the document already exists. Set `num_retries` to `0` to disable retries.

Scout's default HTTP client stops retries when a request is canceled. If you catch `TypesenseClientError` or use a custom queue exception reporter, [check for cancellation](/docs/{{version}}/coroutines#coroutine-cancellation) before handling the error. If you supply your own HTTP client, ensure the SDK doesn't retry canceled requests.

<a name="typesense-searchable-data"></a>
#### Preparing Searchable Data

When utilizing Typesense, your searchable models must define a `toSearchableArray` method that casts your model's primary key to a string and creation date to a UNIX timestamp:

```php
/**
 * Get the indexable data array for the model.
 *
 * @return array<string, mixed>
 */
public function toSearchableArray(): array
{
    return array_merge($this->toArray(),[
        'id' => (string) $this->id,
        'created_at' => $this->created_at->timestamp,
    ]);
}
```

You may define your Typesense collection schema in your application's `config/scout.php` file under `typesense.model-settings`, or directly on the model by defining a `typesenseCollectionSchema` method. A collection schema describes the data types of each field that is searchable via Typesense. Scout derives the collection name from the model's index name, so a `name` key in the schema is ignored. For more information on all available schema options, please consult the [Typesense documentation](https://typesense.org/docs/latest/api/collections.html#schema-parameters).

If you need to change your Typesense collection's schema after it has been defined, you may either run `scout:flush` and `scout:import`, which will delete all existing indexed data and recreate the schema. Or, you may use Typesense's API to modify the collection's schema without removing any indexed data.

If your searchable model is soft deletable, you should define a `__soft_deleted` field in the model's corresponding Typesense schema within your application's `config/scout.php` configuration file:

```php
User::class => [
    'collection-schema' => [
        'fields' => [
            // ...
            [
                'name' => '__soft_deleted',
                'type' => 'int32',
                'optional' => true,
            ],
        ],
    ],
],
```

<a name="typesense-embeddings"></a>
#### Embeddings

To enable semantic and hybrid search, define an `embedding` setting and vector field in the model's Typesense configuration. By default, Scout uses the [Hypervel AI SDK](/docs/{{version}}/ai-sdk) to generate embeddings:

```php
use App\Models\Article;

'model-settings' => [
    Article::class => [
        'collection-schema' => [
            'fields' => [
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'embedding', 'type' => 'float[]', 'num_dim' => 1536],
            ],
        ],
        'search-parameters' => ['query_by' => 'title'],
        'embedding' => [
            'attribute' => 'embedding',
            'dimensions' => 1536,
        ],
    ],
],
```

Your model's `toSearchableEmbedding` method should return the source text that Scout should embed or a precomputed embedding array:

```php
public function toSearchableEmbedding(): string|array
{
    return $this->title.' '.$this->content;
}
```

Alternatively, Typesense may generate document and query embeddings itself using an [auto-embedding field](https://typesense.org/docs/latest/api/vector-search.html). Set the embedding `driver` to `typesense` and define the field's `embed` configuration in the collection schema. Native embeddings do not require a `toSearchableEmbedding` method:

```php
'collection-schema' => [
    'fields' => [
        ['name' => 'title', 'type' => 'string'],
        [
            'name' => 'embedding',
            'type' => 'float[]',
            'embed' => [
                'from' => ['title'],
                'model_config' => ['model_name' => 'ts/all-MiniLM-L12-v2'],
            ],
        ],
    ],
],
'search-parameters' => ['query_by' => 'title'],
'embedding' => [
    'driver' => 'typesense',
    'attribute' => 'embedding',
],
```

Hybrid searches require at least one keyword field in the `query_by` search parameter.

<a name="typesense-dynamic-search-parameters"></a>
#### Dynamic Search Parameters

Default Typesense search parameters may be defined in `config/scout.php` under `typesense.model-settings`, or directly on the model by defining a `typesenseSearchParameters` method. In addition, Typesense allows you to modify your [search parameters](https://typesense.org/docs/latest/api/search.html#search-parameters) dynamically when performing a search operation via the `options` method:

```php
use App\Models\Todo;

Todo::search('Groceries')->options([
    'query_by' => 'title, description'
])->get();
```

Scout owns the `page` and `per_page` parameters used by Typesense. Choose the result size with Scout's `take` or `paginate` methods, or configure the `typesense.max_total_results` limit for large `take` queries. When this setting is omitted, `take` is limited to 1,000 results. Model search parameters and values passed to `options` may customize every other Typesense search parameter.

Typesense accepts between 1 and 250 results per paginator page. Scout rejects values outside that range before sending the search request.

<a name="turbopuffer-configuration"></a>
### Turbopuffer

Turbopuffer requires a schema and searchable attributes for each model. Define them in the `model-settings` array of your `turbopuffer` configuration within the `scout` configuration file:

```php
use App\Models\Article;

'turbopuffer' => [
    // ...
    'model-settings' => [
        Article::class => [
            'searchable-attributes' => [
                'title' => 3,
                'body' => 1,
            ],
            'schema' => [
                'title' => ['type' => 'string', 'full_text_search' => true],
                'body' => ['type' => 'string', 'full_text_search' => true],
                'status' => ['type' => 'string'],
            ],
        ],
    ],
],
```

The numeric values assigned to `searchable-attributes` are relative BM25 weights. In the example above, matches in the article title contribute three times the score of matches in the body.

To enable semantic and hybrid search, add an `embedding` setting and vector schema to the model's configuration:

```php
'turbopuffer' => [
    // ...
    'model-settings' => [
        Article::class => [
            'searchable-attributes' => [
                'title' => 3,
                'body' => 1,
            ],
            'embedding' => [
                'attribute' => 'embedding',
                'dimensions' => 1536,
            ],
            'schema' => [
                'title' => ['type' => 'string', 'full_text_search' => true],
                'body' => ['type' => 'string', 'full_text_search' => true],
                'embedding' => ['type' => '[1536]f32', 'ann' => true],
            ],
        ],
    ],
],
```

Your model's `toSearchableEmbedding` method should return the source text that Scout should embed or a precomputed embedding array. Scout generates source-text embeddings using the [Hypervel AI SDK](/docs/{{version}}/ai-sdk).

Alternatively, you may use Turbopuffer's native embeddings without installing the Hypervel AI SDK or defining a `toSearchableEmbedding` method. Set the embedding driver to `turbopuffer` and configure an `embed` schema on the searchable source attribute:

```php
'embedding' => [
    'driver' => 'turbopuffer',
    'attribute' => 'embedding_text',
],

'schema' => [
    // ...
    'embedding_text' => [
        'type' => 'string',
        'embed' => [
            'model' => 'voyage/voyage-4',
            'dimensions' => 1024,
            'attribute' => 'embedding',
        ],
    ],
],
```

The source attribute must be included in the model's `toSearchableArray` output.

To search with a precomputed query vector, pass a Turbopuffer `rank_by` expression to the `options` method:

```php
$articles = Article::search()
    ->options(['rank_by' => ['embedding', 'ANN', $queryEmbedding]])
    ->get();
```

Scout pages through Turbopuffer results by fetching the requested window, so paginated searches may not go beyond 10,000 results.

<a name="indexing"></a>
## Third-Party Engine Indexing

> [!NOTE]
> The indexing features described in this section are primarily relevant when using a third-party engine (Algolia, Meilisearch, Typesense, or Turbopuffer). The database engine searches your database tables directly, so it does not require manual index management.

<a name="batch-import"></a>
### Batch Import

If you are installing Scout into an existing project, you may already have database records you need to import into your indexes. Scout provides a `scout:import` Artisan command that you may use to import all of your existing records into your search indexes:

```shell
php artisan scout:import "App\Models\Post"
```

You may pass the `--fresh` option to flush the index before importing. This is useful when re-importing a model whose `toSearchableArray` shape has changed, or when you simply want to rebuild the index from scratch:

```shell
php artisan scout:import "App\Models\Post" --fresh
```

Alternatively, the `scout:queue-import` command imports your existing records via [queued jobs](/docs/{{version}}/queues). The work is processed in parallel by your queue workers:

```shell
php artisan scout:queue-import "App\Models\Post"
```

You may optionally control the chunk size, the ID range, and the destination queue:

```shell
php artisan scout:queue-import "App\Models\Post" --chunk=500 --min=1000 --max=50000 --queue=imports
```

Scout processes searchable and unsearchable records in chunks of 500 when their nested configuration members are omitted.

Imports run in ascending key order by default. To process the range from the highest key to the lowest, pass `--order=desc`:

```shell
php artisan scout:queue-import "App\Models\Post" --order=desc
```

The `--min` and `--max` options are useful for resuming a partial import, or for running several imports in parallel against different ranges. There is no `--fresh` option — to rebuild the index from scratch, run `scout:flush` first.

The `flush` command may be used to remove all of a model's records from your search indexes:

```shell
php artisan scout:flush "App\Models\Post"
```

By default, `scout:import` processes chunks in parallel using up to 50 concurrent coroutines. You may tune this by setting `command_concurrency` in your `config/scout.php` file or via the `SCOUT_COMMAND_CONCURRENCY` environment variable.

When the database engine stores embeddings, `scout:import` also limits concurrency to the imported models' connection pool, keeping one connection free for reading chunks. If that pool has only one connection, chunks are imported one at a time. This can mean fewer concurrent embedding requests than `command_concurrency` allows, but it keeps the import from exhausting its own pool. The limit doesn't cover other connections used by your hooks.

<a name="modifying-the-import-query"></a>
#### Modifying the Import Query

If you would like to modify the query that is used to retrieve all of your models for batch importing, you may define a `makeAllSearchableUsing` method on your model. This is a great place to add any eager relationship loading that may be necessary before importing your models:

```php
use Hypervel\Database\Eloquent\Builder;

/**
 * Modify the query used to retrieve models when making all of the models searchable.
 */
protected function makeAllSearchableUsing(Builder $query): Builder
{
    return $query->with('author');
}
```

> [!WARNING]
> When using a queue to batch import models, relationships eager loaded by the `makeAllSearchableUsing` method are [retrieved again in their entirety](/docs/{{version}}/queues#handling-relationships) when the job is processed, so any constraints applied to them are lost. If you need to constrain a relationship, eager load it in the [`makeSearchableUsing`](#modifying-records-before-importing) method instead, which runs within the job.

<a name="adding-records"></a>
### Adding Records

Once you have added the `Hypervel\Scout\Searchable` trait to a model, all you need to do is `save` or `create` a model instance and it will automatically be added to your search index. If you have configured Scout to [use queues](#queueing) this operation will be performed in the background by your queue worker:

```php
use App\Models\Order;

$order = new Order;

// ...

$order->save();
```

<a name="adding-records-via-query"></a>
#### Adding Records via Query

If you would like to add a collection of models to your search index via an Eloquent query, you may chain the `searchable` method onto the Eloquent query. The `searchable` method will [chunk the results](/docs/{{version}}/eloquent#chunking-results) of the query and add the records to your search index. Again, if you have configured Scout to use queues, all of the chunks will be imported in the background by your queue workers:

```php
use App\Models\Order;

Order::where('price', '>', 100)->searchable();
```

You may also call the `searchable` method on an Eloquent relationship instance:

```php
$user->orders()->searchable();
```

Or, if you already have a collection of Eloquent models in memory, you may call the `searchable` method on the collection instance to add the model instances to their corresponding index:

```php
$orders->searchable();
```

> [!NOTE]
> The `searchable` method can be considered an "upsert" operation. In other words, if the model record is already in your index, it will be updated. If it does not exist in the search index, it will be added to the index.

<a name="updating-records"></a>
### Updating Records

To update a searchable model, you only need to update the model instance's properties and `save` the model to your database. Scout will automatically persist the changes to your search index:

```php
use App\Models\Order;

$order = Order::find(1);

// Update the order...

$order->save();
```

You may also invoke the `searchable` method on an Eloquent query instance to update a collection of models. If the models do not exist in your search index, they will be created:

```php
Order::where('price', '>', 100)->searchable();
```

If you would like to update the search index records for all of the models in a relationship, you may invoke the `searchable` on the relationship instance:

```php
$user->orders()->searchable();
```

Or, if you already have a collection of Eloquent models in memory, you may call the `searchable` method on the collection instance to update the model instances in their corresponding index:

```php
$orders->searchable();
```

<a name="modifying-records-before-importing"></a>
#### Modifying Records Before Importing

Sometimes you may need to prepare the collection of models before they are made searchable. For instance, you may want to eager load a relationship so that the relationship data can be efficiently added to your search index. To accomplish this, define a `makeSearchableUsing` method on the corresponding model:

```php
use Hypervel\Database\Eloquent\Collection;

/**
 * Modify the collection of models being made searchable.
 */
public function makeSearchableUsing(Collection $models): Collection
{
    return $models->load('author');
}
```

<a name="conditionally-updating-the-search-index"></a>
#### Conditionally Updating the Search Index

By default, Scout will reindex an updated model regardless of which attributes were modified. If you would like to customize this behavior, you may define a `searchIndexShouldBeUpdated` method on your model:

```php
/**
 * Determine if the search index should be updated.
 */
public function searchIndexShouldBeUpdated(): bool
{
    return $this->wasRecentlyCreated || $this->wasChanged(['title', 'body']);
}
```

<a name="removing-records"></a>
### Removing Records

To remove a record from your index you may simply `delete` the model from the database. This may be done even if you are using [soft deleted](/docs/{{version}}/eloquent#soft-deleting) models:

```php
use App\Models\Order;

$order = Order::find(1);

$order->delete();
```

If you do not want to retrieve the model before deleting the record, you may use the `unsearchable` method on an Eloquent query instance:

```php
Order::where('price', '>', 100)->unsearchable();
```

If you would like to remove the search index records for all of the models in a relationship, you may invoke the `unsearchable` on the relationship instance:

```php
$user->orders()->unsearchable();
```

Or, if you already have a collection of Eloquent models in memory, you may call the `unsearchable` method on the collection instance to remove the model instances from their corresponding index:

```php
$orders->unsearchable();
```

To remove all of the model records from their corresponding index, you may invoke the `removeAllFromSearch` method:

```php
Order::removeAllFromSearch();
```

The optional `force` argument is passed to any registered [model-flush guard](#customizing-scout-lifecycles). Normal model calls and `scout:import --fresh` are unforced; the explicit `scout:flush` command passes `true`:

```php
Order::removeAllFromSearch(force: true);
```

Algolia, Meilisearch, Typesense, and Turbopuffer can also delete only the documents matched by a Scout Builder:

```php
use App\Models\Order;
use Hypervel\Scout\Contracts\DeletesByFilter;
use LogicException;

$builder = Order::search('')->where('account_id', 42);
$engine = (new Order)->searchableUsing();

if (! $engine instanceof DeletesByFilter) {
    throw new LogicException('The configured engine cannot delete by filter.');
}

$engine->deleteByFilter($builder);
```

Filtered deletion refuses an empty filter. It uses an explicit `within` index when provided and otherwise targets the model's writable `indexableAs` index. A missing target index is a successful no-op. The method returns only after the engine reports completion; SDK timeout and transport exceptions are not hidden.

Since Algolia and Meilisearch perform these deletions asynchronously, Scout waits for them to finish before returning. Large deletions may take several minutes; Meilisearch waits up to 500 seconds and checks every five seconds, so long deletions should run in a queued job or console command instead of a web request. Typesense deletes synchronously. Turbopuffer limits how many documents each request may delete, so Scout repeats the request until no matching documents remain.

<a name="pausing-indexing"></a>
### Pausing Indexing

Sometimes you may need to perform a batch of Eloquent operations on a model without syncing the model data to your search index. You may do this using the `withoutSyncingToSearch` method. This method accepts a single closure which will be immediately executed. Any model operations that occur within the closure will not be synced to the model's index:

```php
use App\Models\Order;

Order::withoutSyncingToSearch(function () {
    // Perform model actions...
});
```

The sync-disable state is scoped to the current coroutine, so disabling sync in one request or coroutine does not affect other concurrent coroutines.

If you need to disable and re-enable syncing without wrapping operations in a closure, Scout also exposes lower-level helpers:

```php
Order::disableSearchSyncing();

// Perform model actions without triggering search indexing...

Order::enableSearchSyncing();
```

You may also check the current state via `Order::isSearchSyncingEnabled()`.

<a name="conditionally-searchable-model-instances"></a>
### Conditionally Searchable Model Instances

Sometimes you may need to only make a model searchable under certain conditions. For example, imagine you have `App\Models\Post` model that may be in one of two states: "draft" and "published". You may only want to allow "published" posts to be searchable. To accomplish this, you may define a `shouldBeSearchable` method on your model:

```php
/**
 * Determine if the model should be searchable.
 */
public function shouldBeSearchable(): bool
{
    return $this->isPublished();
}
```

The `shouldBeSearchable` method is only applied when manipulating models through the `save` and `create` methods, queries, or relationships. Directly making models or collections searchable using the `searchable` method will override the result of the `shouldBeSearchable` method.

> [!WARNING]
> The `shouldBeSearchable` method is not applicable when using Scout's "database" engine, as all searchable data is always stored in the database. To achieve similar behavior when using the database engine, you should use [where clauses](#where-clauses) instead.

<a name="customizing-scout-jobs"></a>
### Customizing Scout Jobs

When [queue mode](#queueing) is enabled, Scout dispatches `Hypervel\Scout\Jobs\MakeSearchable` and `Hypervel\Scout\Jobs\RemoveFromSearch` jobs to perform the actual indexing. If you need to override either job class — for example, to add custom logging or middleware — you may register your own job classes from your application's `App\Providers\AppServiceProvider`:

```php
use App\Jobs\MyMakeSearchable;
use App\Jobs\MyRemoveFromSearch;
use Hypervel\Scout\Scout;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    Scout::makeSearchableUsing(MyMakeSearchable::class);
    Scout::removeFromSearchUsing(MyRemoveFromSearch::class);
}
```

Custom job classes should extend the corresponding default job and override only the methods you need to change. These overrides only affect queue-mode indexing. In the default mode, Scout defers indexing during HTTP requests and performs it immediately in other contexts without passing through a job class.

<a name="searching"></a>
## Searching

You may begin searching a model using the `search` method. The search method accepts a single string that will be used to search your models. You should then chain the `get` method onto the search query to retrieve the Eloquent models that match the given search query:

```php
use App\Models\Order;

$orders = Order::search('Star Trek')->get();
```

Since Scout searches return a collection of Eloquent models, you may even return the results directly from a route or controller and they will automatically be converted to JSON:

```php
use App\Models\Order;
use Hypervel\Http\Request;

Route::get('/search', function (Request $request) {
    return Order::search($request->search)->get();
});
```

If you would like to get the raw search results before they are converted to Eloquent models, you may use the `raw` method:

```php
$orders = Order::search('Star Trek')->raw();
```

<a name="custom-indexes"></a>
#### Custom Indexes

When searching using third-party engines, search queries will typically be performed on the index specified by the model's [searchableAs](#configuring-model-indexes) method. However, you may use the `within` method to specify a custom index that should be searched instead:

```php
$orders = Order::search('Star Trek')
    ->within('tv_shows_popularity_desc')
    ->get();
```

<a name="where-clauses"></a>
### Where Clauses

Scout allows you to add "where" clauses to your search queries. For example, basic equality checks are useful for scoping search queries by an owner ID:

```php
use App\Models\Order;

$orders = Order::search('Star Trek')->where('user_id', 1)->get();
```

You may also use the `=`, `!=`, `<`, `>`, `>=`, `<=` comparison operators to build more advanced queries:

```php
Order::search('Star Trek')
  ->where('status', '=', 'completed')
  ->where('is_refunded', '!=', true)
  ->where('total_price', '>', 100)
  ->where('shipping_cost', '<', 20)
  ->where('discount_percent', '>=', 10)
  ->where('item_count', '<=', 5)
  ->get();
```

In addition, the `whereIn` method may be used to verify that a given column's value is contained within the given array:

```php
$orders = Order::search('Star Trek')->whereIn(
    'status', ['open', 'paid']
)->get();
```

The `whereNotIn` method verifies that the given column's value is not contained in the given array:

```php
$orders = Order::search('Star Trek')->whereNotIn(
    'status', ['closed']
)->get();
```

When using Algolia, Scout preserves the type of each filter value. Pass integers and finite floats for numeric filters, strings for text filters, and booleans for boolean filters. Numeric-looking strings remain text values.

> [!WARNING]
> If your application is using Meilisearch, you must configure your application's [filterable attributes](#meilisearch-index-settings) before utilizing Scout's "where" clauses.

<a name="combining-raw-and-builder-filters"></a>
### Combining Raw and Builder Filters

Algolia, Meilisearch, Typesense, and Turbopuffer preserve a raw application filter supplied through `options` when you also add Scout `where` clauses. Scout groups the application expression with its compiled Builder expression so neither side changes the other's precedence:

```php
Order::search('Star Trek')
    ->options(['filters' => 'status:open OR status:paid']) // Algolia
    ->where('account_id', 42)
    ->get();
```

Use `filter` for Meilisearch, `filter_by` for Typesense, and `filters` for Turbopuffer. Meilisearch array filters retain their documented nested OR and outer AND structure; Scout appends its Builder expression as one additional outer AND term. Engine search callbacks receive the final composed options.

<a name="customizing-the-eloquent-results-query"></a>
#### Customizing the Eloquent Results Query

After Scout retrieves a list of matching Eloquent models from your application's search engine, Eloquent is used to retrieve all of the matching models by their primary keys. You may customize this query by invoking the `query` method. The `query` method accepts a closure that will receive the Eloquent query builder instance as an argument:

```php
use App\Models\Order;
use Hypervel\Database\Eloquent\Builder;

$orders = Order::search('Star Trek')
    ->query(fn (Builder $query) => $query->with('invoices'))
    ->get();
```

When using a third-party engine, this callback is invoked after the relevant models have already been retrieved from the search engine, so it should not be used for "filtering" results — use [Scout where clauses](#where-clauses) instead. However, when using the database engine, the `query` method's constraints are applied directly to the database query, so you may use it for filtering as well.

<a name="semantic-search"></a>
### Semantic Search

The database, Meilisearch, Typesense, and Turbopuffer engines support semantic search, which matches records based on the meaning of a query. The [database engine](#database-semantic-and-hybrid-search) requires PostgreSQL with pgvector. When Scout generates embeddings, semantic and hybrid searches require the [Hypervel AI SDK](/docs/{{version}}/ai-sdk). [Meilisearch's](#meilisearch-semantic-and-hybrid-search), [Typesense's](#typesense-embeddings), and [Turbopuffer's](#turbopuffer-configuration) native embeddings and their supported precomputed query vectors do not require the AI SDK.

Install the SDK and configure its embedding provider before using generated embeddings:

```shell
composer require hypervel/ai
```

Scout enables caching for generated embeddings even when `ai.caching.embeddings.cache` is disabled. The cache store, duration, and individual-input caching follow the AI SDK's [embedding cache configuration](/docs/{{version}}/ai-sdk#caching-embeddings). For Meilisearch, Typesense, and Turbopuffer, you may set `provider` and `model` in a model's `embedding` configuration to override the SDK's defaults.

After configuring embeddings for the selected engine, invoke the `semantic` method on a search query:

```php
$articles = Article::search('staying cool in the summer')
    ->semantic()
    ->get();
```

When using Meilisearch or Typesense, you may provide the query's embedding using the `vector` option:

```php
$articles = Article::search('staying cool in the summer')
    ->options(['vector' => $queryEmbedding])
    ->semantic()
    ->get();
```

When using the database engine, Meilisearch, or Typesense, you may provide a minimum similarity threshold between `0` and `1`. Turbopuffer does not support similarity thresholds and ignores this argument:

```php
$articles = Article::search('renewable energy storage')
    ->semantic(minSimilarity: 0.6)
    ->get();
```

To combine full-text and semantic search, use the `hybrid` method. Its first two arguments control the relative weights of text and semantic results:

```php
$articles = Article::search('renewable energy storage')
    ->hybrid(textWeight: 1, semanticWeight: 2)
    ->get();
```

Engines without semantic search support throw a `NotSupportedException` for semantic searches and perform a normal full-text search for hybrid searches.

<a name="pagination"></a>
### Pagination

In addition to retrieving a collection of models, you may paginate your search results using the `paginate` method. This method will return a `Hypervel\Pagination\LengthAwarePaginator` instance just as if you had [paginated a traditional Eloquent query](/docs/{{version}}/pagination):

```php
use App\Models\Order;

$orders = Order::search('Star Trek')->paginate();
```

You may specify how many models to retrieve per page by passing the amount as the first argument to the `paginate` method:

```php
$orders = Order::search('Star Trek')->paginate(15);
```

When using the database engine, you may also use the `simplePaginate` method. Unlike `paginate`, which retrieves the total number of matching records so it can display page numbers, `simplePaginate` only determines whether there are more results beyond the current page — making it more efficient for large datasets where you only need "previous" and "next" links:

```php
$orders = Order::search('Star Trek')->simplePaginate(15);
```

Once you have retrieved the results, you may display the results and render the page links using [Blade](/docs/{{version}}/blade) just as if you had paginated a traditional Eloquent query:

```html
<div class="container">
    @foreach ($orders as $order)
        {{ $order->price }}
    @endforeach
</div>

{{ $orders->links() }}
```

Of course, if you would like to retrieve the pagination results as JSON, you may return the paginator instance directly from a route or controller:

```php
use App\Models\Order;
use Hypervel\Http\Request;

Route::get('/orders', function (Request $request) {
    return Order::search($request->input('query'))->paginate(15);
});
```

> [!WARNING]
> Since search engines are not aware of your Eloquent model's global scope definitions, you should not utilize global scopes in applications that utilize Scout pagination. Or, you should recreate the global scope's constraints when searching via Scout.

<a name="soft-deleting"></a>
### Soft Deleting

If your indexed models are [soft deleting](/docs/{{version}}/eloquent#soft-deleting) and you need to search your soft deleted models, set the `soft_delete` option of the `config/scout.php` configuration file to `true`:

```php
'soft_delete' => true,
```

When this configuration option is `true`, Scout will not remove soft deleted models from the search index. Instead, it will set a hidden `__soft_deleted` attribute on the indexed record. Then, you may use the `withTrashed` or `onlyTrashed` methods to retrieve the soft deleted records when searching:

```php
use App\Models\Order;

// Include trashed records when retrieving results...
$orders = Order::search('Star Trek')->withTrashed()->get();

// Only include trashed records when retrieving results...
$orders = Order::search('Star Trek')->onlyTrashed()->get();
```

> [!NOTE]
> When a soft deleted model is permanently deleted using `forceDelete`, Scout will remove it from the search index automatically.

<a name="customizing-engine-searches"></a>
### Customizing Engine Searches

If you need to perform advanced customization of the search behavior of an engine you may pass a closure as the second argument to the `search` method. For example, you could use this callback to add geo-location data before the search query is sent to Algolia:

```php
use Algolia\AlgoliaSearch\Api\SearchClient;
use App\Models\Order;

Order::search(
    'Star Trek',
    function (SearchClient $algolia, string $query, array $options) {
        $options['aroundLatLng'] = '36,111';
        $options['aroundRadius'] = 1000000;

        return $algolia->searchSingleIndex(
            'orders',
            array_merge(['query' => $query], $options),
        );
    }
)->get();
```

<a name="custom-engines"></a>
## Custom Engines

<a name="writing-the-engine"></a>
#### Writing the Engine

If one of the built-in Scout search engines doesn't fit your needs, you may write your own custom engine and register it with Scout. Your engine should extend the `Hypervel\Scout\Engines\Engine` abstract class. This abstract class contains eleven methods your custom engine must implement:

```php
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;

abstract public function update(EloquentCollection $models): void;
abstract public function delete(EloquentCollection $models): void;
abstract public function search(Builder $builder): mixed;
abstract public function paginate(Builder $builder, int $perPage, int $page): mixed;
abstract public function mapIds(mixed $results): Collection;
abstract public function map(Builder $builder, mixed $results, Model $model): EloquentCollection;
abstract public function lazyMap(Builder $builder, mixed $results, Model $model): LazyCollection;
abstract public function getTotalCount(mixed $results): int;
abstract public function flush(Model $model): void;
abstract public function createIndex(string $name, array $options = []): mixed;
abstract public function deleteIndex(string $name): mixed;
```

You may find it helpful to review the implementations of these methods on the `Hypervel\Scout\Engines\AlgoliaEngine` class. This class will provide you with a good starting point for learning how to implement each of these methods in your own engine.

<a name="engine-capabilities"></a>
#### Engine Capabilities

Custom external engines may opt into additional Scout features by implementing the matching capability contracts in `Hypervel\Scout\Contracts`:

- `PreparesPartitionedSearch` — declares that the engine honors the `Builder` Scout prepares before calling it on reads, passes every indexed document through `Scout::prepareSearchableDocument()`, and passes any engine-owned index or schema settings through `Scout::prepareIndexSettings()`, allowing tenant-scoped models to run on the engine when [Tenancy](/docs/{{version}}/tenancy#scout) is enabled.
- `DeletesByFilter` — deletes matching documents by filter expression (used by tenant purge). Implementations must call `Scout::prepareBuilder()` explicitly before compiling filters and omit model default filters when `$builder->explicitFiltersOnly` is true.
- `ConfiguresFilterAttributes` — configures an attribute as filter-only in the engine's index settings or schema.
- `UpdatesIndexSettings` — supports `scout:sync-index-settings` and settings updates from `scout:index`.
- `IssuesScopedSearchKeys` — issues short-lived `Hypervel\Scout\ScopedSearchKey` browser credentials restricted to one filter value and index set.
- `SupportsSemanticSearch` — declares support for `semantic()` and `hybrid()` queries.

Built-in external engines advertise only the capabilities they support. Algolia, Meilisearch, Typesense, and Turbopuffer all implement `PreparesPartitionedSearch`, `DeletesByFilter`, and `ConfiguresFilterAttributes`. Algolia, Meilisearch, and Typesense also implement `IssuesScopedSearchKeys` using their driver-owned `search_key` settings in `config/scout.php`; Turbopuffer does not issue browser search credentials.

<a name="registering-the-engine"></a>
#### Registering the Engine

Once you have written your custom engine, you may register it with Scout using the `extend` method of the Scout engine manager. Scout's engine manager may be resolved from the Hypervel service container. You should call the `extend` method from the `boot` method of your `App\Providers\AppServiceProvider` class or any other service provider used by your application:

```php
use App\ScoutExtensions\MySqlSearchEngine;
use Hypervel\Scout\EngineManager;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    resolve(EngineManager::class)->extend('mysql', function () {
        return new MySqlSearchEngine;
    });
}
```

Once your engine has been registered, you may specify it as your default Scout `driver` in your application's `config/scout.php` configuration file:

```php
'driver' => 'mysql',
```

<a name="credits"></a>
## Credits

Hypervel Scout began as a port of [Laravel Scout](https://github.com/laravel/scout) and has been adapted for Hypervel's framework architecture and coroutine runtime.
