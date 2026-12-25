# Differences from upstream

- The PSR-7 request and response bindings use Guzzle so a suspended upload read does not capture warnings from other coroutines. Laravel lets Symfony discover a factory. Bind the PSR-7 interfaces yourself to use another implementation.
- `ValidateSignature` does not read the legacy `$except` property that Laravel still accepts on subclasses. Declare `$ignore` or call `ValidateSignature::except()`.
- Laravel's deprecated `UrlGenerator::forceRootUrl()` alias is intentionally not ported. Use `useOrigin()` to override the generated URL origin for the current request without mutating sibling requests.
- Rebinding the container's `request` service does not update the URL generator. Hypervel resolves the current request from coroutine-local request context instead.
- Hypervel checks integer primary keys during route model binding, including non-incrementing keys. Models with string primary keys must declare their [key type](https://hypervel.org/docs/eloquent#primary-keys).
- Routes on the same URI with different HTTP verb lists are all kept and tried in registration order, so the first one that matches handles a verb they share, with or without the route cache. Laravel lets the later route replace the earlier one for the shared verbs until routes are cached. A route with the same URI and the same verbs still replaces the earlier one.
- The `RouteCollectionInterface` contract extends `Countable` and `IteratorAggregate` and also requires `compile()` and `getWarmableRoutes()`. Extending `Hypervel\Routing\AbstractRouteCollection` supplies them.
