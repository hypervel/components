# Laravel Bridge

- [Introduction](#introduction)
- [Installation](#installation)
- [Sharing a Queue](#sharing-a-queue)
    - [Configuring Redis](#configuring-redis)
    - [Dispatching a Job](#dispatching-a-job)
    - [Running the Worker](#running-the-worker)
- [Choosing Compatible Jobs](#choosing-compatible-jobs)

<a name="introduction"></a>
## Introduction

The Laravel bridge lets you dispatch jobs from a Laravel application and process them in a separate Hypervel application. For example, you might use a Hypervel worker to deliver webhooks while your Laravel workers continue to process the rest of your jobs.

<a name="installation"></a>
## Installation

Install the bridge in your Hypervel application using Composer. Your Laravel application doesn't need an additional package.

```shell
composer require hypervel/laravel-bridge
```

The queue integration is disabled by default. To enable it, set `LARAVEL_BRIDGE_QUEUE` to `true` in your Hypervel application's `.env` file.

```ini
LARAVEL_BRIDGE_QUEUE=true
```

> [!NOTE]
> The bridge applies to **all queue connections** in your Hypervel application. Use the same setting for every Hypervel process that shares those queues, including dispatchers, workers, outbox relays, and Artisan commands.
>
> Before changing the setting, stop dispatching new jobs and finish processing pending and delayed jobs, outbox messages, and any failed jobs you intend to retry. Then stop workers and relays through your process manager since `queue:restart` uses a different cache key when the bridge is enabled.

You may also publish the `laravel-bridge.php` configuration file using the `vendor:publish` Artisan command.

```shell
php artisan vendor:publish --tag=laravel-bridge-config
```

<a name="sharing-a-queue"></a>
## Sharing a Queue

Use a dedicated queue for jobs that Hypervel will process. In this example, the Laravel application dispatches jobs to the `webhooks` queue and only Hypervel workers listen to it.

> [!WARNING]
> Hypervel unserializes the PHP objects in each queued job. Only allow trusted applications to push jobs onto queues your workers process.

<a name="configuring-redis"></a>
### Configuring Redis

Use the same queue and cache database settings in both applications. Match Hypervel's [coordination store](/docs/{{version}}/cache#coordination-store) to Laravel's signal store for pause and restart commands. Configure unique-job and overlap locks separately. This example uses standalone Redis with PhpRedis.

```ini
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PREFIX=shop:
REDIS_QUEUE_CONNECTION=default
REDIS_DB=0

CACHE_STORE=redis
CACHE_PREFIX=""
REDIS_CACHE_CONNECTION=cache
REDIS_CACHE_DB=1
```

Both applications use database `1` for cache values and database `0` for queues and locks. Configure locks separately so both clients produce `shop:_lock:<name>` while cache values keep the `shop:` prefix.

- **Hypervel** — Set `REDIS_CACHE_LOCK_CONNECTION=default`. The cache store adds `_lock:` to lock keys.
- **Laravel** — In `config/database.php`, copy the `default` Redis connection to `locks` and set its `prefix` to `shop:_lock:`. Set `REDIS_CACHE_LOCK_CONNECTION=locks`.

Keep serialization settings aligned. If you customize prefixes, match the full physical keys for values and locks separately. On Redis Cluster, both frameworks automatically tag queue names that lack a hash tag.

The `queue:pause` and `queue:resume` commands identify a queue by its connection name and queue name. For this example, run `php artisan queue:pause redis:webhooks` in either application to pause processing. The `queue:restart` signal applies to all workers polling the shared cache key, including workers listening to other queues.

<a name="dispatching-a-job"></a>
### Dispatching a Job

Suppose your Laravel application has an `App\Jobs\DeliverWebhook` job that accepts a delivery ID. You can dispatch the job to the `webhooks` queue using the `onConnection` and `onQueue` methods.

```php
use App\Jobs\DeliverWebhook;

DeliverWebhook::dispatch(42)->onConnection('redis')->onQueue('webhooks');
```

Laravel serializes the job's class name and properties, so your Hypervel job needs the same fully qualified class name and matching properties. Assuming the Laravel job has a public integer `$deliveryId` property, you could define the job in your Hypervel application as follows.

```php
<?php

namespace App\Jobs;

use App\Services\WebhookDelivery;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;

class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public int $deliveryId,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(WebhookDelivery $delivery): void
    {
        $delivery->send($this->deliveryId);
    }
}
```

When the worker processes the job, it restores the `$deliveryId` property without calling the constructor. Hypervel's [service container](/docs/{{version}}/container) then injects the `WebhookDelivery` service into the `handle` method. You can share this service between applications if its dependencies are available in both.

<a name="running-the-worker"></a>
### Running the Worker

Finally, start a worker in your Hypervel application to process jobs from the `webhooks` queue.

```shell
php artisan queue:work redis --queue=webhooks --concurrency=10
```

[Concurrent processing](/docs/{{version}}/queues#concurrent-processing) lets the worker handle other deliveries while one job waits for an HTTP response. Keep per-job values off shared services and static properties. See [coroutine context](/docs/{{version}}/coroutine-context) for storing values during a job.

<a name="choosing-compatible-jobs"></a>
## Choosing Compatible Jobs

Jobs that carry IDs or other simple values are the easiest to share. When choosing other jobs to run on Hypervel, keep the following differences in mind.

- **Serialized objects** – Your Hypervel application needs a compatible class for every object Laravel serializes, including job middleware and objects stored in [context](/docs/{{version}}/context).
- **Eloquent models** – The bridge recognizes Laravel's model identifiers. Your worker needs matching model classes, database connection names, and access to the records.
- **Encrypted jobs** – Configure both applications to use the same application key and cipher.
- **Unique, debounced, or overlapping jobs** – Match job identity, [physical keys](#configuring-redis) and lock scope in both applications. For example, a tenant-specific lock in Hypervel has a different key from an unscoped lock in Laravel.
- **Batches** – Keep a batch and its jobs in one framework since Hypervel and Laravel use different batch schemas and track progress differently.
- **Rate limits** – Each framework tracks its own rate limits, even when both applications use the same Redis server.

Any packages your job depends on must also work in Hypervel. The bridge doesn't enable Laravel workers to restore Hypervel-specific classes.
