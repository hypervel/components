# YAML Frontmatter Support in `hypervel/yaml`

Status: Planned. Next step is implementing Step 1 in `src/yaml` inside `components-markdown`.

Package root: `src/yaml`
Package name: `hypervel/yaml`
Namespace: `Hypervel\Yaml`
Canonical docs: `src/docs/yaml.md`

## Goal and quality bar

Add first-class, high-performance YAML frontmatter framing, parsing, editing, and serialization directly to `hypervel/yaml` with zero new dependencies (`php ^8.4` and `ext-mbstring` only) and zero changes to `hypervel/yaml`'s core YAML 1.2.2 parser, CST, or `Stringifier`.

Frontmatter is a general UTF-8 document envelope used across Markdown/MDX docs (`sonicstack/hypervel-markdown`), `SKILL.md` manifests, prompt templates, and static content files. Owning the envelope format in `hypervel/yaml` keeps every consumer on one tested, byte-accurate implementation while staying completely isolated from the `eemeli/yaml` upstream port directories (`Cst/`, `Parsing/`, `Nodes/`, `Schema/`, `Serialization/`).

Apply `/home/binaryfire/workspace/monorepo/CLAUDE.md` and `AGENTS.md` throughout. Target Hypervel `0.4` and PHP `8.4+` directly.

## Architecture and key decisions

### Directory and class layout

```text
src/yaml/src/
├── Frontmatter.php                      # Hypervel\Yaml\Frontmatter (stateless static entry point)
└── Frontmatter/
    ├── Delimiters.php                   # Hypervel\Yaml\Frontmatter\Delimiters (readonly open/close pair)
    └── Parts.php                        # Hypervel\Yaml\Frontmatter\Parts (readonly source-backed result)
```

- **One public entry point (`Frontmatter`) beside `Yaml`:** mirrors `src/Schema.php` + `src/Schema/`, avoiding redundant `Frontmatter\Frontmatter` stutter and avoiding any class-name collision with `Hypervel\Yaml\Document`.
- **One source-backed result (`Frontmatter\Parts`):** `Frontmatter::split($source)` locates the header boundaries once and retains `$source` plus integer byte/line offsets. Callers slice `$parts->body()` lazily (metadata-only callers never copy a multi-megabyte body), parse `$parts->metadata()` or `$parts->parseDocument()` on demand, translate diagnostics to host-file coordinates, and rewrite either side through the same object — without duplicating boundary metadata across separate slice/result/document wrapper classes.
- **Reuse existing `hypervel/yaml` option, diagnostic, and exception types:**
  - Pass `ParseOptions`, `ConversionOptions`, `DumpOptions`, and `CreateOptions` directly to the methods that use them rather than bundling unrelated settings into one catch-all options class.
  - Reuse `Diagnostic`, `Position`, `ParseException`, `ConversionException`, `DepthLimitException`, and `DumpException` rather than inventing parallel exception hierarchies.
  - Skip rebuilding dot-notation typed getters (`string()`, `integer()`, `boolean()`) inside `hypervel/yaml`: `Document` already provides dot-path lookup, Hypervel applications have `Arr`, and consumers such as the Markdown package expose their own `meta()` convenience.
- **Standalone and coroutine-safe:** `Frontmatter` has pure static methods with zero static state (no `flushState()` needed); `Delimiters` and `Parts` are `readonly` immutable value objects safe to share across concurrent Swoole coroutines. `tests/Yaml/StandaloneTest.php` continues asserting `['php' => '^8.4', 'ext-mbstring' => '*']`.

### Framing contract (header scanning without interpreting the body)

- **UTF-8 envelope with optional leading BOM:** recognizes an optional leading 3-byte UTF-8 BOM (`\xEF\xBB\xBF`) at byte 0 before checking line 1 for the opening delimiter.
- **Exact delimiter matching at column zero:**
  - Opening delimiter matches only on line 1 (immediately after optional UTF-8 BOM), at column 0, followed only by optional horizontal whitespace (`[ \t]*`) and a line break (`\r\n`, `\n`, or `\r`). A bare opening delimiter with no line break before EOF is unclosed.
  - Closing delimiter matches the first subsequent line starting at column 0 with `$delimiters->close`, followed only by optional horizontal whitespace (`[ \t]*`) and either a line break (`\r\n`, `\n`, or `\r`) or EOF.
  - Indented lines matching the delimiter (such as `  ---` inside a YAML block scalar), longer runs (`----`), or delimiter lines with non-whitespace trailing text (`--- extra`) are YAML content, not closers.
  - Unclosed opening delimiters leave the entire source untouched (`hasFrontmatter() === false`, `rawYaml() === null`, `bodyStartLine === 1`, `bodyStartOffset === 0`, `body() === $source`).
- **Exact body preservation:** after a valid closing delimiter, consume only that closing line's single line ending (`\r\n`, `\n`, or `\r`, if present) and preserve every subsequent byte unchanged, including intentional leading blank lines.
  - When a closing delimiter ends with a line break on line `L`, `bodyStartLine` is `L + 1` and `bodyStartOffset` is the byte immediately after that line break.
  - When a closing delimiter sits at EOF with no trailing line break on line `L`, `bodyStartLine` is `L`, `bodyStartOffset` is `strlen($source)`, and `body()` is `''`.
