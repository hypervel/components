<?php

declare(strict_types=1);

namespace Hypervel\Sentry;

use Hypervel\Auth\Events as AuthEvents;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Core\Events\OnWorkerExit;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Events as DatabaseEvents;
use Hypervel\Log\Events as LogEvents;
use Hypervel\Routing\Events as RoutingEvents;
use Hypervel\Sanctum\Events as Sanctum;
use Hypervel\Sentry\Http\HypervelRequestFetcher;
use Hypervel\Sentry\Tracing\Middleware;
use Hypervel\Sentry\Transport\HttpPoolTransport;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\Client;
use Sentry\DataCollection\DatabaseDataCollector;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use Throwable;

use function array_filter;
use function array_key_exists;
use function method_exists;
use function strtolower;

class EventHandler
{
    /**
     * Map event handlers to events.
     *
     * @var array<class-string, string>
     */
    protected static array $eventHandlerMap = [
        LogEvents\MessageLogged::class => 'messageLogged',
        RoutingEvents\RouteMatched::class => 'routeMatched',
        DatabaseEvents\QueryExecuted::class => 'queryExecuted',
        BeforeServerFork::class => 'beforeServerFork',
        OnWorkerExit::class => 'workerExit',
    ];

    /**
     * Map authentication event handlers to events.
     *
     * @var array<class-string, string>
     */
    protected static array $authEventHandlerMap = [
        AuthEvents\Authenticated::class => 'authenticated',
        Sanctum\TokenAuthenticated::class => 'sanctumTokenAuthenticated',
    ];

    // Upstream's Octane handlers are not ported: each request runs in its own coroutine
    // with its own scope and transaction name, and the request context flushes its events.

    /**
     * Indicates if we should add SQL queries to the breadcrumbs.
     */
    private readonly bool $recordSqlQueries;

    /**
     * Indicates if we should add query bindings to the breadcrumbs.
     */
    private readonly bool $recordSqlBindings;

    /**
     * Indicates if we should add SQL transactions to the breadcrumbs.
     */
    private readonly bool $recordSqlTransactions;

    /**
     * Indicates if we should add Hypervel logs to the breadcrumbs.
     */
    private readonly bool $recordLogs;

    /**
     * Create a new event handler instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Container $container,
        array $config,
    ) {
        $breadcrumbs = $config['breadcrumbs'];

        $this->recordSqlQueries = $breadcrumbs['sql_queries'] === true;
        $this->recordSqlBindings = $breadcrumbs['sql_bindings'] === true;
        $this->recordSqlTransactions = $breadcrumbs['sql_transactions'] === true;
        $this->recordLogs = $breadcrumbs['logs'] === true;
    }

    /**
     * Attach all event handlers.
     */
    public function subscribe(Dispatcher $dispatcher): void
    {
        foreach (static::$eventHandlerMap as $eventName => $handler) {
            if ($eventName === DatabaseEvents\QueryExecuted::class && ! $this->recordSqlQueries) {
                continue;
            }

            if ($eventName === LogEvents\MessageLogged::class && ! $this->recordLogs) {
                continue;
            }

            $dispatcher->listen($eventName, [$this, $handler]);
        }

        if ($this->recordSqlTransactions) {
            $dispatcher->listen(DatabaseEvents\TransactionBeginning::class, [$this, 'transactionEvent']);
            $dispatcher->listen(DatabaseEvents\TransactionCommitted::class, [$this, 'transactionEvent']);
            $dispatcher->listen(DatabaseEvents\TransactionRolledBack::class, [$this, 'transactionEvent']);
        }
    }

    /**
     * Attach all authentication event handlers.
     */
    public function subscribeAuthEvents(Dispatcher $dispatcher): void
    {
        foreach (static::$authEventHandlerMap as $eventName => $handler) {
            $dispatcher->listen($eventName, [$this, $handler]);
        }
    }

    /**
     * Pass through the event and capture any errors.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $method, array $arguments): void
    {
        $handlerMethod = "{$method}Handler";

        if (! method_exists($this, $handlerMethod)) {
            throw new RuntimeException("Missing event handler: {$handlerMethod}");
        }

        try {
            $this->{$handlerMethod}(...$arguments);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            // Ignore
        }
    }

    /**
     * Handle a route matched event.
     */
    protected function routeMatchedHandler(RoutingEvents\RouteMatched $match): void
    {
        Middleware::signalRouteWasMatched();

        [$routeName] = Integration::extractNameAndSourceForRoute($match->route);

        Integration::addBreadcrumb(new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_NAVIGATION,
            'route',
            $routeName
        ));

