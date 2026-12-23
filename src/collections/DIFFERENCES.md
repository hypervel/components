# Differences from upstream

- `Arr` uses the same offsets for arrays and `ArrayAccess` objects. Laravel forwards float and null offsets to the object unchanged. Hypervel converts them to strings to prevent fractional keys from selecting or deleting an integer entry. For maps that distinguish these keys, use the map's own lookup methods.
- Laravel's deprecated `containsOneItem()` and `containsManyItems()` aliases are intentionally not ported. Use `hasSole()` and `hasMany()` instead.
- `Enumerable::random()` exposes the optional `preserveKeys` argument supported by both concrete collection implementations and reports the preserved key type accurately. Laravel exposes this argument only on the concrete classes and always reports integer keys through the contract.
- `Enumerable` extends `CanBeEscapedWhenCastToString` and also requires `fromJson()`, `collapseWithKeys()`, `doesntContainStrict()`, `ensure()`, `value()`, `multiply()`, `select()`, `percentage()`, and `reduceWithKeys()`, matching the shared public API of `Collection` and `LazyCollection`. Extending `Collection` or `LazyCollection` supplies the shared implementations.