- **Header-bounded byte scanning (no body line arrays or unnecessary copies):**
  - Absent headers fail on byte 0 (after optional 3-byte BOM) via `substr_compare($source, $open, $pos, $openLen) !== 0`: `has()` performs no allocations, `strip()` returns `$source` directly without copying, and `split()` allocates only one `Parts` value object.
  - Present headers scan forward line by line with `strcspn($source, "\r\n", $cursor)` and `substr_compare()` — zero regex backtracking, zero line-array allocation, and zero scanning of body bytes once the closer is found. Metadata-only callers (`parse()`, `$parts->metadata()`) never copy the body; `strip()` and `$parts->body()` slice only when a body substring is actually requested.
  - `Frontmatter::has($source)` and `Frontmatter::strip($source)` never invoke the YAML lexer or parser.

### Mapping root contract (read and write)

Verified directly against `hypervel/yaml` (`Yaml::parseDocument()`, `Document::from()`, `ConversionContext`, `Stringifier`):

- **Read (`Frontmatter::parse()` and `$parts->metadata()`):**
  - Absent header (`! $parts->hasFrontmatter()`): returns `[]` without invoking YAML.
  - Empty header (`---\n---`, `$yamlStartOffset === $yamlEndOffset`): returns `[]` without invoking YAML.
  - **Validate YAML errors before classifying the root:** call `$document->throwIfInvalid()` (translating the first error diagnostic to host coordinates) before inspecting `$document->value`, so syntax diagnostics on implicit-null documents (such as `%YAML 1.2\n`, which has both an implicit-null `Scalar` root and `MISSING_CHAR`) and unresolved root aliases (`BAD_ALIAS`) survive intact instead of being masked as `[]` or `NON_MAPPING_ROOT`.
  - Comment-only / whitespace-only header (`$document->value instanceof Scalar && $value->value === null && $value->source === '' && $value->tag === null && $value->anchor === null`): returns `[]`.
  - Mapping root (`$document->value instanceof Mapping && ! $document->value instanceof Set`): converts via `$document->toNative($conversion)`. Inspecting the root `Node` before conversion accepts `{}` (empty `Mapping` -> `[]`) and `{0: first, 1: second}` (integer-keyed `Mapping` -> `[0 => 'first', 1 => 'second']`) while rejecting `[]` (empty `Sequence`) and `!!set` (`Nodes\Set extends Mapping`, whose native conversion returns a value list `[0 => 'red']` and drops the mapping keys; callers needing sets can use `$parts->parseDocument()`).
  - Any other root (`Sequence`, `Set`, non-empty `Scalar`, explicit `null` / `~` / `!!null`, anchored null scalar): throws `ParseException` carrying a host-file-translated `Diagnostic` with code `'NON_MAPPING_ROOT'`.
  - `ConversionOptions(associative: false)`: rejected immediately with `InvalidArgumentException` pointing callers to `$parts->parseDocument()->toNative($conversion)` for object conversion.
  - Root-transforming `ConversionOptions::$reviver`: if the revived root is not an `array`, throws `ConversionException` with host-file range `[$yamlStartOffset, $yamlEndOffset]` pointing callers to `$parts->parseDocument()->toNative($conversion)`.
  - Unknown tags (such as `!php/object`) and unconvertible keys/aliases fail through `ConversionContext`'s existing `ConversionException` (with range translated to host-file bytes), and depth limits propagate `DepthLimitException` directly.