        Integration::setTransaction($routeName);
    }

    /**
     * Handle a SQL query executed event.
     */
    protected function queryExecutedHandler(DatabaseEvents\QueryExecuted $query): void
    {
        if ($query->pretending) {
            return;
        }

        $data = ['connectionName' => $query->connectionName];

        if ($query->time !== null) {
            $data['executionTimeMs'] = $query->time;
        }

        $policy = DataCollectionPolicy::fromHub(SentrySdk::getCurrentHub());

        // The data collection options replace the `sql_bindings` option
        if ($this->recordSqlBindings && $policy->isLegacyMode()) {
            $data['bindings'] = $query->bindings;
        }

        $data += DatabaseDataCollector::collectQueryData($policy, $query->bindings);

        Integration::addBreadcrumb(new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_DEFAULT,
            'db.sql.query',
            $query->sql,
            $data
        ));
    }

    /**
     * Handle a SQL transaction event (begin, commit, rollback).
     */
    protected function transactionEventHandler(
        DatabaseEvents\TransactionBeginning|DatabaseEvents\TransactionCommitted|DatabaseEvents\TransactionRolledBack $event,
    ): void {
        Integration::addBreadcrumb(new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_DEFAULT,
            'db.sql.transaction',
            $event::class,
            ['connectionName' => $event->connectionName],
        ));
    }

    /**
     * Handle a message logged event.
     */
    protected function messageLoggedHandler(LogEvents\MessageLogged $logEntry): void
    {
        Integration::addBreadcrumb(new Breadcrumb(
            $this->logLevelToBreadcrumbLevel($logEntry->level),
            Breadcrumb::TYPE_DEFAULT,
            'log.' . $logEntry->level,
            $logEntry->message,
            $logEntry->context
        ));
    }

    /**
     * Send the telemetry buffered while the server booted.
     *
     * Every forked process would otherwise inherit and send its own copy.
     */
    protected function beforeServerForkHandler(BeforeServerFork $event): void
    {
        Integration::drainEvents();
    }

    /**
     * Flush buffered telemetry and stop accepting new transport work.
     */
    protected function workerExitHandler(OnWorkerExit $event): void
    {
        Coroutine::create(function (): void {
            CoordinatorManager::until(Constants::WORKER_EXIT)->yield();

            try {
                try {
                    Integration::drainEvents();
                } finally {
                    $client = SentrySdk::getCurrentHub()->getClient();

                    if ($client instanceof Client) {
                        $transport = $client->getTransport();

                        if ($transport instanceof HttpPoolTransport) {
                            $transport->shutdown();
                        }
                    }
                }
            } catch (Throwable $throwable) {
                $this->container->make(ExceptionHandler::class)->report($throwable);
            }
        });
    }

    /**
     * Handle an authenticated event.
     */
    protected function authenticatedHandler(AuthEvents\Authenticated $event): void
    {
        $this->configureUserScopeFromModel($event->user);
    }

    /**
     * Handle a Sanctum token authenticated event.
     */
    protected function sanctumTokenAuthenticatedHandler(Sanctum\TokenAuthenticated $event): void
    {
        $this->configureUserScopeFromModel($event->token->tokenable);
    }

    /**
     * Configure the user scope with user data and values from the HTTP request.
     */
    private function configureUserScopeFromModel(mixed $authUser): void
    {
        $userData = [];

        // If the user is an Eloquent model we try to extract some common fields from it
        if ($authUser instanceof Model) {
            $email = null;

            if ($this->modelHasAttribute($authUser, 'email')) {
                $email = $authUser->getAttribute('email');

                if ($email !== null) {
                    $email = (string) $email;
                }
            } elseif ($this->modelHasAttribute($authUser, 'mail')) {
                $email = $authUser->getAttribute('mail');

                if ($email !== null) {
                    $email = (string) $email;
                }
            }

            $username = null;

            if ($this->modelHasAttribute($authUser, 'username')) {
                $username = $authUser->getAttribute('username');

                if ($username !== null) {
                    $username = (string) $username;
                }
            }

            $userData = [
                'id' => $authUser instanceof Authenticatable
                    ? $authUser->getAuthIdentifier()
                    : $authUser->getKey(),
                'email' => $email,
                'username' => $username,
            ];
        }

        // The container falls back to a default request with a fake local address where no request is set
        $ipAddress = HypervelRequestFetcher::currentRequest()?->ip();

        if ($ipAddress !== null) {
            $userData['ip_address'] = $ipAddress;
        }

        Integration::configureScope(static function (Scope $scope) use ($userData): void {
            $scope->setUser(array_filter(
                $userData,
                static fn (mixed $value): bool => $value !== null,
            ));
        });
    }

    /**
     * Check if a model has a given attribute.
     */
    private function modelHasAttribute(Model $model, string $key): bool
    {
        return array_key_exists($key, $model->getAttributes())
            || $model->hasGetMutator($key)
            || $model->hasAttributeMutator($key);
    }

    /**
     * Translate common log levels to Sentry breadcrumb levels.
     */
    private function logLevelToBreadcrumbLevel(string $level): string
    {
        return match (strtolower($level)) {
            'debug' => Breadcrumb::LEVEL_DEBUG,
            'warning' => Breadcrumb::LEVEL_WARNING,
            'error' => Breadcrumb::LEVEL_ERROR,
            'critical', 'alert', 'emergency' => Breadcrumb::LEVEL_FATAL,
            default => Breadcrumb::LEVEL_INFO,
        };
    }
}
