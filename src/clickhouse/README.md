Hypervel ClickHouse
===

Documentation: https://hypervel.org/docs/clickhouse

## Differences From Laravel

- [Array predicate operands](https://hypervel.org/docs/clickhouse#array-predicates) remain complete ClickHouse values instead of being reduced to their first member. `whereIn()` retains Laravel's scalar-list API.
- Database operations that ClickHouse cannot honor, such as transactions and row locks, are unsupported rather than approximated.

See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for license notices covering code derived from `laravel-clickhouse`.