- **Write (`Frontmatter::dump()` and `$parts->replaceMetadata()`):**
  - **PHP array evaluation order (apply `CreateOptions::$replacer` and `$tag` first):** for any PHP array input (`[]` or non-empty), run any configured root `CreateOptions::$replacer` and check `CreateOptions::$tag` before deciding whether the empty-metadata path applies (so a replacer that turns `[]` into `['title' => 'Intro']` keeps its entries regardless of `DumpOptions::$directives`).
    - If the resulting value is non-empty (including sequential integer-keyed arrays like `[0 => 'first', 1 => 'second']`) or carries an explicit `CreateOptions::$tag`: construct a `Document` whose root is guaranteed to be a plain `Mapping` (never a `Sequence` or `Set`) via `CreateContext`, honoring `CreateOptions` (`schema`, `version`, `aliasDuplicateObjects`, `anchorPrefix`, `tag`, `flow`, `replacer`, `maxDepth`, `maxNodes`). If a `replacer` or explicit `CreateOptions::$tag` produces a non-`Mapping` or `Set` root, throws `DumpException`.
    - If the resulting value is still `[]` with no explicit `CreateOptions::$tag`, evaluate the unified empty-metadata rule below.
  - **`Document` input:** validates via `$document->throwIfInvalid()` and requires `$document->value` to be either a plain `Mapping` (`$value instanceof Mapping && ! $value instanceof Set`) or an empty/comment-only null `Scalar` (`$value->value === null && $value->source === '' && $value->tag === null && $value->anchor === null`); rejects `Sequence`, `Set`, explicit `null` / `~` / `!!null`, anchored scalars, non-empty scalars, and `Alias` roots with `DumpException`.
  - **Unified directive/marker decision for empty arrays and empty/comment-only `Document`s:**
    - Prepare effective `$directives`: for empty arrays, `new Directives($creation->version ?? Version::Yaml12)`; for an empty/comment-only `Document`, copy `$document->directives` and apply the same independent redundant `documentStart` / `documentEnd` clearing when `$options?->directives === null`.
    - Check whether `Stringifier` must emit directives or boundary markers: `$needsSerialization = ($options?->directives === true) || ($directives->version !== Version::Yaml12) || ($directives->documentEnd === true) || ($options?->directives !== false && ($directives->toYaml([]) !== '' || $directives->documentStart === true))` — keeping surviving `$directives->documentEnd === true` outside the `$options?->directives !== false` guard because `Stringifier::stringify()` always emits `...` when `$directives->documentEnd` is `true`, even under `DumpOptions(directives: false)`, and using `$directives->toYaml([])` because `Directives::$tags` always contains the default `!` and `!!` handles.
    - **When `$needsSerialization` is `false`:**
      - Empty PHP array (`[]`): emits an empty frontmatter block (`---\n---\n` + `$body`) rather than `Yaml::dump([])`'s `"[]\n"`, round-tripping cleanly to `hasFrontmatter() === true`, `rawYaml() === ''`, `metadata() === []`.
      - Empty/comment-only `Document`: emits only its comments (`commentBefore`, `$value->commentBefore`, `$value->comment`, `$document->comment` formatted through `StringFormatter::comment($comment, $options)`, honoring `DumpOptions::$commentFormatter`) with no `!!null null` scalar — still checked by the closer-line collision guard (e.g. for custom `Delimiters('#')`) — so `"---\n# intro\n---\nBody"` round-trips cleanly.
    - **When `$needsSerialization` is `true`** (for example `DumpOptions(directives: true)`, `CreateOptions(version: Version::Yaml11)`, explicit `%YAML` version, surviving `documentStart`, or surviving `documentEnd` such as `Yaml::parseDocument("---\n# intro\n...\n")` with `DumpOptions(directives: false)`): construct an empty `Mapping` (carrying the comment-only `Document`'s comments when applicable) with those `$directives`, serialize through `Stringifier`, and enforce the same closer-line collision guard (so conflicting `---` or `...` closers throw `DumpException`, while non-conflicting closers such as `~~~` succeed and retain the inner end marker).

### Round-trip and write-safety guarantees

`hypervel/yaml` already provides two distinct editing layers — `Document` AST serialization (`toYaml()`, which preserves values, quote styles, and comments while normalizing spacing and emitting LF) and the CST token API (`Cst\Parser` + `ScalarTokens::replace()` + `toSource()`, which preserves exact surrounding bytes). Frontmatter builds three explicit write guarantees on top of them with zero changes to `Stringifier`:

1. **`$parts->replaceBody(string $body): string`**
   - Preserves the entire original header **byte-for-byte** (UTF-8 BOM, delimiters, trailing delimiter spaces, comments, spacing, quotes, CRLF/CR/LF) — even if the YAML inside the header is malformed — with two documented framing-byte exceptions needed so the output splits back to the exact supplied `$body`:
     - If the original closing delimiter sat at EOF without a trailing line break (`"---\ntitle: Hi\n---"`) and the new `$body` is non-empty, inserts the header's newline between the closing delimiter and `$body` (`"---\ntitle: Hi\n---\nBody"`). When `$body === ''`, keeps the original prefix verbatim.
     - If the closing delimiter ends with a lone CR (`"\r"`) and `$body` starts with LF (`"\n"`), completes that framing `"\r"` to `"\r\n"` before appending `$body` so the reader does not merge the framing CR with `$body[0]` into one CRLF and lose the leading LF.
   - When `! $parts->hasFrontmatter()`, returns `$body`.
2. **`$parts->replaceMetadata(array|Document $metadata, ?DumpOptions $options = null, ?CreateOptions $creation = null): string`**
   - Preserves the body **byte-for-byte**.
   - When `$parts->hasFrontmatter()`, reuses the file's original UTF-8 BOM, delimiters, and header line-ending style (`\r\n`, `\r`, or `\n` — converting emitted LF breaks inside the YAML header to match the header's newline style).
   - When adding a new header to headerless input (`! $parts->hasFrontmatter()`), defaults to LF (`"\n"`) so inserting a header never scans the body for a newline; if the headerless input began with a UTF-8 BOM (`"\xEF\xBB\xBFHello"`), keeps the BOM at byte 0 before the new opening delimiter rather than stranding it mid-file after `---`.
   - When passed an edited `Document`, retains comments and quote styles supported by `Stringifier`. When passed a plain array, writes a fresh mapping header.
   - Preserves EOF closing-delimiter style when `$body === ''` and `! $closeHasNewline`; always terminates the closing delimiter with a newline before a non-empty `$body` (completing lone CR to CRLF if `$body` begins with LF).
3. **`$parts->replaceRawYaml(string $rawYaml): string`**
   - Preserves the caller's supplied `$rawYaml` bytes verbatim and preserves the surrounding file (BOM, original opening/closing delimiter lines, and body bytes) — enabling byte-exact single-field edits built on `Cst\Parser` + `ScalarTokens::replace()` + `toSource()` — with the same lone-CR boundary guard: if a CR-terminated opening line meets `$rawYaml` starting with `"\n"`, completes that opening framing `"\r"` to `"\r\n"` so splitting recovers `$rawYaml` verbatim.
   - Validates that `$rawYaml` contains no line matching `$this->delimiters->close` at column 0 (throws `DumpException` otherwise), appends the header newline (or LF when inserting a new header on headerless input) only if `$rawYaml` is non-empty and does not already end with `\n` or `\r`, and can also add a header when `! $parts->hasFrontmatter()`.

