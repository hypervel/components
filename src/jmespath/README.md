JMESPath for Hypervel
===

Documentation: https://hypervel.org/docs/jmespath

## Differences From jmespath.php

Use the `JmesPath` facade or inject `Factory` to search data. Hypervel caches compiled expressions in worker memory. Each search has its own evaluation budget, and applications can set limits on expression size and depth.

The default mode preserves JSON objects as `stdClass`. Pass `associative: true` to work with data decoded as PHP arrays.

Ported from: https://github.com/jmespath/jmespath.php
