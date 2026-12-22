# Differences from upstream

- Hypervel requires a callable when registering a macro. Laravel accepts non-invokable objects until the macro is called. Since `mixin()` registers the result of each public and protected method, make helper methods private if they don't return macros.