**Universal writer round-trip checks (shared by `dump()`, `replaceMetadata()`, and `replaceRawYaml()`):**

- **Protect CR/LF framing boundaries:** whenever any framing delimiter line break ends with lone `"\r"` and the immediately following payload (`$rawYaml` or `$body`, including `Frontmatter::dump(..., newline: "\r")` with body `"\nHello"`) starts with `"\n"`, complete that framing `"\r"` to `"\r\n"` so `Frontmatter::split()` recovers the exact supplied payload.
- **Independent redundant-marker suppression:** when `$options?->directives === null`, clone a shallow `Document` with copied `Directives` and handle start and end markers independently:
  - If `$delimiters->close === '---'` and `$copy->directives->documentStart === true`, set `$copy->directives->documentStart = false` (leaving `Stringifier::stringify()` to independently emit `---` whenever `%YAML 1.1`, an explicit `%YAML`, a used `%TAG` handle, or explicit `DumpOptions(directives: true)` requires one).
  - If `$delimiters->close === '...'` and `$copy->directives->documentEnd === true`, set `$copy->directives->documentEnd = false` (independently of `documentStart`, since documents like `"key: value\n...\n"` have `documentStart === null` and `documentEnd === true`; `Stringifier` still retains any trailing `$copy->comment`).
- **Closer-line collision guard:** scan every emitted line with the same column-0 closer check used by the reader; if any line matches `$delimiters->close` followed only by `[ \t]*`, throw `DumpException`.
- **Significant trailing newlines:** never `rtrim()` newlines off serialized YAML, so `|+` block scalars (such as `"desc: |+\n  hello\n\n"`) keep their trailing newlines intact across dump/parse round-trips.

### Host-file diagnostics and positions

- `Parts::parseDocument()` returns `?Document` (`null` when no frontmatter is present) with **header-relative** node ranges intact, because `Document::positionAt()`, CST tokens, and `Document` editing APIs index into the header's own source string (`$rawYaml`).
- **Single-pass UTF-8 validation (no double scan):** `Parsing\Input::normalize()` already runs `mb_check_encoding($source, 'UTF-8')` on every ordinary UTF-8 parse and throws `ParseException` with `Diagnostic('INVALID_ENCODING', ..., range: null, position: null)`. Before delegating to `Yaml::parseDocument($rawYaml, $options)`, check only the four constant-time UTF-16/UTF-32 BOM signatures (`\x00\x00\xFE\xFF`, `\xFF\xFE\x00\x00`, `\xFE\xFF`, `\xFF\xFE`) so raw UTF-16/32 BOM bytes after `---\n` cannot trigger transcoding and break byte offsets. On both a detected UTF-16/32 BOM and a caught `INVALID_ENCODING` `ParseException` from `Input::normalize()`, construct a host-located `Diagnostic` preserving the original `$code` and `$message` with whole-header range `[$yamlStartOffset, $yamlEndOffset]`, opening `Position($yamlStartLine, 1, 1)`, and empty excerpt (avoiding both a second encoding scan and building an excerpt from malformed bytes).
- Because the opening delimiter occupies line 1 (with optional leading UTF-8 BOM) and ends with a line break, byte 0 of `$rawYaml` always starts at column 1 of `$yamlStartLine` (`2`) in `$source`. `Parts` translates header-relative coordinates to host-file coordinates without scanning the body:
  - `hostOffset(int $yamlOffset): int` -> O(1); validates `0 <= $yamlOffset <= ($yamlEndOffset - $yamlStartOffset)`, returns `$yamlOffset + $yamlStartOffset`.
  - `hostPosition(Position $yamlPosition): Position` -> O(1); returns `new Position($yamlPosition->line + $yamlStartLine - 1, $yamlPosition->column, $yamlPosition->utf16Column)`.
  - `hostDiagnostic(Diagnostic $diagnostic): Diagnostic` -> O(1) when `$diagnostic->position !== null` (already attached by `Yaml::parseDocument()`); when `$diagnostic->range !== null && $diagnostic->position === null`, rebuilds source context through a header-only `LineCounter` (proportional to header size, never scanning the body), then shifts `$range` by `+$yamlStartOffset` and `$position`/`$endPosition` lines by `+($yamlStartLine - 1)`, preserving `$code`, `$message`, `$severity`, and `$excerpt`.
  - Calling `hostOffset()`, `hostPosition()`, or `hostDiagnostic()` when `! $this->hasFrontmatter()` throws `LogicException`.
- `Frontmatter::parse()` and `$parts->metadata()` translate both `ParseException` diagnostics (syntax errors, duplicate keys, multiple YAML documents inside the header, non-mapping root) and `ConversionException::$range` offsets into host-file coordinates.

## Public API and code contracts

### `Hypervel\Yaml\Frontmatter\Delimiters`

