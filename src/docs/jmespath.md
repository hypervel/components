# JMESPath

Use `Hypervel\JmesPath\JmesPath` to select, filter and reshape decoded JSON with a [JMESPath](https://jmespath.org) expression, including expressions your users supply.

## Key rules

- Inject `Hypervel\JmesPath\JmesPath`. One instance serves the whole worker. It applies your configured limits, your registered functions and the expression cache.
- Every expression compiles within size limits and every search runs within a budget of work units. A search that runs out throws instead of exhausting the worker.
- Pass JSON values only: `null`, booleans, numbers, strings, lists and objects. Convert collections, `JsonSerializable` and `Stringable` objects first. The search never calls application code to convert them.
- Objects are `stdClass` by default, as `json_decode()` returns them. Pass `associative: true` when your data is PHP arrays.
- Register custom functions during boot. They are shared by every request the worker handles.
- **Performance.** Compiled expressions are cached per worker, so repeating the same source does not compile it again. Compile once and keep the `Expression` when one piece of code searches many documents.

Install the package with `composer require hypervel/jmespath`. It needs the `mbstring` extension and registers its provider automatically. Publish `config/jmespath.php` with `php artisan vendor:publish --tag=jmespath-config`.

## Choose a call

| Need | Call | Result |
| --- | --- | --- |
| Search one document | `$jmespath->search($source, $data)` | The selected JSON value |
| Search many documents with one expression | `$jmespath->compile($source)`, then `$expression->search($data)` | A reusable `Expression` |
| List what is wrong with an expression | `$jmespath->validate($source)` | A list of messages, empty when valid |
| Check submitted input | `new JmesPathExpression($jmespath)` validation rule | One validation error per problem |
| Rebuild from a stored tree | `$jmespath->restore($source, $ast)` | An `Expression`, without the compile checks |
| Compile without configuration, functions or cache | `Expression::compile($source)` | An `Expression` with the default limits and budget |

## Search a document

```php
use Hypervel\JmesPath\JmesPath;

final readonly class DelayedShipments
{
    public function __construct(private JmesPath $jmespath)
    {
    }

    public function in(string $json): mixed
    {
        return $this->jmespath->search(
            "shipments[?status == 'delayed'].{tracking: tracking_number, carrier: carrier.name}",
            json_decode($json, flags: JSON_THROW_ON_ERROR),
        );
    }
}
```

The expression compiles with the configured `limits` and the search spends at most the configured `work_units`.

## Reuse a compiled expression

```php
$expression = $this->jmespath->compile("shipments[?status == 'delayed'].tracking_number");

foreach ($batches as $json) {
    $delayed[] = $expression->search(json_decode($json, flags: JSON_THROW_ON_ERROR));
}
```

An `Expression` can be searched any number of times, including from concurrent coroutines. Each search has its own state and budget. An `Expression` from `$jmespath->compile()` or `$jmespath->restore()` spends at most the configured `work_units` unless you pass `workUnits` to `search()`. One from `Expression::compile()` or `Expression::fromAst()` spends 250,000 units unless you give those methods or the search another budget.

## Keep an outer value with `let`

A filter changes the current value to each element. Bind what you need from the outer document first.

```php
$names = $this->jmespath->search('let $region = home_region in warehouses[?region == $region].name', $document);
```

Write the expression in a single-quoted PHP string so PHP does not interpolate the variable. Separate several bindings with commas. Each reads from the enclosing scope, so nest a second `let` to build one binding from another. A variable bound to a missing field is `null`. Reading an undefined variable throws `EvaluationException`.

<a name="associative-mode"></a>
## Search PHP arrays

```php
$skus = $this->jmespath->search('items[*].sku', $order->toArray(), associative: true);
```

Pass lists with consecutive keys from `0` or arrays whose keys are all strings. Sparse arrays and arrays mixing integer and string keys are not supported.

In associative mode the objects an expression builds are arrays too, and arrays cannot tell some JSON values apart:

- An empty array is also an empty object, and the two compare as equal.
- An object whose names are `"0"`, `"1"` and so on in order becomes a list. Field lookups such as `"0"` still read from it.
- Compilation rejects object literals that would become arrays with mixed or nonconsecutive integer keys, and multi-select keys PHP would turn into integers, such as `"200"`.

Use the default object mode when these distinctions matter. There, an object with integer-like names such as `{"200": "ok"}` must be a `stdClass`.

## Limit untrusted expressions

Compile limits bound the expression. Pass `ExpressionLimits` to `compile()` or `validate()` to replace the configured limits for one expression.

```php
use Hypervel\JmesPath\ExpressionLimits;

$expression = $this->jmespath->compile($source, new ExpressionLimits(bytes: 2_048, nodes: 128, depth: 8));
```

| Limit | Default | Bounds |
| --- | --- | --- |
| `bytes` | 16,384 | The source, and each literal's encoded JSON |
| `nodes` | 512 | Nodes in the parsed expression |
| `depth` | 32 | Nesting, parentheses included |

The work budget bounds each search. Change the default with `work_units` in the config file or pass one for a single search. Each limit and the configured `work_units` must be at least 1, and a lower value throws `InvalidArgumentException` when the service or the limits are created.

```php
$result = $this->jmespath->search($source, $data, workUnits: 1_000_000);
```

- A unit is about one step: visiting a node, producing an array element, comparing two numbers, or handling 64 bytes of a string. Work is charged before it is done, so a search that runs out fails before allocating the memory.
- A two-field projection over 16,000 objects costs about 80,000 units. Sorting charges per comparison: 20,000 numbers in random order need about 300,000, more than the default budget.
- The result has a separate allowance of 64 bytes of compact JSON per unit of the budget, 16 MB at the default.
- A search can nest at most 32 operations that call an expression reference: `map`, `min_by`, `max_by`, `sort_by` and registered functions.

<a name="custom-functions"></a>
## Register a custom function

Register in a service provider's `boot()` method. Each function has a name, its argument types and a callback.

```php
use Hypervel\JmesPath\JmesPath;

public function boot(JmesPath $jmespath): void
{
    $jmespath->extend('lower', ['string'], static fn (string $value): string => mb_strtolower($value));
    $jmespath->extend('path', ['string', 'string...'], static fn (string ...$segments): string => implode('/', $segments));
}
```

- Argument types are `any`, `null`, `boolean`, `number`, `string`, `array`, `object` and `expression`. Join alternatives with `|`. Write `array[number]` for a list of numbers and `expression->string` for an expression reference returning a string. End the last type with `...` to let it repeat.
- The argument count is checked when an expression compiles and each type before every call. An `expression` argument arrives as a closure to call with a value.
- A name must be a valid identifier and cannot replace a standard function.
- Registering clears the expression cache. Expressions already compiled keep the functions they were compiled with. PHPStan reports `extend()` on the shared service outside boot.
- The budget charges for the call and its arguments but cannot interrupt your callback. Exceptions it throws reach the caller unchanged.

For `Expression::compile()`, pass the functions explicitly. `$jmespath->functions()` returns the registered set and `with()` returns a copy with more added.

```php
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionFunction;
use Hypervel\JmesPath\ExpressionFunctions;

$functions = new ExpressionFunctions(
    new ExpressionFunction('lower', ['string'], static fn (string $value): string => mb_strtolower($value)),
);

$expression = Expression::compile('lower(carrier.name)', functions: $functions);
```

## Validate a submitted expression

Give the rule the injected service. It checks against your configured limits and registered functions and reports each problem as its own error.

```php
use Hypervel\JmesPath\JmesPath;
use Hypervel\JmesPath\Rules\JmesPathExpression;

public function __invoke(Request $request, JmesPath $jmespath): Response
{
    $request->validate([
        'filter' => ['required', new JmesPathExpression($jmespath)],
    ]);

    // ...
}
```

Pass `ExpressionLimits` as the second argument and `associative: true` when the expression will search PHP arrays.

## Store an expression

Store the source and compile it again when needed. To skip parsing, also store the tree from `$expression->ast` and rebuild with `restore()` in the same mode.

```php
$expression = $this->jmespath->compile($source, associative: true);
$ast = $expression->ast;

$expression = $this->jmespath->restore($source, $ast, associative: true);
```

- `restore()` does not repeat the compile checks. Only restore a tree that `compile()` produced.
- Restoring uses the functions registered now. They must still accept the calls in the stored expression.
- In object mode the tree holds `stdClass` literals, which do not survive associative JSON. Store the source, or `serialize()` the tree. An `Expression` itself cannot be serialized.
- Use `Expression::fromAst()` with the same mode and functions for a tree from `Expression::compile()`.

## Handle errors

| Failure | Exception in `Hypervel\JmesPath\Exceptions` |
| --- | --- |
| The expression does not compile | `InvalidExpressionException` |
| The expression cannot be evaluated against the data, such as `sum()` over a string | `EvaluationException` |
| The search ran out of work units | `ExpressionBudgetExceededException`, which extends `EvaluationException` |

`InvalidExpressionException::messages()` lists every problem, each with an `:attribute` placeholder for the field name. For a syntax error, the previous exception is a `SyntaxErrorException` whose message points at the character where parsing stopped.

```php
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;

try {
    $expression = $this->jmespath->compile($source);
} catch (InvalidExpressionException $exception) {
    $errors = str_replace(':attribute', 'filter', $exception->messages());
}
```

## Tune the expression cache

`cache.bytes` sets about how much memory each worker may hold in compiled expressions, 16 MiB by default. The least recently used expressions are dropped to make room. An expression larger than the whole cache is compiled but not kept, and failed compilations are never cached. Expressions compiled with different limits or modes are cached separately. Set `cache.bytes` to `0` to disable the cache. A negative value is rejected.

## Search from the command line

```shell
php artisan jmespath:search "shipments[?status == 'delayed'].tracking_number" --file=shipments.json

curl -s https://api.example.com/shipments | php artisan jmespath:search "length(shipments)"
```

The command uses your configured limits, budget and registered functions and writes formatted JSON to standard output. `--associative` decodes objects as arrays, `--work-units` sets the budget and `--ast` also writes the parsed expression. Errors and the parsed expression go to standard error, and an invalid expression or failed search exits nonzero.

## Credits

The lexer, parser and compliance fixtures build on Michael Dowling's [jmespath.php](https://github.com/jmespath/jmespath.php).
