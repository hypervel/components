# Eloquent benchmarks

This developer-only harness times how Eloquent runs a query and builds models from its rows, how it gathers the keys of an eager load, how it turns models into arrays and JSON (collections, their related models, resource collections and single models), and how it builds a new model. It shows what a change to any of those costs or saves for each shape. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Eloquent/benchmark.php
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Eloquent/benchmark.php --scenarios=collection-to-array-100,model-to-array --json
```

The script creates a temporary SQLite database with 10 authors and 200 chirps, the data of the public chirps workload, plus 40 likes for the many-to-many cases, and removes it when it finishes. Models and rows are prepared once per scenario, before timing starts, so only the hydration, the key gathering or the conversion is timed. The `query-*` scenarios time whole queries.

`--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per call (median, minimum and maximum of the samples) and the peak heap one call adds. `--json` prints the same figures as JSON.

## Coverage

| Scenarios | Purpose |
|---|---|
| `query-1`, `query-15`, `query-100`, `query-200` | A whole `get()` of that many chirps. Swoole's SQLite hook is off while they run: inside a coroutine it sends every row step to a thread pool, which would bury the framework's own cost |
| `query-author-1`, `query-author-50`, `query-author-offset` | Load one chirp, 50 chirps or the second 50 with the author's ID and username using `with` |
| `query-joined-1`, `query-joined-50`, `query-joined-offset` | The same reads using `withJoined`, including the second page that uses a separate author query |
| `query-model-*`, `query-array-*` | Read and serialize 1, 50 or 200 chirps with or without authors using `get()->toArray()` or `asArray()->get()->all()`. The listener cases read 50 chirps with a `retrieved` listener |
| `cursor-page-15`, `cursor-page-read-15` | A middle `cursorPaginate(15)` page of chirps, built only and with its next and previous cursors read as a response does. The SQLite hook is off |
| `cursor-page-pivot-15`, `cursor-page-pivot-read-15` | The same page through a many-to-many relation, which also builds a pivot for each row |
| `cursor-100`, `cursor-callback-100` | Consume 100 models through a cursor, with and without an after-query callback. The SQLite hook is off |
| `hydrate-1`, `hydrate-2`, `hydrate-15`, `hydrate-100`, `hydrate-1000` | `hydrate()` on one query builder for that many rows; one row is built on its own, as `find()` does |
| `hydrate-defaults-15` | Hydrate 15 rows when the model's own `defaults()` requires checking all properties on every query |
| `hydrate-listener-100` | Hydrate 100 rows for a model with a `retrieved` listener |
| `hydrate-pivots-2`, `hydrate-pivots-100`, `hydrate-pivots-wide-100` | Copy the related models and hydrate timestamped pivots on a warm relation. The wide rows include 40 extra columns. Querying and serialization are excluded |
| `relation-keys-15` to `relation-keys-10000` | The keys a `hasMany` eager load gathers from that many parents, each with its own integer key |
| `relation-keys-string-15` to `relation-keys-string-10000` | The same with string keys |
| `belongs-to-keys-15` to `belongs-to-keys-1000` | The foreign keys a `belongsTo` eager load gathers from that many children of ten parents, as a page of chirps gives |
| `belongs-to-keys-distinct-100`, `belongs-to-keys-distinct-1000` | The same when every child has its own parent |
| `belongs-to-keys-string-100`, `belongs-to-keys-string-distinct-1000` | String foreign keys, shared and one per child |
| `belongs-to-match-50` | `match()` alone for a page of chirps and their ten authors: the relation has not read these chirps' keys, so it reads each one itself |
| `eager-parse-one`, `eager-parse-nested` | Clone a builder and call `with()` on one name or a three-level path, without running the query |
| `eager-parse-wide`, `eager-parse-parents` | Parse 100 names or 100 parents each with one child, using the same builder setup |
| `eager-load-belongs-to-50` | A whole `belongsTo` eager load onto a page of 50 chirps: the constraints, the query for the ten authors and the match. The SQLite hook is off, as for the queries |
| `eager-steps-has-many-100` | The steps of a `hasMany` eager load around its query, for 100 parents with two children each: building the relation, the constraints, `initRelation()` and `match()` |
| `collection-to-array-2`, `collection-to-array-15`, `collection-to-array-100` | `toArray()` on chirps that share ten eager-loaded authors, as a page of results does |
| `collection-to-array-pairs-100` | Each adjacent pair shares a distinct author instance, so most authors first appear after the first repeated instance |
| `collection-to-array-plain-100` | 100 chirps without relations |
| `collection-to-array-casts-100` | 100 accounts with a hidden attribute, a `bool` and a `datetime` cast, and an accessor for a value that is not stored |
| `collection-to-array-general-100` | The same accounts with a column that has an `array` cast |
| `collection-to-array-merged-casts-100` | The same accounts, each with one cast its class does not have, as `withCasts()` and `withExists()` give every model of a query |
| `collection-to-array-made-hidden-100` | The same accounts after `makeHidden()` on the collection |
| `collection-to-array-zone-100` | The same accounts in a zone other than UTC, where every date takes the date parser |
| `collection-to-array-refused-100` | The same accounts of a class that overrides a method the serialization shortcuts skip |
| `collection-to-array-unshared-100` | Every chirp holds its own author instance, so nothing can be reused |
| `collection-to-array-pivot-100` | 100 authors that each hold a pivot model, as a `belongsToMany` relation returns them |
| `collection-to-array-hidden-pivot-100` | The same authors with the pivot hidden |
| `collection-to-array-nested` | Ten authors, each with a collection of twenty chirps |
| `collection-to-array-empty-children-100` | Every chirp holds an empty child collection |
| `resource-fields`, `resource-merge-named-20`, `resource-merge-list-20` | Resolve a single resource with nested fields or 20 merges of named fields or list items |
| `resource-rows-1`, `resource-rows-100` | Resolve a collection of one or 100 two-field arrays |
| `resource-wrap-100`, `resource-collection-100` | Wrap 100 chirps with eager-loaded authors in resources, or resolve the already wrapped collection |
| `resource-model-fields-100` | Resolve 100 chirps through a resource that names its fields: the key, the text, the creation date and the loaded author |
| `json-api-1`, `json-api-100` | Wrap and resolve one or 100 chirps as JSON:API resources with authors already loaded and no requested relationships |
| `json-api-sparse-100`, `json-api-author-100` | Resolve the same 100 chirps with only the text field or with author identifiers |
| `json-api-included-authors-100`, `json-api-included-chirps-200` | Resolve the included resources and then the data, as a response does: 100 chirps that share ten authors, and ten authors with twenty chirps each |
| `collection-json-15`, `collection-json-100` | `json_encode()` on the shared-author collections |
| `model-to-array`, `model-to-array-plain` | One model on its own, with and without its author |
| `model-to-array-null-casts` | Serialize three loaded null columns on a model that forwards `castAttribute()` to its parent |
| `model-read`, `model-read-uuid` | Reading the key, a plain attribute and a `bool` attribute of one stored model, and the same for a model with a UUID key |
| `model-isset`, `model-isset-relation`, `model-isset-accessor`, `model-isset-missing` | Check a stored column, a loaded relation, a virtual accessor or a missing name |
| `model-data-get-missing` | Look up a missing name with `data_get()` |
| `model-isset-missing-cast`, `model-isset-virtual-cast`, `model-read-virtual-cast` | Probe an omitted primitive and enum together, or probe or read a custom cast built from another column. Add `-override` for a model that forwards `castAttribute()` to its parent. Append `-first` to either form for a fresh clone per call. |
| `model-read-casts-first`, `model-read-casts-repeat` | Read an object, a collection and a timestamp on a fresh clone or repeatedly on one model |
| `model-read-timestamp` | Reading `created_at` of one stored model, which has no cast of its own |
| `model-new` | One new model with no attributes |
| `model-new-defaults` | The same for a class with its own `defaults()`, which runs every construction step for each instance |
| `model-new-instance` | `newInstance()` on a model with casts, as a query calls it for the models it builds |
| `model-new-filled` | One new model given two fillable attributes |
| `model-new-filled-casts` | One new model given five, with an `int`, a `bool`, a `datetime` and an `array` cast among them |
| `model-new-filled-decimal` | One new model given one attribute with a `decimal` cast, which takes the general checks |
| `model-new-filled-customized` | The two attributes for a class with its own version of a check the attribute shortcuts skip |
| `save-insert`, `create` | Inserting a new model with two attributes set, through `save()` and through `create()` |
| `save-update`, `model-update` | Saving a stored model with one changed attribute, and the same through `update()` |
| `save-update-observer` | The same save with one class observer for the `saved` event |
| `save-update-customized` | The same save for a class with its own version of every step a save may skip, and of a check the attribute shortcuts skip |
| `save-update-casts` | A save with a changed `bool` and a changed `int` attribute |
| `save-update-uuid` | The save of `save-update` for a model with a UUID key |
| `save-update-zone` | The same save in a time zone other than UTC, where stored dates are parsed to compare them |
| `save-unchanged` | Saving a stored model with nothing changed |
| `model-delete` | Deleting a stored model |
| `upsert-1`, `upsert-100` | Upsert one or 100 rows with automatic timestamps on the instant connection |
| `builder-update` | An update through the model's query builder, which adds the timestamp |

The scenarios that write run on a connection that answers every statement at once, so they time the model's own work around the statement and not the database. Each write starts from the row as a query read it.

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each. Check the single-model and single-row scenarios as well as the collection ones: work shared across a collection or a batch must not make a lone model slower.