```php
<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Frontmatter;

use InvalidArgumentException;

use function mb_check_encoding;
use function str_starts_with;
use function strpbrk;
use function trim;

readonly class Delimiters
{
    public string $close;

    /**
     * Define the opening and closing fence lines for a frontmatter block.
     */
    public function __construct(
        public string $open = '---',
        ?string $close = null,
    ) {
        $close ??= $open;

        self::validate($open, 'opening');
        self::validate($close, 'closing');

        if (str_starts_with($open, "\xEF\xBB\xBF")) {
            throw new InvalidArgumentException('The frontmatter opening delimiter cannot start with a UTF-8 BOM.');
        }

        $this->close = $close;
    }

    /**
     * Validate a delimiter line token.
     */
    private static function validate(string $delimiter, string $role): void
    {
        if ($delimiter === '') {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter cannot be empty.");
        }

        if (! mb_check_encoding($delimiter, 'UTF-8')) {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter must be valid UTF-8.");
        }

        if (strpbrk($delimiter, "\r\n") !== false) {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter cannot contain line breaks.");
        }

        if (trim($delimiter, " \t") !== $delimiter) {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter cannot have leading or trailing whitespace.");
        }
    }
}
```

### `Hypervel\Yaml\Frontmatter`

```php
<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use Hypervel\Yaml\Frontmatter\Delimiters;
use Hypervel\Yaml\Frontmatter\Parts;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;

class Frontmatter
{
    /**
     * Split a source string into its frontmatter boundaries and body without parsing YAML.
     */
    public static function split(string $source, ?Delimiters $delimiters = null): Parts;

    /**
     * Determine whether the source begins with a closed frontmatter block without parsing YAML.
     */
    public static function has(string $source, ?Delimiters $delimiters = null): bool;

    /**
     * Remove a leading closed frontmatter block without parsing YAML.
     */
    public static function strip(string $source, ?Delimiters $delimiters = null): string;

    /**
     * Parse the leading frontmatter mapping into native PHP values.
     *
     * @return array<array-key, mixed>
     */
    public static function parse(
        string $source,
        ?ParseOptions $options = null,
        ?ConversionOptions $conversion = null,
        ?Delimiters $delimiters = null,
    ): array;

    /**
     * Emit a complete document with YAML frontmatter and body content.
     *
     * @param array<array-key, mixed>|Document $metadata
     */
    public static function dump(
        array|Document $metadata,
        string $body = '',
        ?DumpOptions $options = null,
        ?CreateOptions $creation = null,
        ?Delimiters $delimiters = null,
        string $newline = "\n",
    ): string;
}
```

### `Hypervel\Yaml\Frontmatter\Parts`

```php
<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Frontmatter;

use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Position;

readonly class Parts
{
    public function __construct(
        private string $source,
        public Delimiters $delimiters,
        public ?int $yamlStartLine,
        public ?int $yamlStartOffset,
        public ?int $yamlEndOffset,
        public int $bodyStartLine,
        public int $bodyStartOffset,
    ) {
    }

    public function hasFrontmatter(): bool; // $this->yamlStartOffset !== null

    public function rawYaml(): ?string;

    public function body(): string;

    /**
     * Parse the header mapping into native PHP values.
     *
     * @return array<array-key, mixed>
     */
    public function metadata(?ParseOptions $options = null, ?ConversionOptions $conversion = null): array;

    /**
     * Parse the header into an editable YAML Document with header-relative ranges, or null when absent.
     */
    public function parseDocument(?ParseOptions $options = null): ?Document;

    public function hostOffset(int $yamlOffset): int;

    public function hostPosition(Position $yamlPosition): Position;

    public function hostDiagnostic(Diagnostic $diagnostic): Diagnostic;

    public function replaceBody(string $body): string;

    /**
     * Replace or insert the frontmatter header while preserving the body byte-for-byte.
     *
     * @param array<array-key, mixed>|Document $metadata
     */
    public function replaceMetadata(
        array|Document $metadata,
        ?DumpOptions $options = null,
        ?CreateOptions $creation = null,
    ): string;

    public function replaceRawYaml(string $rawYaml): string;
}
```

### Usage examples

```php
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Cst\ScalarTokens;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Frontmatter\Delimiters;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Set;
use UnexpectedValueException;

// Metadata-only read (returns [] when absent; never copies the body)
$metadata = Frontmatter::parse($source);

// Full split for Markdown/docs engines (header-bounded scan; lazy body slice)
$parts = Frontmatter::split($source);
$metadata = $parts->metadata();
$body = $parts->body();
$bodyStartLine = $parts->bodyStartLine;
$bodyStartOffset = $parts->bodyStartOffset;

// Body-only edit (preserves header bytes verbatim, even if YAML is invalid)
$updated = $parts->replaceBody($newBody);

// AST metadata edit (validate first; initialize only absent or empty/comment-only headers)
$document = $parts->parseDocument();
if ($document === null) {
    $updated = $parts->replaceMetadata(['title' => 'Installation']);
} else {
    $document->throwIfInvalid();

    if ($document->value instanceof Mapping && ! $document->value instanceof Set) {
        $document->set('title', 'Installation');
        $updated = $parts->replaceMetadata($document);
    } elseif ($document->value instanceof Scalar && $document->value->value === null && $document->value->source === '' && $document->value->tag === null && $document->value->anchor === null) {
        $updated = $parts->replaceMetadata(['title' => 'Installation']);
    } else {
        throw new UnexpectedValueException('Frontmatter metadata must be a YAML mapping.');
    }
}

// Byte-exact single-scalar CST edit spliced back into the host file
$tokens = iterator_to_array((new Parser)->parse($parts->rawYaml() ?? ''));
// ... mutate target scalar via ScalarTokens::replace(...) ...
$reconstructed = implode('', array_map(static fn ($token): string => $token->toSource(), $tokens));
$updated = $parts->replaceRawYaml($reconstructed);

// Custom delimiters and fast body stripping
$bodyOnly = Frontmatter::strip($source, new Delimiters('---', '...'));
$written = Frontmatter::dump(['title' => 'Intro'], "# Hello\n");
```

