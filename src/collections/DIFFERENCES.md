# Differences from upstream

- Laravel's deprecated `containsOneItem()` and `containsManyItems()` aliases are intentionally not ported. Use `hasSole()` and `hasMany()` instead.
- `Enumerable::random()` exposes the optional `preserveKeys` argument supported by both concrete collection implementations and reports the preserved key type accurately. Laravel exposes this argument only on the concrete classes and always reports integer keys through the contract.
- `Enumerable` extends `CanBeEscapedWhenCastToString` and also requires `fromJson()`, `collapseWithKeys()`, `doesntContainStrict()`, `ensure()`, `value()`, `multiply()`, `select()`, `percentage()`, and `reduceWithKeys()`, matching the shared public API of `Collection` and `LazyCollection`. Extending `Collection` or `LazyCollection` supplies the shared implementations.
