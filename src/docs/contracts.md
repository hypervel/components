# Contracts

- [Introduction](#introduction)
    - [Contracts vs. Facades](#contracts-vs-facades)
- [When to Use Contracts](#when-to-use-contracts)
- [How to Use Contracts](#how-to-use-contracts)
- [Contract Reference](#contract-reference)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Hypervel's "contracts" are a set of interfaces that define the core services provided by the framework. For example, a `Hypervel\Contracts\Queue\Queue` contract defines the methods needed for queueing jobs, while the `Hypervel\Contracts\Mail\Mailer` contract defines the methods needed for sending e-mail.

Each contract has a corresponding implementation provided by the framework. For example, Hypervel provides a queue implementation with a variety of drivers, and a mailer implementation that is powered by [Symfony Mailer](https://symfony.com/doc/current/mailer.html).

All of the Hypervel contracts live in [their own GitHub repository](https://github.com/hypervel/contracts). This provides a quick reference point for all available contracts, as well as a single, decoupled package that may be utilized when building packages that interact with Hypervel services.

<a name="contracts-vs-facades"></a>
### Contracts vs. Facades

Hypervel's [facades](/docs/{{version}}/facades) and helper functions provide a simple way of utilizing Hypervel's services without needing to type-hint and resolve contracts out of the service container. In most cases, each facade has an equivalent contract.

Unlike facades, which do not require you to require them in your class' constructor, contracts allow you to define explicit dependencies for your classes. Some developers prefer to explicitly define their dependencies in this way and therefore prefer to use contracts, while other developers enjoy the convenience of facades. **In general, most applications can use facades without issue during development.**

<a name="when-to-use-contracts"></a>
## When to Use Contracts

The decision to use contracts or facades will come down to personal taste and the tastes of your development team. Both contracts and facades can be used to create robust, well-tested Hypervel applications. Contracts and facades are not mutually exclusive. Some parts of your applications may use facades while others depend on contracts. As long as you are keeping your class' responsibilities focused, you will notice very few practical differences between using contracts and facades.

In general, most applications can use facades without issue during development. If you are building a package that integrates with multiple PHP frameworks you may wish to use the `hypervel/contracts` package to define your integration with Hypervel's services without the need to require Hypervel's concrete implementations in your package's `composer.json` file.

<a name="how-to-use-contracts"></a>
## How to Use Contracts

So, how do you get an implementation of a contract? It's actually quite simple.

Many types of classes in Hypervel are resolved through the [service container](/docs/{{version}}/container), including controllers, event listeners, middleware, queued jobs, and even route closures. So, to get an implementation of a contract, you can just "type-hint" the interface in the constructor of the class being resolved.

For example, take a look at this event listener:

```php
<?php

namespace App\Listeners;

use App\Events\OrderWasPlaced;
use Hypervel\Contracts\Cache\Factory;

class CacheOrderInformation
{
    /**
     * Create the event listener.
     */
    public function __construct(
        protected Factory $cache,
    ) {}

    /**
     * Handle the event.
     */
    public function handle(OrderWasPlaced $event): void
    {
        // ...
    }
}
```

When the event listener is resolved, the service container will read the type-hints on the constructor of the class, and inject the appropriate value. To learn more about registering things in the service container, check out [its documentation](/docs/{{version}}/container).

<a name="contract-reference"></a>
## Contract Reference

This table provides a quick reference to common Hypervel contracts and their equivalent facades:

<div class="overflow-auto">

| Contract | References Facade |
| --- | --- |
| [Hypervel\Contracts\Auth\Access\Authorizable](https://github.com/hypervel/contracts/blob/{{version}}/Auth/Access/Authorizable.php) | &nbsp; |
| [Hypervel\Contracts\Auth\Access\Gate](https://github.com/hypervel/contracts/blob/{{version}}/Auth/Access/Gate.php) | `Gate` |
| [Hypervel\Contracts\Auth\Authenticatable](https://github.com/hypervel/contracts/blob/{{version}}/Auth/Authenticatable.php) | &nbsp; |
| [Hypervel\Contracts\Auth\CanResetPassword](https://github.com/hypervel/contracts/blob/{{version}}/Auth/CanResetPassword.php) | &nbsp; |
| [Hypervel\Contracts\Auth\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Auth/Factory.php) | `Auth` |
| [Hypervel\Contracts\Auth\Guard](https://github.com/hypervel/contracts/blob/{{version}}/Auth/Guard.php) | `Auth::guard()` |
| [Hypervel\Contracts\Auth\PasswordBroker](https://github.com/hypervel/contracts/blob/{{version}}/Auth/PasswordBroker.php) | `Password::broker()` |
| [Hypervel\Contracts\Auth\PasswordBrokerFactory](https://github.com/hypervel/contracts/blob/{{version}}/Auth/PasswordBrokerFactory.php) | `Password` |
| [Hypervel\Contracts\Auth\StatefulGuard](https://github.com/hypervel/contracts/blob/{{version}}/Auth/StatefulGuard.php) | &nbsp; |
| [Hypervel\Contracts\Auth\SupportsBasicAuth](https://github.com/hypervel/contracts/blob/{{version}}/Auth/SupportsBasicAuth.php) | &nbsp; |
| [Hypervel\Contracts\Auth\UserProvider](https://github.com/hypervel/contracts/blob/{{version}}/Auth/UserProvider.php) | &nbsp; |
| [Hypervel\Contracts\Broadcasting\Broadcaster](https://github.com/hypervel/contracts/blob/{{version}}/Broadcasting/Broadcaster.php) | `Broadcast::connection()` |
| [Hypervel\Contracts\Broadcasting\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Broadcasting/Factory.php) | `Broadcast` |
| [Hypervel\Contracts\Broadcasting\ShouldBroadcast](https://github.com/hypervel/contracts/blob/{{version}}/Broadcasting/ShouldBroadcast.php) | &nbsp; |
| [Hypervel\Contracts\Broadcasting\ShouldBroadcastNow](https://github.com/hypervel/contracts/blob/{{version}}/Broadcasting/ShouldBroadcastNow.php) | &nbsp; |
| [Hypervel\Contracts\Bus\Dispatcher](https://github.com/hypervel/contracts/blob/{{version}}/Bus/Dispatcher.php) | `Bus` |
| [Hypervel\Contracts\Bus\QueueingDispatcher](https://github.com/hypervel/contracts/blob/{{version}}/Bus/QueueingDispatcher.php) | `Bus::dispatchToQueue()` |
| [Hypervel\Contracts\Cache\CanFlushLocks](https://github.com/hypervel/contracts/blob/{{version}}/Cache/CanFlushLocks.php) | &nbsp; |
| [Hypervel\Contracts\Cache\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Cache/Factory.php) | `Cache` |
| [Hypervel\Contracts\Cache\Lock](https://github.com/hypervel/contracts/blob/{{version}}/Cache/Lock.php) | &nbsp; |
| [Hypervel\Contracts\Cache\LockProvider](https://github.com/hypervel/contracts/blob/{{version}}/Cache/LockProvider.php) | &nbsp; |
| [Hypervel\Contracts\Cache\RefreshableLock](https://github.com/hypervel/contracts/blob/{{version}}/Cache/RefreshableLock.php) | &nbsp; |
| [Hypervel\Contracts\Cache\Repository](https://github.com/hypervel/contracts/blob/{{version}}/Cache/Repository.php) | `Cache::driver()` |
| [Hypervel\Contracts\Cache\Store](https://github.com/hypervel/contracts/blob/{{version}}/Cache/Store.php) | &nbsp; |
| [Hypervel\Contracts\Concurrency\Driver](https://github.com/hypervel/contracts/blob/{{version}}/Concurrency/Driver.php) | `Concurrency` |
| [Hypervel\Contracts\Config\Repository](https://github.com/hypervel/contracts/blob/{{version}}/Config/Repository.php) | `Config` |
| [Hypervel\Contracts\Console\Application](https://github.com/hypervel/contracts/blob/{{version}}/Console/Application.php) | &nbsp; |
| [Hypervel\Contracts\Console\Kernel](https://github.com/hypervel/contracts/blob/{{version}}/Console/Kernel.php) | `Artisan` |
| [Hypervel\Contracts\Container\Container](https://github.com/hypervel/contracts/blob/{{version}}/Container/Container.php) | `App` |
| [Hypervel\Contracts\Cookie\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Cookie/Factory.php) | `Cookie` |
| [Hypervel\Contracts\Cookie\QueueingFactory](https://github.com/hypervel/contracts/blob/{{version}}/Cookie/QueueingFactory.php) | `Cookie::queue()` |
| [Hypervel\Contracts\Database\ModelIdentifier](https://github.com/hypervel/contracts/blob/{{version}}/Database/ModelIdentifier.php) | &nbsp; |
| [Hypervel\Contracts\Debug\ExceptionHandler](https://github.com/hypervel/contracts/blob/{{version}}/Debug/ExceptionHandler.php) | `Exceptions` |
| [Hypervel\Contracts\Encryption\Encrypter](https://github.com/hypervel/contracts/blob/{{version}}/Encryption/Encrypter.php) | `Crypt` |
| [Hypervel\Contracts\Encryption\StringEncrypter](https://github.com/hypervel/contracts/blob/{{version}}/Encryption/StringEncrypter.php) | &nbsp; |
| [Hypervel\Contracts\Events\Dispatcher](https://github.com/hypervel/contracts/blob/{{version}}/Events/Dispatcher.php) | `Event` |
| [Hypervel\Contracts\Filesystem\Cloud](https://github.com/hypervel/contracts/blob/{{version}}/Filesystem/Cloud.php) | &nbsp; |
| [Hypervel\Contracts\Filesystem\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Filesystem/Factory.php) | `Storage` |
| [Hypervel\Contracts\Filesystem\Filesystem](https://github.com/hypervel/contracts/blob/{{version}}/Filesystem/Filesystem.php) | `Storage::disk()` |
| [Hypervel\Contracts\Foundation\Application](https://github.com/hypervel/contracts/blob/{{version}}/Foundation/Application.php) | `App` |
| [Hypervel\Contracts\Foundation\MaintenanceMode](https://github.com/hypervel/contracts/blob/{{version}}/Foundation/MaintenanceMode.php) | `MaintenanceMode` |
| [Hypervel\Contracts\Hashing\Hasher](https://github.com/hypervel/contracts/blob/{{version}}/Hashing/Hasher.php) | `Hash` |
| [Hypervel\Contracts\Http\Kernel](https://github.com/hypervel/contracts/blob/{{version}}/Http/Kernel.php) | &nbsp; |
| [Hypervel\Contracts\Mail\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Mail/Factory.php) | `Mail` |
| [Hypervel\Contracts\Mail\Mailable](https://github.com/hypervel/contracts/blob/{{version}}/Mail/Mailable.php) | &nbsp; |
| [Hypervel\Contracts\Mail\Mailer](https://github.com/hypervel/contracts/blob/{{version}}/Mail/Mailer.php) | `Mail::mailer()` |
| [Hypervel\Contracts\Mail\MailQueue](https://github.com/hypervel/contracts/blob/{{version}}/Mail/MailQueue.php) | `Mail::queue()` |
| [Hypervel\Contracts\Notifications\Dispatcher](https://github.com/hypervel/contracts/blob/{{version}}/Notifications/Dispatcher.php) | `Notification` |
| [Hypervel\Contracts\Notifications\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Notifications/Factory.php) | `Notification` |
| [Hypervel\Contracts\Pagination\LengthAwarePaginator](https://github.com/hypervel/contracts/blob/{{version}}/Pagination/LengthAwarePaginator.php) | &nbsp; |
| [Hypervel\Contracts\Pagination\Paginator](https://github.com/hypervel/contracts/blob/{{version}}/Pagination/Paginator.php) | &nbsp; |
| [Hypervel\Contracts\Pipeline\Hub](https://github.com/hypervel/contracts/blob/{{version}}/Pipeline/Hub.php) | &nbsp; |
| [Hypervel\Contracts\Pipeline\Pipeline](https://github.com/hypervel/contracts/blob/{{version}}/Pipeline/Pipeline.php) | `Pipeline` |
| [Hypervel\Contracts\Queue\EntityResolver](https://github.com/hypervel/contracts/blob/{{version}}/Queue/EntityResolver.php) | &nbsp; |
| [Hypervel\Contracts\Queue\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Queue/Factory.php) | `Queue` |
| [Hypervel\Contracts\Queue\Interruptible](https://github.com/hypervel/contracts/blob/{{version}}/Queue/Interruptible.php) | &nbsp; |
| [Hypervel\Contracts\Queue\Job](https://github.com/hypervel/contracts/blob/{{version}}/Queue/Job.php) | &nbsp; |
| [Hypervel\Contracts\Queue\Monitor](https://github.com/hypervel/contracts/blob/{{version}}/Queue/Monitor.php) | `Queue` |
| [Hypervel\Contracts\Queue\PreparesForDispatch](https://github.com/hypervel/contracts/blob/{{version}}/Queue/PreparesForDispatch.php) | &nbsp; |
| [Hypervel\Contracts\Queue\Queue](https://github.com/hypervel/contracts/blob/{{version}}/Queue/Queue.php) | `Queue::connection()` |
| [Hypervel\Contracts\Queue\QueueableCollection](https://github.com/hypervel/contracts/blob/{{version}}/Queue/QueueableCollection.php) | &nbsp; |
| [Hypervel\Contracts\Queue\QueueableEntity](https://github.com/hypervel/contracts/blob/{{version}}/Queue/QueueableEntity.php) | &nbsp; |
| [Hypervel\Contracts\Queue\ShouldQueue](https://github.com/hypervel/contracts/blob/{{version}}/Queue/ShouldQueue.php) | &nbsp; |
| [Hypervel\Contracts\Redis\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Redis/Factory.php) | `Redis` |
| [Hypervel\Contracts\Routing\BindingRegistrar](https://github.com/hypervel/contracts/blob/{{version}}/Routing/BindingRegistrar.php) | `Route` |
| [Hypervel\Contracts\Routing\Registrar](https://github.com/hypervel/contracts/blob/{{version}}/Routing/Registrar.php) | `Route` |
| [Hypervel\Contracts\Routing\ResponseFactory](https://github.com/hypervel/contracts/blob/{{version}}/Routing/ResponseFactory.php) | `Response` |
| [Hypervel\Contracts\Routing\UrlGenerator](https://github.com/hypervel/contracts/blob/{{version}}/Routing/UrlGenerator.php) | `URL` |
| [Hypervel\Contracts\Routing\UrlRoutable](https://github.com/hypervel/contracts/blob/{{version}}/Routing/UrlRoutable.php) | &nbsp; |
| [Hypervel\Contracts\Session\Session](https://github.com/hypervel/contracts/blob/{{version}}/Session/Session.php) | `Session::driver()` |
| [Hypervel\Contracts\Support\Arrayable](https://github.com/hypervel/contracts/blob/{{version}}/Support/Arrayable.php) | &nbsp; |
| [Hypervel\Contracts\Support\Htmlable](https://github.com/hypervel/contracts/blob/{{version}}/Support/Htmlable.php) | &nbsp; |
| [Hypervel\Contracts\Support\Jsonable](https://github.com/hypervel/contracts/blob/{{version}}/Support/Jsonable.php) | &nbsp; |
| [Hypervel\Contracts\Support\MessageBag](https://github.com/hypervel/contracts/blob/{{version}}/Support/MessageBag.php) | &nbsp; |
| [Hypervel\Contracts\Support\MessageProvider](https://github.com/hypervel/contracts/blob/{{version}}/Support/MessageProvider.php) | &nbsp; |
| [Hypervel\Contracts\Support\Renderable](https://github.com/hypervel/contracts/blob/{{version}}/Support/Renderable.php) | &nbsp; |
| [Hypervel\Contracts\Support\Responsable](https://github.com/hypervel/contracts/blob/{{version}}/Support/Responsable.php) | &nbsp; |
| [Hypervel\Contracts\Translation\Loader](https://github.com/hypervel/contracts/blob/{{version}}/Translation/Loader.php) | &nbsp; |
| [Hypervel\Contracts\Translation\Translator](https://github.com/hypervel/contracts/blob/{{version}}/Translation/Translator.php) | `Lang` |
| [Hypervel\Contracts\Validation\Factory](https://github.com/hypervel/contracts/blob/{{version}}/Validation/Factory.php) | `Validator` |
| [Hypervel\Contracts\Validation\ValidatesWhenResolved](https://github.com/hypervel/contracts/blob/{{version}}/Validation/ValidatesWhenResolved.php) | &nbsp; |
| [Hypervel\Contracts\Validation\ValidationRule](https://github.com/hypervel/contracts/blob/{{version}}/Validation/ValidationRule.php) | &nbsp; |
| [Hypervel\Contracts\Validation\Validator](https://github.com/hypervel/contracts/blob/{{version}}/Validation/Validator.php) | `Validator::make()` |
| [Hypervel\Contracts\View\Engine](https://github.com/hypervel/contracts/blob/{{version}}/View/Engine.php) | &nbsp; |
| [Hypervel\Contracts\View\Factory](https://github.com/hypervel/contracts/blob/{{version}}/View/Factory.php) | `View` |
| [Hypervel\Contracts\View\View](https://github.com/hypervel/contracts/blob/{{version}}/View/View.php) | `View::make()` |

</div>

<a name="credits"></a>
## Credits

Hypervel Contracts began as a port of [Laravel Contracts](https://github.com/illuminate/contracts) and has been adapted for Hypervel's framework architecture and coroutine runtime.