## Downstream consumer integration notes

- **`sonicstack/hypervel-markdown` (primary immediate consumer):** after `hypervel/yaml` frontmatter lands in `components-markdown`, update the Markdown package plan to remove `FrontmatterParser`, `FrontmatterResult`, and `FrontmatterException` and call `Frontmatter::split($source)` directly (reading `$parts->metadata()`, `$parts->body()`, `$parts->bodyStartLine`, `$parts->bodyStartOffset`, and letting `Hypervel\Yaml\Exceptions\ParseException` / `ConversionException` propagate naturally).
- **Existing Hypervel framework consumers (`src/ai` and `src/mcp`):** both currently parse `SKILL.md` frontmatter with custom regexes and `symfony/yaml`, and `src/mcp/src/Server/Skills/InlineSkill.php` hand-assembles `---\n...\n---\n`. Evaluate adoption separately with full upstream-parity checks:
  - `src/ai/src/Skills/Skill.php` is ported from `laravel/ai` and `tests/Ai/Feature/Tools/LoadSkillTest.php` asserts `Symfony\Component\Yaml\Exception\ParseException` containing the file path; changing its public exception class requires explicit owner approval under `AGENTS.md`.
  - `src/mcp/src/Server/Skill.php` wraps YAML errors into `InvalidArgumentException` and expects `!php/object` rejection (already enforced by `ConversionContext::ensureConvertible()`). Note for the separate migration review that `Skill::parse()` currently passes `Yaml::PARSE_DATETIME` to Symfony YAML and `Skill::normalize()` reformats `DateTimeInterface` values to `Y-m-d` or `DateTimeInterface::ATOM` — so a datetime spelled with a space and offset (such as `2024-01-01 10:30:00+02:00`) is normalized to `2024-01-01T10:30:00+02:00` today, whereas `hypervel/yaml`'s YAML 1.2 core schema preserves the original string verbatim.

## Implementation steps

### Step 1: Implement `Delimiters`, `Parts`, and `Frontmatter`

- Create `src/yaml/src/Frontmatter/Delimiters.php` with strict validation (non-empty, valid UTF-8, no `\r`/`\n`, no leading/trailing spaces/tabs, opening delimiter cannot start with UTF-8 BOM; `?string $close = null` defaulting to `$open`).
- Create `src/yaml/src/Frontmatter/Parts.php` with:
  - Minimal 7-property `readonly` layout (`$source`, `$delimiters`, `$yamlStartLine`, `$yamlStartOffset`, `$yamlEndOffset`, `$bodyStartLine`, `$bodyStartOffset`), deriving `hasFrontmatter()` from `$yamlStartOffset !== null` and deriving BOM, closer line-break presence, and existing-header newline style on demand inside write methods (defaulting to LF when inserting a new header on headerless input so writes never scan the body).
  - Lazy `rawYaml()` and `body()` slicing directly from `$this->source`.
  - `parseDocument()` (checking only the four UTF-16/UTF-32 BOM signatures before calling `Yaml::parseDocument()` and attaching the whole-header range `[$yamlStartOffset, $yamlEndOffset]` and opening `Position($yamlStartLine, 1, 1)` on both UTF-16/32 BOM and caught `Input::normalize()` `INVALID_ENCODING` errors without a second scan or excerpt from malformed bytes, returning `null` when absent).
  - `metadata()` (fast paths for absent/empty headers, `$document->throwIfInvalid()` before root classification, `ConversionOptions::$associative` validation, root plain `Mapping` excluding `Set` / empty-or-comment-only null `Scalar` enforcement, host-translated `ParseException` and `ConversionException` ranges).
  - `hostOffset()`, `hostPosition()`, and `hostDiagnostic()` (header-only `LineCounter` fallback when `$diagnostic->position === null`, throwing `LogicException` when no frontmatter exists).
  - `replaceBody()`, `replaceMetadata()`, and `replaceRawYaml()` with BOM, delimiter, EOF-closer, CR/LF boundary protection, header CRLF/CR/LF preservation (LF default on headerless insert), and closer-line collision rejection.
- Create `src/yaml/src/Frontmatter.php` with:
  - Header-bounded byte scanner (`split()`, `has()`, `strip()`, `parse()`) avoiding regexes, body line arrays, and body copies on metadata-only calls.
  - `dump()` supporting `array|Document`, running root `CreateOptions::$replacer` and `$tag` checks before choosing the empty-metadata path, unified directive/marker check (`$options?->directives === true || $directives->version !== Version::Yaml12 || $directives->documentEnd === true || ($options?->directives !== false && ($directives->toYaml([]) !== '' || $directives->documentStart === true))`) for empty arrays and empty/comment-only `Document`s (emitting empty `---\n---\n` or `StringFormatter::comment()` when no directives/markers apply, or serializing an empty `Mapping` carrying any comments through `Stringifier` when directives/markers are required), guaranteed plain `Mapping` root construction for non-empty arrays (including sequential integer-keyed mappings like `[0 => 'first', 1 => 'second']`), rejecting `Set` roots, independent redundant `documentStart`/`documentEnd` suppression where safe, CR/LF framing boundary protection, significant trailing newline preservation (`|+`), closer-line collision guard, and `$newline` validation (`\n`, `\r\n`, `\r`).

