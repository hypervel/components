<p align="center"><a href="https://hypervel.org" target="_blank"><img src="https://hypervel.org/logo.png" width="400"></a></p>

<p align="center">
<a href="https://github.com/hypervel/components/actions"><img src="https://github.com/hypervel/components/actions/workflows/tests.yml/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/hypervel/framework"><img src="https://img.shields.io/packagist/dt/hypervel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/hypervel/components"><img src="https://img.shields.io/packagist/v/hypervel/components" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/hypervel/components"><img src="https://img.shields.io/packagist/l/hypervel/components" alt="License"></a>
</p>

> [!WARNING]
> This branch contains the ongoing, unreleased work for the Hypervel 0.4 rewrite.
>
> Hypervel 0.4 is not ready for use yet. APIs, behavior, configuration, and package internals may change unexpectedly while the rewrite is still in progress.
>
> If you are experimenting with this branch, see the [0.4 documentation](https://hypervel.org/docs). If you are coming from Laravel, begin with the [porting guide](https://hypervel.org/docs/porting-from-laravel).
>
> Please do not use this branch for projects until a beta release is tagged. If you are experimenting or testing the rewrite, bug reports and feedback are very welcome.

## About Hypervel

> [!NOTE]
> This repository contains the core components of the Hypervel framework. If you want to create a Hypervel application, visit the [Hypervel application repository](https://github.com/hypervel/hypervel).

Hypervel is a modern, asynchronous PHP framework built for high performance and scalability.

Hypervel runs applications in long-lived Swoole workers, using coroutines to handle requests, background jobs, and network operations concurrently. While one coroutine waits for a database query, HTTP response, or other I/O, the worker can continue other work. This concurrency model runs throughout the framework, letting you write familiar sequential PHP while taking advantage of concurrent execution.

Hypervel is built for traditional web applications, APIs, microservices, real-time services, background workers, and other applications that spend meaningful time waiting on external systems.

## Framework Features

Hypervel includes the features expected from a modern full-stack framework:

- Fast, expressive [routing](https://hypervel.org/docs/routing) and middleware.
- A powerful [dependency injection container](https://hypervel.org/docs/container) and service provider system.
- [Eloquent ORM](https://hypervel.org/docs/eloquent), schema building, and [database migrations](https://hypervel.org/docs/migrations).
- Multiple [session](https://hypervel.org/docs/session) and [cache](https://hypervel.org/docs/cache) stores.
- [Background jobs](https://hypervel.org/docs/queues), job batching, and [task scheduling](https://hypervel.org/docs/scheduling).
- Real-time [event broadcasting](https://hypervel.org/docs/broadcasting) and [WebSocket support](https://hypervel.org/docs/websockets).
- [Authentication](https://hypervel.org/docs/authentication), [authorization](https://hypervel.org/docs/authorization), [validation](https://hypervel.org/docs/validation), [notifications](https://hypervel.org/docs/notifications), [mail](https://hypervel.org/docs/mail), and [filesystem storage](https://hypervel.org/docs/filesystem).
- [Blade templates](https://hypervel.org/docs/blade) and [Vite](https://hypervel.org/docs/vite) integration for full-stack applications.
- [AI SDK](https://hypervel.org/docs/ai-sdk) for agents, tools, and streaming, plus [MCP](https://hypervel.org/docs/mcp) server support.
- First-class [coroutines](https://hypervel.org/docs/coroutines) and [concurrent HTTP requests](https://hypervel.org/docs/http-client#concurrent-requests).
- Persistent [database](https://hypervel.org/docs/database#connection-pooling) and [Redis](https://hypervel.org/docs/redis#connection-pooling) connection pools.
- Coroutine-aware [testing](https://hypervel.org/docs/testing), with [Testbench](https://hypervel.org/docs/testbench) for package development.
- [gRPC](https://hypervel.org/docs/grpc) and [custom server processes](https://hypervel.org/docs/server-processes).

## Laravel Compatibility

Hypervel aims for Laravel API compatibility wherever it fits, while having its own architecture, features, supported integrations, and direction. Many Hypervel components are adapted from Laravel packages for Hypervel's asynchronous runtime, performance requirements, and coroutine safety.

Moving an existing Laravel application or package to Hypervel is a deliberate port, not a namespace replacement. The [porting guide](https://hypervel.org/docs/porting-from-laravel) explains what needs to change and why.

## Project Direction

Hypervel will continue to track and port Laravel features where they fit, while building features designed for Hypervel's runtime. Examples include:

- First-class [modular monolith support](https://hypervel.org/docs/modules) with self-contained Composer path-package modules wired by convention.
- Integrated [framework-level multi-tenancy](https://hypervel.org/docs/tenancy) with coroutine-scoped isolation across Eloquent, queues, sessions, authentication, cache, broadcasting, and rate limiters.
- [Native WebSocket support](https://hypervel.org/docs/websockets), integrated with Hypervel's routing, middleware, dependency injection, and events.
- [Reverb powered by Swoole's built-in WebSocket server](https://hypervel.org/docs/reverb), running alongside your application with no separate deployment and scaling across multiple workers.
- Coroutine-aware [PHPStan static analysis](https://hypervel.org/docs/static-analysis), combining framework model and container analysis with checks for coroutine and long-running worker safety.
- A [transactional queue outbox](https://hypervel.org/docs/queue-outbox) that stores jobs in the same transaction as your database changes, so they survive an application crash or queue outage after commit.
- [gRPC client and server support](https://hypervel.org/docs/grpc).
- [OpenTelemetry integration](https://hypervel.org/docs/opentelemetry) for metrics, traces, and logs.
- First-party [ClickHouse database support](https://hypervel.org/docs/clickhouse) with pooled HTTP connections, streaming queries and ingestion, analytical query builder clauses, Eloquent models, migrations, and cluster-aware schema management.
- [API integrations and SDKs](https://hypervel.org/docs/saloon), built on Hypervel's HTTP client with coroutine concurrency, caching, rate limiting, and Telescope support.
- [Typed data objects](https://hypervel.org/docs/data-objects) integrated with request validation, Eloquent, HTTP responses, and contextual dependency injection.
- [Role and permission management](https://hypervel.org/docs/permission) integrated with Hypervel's authorization system, with explicit allow and deny permissions and tenant partitioning.
- Authentication caching for [user lookups](https://hypervel.org/docs/authentication#user-lookup-cache), [Sanctum tokens](https://hypervel.org/docs/sanctum#token-caching), and [Passport tokens and clients](https://hypervel.org/docs/passport#token-and-client-caching).
- A [Redis session system with user-session management](https://hypervel.org/docs/session#managing-user-sessions).
- A dedicated [rate limiter](https://hypervel.org/docs/rate-limiting).
- [Layered cache stores](https://hypervel.org/docs/cache#building-cache-stacks).
- [Dual-mode Redis cache tags](https://hypervel.org/docs/cache#redis-tag-modes).
- [Redis-backed job batch results](https://hypervel.org/docs/queues#storing-batch-results-in-redis) for processing large batches without updating a shared database row for every job completion.
- Persistent [database](https://hypervel.org/docs/database#connection-pooling) and [Redis](https://hypervel.org/docs/redis#connection-pooling) connection pools.
- [Object pooling](https://hypervel.org/docs/pools#object-pools) for reusable SDK clients and other expensive objects.
- [Aspect-oriented programming (AOP)](https://hypervel.org/docs/aop) for intercepting method calls without modifying the target classes.

Built-in integration with [SonicStack](https://sonicstack.io) is also planned. SonicStack is Hypervel's deployment platform and is how we plan to fund ongoing framework development.

## Requirements

Hypervel 0.4 requires PHP 8.5 or later and the official Swoole extension 6.3.2 or later. Hypervel's Redis integrations use the PhpRedis extension 6.1 or later; Predis is not supported.

See the [installation documentation](https://hypervel.org/docs/installation#requirements) for the complete list of required PHP extensions and setup instructions.

## This Repository

This monorepo contains Hypervel's core framework components and first-party packages. Components are developed and tested together here, then published as separate Composer packages. Framework changes and pull requests should be submitted to this repository rather than the split package repositories.

## Documentation

Documentation for Hypervel is available at [hypervel.org/docs](https://hypervel.org/docs).

Hypervel's documentation follows the structure and style of Laravel's documentation, and portions are adapted from it. Our thanks to the Laravel community.

## Contributing

Thank you for considering contributing to Hypervel. The [contribution guide](https://hypervel.org/docs/contributions) explains which changes are accepted, how to run the required checks, and how to prepare a pull request.

For support questions, ideas, and feature requests, please use [GitHub Discussions](https://github.com/hypervel/components/discussions).

## Code of Conduct

Please review and follow Hypervel's [Code of Conduct](https://hypervel.org/docs/contributions#code-of-conduct) when participating in the community.

## Security Vulnerabilities

If you discover a security vulnerability in Hypervel, please report it privately by emailing Albert Chen at [albert@hypervel.org](mailto:albert@hypervel.org). Security vulnerabilities will be addressed promptly.

Please do not report security vulnerabilities through public GitHub issues or discussions.

## License

The Hypervel framework is open-sourced software licensed under the [MIT license](https://github.com/hypervel/components/blob/0.4/LICENSE.md).

## Created by

<table align="center">
    <tr>
        <td align="center">
            <a href="https://github.com/albertcht">
                <img src="https://github.com/albertcht.png?size=96" width="96" alt="Albert Chen">
                <br>
                <sub><b>Albert Chen</b></sub>
            </a>
        </td>
        <td align="center">
            <a href="https://github.com/binaryfire">
                <img src="https://github.com/binaryfire.png?size=96" width="96" alt="Raj Siva-Rajah">
                <br>
                <sub><b>Raj Siva-Rajah</b></sub>
            </a>
        </td>
    </tr>
</table>
