# Differences from upstream

- The outgoing channel formatter and incoming channel authorizer are also worker-wide and should be configured during worker boot.
- `Broadcaster::retrieveUser()` takes an optional third `$options` argument holding the matched channel's options. Custom broadcasters that override it must add the parameter.
- Custom drivers may opt into Hypervel's connection pooling through the broadcast manager.
- The default Pusher/Reverb client rejects Guzzle's `max_host_connections` and `max_total_connections` options because enforcing them across coroutines requires an unsafe shared multi-handler. Bound broadcast concurrency or use rate limiting instead.
- Mercure uses a standalone HTTP hub. FrankenPHP's in-process `mercure_publish()` integration is not available under Swoole. Set [`topic_prefix`](https://hypervel.org/docs/broadcasting#mercure) if your hub requires a prefix other than `https://hypervel.alt/echo/`.
- The broadcast service provider does not implement Laravel's `DeferrableProvider` marker because Hypervel has no deferred service provider mechanism.