### Step 2: Unit, standalone, and coroutine-safety tests

Run each test file immediately after creating or updating it (`./vendor/bin/phpunit --no-progress <path>`).

- Create `tests/Yaml/Frontmatter/DelimitersTest.php` and run it.
- Create `tests/Yaml/Frontmatter/FrontmatterParseTest.php` and run it.
- Create `tests/Yaml/Frontmatter/FrontmatterWriteTest.php` and run it.
- Create `tests/Yaml/Frontmatter/FrontmatterDiagnosticTest.php` and run it.
- Extend `tests/Yaml/CoroutineSafetyTest.php` with concurrent `parallel()` frontmatter coverage (shared `Delimiters`, `ParseOptions`, yielding custom tag across `split()`, `metadata()`, `parseDocument()`, `replaceBody()`, `replaceMetadata()`, `dump()`) and run it.
- Extend `tests/Yaml/Fixtures/Standalone/run.php` and `tests/Yaml/StandaloneTest.php` to verify `Frontmatter` works standalone under `php -n` with only `ext-mbstring` and run it.

### Step 3: Documentation and verification

- Add a concise, Laravel-docs-style `## Frontmatter` section to `src/docs/yaml.md` covering `split()`, `parse()`, `strip()`, `has()`, `dump()`, `Delimiters`, mapping-only metadata vs `parseDocument()`, host-file diagnostic translation, and the three write guarantees (`replaceBody()`, `replaceMetadata()`, `replaceRawYaml()` + CST token example).
- Note in `src/yaml/UPSTREAM.md` that `Frontmatter.php` and `Frontmatter/` are Hypervel-native additions outside the `eemeli/yaml` port.
- Run verification sequentially from `components-markdown`:
  1. `composer analyse`
  2. `composer lint:fix`
  3. `composer test:parallel -- --processes=4 tests/Yaml`

### Step 4: Frontmatter benchmarks

- Extend `tests/Benchmarks/Yaml/run.php` (reusing its existing warmup, `gc_collect_cycles()`, `memory_reset_peak_usage()`, `hrtime(true)`, and JSON reporting loop) with frontmatter workloads and document reproduction commands in `tests/Benchmarks/Yaml/README.md`.
- Cover workloads: absent header on large body (fast byte-0 reject), short header on small and multi-megabyte body (`split()`, `metadata()`, `strip()`, `has()`, `replaceBody()`), malformed header (error translation cost without scanning body), unclosed opener (worst-case scan to EOF), and `dump()` / `replaceMetadata()`.
- Run measurements only after fresh owner confirmation that the machine is idle, inspect hot paths and memory retention (`peakDelta` / `retainedDelta` — verifying zero body copy on metadata-only calls), and optimize if profiling reveals avoidable overhead.

## Testing plan

All tests extend `Hypervel\Tests\TestCase`.

