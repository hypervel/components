JMESPath for Hypervel
===

Documentation: https://hypervel.org/docs/jmespath

## Differences From jmespath.php

Use the `JmesPath` facade or inject `Factory` to search data. Hypervel caches compiled expressions in worker memory. Each search has its own evaluation budget, and applications can set limits on expression size and depth.

The [JMESPath specification](https://jmespath.org/specification.html) is Hypervel’s language baseline. Hypervel adopts upstream additions such as [lexical variables](https://hypervel.org/docs/jmespath#binding-variables) when they solve a useful query problem, preserve existing expressions, and fit its compilation and evaluation limits.

The default mode preserves JSON objects as `stdClass`. Pass `associative: true` to work with data decoded as PHP arrays.

Hypervel searches decoded JSON values. Convert PHP collections, `Stringable` objects, and `JsonSerializable` objects to their JSON values before searching. Implicit conversion can run application code, such as a lazy iterator that queries a database. The evaluator can limit the work it does on each value, but it cannot limit the work application code does to produce that value.

Ported from: https://github.com/jmespath/jmespath.php
