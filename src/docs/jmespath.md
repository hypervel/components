# JMESPath

- [Introduction](#introduction)
- [Installation](#installation)
    - [Configuration](#configuration)
- [Searching Data](#searching-data)
    - [Binding Variables](#binding-variables)
    - [Compiling Expressions](#compiling-expressions)
    - [The Expression Cache](#the-expression-cache)
- [Data](#data)
    - [Associative Mode](#associative-mode)
- [Limits](#limits)
    - [Compile-Time Limits](#compile-time-limits)
    - [The Evaluation Budget](#the-evaluation-budget)
- [Custom Functions](#custom-functions)
- [Validating Expressions](#validating-expressions)
- [Storing Expressions](#storing-expressions)
- [Errors](#errors)
- [Searching From the Command Line](#searching-from-the-command-line)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

The JMESPath package allows you to select, filter, and transform JSON data using [JMESPath](https://jmespath.org) expressions. For example, you may extract values from an API response, filter a list of orders, or let users define their own data mappings.

Expressions have configurable size and evaluation limits, making them suitable for use in long-running Hypervel workers. A search that exceeds its evaluation budget throws an exception.

The package implements the [JMESPath specification](https://jmespath.org/specification.html) and supports [lexical variables](#binding-variables) from jmespath.php. Any [functions you register](#custom-functions) are extensions to the language.

<a name="installation"></a>
## Installation

Install the package with Composer:

```sh
composer require hypervel/jmespath
```

The package requires PHP 8.5 or later and the `mbstring` extension. Its service provider is registered automatically.

<a name="configuration"></a>
### Configuration

You may publish the package's configuration file using the `jmespath-config` tag:

```shell
php artisan vendor:publish --tag=jmespath-config
```

The configuration file sets the default [limits](#limits) for expressions and the size of the [expression cache](#the-expression-cache).

<a name="searching-data"></a>
## Searching Data

To search a document, pass the expression and the decoded data to the `search` method of the `JmesPath` facade:

```php
use Hypervel\JmesPath\Facades\JmesPath;

$orders = JmesPath::search('orders[?total > `100`].{id: id, total: total}', json_decode($payload));
```

The expression is compiled with your configured limits and searched within the configured [work budget](#the-evaluation-budget).

To use the same API through dependency injection, type-hint `Hypervel\JmesPath\Factory` in your class's constructor or method.

<a name="binding-variables"></a>
### Binding Variables

A `let` expression names a value you want to use later in the query. For example, save a threshold from the outer document before a filter changes the current value to an individual order:

```php
$orders = JmesPath::search('let $minimum = minimum in orders[?total >= $minimum]', $document);
```

You can bind several variables before `in`, separated by commas. Each binding reads from the enclosing scope. To use one binding in the definition of another, nest a second `let`. Variables are visible only in the body after `in`. Reading an undefined variable raises an `EvaluationException`, while a variable bound to a missing field holds `null`.

<a name="compiling-expressions"></a>
### Compiling Expressions

If you would like to check an expression before using it, or search several documents with it, you may compile it using the `compile` method. This method returns an `Expression` instance, which you may search as many times as you like:

```php
$expression = JmesPath::compile('orders[?total > `100`].{id: id, total: total}');

$orders = $expression->search(json_decode($payload));
```

You may reuse the same expression to search other documents, including from concurrent coroutines. Each search has its own evaluation state and work budget. The compiled program is created on the first search and reused by later searches.

You may also compile an expression without the facade using `Expression::compile`. Expressions compiled this way do not use your configuration or registered functions, and they are not cached:

```php
use Hypervel\JmesPath\Expression;

$expression = Expression::compile('orders[*].id');
```

<a name="the-expression-cache"></a>
### The Expression Cache

The facade keeps recently compiled expressions in each worker's memory, so searching with the same expression again does not compile it again. Expressions compiled with different limits or modes are cached separately.

The `cache.bytes` configuration option sets roughly how much memory the cache may use, 16 MiB by default. When a new expression does not fit, the least recently used expressions are removed to make room. An expression larger than the whole cache is compiled but not cached, and expressions that fail to compile are never cached. You may disable the cache by setting `cache.bytes` to `0`.

<a name="data"></a>
## Data

Expressions accept JSON values: `null`, booleans, numbers, strings, lists, and objects. By default, JSON objects use the `stdClass` instances returned by `json_decode`. Objects created by an expression also use `stdClass`, preserving the distinction between an empty object (`{}`) and an empty array (`[]`), as well as objects with integer-like property names.

Convert collections, `Stringable` and `JsonSerializable` objects to JSON values before searching. Hypervel does not invoke application code to convert them. For example, iterating a lazy collection could run queries outside the expression’s evaluation budget.

You may also provide PHP lists with consecutive keys starting at `0`, or associative arrays whose keys are all strings. An object with integer-like property names, such as `{"200": "ok"}`, must use `stdClass`, since PHP converts these names to integer array keys. Sparse arrays and arrays that mix integer and string keys are not supported.

PHP objects cannot hold a property whose name starts with a null byte, so an expression that would build one, such as the multi-select `{"\u0000a": @}`, is rejected when it is compiled, and `merge()` fails for an array with such a key.

<a name="associative-mode"></a>
### Associative Mode

If your data is held in PHP arrays, as `json_decode($json, true)` returns it, search or compile the expression in associative mode:

```php
$result = JmesPath::search('{id: id, tags: tags}', $attributes, associative: true);
```

In associative mode, JSON literals and the objects an expression builds are arrays as well. Arrays cannot tell some JSON values apart, so this mode follows `json_decode()`'s choices:

- An empty array is also an empty object, and the two compare as equal.
- Decoding turns an object whose names are `"0"`, `"1"` and so on, in order, into a list. Field lookups such as `"0"` still read from that list.

Compilation rejects object literals that would become arrays with mixed or nonconsecutive integer keys, such as `` `{"0": "a", "x": "b"}` ``. It also rejects multi-select keys that PHP would convert to integers, such as `"200"`. The `merge` function rejects `stdClass` properties whose names PHP would convert to integer array keys. Use the default object mode when these distinctions matter to your application.

<a name="limits"></a>
## Limits

<a name="compile-time-limits"></a>
### Compile-Time Limits

Expressions are compiled within limits on their size. The facade uses the `limits` from your configuration file, while the `compile` and `validate` methods also accept an `ExpressionLimits` instance for a single expression:

```php
use Hypervel\JmesPath\ExpressionLimits;

$expression = JmesPath::compile($source, new ExpressionLimits(
    bytes: 4_096,
    nodes: 256,
    depth: 16,
));
```

| Limit | Default | Bounds |
|---|---|---|
| `bytes` | 16,384 | The expression's source, and each literal's encoded JSON |
| `nodes` | 512 | The nodes in the parsed expression |
| `depth` | 32 | How deeply the expression nests, parentheses included |

The parser applies the `nodes` and `depth` limits as it reads the expression, so deeply nested parentheses fail early rather than after the whole expression has been parsed. Compilation also rejects unknown functions, calls with the wrong number of arguments, and slices with a step of zero.

<a name="the-evaluation-budget"></a>
### The Evaluation Budget

Each search may spend a budget of work units, 250,000 by default. You may change the default using the `work_units` configuration option, or pass a budget for a single search:

```php
$result = JmesPath::search($source, $data, workUnits: 1_000_000);

$result = $expression->search($data, workUnits: 1_000_000);
```

The configured budget applies to the facade's `search` method. When you search a compiled `Expression` yourself, it spends 250,000 units unless you pass a budget.

A search can nest up to 32 operations that can call an expression reference on the same coroutine. These operations are `map`, `min_by`, `max_by`, `sort_by`, and registered functions. A map over a list counts as one active operation for the entire list. This limit is independent of parser depth and work units. Exceeding it throws an `EvaluationException`.

A unit is roughly one step of work: visiting a node of the expression, producing one array element, comparing two numbers, or producing, scanning or comparing 64 bytes of a string. The package charges for work before doing it, so an expression that runs out fails before it allocates the memory it would have used. For example, a two-field projection such as `[*].{id: id, total: total}` over 16,000 objects costs about 80,000 units.

Sorting spends units on each comparison it makes, so its cost depends on the order and length of the values as well as how many there are. As an example, sorting 20,000 numbers in random order needs about 300,000 comparisons, which is more than the default budget.

Before returning, the package also checks the result against a separate size allowance derived from the same budget. With the default budget, the result can occupy at most 16,000,000 bytes (about 15.3 MiB) of compact JSON. This check does not consume the work units used to evaluate the expression. Results that are not JSON values, such as an infinite number from an overflowing `sum`, also cause an evaluation exception.

<a name="custom-functions"></a>
## Custom Functions

You may register custom functions using the `extend` method of the `JmesPath` facade. Each function has a name, the types of its arguments, and a callback. Typically, you should register functions within the `boot` method of one of your application's service providers:

```php
use Hypervel\JmesPath\Facades\JmesPath;

public function boot(): void
{
    JmesPath::extend('to_upper', ['string'], fn (string $value) => mb_strtoupper($value));
    JmesPath::extend('concat', ['string', 'string...'], fn (string ...$values) => implode('', $values));
}
```

Expressions compiled through the facade, and the [validation rule](#validating-expressions), may then call these functions:

```php
$name = JmesPath::search("to_upper(concat(first, ' ', last))", $person);
```

A name must be a valid identifier and cannot replace one of the standard functions. Registered functions are shared by every request a worker handles, so only register them while your application boots. Registering a function clears the expression cache, while expressions you have already compiled keep the functions they were compiled with.

When you compile an expression with `Expression::compile`, pass the functions it may call as an `ExpressionFunctions` instance. The facade's `functions` method returns the registered set, and `with()` returns a copy of a set with more functions added:

```php
use Hypervel\JmesPath\ExpressionFunction;
use Hypervel\JmesPath\ExpressionFunctions;

$functions = new ExpressionFunctions(
    new ExpressionFunction('to_upper', ['string'], fn (string $value) => mb_strtoupper($value)),
);

$expression = Expression::compile('to_upper(name)', functions: $functions);
```

Argument types use the specification's names: `any`, `null`, `boolean`, `number`, `string`, `array`, `object` and `expression`. You may join alternatives with `|`, write `array[number]` for an array holding only numbers, and write `expression->string` for an expression reference that must return a string. Ending the last argument's type with `...` lets it repeat, so `'string...'` accepts one or more strings.

The number of arguments is checked when the expression is compiled, and each argument's type before every call. An `expression` argument arrives as a closure that you call with a value. Your callback receives each value in its PHP form: an `object` is a `stdClass` or an array, depending on the data and [mode](#associative-mode), and a `number` is an `int` or a `float`. It should return a JSON value.

Callbacks are your application's own code, so they run as written: the budget charges for the call, its arguments and whatever later work is done with its result, but cannot interrupt the callback itself. Exceptions it throws reach the caller unchanged.

<a name="validating-expressions"></a>
## Validating Expressions

To validate an expression submitted to your application, use the `JmesPathExpression` rule. Each problem with the expression is reported as a separate validation error:

```php
use Hypervel\JmesPath\Rules\JmesPathExpression;

$request->validate([
    'filter' => ['required', new JmesPathExpression],
]);
```

The rule checks the expression against your configured limits and registered functions. You may also pass the limits to use, and whether the expression will search PHP arrays in [associative mode](#associative-mode):

```php
use Hypervel\JmesPath\ExpressionLimits;

new JmesPathExpression(new ExpressionLimits(bytes: 4_096), associative: true);
```

To check an expression outside of validation, the facade's `validate` method returns its problems as a list of messages, which is empty when the expression is valid.

<a name="storing-expressions"></a>
## Storing Expressions

To persist an expression, you may store its source and compile it again when needed. You may also store its parsed tree using the `ast` property and restore it with the facade's `restore` method. Use the same mode when restoring the expression:

```php
$expression = JmesPath::compile($source, associative: true);
$ast = $expression->ast;

// Later...
$expression = JmesPath::restore($source, $ast, associative: true);
```

Restored expressions are cached like compiled ones, so restoring the same tree again does not rebuild it. Restoration uses your currently registered functions, which must remain compatible with calls in the stored expression. To restore an expression compiled with `Expression::compile`, use `Expression::fromAst` with the same mode and functions.

`restore` and `fromAst` do not repeat the compile-time checks, so only restore trees that `compile` produced, and compile anything you have not checked yourself. In the default object mode the tree holds `stdClass` objects for object literals, which do not survive a round trip through associative JSON; store the source of such expressions, or `serialize()` the tree. An `Expression` itself cannot be serialized.

<a name="errors"></a>
## Errors

Compiling or searching an invalid expression throws `Hypervel\JmesPath\Exceptions\InvalidExpressionException`. Its `messages()` method returns every problem found, each with an `:attribute` placeholder where you can put the expression's name:

```php
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;

try {
    $expression = JmesPath::compile($source);
} catch (InvalidExpressionException $e) {
    $errors = array_map(
        fn (string $message) => str_replace(':attribute', 'filter', $message),
        $e->messages(),
    );
}
```

When the problem is the expression's syntax, the exception's previous exception is a `SyntaxErrorException` that shows where the parser stopped:

```text
Syntax error at character 5
a || ,b
     ^
```

`search()` throws `Hypervel\JmesPath\Exceptions\EvaluationException` when an expression cannot be evaluated against its data, such as `sum()` of a list holding a string. When a search runs out of work units, it throws `ExpressionBudgetExceededException`, which extends `EvaluationException`, so catching `EvaluationException` handles both.

<a name="searching-from-the-command-line"></a>
## Searching From the Command Line

The `jmespath:search` Artisan command searches JSON from standard input, or from a file given with the `--file` option, and writes the result as formatted JSON:

```shell
curl -s https://api.example.com/orders | php artisan jmespath:search "orders[?total > \`100\`].id"

php artisan jmespath:search "orders[0]" --file=orders.json
```

The search uses your configured limits, budget and registered functions. You may pass the `--associative` option to decode objects as PHP arrays, the `--work-units` option to change the budget, and the `--ast` option to also write the parsed expression. Errors and the parsed expression are written to standard error, so standard output holds only the result, and an invalid expression or failed search exits with a non-zero status.

<a name="credits"></a>
## Credits

Hypervel JMESPath builds on Michael Dowling’s [jmespath.php](https://github.com/jmespath/jmespath.php), including its lexer, parser, and compliance fixtures.