| Test file | Coverage |
|---|---|
| `tests/Yaml/Frontmatter/DelimitersTest.php` | Default `---`/`---`, single-arg symmetric `new Delimiters('~~~')`, asymmetric `new Delimiters('---', '...')` and `new Delimiters('/*---', '---*/')`, rejecting empty delimiters, invalid UTF-8 delimiters, opening delimiters starting with UTF-8 BOM (`\xEF\xBB\xBF`), embedded `\r`/`\n`, and leading/trailing spaces or tabs |
| `tests/Yaml/Frontmatter/FrontmatterParseTest.php` | Standard `---` header with LF, CRLF, lone CR, and closer at EOF; optional UTF-8 BOM preserving exact `yamlStartOffset`/`yamlEndOffset`/`bodyStartOffset` and `yamlStartLine`/`bodyStartLine`; trailing spaces/tabs on open and close delimiter lines; indented `  ---` inside YAML block scalars, `----`, and `--- extra` staying YAML content; unclosed opener leaving entire source intact (`hasFrontmatter() === false`, `body() === $source`, `bodyStartLine === 1`, `bodyStartOffset === 0`); bare `"---"` at EOF without newline; mid-document `---` thematic breaks and code blocks with frontmatter examples untouched; preserving intentional blank lines immediately after closing delimiter; `has()` and `strip()` succeeding even when YAML inside the header is invalid; empty header (`---\n---`), whitespace-only header, comment-only header, and `{}` mapping returning `[]`; integer-keyed mapping `{0: first, 1: second}` returning `[0 => 'first', 1 => 'second']`; YAML syntax errors taking precedence over root classification (including `%YAML 1.2\n` raising `MISSING_CHAR` and unresolved root alias raising `BAD_ALIAS`); rejecting `[]` sequence, `!!set` (`Nodes\Set`), explicit `null`, `~`, `!!null`, anchored null `&a`, and scalar strings/numbers with `ParseException` (`code === 'NON_MAPPING_ROOT'`); `parseDocument()` returning `null` when absent and header-relative `Document` when present (allowing `Set`, unrestricted values, `ConversionOptions(associative: false)`, and root revivers via `toNative()`); rejecting `ConversionOptions(associative: false)` on `parse()`/`metadata()` with `InvalidArgumentException` and non-array root reviver with `ConversionException`; unknown tags (`!php/object`) throwing `ConversionException` and depth limits throwing `DepthLimitException`; custom `Delimiters` (`~~~`, `---`/`...`, `/*---`/`---*/`) |
| `tests/Yaml/Frontmatter/FrontmatterWriteTest.php` | `dump()` with associative arrays, sequential integer-keyed arrays (`[0 => 'first', 1 => 'second']` writing a YAML mapping and round-tripping), empty array `[]` applying `CreateOptions::$replacer` / `$tag` first (including a replacer turning `[]` into `['title' => 'Intro']` with `DumpOptions(directives: true)`), emitting empty `---\n---\n` block by default and routing through `Stringifier` when `DumpOptions(directives: true)` or `CreateOptions(version: Version::Yaml11)` is passed (failing with `DumpException` under `---` closer and succeeding under `~~~` / `...` closer), `Document` with plain `Mapping` root, comment-only `Document` emitting exact default comment output `"---\n# intro\n---\nBody"` without `!!null null` and serializing an empty `Mapping` carrying comments through `Stringifier` when directives/version/surviving markers apply (including `Yaml::parseDocument("---\n# intro\n...\n")` with `DumpOptions(directives: false)` retaining the inner `...` under `~~~` fences and throwing `DumpException` under `...` closers), rejecting invalid `Document` (`ParseException`), rejecting `Sequence` / `Set` / explicit `null` / scalar / `Alias` `Document` (`DumpException`), rejecting non-array `CreateOptions::$replacer` or non-mapping `CreateOptions::$tag` root (`DumpException`), independent suppression of redundant `documentStart` (under `---` closer) and `documentEnd` (under `...` closer, including `"key: value\n...\n"` and `"key: value\n... # tail\n"` retaining `# tail`), rejecting output containing a column-0 closer line (`%YAML 1.1` or explicit `DumpOptions(directives: true)` under `---` closer -> `DumpException`, succeeding under `~~~` or `...` closer), preserving significant trailing newlines in `|+` block scalars across round-trip, CR/LF boundary protection (`dump(..., "\nHello", newline: "\r")` splitting back to exact `"\nHello"`), custom `$newline` (`\n`, `\r\n`, `\r`) and rejecting invalid `$newline`; `replaceBody()` preserving malformed header bytes verbatim (BOM, trailing spaces, comments, CRLF), inserting header newline when original closer sat at EOF and new body is non-empty, completing lone CR closer to CRLF before leading LF `$body` so splitting recovers exact `$body`, and returning `$body` when no frontmatter exists; `replaceMetadata()` preserving body byte-for-byte, preserving existing header BOM/delimiters/CRLF, defaulting to LF when inserting a new header on headerless input (including moving leading BOM to byte 0 without scanning the body), preserving `Document` comments and quote styles; `replaceRawYaml()` preserving supplied CST `ScalarTokens::replace()` output and surrounding BOM/delimiters/CRLF/body byte-for-byte, completing lone CR opener to CRLF before leading LF `$rawYaml` so splitting recovers exact `$rawYaml`, inserting trailing newline only when missing, adding an LF header to a headerless file, and rejecting raw YAML containing a column-0 closer line (`DumpException`) |
| `tests/Yaml/Frontmatter/FrontmatterDiagnosticTest.php` | Host-file line/column/UTF-16-column/byte-range/excerpt translation on syntax errors (including `%YAML 1.2\n` `MISSING_CHAR` and `BAD_ALIAS`), duplicate keys (YAML line 2 -> host line 3, including multibyte/emoji UTF-16 columns and BOM byte offsets), multiple YAML documents inside header (`MULTIPLE_DOCS`), `NON_MAPPING_ROOT` pointing at the offending root node in host coordinates, both ordinary malformed UTF-8 (`"x: \xFF\n"`) and raw `\xFE\xFF` / UTF-16 / UTF-32 BOM bytes inside header throwing `INVALID_ENCODING` with whole-header host range `[$yamlStartOffset, $yamlEndOffset]`, opening `Position($yamlStartLine, 1, 1)`, and empty excerpt without UTF-16 transcoding, `ConversionException::$range` shifted to host byte offsets, `Parts::parseDocument()` keeping `Document` ranges header-relative while `hostOffset()`/`hostPosition()`/`hostDiagnostic()` translate cleanly (including diagnostics without pre-attached positions), out-of-bounds `hostOffset()` throwing `InvalidArgumentException`, and calling translation methods without frontmatter throwing `LogicException` |
| `tests/Yaml/CoroutineSafetyTest.php` | Concurrent `parallel()` coroutines sharing `Delimiters` and `ParseOptions` with yielding custom tag across `split()`, `metadata()`, `parseDocument()`, `replaceBody()`, `replaceMetadata()`, and `dump()`, proving zero cross-coroutine leakage |
| `tests/Yaml/StandaloneTest.php` | `Frontmatter::split()`, `parse()`, `replaceBody()`, `replaceMetadata()`, `replaceRawYaml()`, and `dump()` running under `php -n` with only `ext-mbstring` and zero framework autoloader |
