# YAML

- [Introduction](#introduction)
- [Reading And Writing YAML](#reading-and-writing-yaml)
- [Editing Documents](#editing-documents)
- [Schemas And Tags](#schemas-and-tags)
- [PHP Values](#php-values)
- [Anchors And Merges](#anchors-and-merges)
- [Formatting](#formatting)
- [Traversing Documents](#traversing-documents)
- [Diagnostics And Positions](#diagnostics-and-positions)
- [Limits And Concurrent Use](#limits-and-concurrent-use)
- [Working With Tokens](#working-with-tokens)
- [Frontmatter](#frontmatter)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

The YAML package provides expressive APIs for reading configuration, editing
documents, and generating YAML. You may work with ordinary PHP values or retain
a document's comments, styles, tags, and anchors while making changes.

The package requires PHP 8.4 and mbstring. It works in Hypervel applications,
packages, and standalone PHP scripts without a container, Swoole, or another
YAML parser:

```sh
composer require hypervel/yaml
```

<a name="reading-and-writing-yaml"></a>
## Reading And Writing YAML

To read a YAML document, pass its contents to the `parse` method. Mappings become
PHP arrays, sequences become lists, and scalar values retain their PHP types:

```php
use Hypervel\Yaml\Yaml;

$configuration = Yaml::parse("name: Build\non: [push]\nretries: 3\n");

$configuration['name']; // 'Build'
$configuration['on']; // ['push']
$configuration['retries']; // 3
```

The parser accepts text, not a filename or URL. You may read a file with your
application's filesystem or PHP's `file_get_contents` function before parsing it.

To generate YAML, pass a value to `dump`:

```php
$yaml = Yaml::dump([
    'name' => 'Build',
    'on' => ['push'],
    'retries' => 3,
]);
```

Generated YAML ends with a newline. Strings that resemble numbers, booleans, or
other YAML values are quoted when needed to keep their meaning.

<a name="working-with-documents"></a>
### Working With Documents

When you need to inspect or edit YAML, use `parseDocument`. It returns a
`Document` instead of converting its contents to PHP arrays:

```php
$document = Yaml::parseDocument("name: Build\nretries: 3\n");
$document->throwIfInvalid();

$document->get('name')->value; // 'Build'
$configuration = $document->toNative();
$yaml = $document->toYaml();
```

`parseDocument` retains recoverable errors so an editor can inspect an incomplete
document. Call `throwIfInvalid` before using it as valid configuration. Both
`toNative` and `toYaml` reject documents containing errors. Invalid encodings and
resource-limit failures throw immediately, including through document APIs.

An empty input becomes a null value through `parse` or `parseDocument`. Both
methods reject input containing more than one document.

<a name="multiple-documents"></a>
### Multiple Documents

Use `parseDocuments` for a manifest containing several documents. The returned
`DocumentStream` is countable and iterable:

```php
$stream = Yaml::parseDocuments("name: first\n---\nname: second\n");
$stream->throwIfInvalid();

foreach ($stream as $document) {
    $document->set('enabled', true);
}

$yaml = $stream->toYaml();
```

The stream keeps document order, separate anchor scopes, and comments outside
documents. Empty and comment-only streams contain no documents. Parsing is
eager: the complete input and its documents are held in memory, not read one
document at a time from a file.

<a name="editing-documents"></a>
## Editing Documents

The `get`, `has`, `set`, and `forget` methods accept dot paths or arrays of literal
path segments:

```php
$document = Yaml::parseDocument("jobs:\n  build:\n    runs-on: ubuntu-latest\n");

$document->set('jobs.build.runs-on', 'ubuntu-24.04');
$document->set('jobs.build.steps.0.run', 'echo ready');
$document->set(['env', 'app.version'], '1.0');

$document->get(['env', 'app.version'])->value; // '1.0'
$document->has('jobs.build.steps.0'); // true
$document->forget('jobs.build.steps.0');
```

Array paths preserve literal dots and distinguish string keys from integer keys.
For example, `['settings', 1]` selects an integer mapping key, while
`['settings', '1']` selects a string key. In dot paths, decimal segments address
existing sequences. A `*` is always a literal key, not a wildcard.

`get` returns a node or null when the path is missing. A YAML null value is a
scalar node whose `value` is null, so `has` can distinguish it from a missing key.
An empty array path addresses the root: `set([], $value)` replaces it and
`forget([])` sets it to null.

`set` creates missing containers, but does not replace an existing scalar
intermediate with a mapping. New sequence entries must be appended at the next
index; gaps are not filled implicitly. Paths also stop at aliases. Resolve an
alias explicitly when you want to edit its target.

<a name="comments-and-styles"></a>
### Comments And Styles

Nodes expose `commentBefore`, `comment`, and `spaceBefore` for presentation
changes. Use a scalar's `style` to choose its preferred representation:

```php
use Hypervel\Yaml\Enums\ScalarStyle;

$document->set('jobs.build.steps.0.run', "set -eu\necho ready\n");
$command = $document->get('jobs.build.steps.0.run');
$command->style = ScalarStyle::Literal;
$command->commentBefore = ' Build command';

$document->getPair('jobs.build')->key->commentBefore = ' Main job';
```

Comment text does not include the `#`. A leading space produces the familiar
`# Comment` style. `getPair` returns a mapping entry so you can edit its key's
presentation; it returns null for a root, sequence entry, or missing path.

Replacing an anchored scalar or collection with a native value keeps the anchor,
so existing aliases still resolve. For scalars, `set` also keeps the comments
and compatible style while inferring the replacement's type. To keep a specific
tag, use `withValue` and install the returned scalar:

```php
$document = Yaml::parseDocument('payload: !!binary aGVsbG8=');
$payload = $document->get('payload')->withValue('updated bytes');
$document->set('payload', $payload);
```

`withValue` and `withTag` return replacements; they do not change the original
scalar. Supplying a complete node to `set` also supplies its metadata, rather
than inheriting the replaced node's comments.

Document output preserves values and supported presentation details, not the
original bytes. Spacing, quoting, and numeric spelling may change. Reparse the
output when you need positions in the newly generated text.

<a name="collections-and-copies"></a>
### Collections And Copies

Mappings expose `get`, `has`, `set`, `forget`, `getPair`, `setPair`, `replaceKey`,
and `pairs`. Mapping methods address one YAML key, without dot-path expansion,
and accept nodes when you need complex keys. Change a key through `replaceKey`,
not by changing a pair's read-only `key` property.

Sequences expose `get`, `has`, `set`, `push`, `splice`, and `forget`. Negative
indexes count from the end. `set` at the sequence length appends; `splice`
returns the removed nodes. Both collections support counting and iteration:

```php
$document = Yaml::parseDocument('steps: [build, test]');
$steps = $document->get('steps');
$steps->push('publish');
$steps->set(-1, 'deploy');

$copy = $document->copy();
$copy->set('steps.0', 'lint');
```

Use `copy`, rather than PHP's `clone`, for documents and nodes. It copies
library-owned mutable state, including retained tokens, while preserving shared
node identities within the copy. Immutable schemas and application-owned custom
objects remain shared.

For native values containing shared objects, prefer document-level `set`,
`createNode`, or `createPair`. These methods can reserve anchor names against the
whole document. Collection methods wrap native values independently and do not
automatically create object aliases.

<a name="schemas-and-tags"></a>
## Schemas And Tags

YAML 1.2 core is the default schema. In particular, `on`, `off`, `yes`, and `no`
remain strings. You may select another schema through `ParseOptions`:

```php
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;

$options = new ParseOptions(schema: Schema::failsafe());
$values = Yaml::parse('enabled: true', $options);

$values['enabled']; // 'true'
```

| Schema | Scalar Resolution |
| --- | --- |
| `Schema::core()` | YAML 1.2 strings, nulls, booleans, integers, and floats |
| `Schema::json()` | YAML's strict JSON scalar spellings; YAML collection syntax is still allowed |
| `Schema::failsafe()` | Untagged scalars remain strings |
| `Schema::yaml11()` | YAML 1.1 booleans, octal and sexagesimal numbers, timestamps, and merge keys |

The YAML version and schema are separate choices. A `%YAML` directive controls
its document's version. An explicitly supplied schema remains your chosen
schema. To choose a default version for input without a directive, pass
`version: Version::Yaml11` using `Hypervel\Yaml\Enums\Version`.

The core schema also recognizes explicit `!!binary`, `!!timestamp`, `!!set`,
`!!omap`, and `!!pairs` tags. `withKnownTags(false)` disables those additional
known definitions. Use `withCompatibility(Schema::yaml11())` when emitted strings
must also remain strings for a YAML 1.1 consumer.

To read every scalar key as decoded text, use `stringKeys: true`. This rejects
collection keys, but does not change PHP's numeric-string array-key rules.

<a name="custom-scalar-tags"></a>
### Custom Scalar Tags

To support a domain-specific value, extend `ScalarTag` and add an instance to
your schema. For example, a `!Ref` tag can represent an application reference:

```php
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Serialization\StringifyContext;

readonly class Reference
{
    /**
     * Create a named reference.
     */
    public function __construct(public string $name)
    {
    }
}

class ReferenceTag extends ScalarTag
{
    /**
     * Return the YAML tag name.
     */
    public function name(): string
    {
        return '!Ref';
    }

    /**
     * Resolve a reference from its YAML text.
     */
    public function resolve(string $value, ParseContext $context): Reference
    {
        return new Reference($value);
    }

    /**
     * Identify references when constructing documents.
     */
    public function identifies(mixed $value): bool
    {
        return $value instanceof Reference;
    }

    /**
     * Validate references supplied through explicit creation or replacement.
     */
    public function validate(mixed $value): void
    {
        if (! $value instanceof Reference) {
            throw new InvalidArgumentException('A reference value is required.');
        }
    }

    /**
     * Emit the reference using the shared string formatter.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        return $context->string($node->value->name);
    }

    /**
     * Compare references used as mapping keys.
     */
    public function canonicalKey(mixed $value): string
    {
        return $value->name;
    }
}

$schema = Schema::core()->withTags([new ReferenceTag]);
$options = new ParseOptions(schema: $schema);
$document = Yaml::parseDocument('image: !Ref ContainerImage', $options);
$reference = $document->toNative()['image'];
$yaml = $document->toYaml();
```

`identifies` is used when inferring a tag from a PHP value. Explicitly selected
tags instead use `validate` for programmatic values. The resolver validates its
own YAML input; call `$context->error($message)` to report a resolution problem.
Exceptions from application code are not hidden or relabeled as YAML errors.

To make a scalar tag implicit, override `isImplicit` and `matches`. Definitions
are tried in schema order. `withTags` appends an array of definitions; pass a
closure instead to replace or reorder the existing definitions. `Schema::custom`
constructs a schema from an explicitly ordered list.

Override `canonicalKey` when custom object or array values may be mapping keys.
Its text defines equality within the tag and supplies the PHP key text during
native conversion. The default handles ordinary scalar values but rejects
custom object and array keys.

<a name="collection-tags"></a>
### Collection Tags

For tagged mappings or sequences, extend `CollectionTag`. Implement `name` and
`nodeClass`, returning a `Mapping` or `Sequence` subclass. The default `newNode`
constructs that class, `create` wraps PHP values, and `stringify` uses the shared
collection formatter. Override `resolve` when composing the collection needs
domain-specific behavior, and `validate` for shape rules that must also hold
after edits. Its error callback accepts the offending node, message, and
diagnostic code. Validation receives the current key comparator for collection
key checks.

Unknown tags are preserved with a warning for document inspection and emission.
Native conversion rejects them until you provide their meaning. Tags never
instantiate arbitrary PHP classes, execute expressions, load files, or make
network requests by themselves.

<a name="php-values"></a>
## PHP Values

Integer values within PHP's native range become `int`. Larger integers become
`BigInteger` and retain every digit:

```php
use Hypervel\Yaml\BigInteger;

$value = Yaml::parse('18446744073709551615');
$value->toString(); // '18446744073709551615'

$yaml = Yaml::dump([
    'maximum' => BigInteger::fromString('18446744073709551615'),
]);
```

`BigInteger` stores exact signed decimal digits; it is not an arithmetic library.
Floats use PHP's binary64 precision. Their output preserves the float type,
negative zero, and supported infinity/NaN values without changing PHP's global
precision settings.

Binary tags convert to byte strings. Timestamps use `DateTimeImmutable` when
their precision fits PHP's microseconds. Higher-precision timestamps remain
exact in documents but cannot be converted to a native date. Set nodes convert
to member lists, ordered maps to ordered PHP arrays, and pairs to lists of
`[key, value]` tuples.

Mappings become PHP arrays by default. To keep mappings distinct from sequences,
set `associative` to false. Ordinary mappings then become `stdClass` objects,
including empty mappings and mappings with integer keys. Sequences remain lists:

```php
use Hypervel\Yaml\Options\ConversionOptions;

$value = Yaml::parse(
    '{ settings: {}, steps: [] }',
    conversion: new ConversionOptions(associative: false),
);

$value->settings; // stdClass
$value->steps; // []
```

You may also pass these options to `Document::toNative`. Each mapping occurrence
has its own object, so editing a value expanded from an alias does not change
another occurrence. Sets, ordered maps, and pairs keep their array forms.

<a name="constructing-documents"></a>
### Constructing Documents

`Document::from` accepts arrays, scalars, explicit nodes, `stdClass`,
`BigInteger`, dates, enums, iterables, `JsonSerializable` values, and objects
identified by a custom tag. Dates are captured as immutable values. Backed enums
use their backing value and unit enums their case name unless a custom tag
handles them first. When a `JsonSerializable` returns another serializable object,
`maxDepth` also limits how many wrappers can be unwrapped consecutively.
Other objects are not reflected automatically.

PHP list arrays become sequences; other arrays become mappings. Use `(object) []`
or an explicit `Mapping` to create an empty mapping:

```php
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Options\CreateOptions;

$document = Document::from(['settings' => (object) [], 'steps' => []]);
$binary = $document->createNode('hello', new CreateOptions(tag: '!!binary'));
$document->set('payload', $binary);
```

`CreateOptions` also supports version/schema selection for new documents,
automatic aliases for repeated objects, the generated anchor prefix, an explicit
root tag/flow style, and construction limits. `createNode` and `createPair` on an
existing document use that document's schema.

<a name="mapping-keys"></a>
### Mapping Keys

YAML permits keys that PHP arrays cannot distinguish. Native conversion throws
`ConversionException` if different YAML keys would collapse to the same PHP key,
such as integer `1` and string `'1'`. Use document nodes when these distinctions
need to survive.

Native integers remain integer keys. Strings and large integers use text keys,
subject to PHP's numeric-string coercion. Boolean, null, float, and date keys use
their YAML text instead of PHP's implicit casts. Collection keys use flow-style
YAML text. Aliases resolve to their target before key conversion. Collisions are
checked for ordinary mappings, ordered maps, and merged values alike.
With `associative: false`, ordinary mapping keys become object property names;
the same collision checks still apply. PHP does not allow property names that
start with a null byte, so these keys raise `ConversionException` in object mode.
They remain supported in arrays and document nodes.

<a name="transforming-values"></a>
### Transforming Values

A creation replacer can adapt or remove PHP values before they become nodes.
A conversion reviver runs after children have been converted. Both closures
receive the key, value, and path, and use `VisitAction::Remove` to omit a value:

```php
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Options\ConversionOptions;

$document = Document::from(
    ['name' => 'Build', 'secret' => 'local'],
    new CreateOptions(replacer: fn ($key, $value, $path) =>
        $key === 'secret' ? VisitAction::Remove : $value
    ),
);

$values = $document->toNative(new ConversionOptions(
    reviver: fn ($key, $value, $path) => $key === 'name' ? strtoupper($value) : $value,
));
```

The root key is null. Reviver paths contain native PHP keys, not YAML node
ancestry. Removing a root yields null; removing list entries reindexes the list
after its original children have been visited. A callback's returned value is
not traversed again. Custom object values are leaves by default.

With `associative: false`, revivers visit `stdClass` properties, including those
of custom scalar values. Property keys in callbacks and paths are strings, even
for numeric names. Removing a property leaves the other names unchanged. Other
custom object types remain leaves.

<a name="anchors-and-merges"></a>
## Anchors And Merges

Parsed documents retain anchors and aliases. To create an alias explicitly, use
the owning document so its generated name does not conflict with another anchor:

```php
$document = Document::from(['defaults' => ['retries' => 3]]);
$target = $document->get('defaults');
$document->set('build', $document->createAlias($target));

$alias = $document->get('build');
$alias->resolve($document); // The defaults node
```

Aliases bind to the last matching anchor before them in document order. Names
may be reused and never cross document boundaries. Paths do not follow aliases
implicitly. Native conversion expands repeated values into ordinary PHP values,
but rejects circular expansion; recursive graphs can still be represented and
emitted as YAML.

Merge keys are enabled by the YAML 1.1 schema. You may enable them for core YAML
explicitly:

```php
$options = new ParseOptions(schema: Schema::core()->withMergeKeys());
$values = Yaml::parse(
    "defaults: &defaults {retries: 3}\nbuild: {<<: *defaults, retries: 5}\n",
    $options,
);

$values['build']['retries']; // 5
```

Explicit local keys take precedence, wherever they appear. In a sequence of
merge sources, earlier sources take precedence over later ones. Documents retain
the merge syntax; `toNative` expands it. Quoted or explicitly string-tagged `<<`
remains an ordinary key.

<a name="formatting"></a>
## Formatting

Pass `DumpOptions` to `dump`, `Document::toYaml`, or `DocumentStream::toYaml`:

```php
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Options\DumpOptions;

$format = new DumpOptions(
    indent: 4,
    lineWidth: 100,
    collectionStyle: CollectionStyle::Block,
    defaultStringStyle: ScalarStyle::Literal,
);

$yaml = $document->toYaml($format);
```

Formatting preferences never authorize changing a value. The formatter quotes
or escapes text when its preferred style would be ambiguous.

| Options | Purpose |
| --- | --- |
| `indent`, `indentSequences` | Control block indentation; defaults to two spaces and indented sequences |
| `lineWidth`, `minContentWidth` | Fold long text where safe; width zero disables wrapping |
| `collectionStyle` | Preserve node styles, or prefer block/flow collections |
| `defaultStringStyle`, `defaultKeyStyle` | Prefer plain, single/double quoted, literal, or folded text |
| `blockQuote`, `singleQuote` | Allow or choose block scalars and influence quote selection |
| `doubleQuotedAsJson`, `doubleQuotedMinMultilineLength` | Control double-quoted escaping and multiline layout |
| `flowCollectionPadding`, `trailingComma` | Control padding and multiline flow collection commas |
| `trueString`, `falseString`, `nullString` | Choose spellings valid for the document's schema |
| `simpleKeys` | Require simple scalar keys rather than explicit collection keys |
| `directives` | Preserve normal behavior, force a document-start marker, or suppress directives where the version permits |
| `commentFormatter` | Format comment text with your own closure |
| `sortMapEntries` | Sort scalar keys naturally, or supply a comparator receiving two pairs |
| `verifyAliasOrder` | Check that emitted aliases still reference the intended preceding anchor |

`BlockStyle::Literal` and `BlockStyle::Folded` may be passed to `blockQuote`;
false disables block scalars. `sortMapEntries: true` sorts scalar keys by kind,
then value, retaining original order for ties. Use a comparator for complex or
alias keys. Sorting changes output order, not the document's pair order.

Stream output adds separators and necessary version/tag declarations. Suppressing
directives fails when an actual version change needs a declaration. Alias-order
verification is enabled by default; disabling it is a low-level escape hatch,
not a way to make a reordered graph preserve its meaning.

<a name="traversing-documents"></a>
## Traversing Documents

Use `visit` when a change depends on node type or ancestry rather than a fixed
path. Its closure receives the current slot, node or pair, and ancestor list:

```php
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Pair;

$document->visit(function (string|int|null $key, Node|Pair $node, array $path) {
    if ($node instanceof Pair && $node->key instanceof Scalar && $node->key->value === 'secret') {
        return VisitAction::Remove;
    }

    return null;
});
```

The root slot is null, collection slots are numeric, and pair children use
`'key'` and `'value'`. The path contains ancestor objects, beginning with the
document, rather than a dot path. Returning null continues traversal.

Return `VisitAction::Skip`, `Stop`, or `Remove` to control traversal, a replacement
node/pair to install it, or an integer to select the next sibling index.
Replacements are visited again; returning the current object simply continues.
Removing the root or one side of a pair installs a null scalar. A mapping entry
must be replaced by a pair. Completed edits remain applied when traversal stops
or a callback throws. Aliases are leaves and are not followed automatically.

For reusable visitors, extend `Visitor` and override methods such as
`visitScalar`, `visitMapping`, `visitSequence`, or `visitPair`. More-specific
methods take precedence over their generic node/collection counterparts.

<a name="diagnostics-and-positions"></a>
## Diagnostics And Positions

Document and stream results expose `errors` and `warnings` without logging or
printing them. Each diagnostic includes a string `code`, message, severity,
and available source range and positions:

```php
$document = Yaml::parseDocument("name: first\nname: second\n");

foreach ($document->errors as $error) {
    $message = $error->describe();
    $code = $error->code; // 'DUPLICATE_KEY'
}
```

`ParseException` carries its diagnostic in the `diagnostic` property.
`ConversionException` reports values that cannot be represented as PHP values.
Its readonly `range` contains `[start, end]` byte offsets when a source location
is available, or null for values without one. The end is exclusive, and you may
pass either offset to `Document::positionAt` for its line and column.
`DumpException` reports invalid output requests. Application callback exceptions
propagate unchanged. `strict: false` relaxes recoverable presentation errors,
not duplicate keys, invalid Unicode, or resource limits.

Node ranges contain `[start, valueEnd, triviaEnd]` with exclusive ends.
`positionAt` converts an offset to one-based line, Unicode column, and UTF-16
column for editor integrations:

```php
$document = Yaml::parseDocument("name: Build\n");
$name = $document->get('name');
$position = $document->positionAt($name->range[0]);

$position->line; // 1
$position->column; // 7
$position->utf16Column; // 7
```

Input is UTF-8 unless a BOM identifies UTF-16 or UTF-32. Those inputs are validated
and converted to UTF-8 before parsing. All offsets refer to that normalized text,
not the original encoded bytes. Line endings remain unchanged. LF, CRLF, and CR
are line breaks; literal NEL and Unicode line/paragraph separators remain content,
with a compatibility warning in YAML 1.1 documents.

A parsed scalar's `source` is decoded text before tag resolution, not necessarily
its original quoting. Set `keepSourceTokens: true` to retain original scalar and
collection tokens. Retention uses more memory. Original ranges remain original
after edits; constructed documents have no original source positions.

<a name="limits-and-concurrent-use"></a>
## Limits And Concurrent Use

Parsing and creation support `maxDepth` and optional `maxNodes`. Depth defaults
to 512, with the document root at depth one. `maxNodes` counts value nodes across
the input stream, not bytes or comments. Limit supplied input bytes in your
application before calling the parser.

```php
$options = new ParseOptions(maxDepth: 100, maxNodes: 10000);
$document = Yaml::parseDocument($source, $options);

$values = $document->toNative(new ConversionOptions(maxAliasCount: 100, maxDepth: 100));
```

Alias limits constrain repeated expansion, including nested aliases. They are
not a simple quota on anchor names. Set `maxAliasCount` to zero to forbid alias
expansion or -1 to disable that count check. Cycles and depth remain checked.
Copying, editing, traversal, and emission also accept their own depth limits.

Schema/options instances may be reused across operations and coroutines. Keep
per-call data in local variables or supplied contexts, not on shared custom tag
instances. Documents, lexers, and parsers are mutable caller-owned objects;
do not share an active operation across coroutines or resolve it as a worker
singleton.

Parsing is synchronous CPU work. It does not yield to other requests and does
not provide constant-memory parsing. Run large or unusually complex imports in
an appropriate job or separate process. Ordinary operations release their
temporary state when finished; documents retain their own nodes and source until
the caller releases them.

<a name="working-with-tokens"></a>
## Working With Tokens

Most applications should use documents. Lower-level tools may use `Lexer`, the
CST `Parser`, and `Composer` directly. Low-level inputs must already be valid
UTF-8; `Parsing\Input::normalize` provides the public parser's encoding boundary.

The lexer yields lexemes and the CST parser yields completed top-level tokens.
Each token's `toSource` reconstructs its original UTF-8 text, including retained
trivia:

```php
use Hypervel\Yaml\Cst\Parser;

$source = "name: Build # workflow\n";
$reconstructed = '';

foreach ((new Parser)->parse($source) as $token) {
    $reconstructed .= $token->toSource();
}
```

For incremental token feeding, pass each `Lexer::lex($source)` result to
`Parser::next`, then consume the remaining tokens from `end`. Pass resulting
CST tokens to `Composer::next` and finish with `Composer::end`. These APIs accept
complete input, not arbitrary byte chunks from a socket. Do not mix a parser's
active generator with manual feeding of that same instance.

Scalar tokens expose `resolve` without applying a schema. Use `ScalarTokens`
to create or replace one through the same formatter used by documents:

```php
use Hypervel\Yaml\Cst\ScalarTokens;

$token = ScalarTokens::create('true', style: ScalarStyle::SingleQuoted);
$replacement = ScalarTokens::replace($token, "echo ready\n", style: ScalarStyle::Literal);
$text = $replacement->toSource();
```

Install a returned replacement in its parent yourself. `indent` is the
continuation/body column and `parentIndent` the containing block column; their
defaults are two and zero. Supply both for nested placement, and use
`implicitKey`/`inFlow` where applicable. The helpers are schema-free: choosing
plain `true` does not promise a string when another parser resolves it.
Replacement offsets still refer to the original input.

CST documents and collection items also provide `visit`, `itemAtPath`, and
`parentCollection`. Paths contain `['key'|'value', index]` segments. CST visitor
callbacks receive the item and path. Return a callback to run after the key;
it may return another callback for exit. With no key, the pending callback runs
on exit. Visit controls can skip, stop, remove owned items, or choose the next
sibling. Token editing and reconstruction do not turn document emission into a
byte-preserving editor.

<a name="frontmatter"></a>
## Frontmatter

Use `Frontmatter` to read, strip, update, and emit leading YAML metadata blocks
on UTF-8 documents such as Markdown files, skill manifests, and prompt
templates:

```php
use Hypervel\Yaml\Frontmatter;

$source = "---\ntitle: Installation\norder: 1\n---\n# Installation\n";

$metadata = Frontmatter::parse($source); // ['title' => 'Installation', 'order' => 1]
$body = Frontmatter::strip($source); // "# Installation\n"
$hasHeader = Frontmatter::has($source); // true

$parts = Frontmatter::split($source);
$parts->hasFrontmatter(); // true
$parts->metadata(); // ['title' => 'Installation', 'order' => 1]
$parts->body(); // "# Installation\n"
$parts->bodyStartLine; // 5
$parts->bodyStartOffset; // 37
```

`split` locates the opening and closing fence lines once and slices `rawYaml`
and `body` lazily, so reading metadata never copies the body. `has` and `strip`
never invoke the YAML parser. When no closed frontmatter block is present at the
start of the input (after an optional UTF-8 BOM), `has` returns false, `parse`
returns `[]`, and `strip` returns the original string unchanged.

To match non-default fences, pass a `Delimiters` instance. A single argument
sets both fences; a second argument sets an asymmetric closing fence:

```php
use Hypervel\Yaml\Frontmatter\Delimiters;

$tilde = new Delimiters('~~~');
$yamlMarkers = new Delimiters('---', '...');
$commentBlock = new Delimiters('/*---', '---*/');

$body = Frontmatter::strip($source, $yamlMarkers);
```

Delimiters match only at column zero with optional trailing spaces or tabs.
Indented lines matching the fence, longer runs such as `----`, and delimiter
lines with trailing text remain part of the YAML header.

<a name="frontmatter-documents-and-diagnostics"></a>
### Documents And Host Diagnostics

`parse` and `$parts->metadata()` accept `ParseOptions` and `ConversionOptions`.
Empty and comment-only headers return `[]`. Non-mapping roots—including
sequences, scalars, explicit `null`, and `!!set`—throw `ParseException` with
code `NON_MAPPING_ROOT`. `ParseException` diagnostics and `ConversionException`
ranges produced for the header are translated to host-file lines and byte
offsets; exceptions thrown by application revivers propagate unchanged.

When you need non-mapping roots, `ConversionOptions(associative: false)`,
comments, or editable AST nodes, call `$parts->parseDocument()`. It returns a
`Document` whose ranges stay relative to the YAML header, or `null` when no
frontmatter is present. Use `hostOffset`, `hostPosition`, and `hostDiagnostic`
to map header-relative coordinates back to the host file:

```php
$parts = Frontmatter::split($source);
$document = $parts->parseDocument();

if ($document !== null) {
    foreach ($document->errors as $error) {
        $hostError = $parts->hostDiagnostic($error);
        $line = $hostError->position?->line;
    }
}
```

<a name="frontmatter-writing-and-editing"></a>
### Writing And Editing Frontmatter

Use `Frontmatter::dump` to emit a complete document from an associative array,
integer-keyed array, or mapping `Document`. Pass `DumpOptions`, `CreateOptions`,
`Delimiters`, and `$newline` (`"\n"`, `"\r\n"`, or `"\r"`) as needed:

```php
$output = Frontmatter::dump(
    ['title' => 'Installation', 'order' => 1],
    "# Installation\n",
);
```

`Parts` provides three editing methods with distinct preservation guarantees:

- `replaceBody($body)` preserves the entire original header byte-for-byte
  (BOM, delimiters, comments, spacing, and line endings), even when the header
  contains invalid YAML. When `$body` is non-empty, it inserts the header
  newline if the original closing fence ended at EOF without one, and completes
  a lone-CR closing break to CRLF when `$body` starts with LF.
- `replaceMetadata($metadata, $options, $creation)` preserves the body
  byte-for-byte. Passing an edited `Document` retains comments and quote styles;
  passing a plain array writes a fresh header. On headerless input, a new
  LF-delimited header is inserted while keeping any leading UTF-8 BOM at byte
  zero.
- `replaceRawYaml($rawYaml)` splices exact YAML bytes back into the existing
  envelope, preserving surrounding delimiters and body bytes, appending a
  trailing newline only when non-empty YAML does not already end with one (and
  completing a lone-CR opening break to CRLF when `$rawYaml` starts with LF).
  Combine it with the CST `Parser` and `ScalarTokens::replace` for byte-exact
  single-field edits:

```php
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Cst\ScalarTokens;
use Hypervel\Yaml\Frontmatter;

$source = "---\ntitle:    'Old'  # keep\norder: 1\n---\n# Guide\n";
$parts = Frontmatter::split($source);
$tokens = iterator_to_array((new Parser)->parse($parts->rawYaml()));

$first = $tokens[0]->value->items[0];
$first->value = ScalarTokens::replace($first->value, 'Getting Started');

$rawYaml = implode('', array_map(static fn ($token): string => $token->toSource(), $tokens));
$updated = $parts->replaceRawYaml($rawYaml);
// "---\ntitle:    'Getting Started'  # keep\norder: 1\n---\n# Guide\n"
```

`dump`, `replaceMetadata`, and `replaceRawYaml` reject emitted or supplied YAML
containing a column-zero line matching the closing delimiter by throwing
`DumpException`.

<a name="credits"></a>
## Credits

Hypervel YAML is a PHP port of [eemeli/yaml](https://github.com/eemeli/yaml) by Eemeli Aro.
