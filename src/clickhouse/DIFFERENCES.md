# Differences from upstream

- [Array predicate operands](https://hypervel.org/docs/clickhouse#array-predicates) remain complete ClickHouse values instead of being reduced to their first member. `whereIn()` retains Laravel's scalar-list API.
- Database operations that ClickHouse cannot honor, such as transactions and row locks, are unsupported rather than approximated.
