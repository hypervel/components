<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Collectors;

use Hypervel\Filesystem\Filesystem;
use Hypervel\PHPStan\Concerns\CollectsTranslationLookups;
use Hypervel\PHPStan\Support\BladeScanner;
use Hypervel\PHPStan\Support\ViewFileHelper;
use Hypervel\PHPStan\Support\ViewParser;
use Hypervel\Support\Facades\Lang;
use Hypervel\View\Compilers\Concerns\CompilesUseStatements;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\NameContext;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor\NameResolver;
use PHPStan\DependencyInjection\AutowiredService;

use function array_push;
use function is_string;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function strtolower;
use function substr_count;
use function usort;

use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;
use const PREG_UNMATCHED_AS_NULL;

/**
 * @phpstan-import-type TranslationLookup from CollectsTranslationLookups
 */
#[AutowiredService]
class UsedTranslationViewCollector
{
    use CollectsTranslationLookups;
    use CompilesUseStatements;

    private const string LOOKUP_NAMES = 'trans|__|lang|\b(?:use|namespace)\b';

    /**
     * Component tags, whose attributes are matched as Blade matches them.
     */
    private const string COMPONENT_TAG_REGEX = <<<'REGEXP'
    /
        <\s*x[-:][\w\-:.]*
        (?<attributes>
            (?:
                \s+
                (?:
                    @(?:class|style)(?<parentheses>\((?:[^()]++|(?&parentheses))*\))
                    |
                    \{\{\s*\$attributes(?:[^}]+?)?\s*\}\}
                    |
                    :\$\w+
                    |
                    [\w\-:.@%]+(?:=(?:"[^"]*"|'[^']*'|[^'"=<>]+))?
                )
            )*
            \s*
        )
        \/?>
    /x
    REGEXP;

    /**
     * Component attributes bound with a single colon or bind:, whose values are PHP expressions.
     */
    private const string BOUND_ATTRIBUTE_REGEX = '/(?<!\S)(?:bind:|:(?!:))[\w\-:.@]+=(?:"(?<double>[^"]*)"|\'(?<single>[^\']*)\')/';

    /**
     * Echoes in Blade's compile order: raw, escaped, then regular. An @ prefix leaves an echo as text.
     *
     * @var list<non-empty-string>
     */
    private const array ECHO_REGEXES = [
        '/(@)?\{!!\s*(.+?)\s*!!\}/s',
        '/(@)?\{\{\{\s*(.+?)\s*\}\}\}/s',
        '/(@)?\{\{\s*(.+?)\s*\}\}/s',
    ];

    /**
     * Create a new collector instance.
     */
    public function __construct(
        private ViewParser $viewParser,
        private BladeScanner $bladeScanner,
        private ViewFileHelper $viewFileHelper,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * Get the translations looked up by the root views, keyed by view file.
     *
     * @return array<string, TranslationLookup[]>
     */
    public function getUsedTranslations(): array
    {
        $translations = [];

        foreach ($this->viewFileHelper->getRootViewFilePaths() as $viewFile) {
            $translations[$viewFile] = $this->processView($this->filesystem->get($viewFile));
        }

        return $translations;
    }

    /**
     * Get the translations looked up by the given view source.
     *
     * Upstream matches translation calls anywhere in a view's text, so literal text,
     * JavaScript and string literals count as lookups, while native PHP does not. This
     * reads only the code Blade runs, following Blade's own passes.
     *
     * @return list<TranslationLookup>
     */
    private function processView(string $source): array
    {
        $fragments = [];
        $mayHaveImports = preg_match('/\b(?:use|namespace)\b/i', $source) === 1;

        [$verbatimBlocks, $phpBlocks] = $this->bladeScanner->setAside($source);

        // Blade restores a verbatim block as written: its Blade syntax stays text, while its
        // PHP tags still run.
        foreach ($verbatimBlocks as [$code, $offset]) {
            $fragments[] = [$offset, $code, 1 + substr_count($source, "\n", 0, $offset)];
        }

        foreach ($phpBlocks as [$code, $offset]) {
            $fragments[] = [$offset, "<?php {$code} ?>", 1 + substr_count($source, "\n", 0, $offset)];
        }

        preg_match_all(self::COMPONENT_TAG_REGEX, $source, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($tags as $tag) {
            preg_match_all(self::BOUND_ATTRIBUTE_REGEX, $tag['attributes'][0], $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

            foreach ($attributes as $attribute) {
                [$value, $offset] = $attribute['double'][0] === null ? $attribute['single'] : $attribute['double'];

                $offset += $tag['attributes'][1];
                $fragments[] = [$offset, "<?php {$value};", 1 + substr_count($source, "\n", 0, $offset)];
            }
        }

        foreach ($this->bladeScanner->text($source) as [$html, $line, $start]) {
            foreach ($this->textFragments($html) as [$code, $offset]) {
                $fragments[] = [$start + $offset, $code, $line + substr_count($html, "\n", 0, $offset)];
            }
        }

        // Native PHP is read only when the view parses as PHP before Blade compiles it.
        foreach ($this->parseStatements($source) as $statement) {
            if (! $statement instanceof Stmt\InlineHTML) {
                $fragments[] = [$statement->getStartFilePos(), $statement, 1];
            }
        }

        if ($mayHaveImports) {
            usort($fragments, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        }

        $translations = [];
        $resolver = null;
        $pattern = '/' . self::LOOKUP_NAMES . '/i';

        foreach ($fragments as [, $fragment, $line]) {
            if (is_string($fragment) && ! preg_match($pattern, $fragment)) {
                continue;
            }

            $statements = is_string($fragment) ? $this->parseStatements($fragment) : [$fragment];

            foreach ($statements as $statement) {
                if ($statement instanceof Stmt\Namespace_ || $statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse) {
                    if ($resolver === null) {
                        $resolver = new NameResolver(new Collecting);
                        $resolver->beforeTraverse([]);
                    }

                    $resolver->enterNode($statement);
                    $pattern = $this->lookupPattern($resolver->getNameContext());
                } else {
                    array_push($translations, ...$this->lookups([$statement], $line - 1, $resolver?->getNameContext()));
                }
            }
        }

        return $translations;
    }

    /**
     * Yield namespace declarations and their statements so Blade expressions between them share PHP's import scope.
     *
     * @return iterable<Stmt>
     */
    private function parseStatements(string $code): iterable
    {
        foreach ($this->viewParser->parseCode($code) as $statement) {
            yield $statement;

            if ($statement instanceof Stmt\Namespace_) {
                yield from $statement->stmts;
            }
        }
    }

    /**
     * Include imported names in the filter for fragments that can contain a translation call.
     */
    private function lookupPattern(NameContext $context): string
    {
        $names = $context->getPossibleNames(Lang::class, Stmt\Use_::TYPE_NORMAL);

        foreach (['__', 'trans', 'trans_choice'] as $function) {
            array_push($names, ...$context->getPossibleNames($function, Stmt\Use_::TYPE_FUNCTION));
        }

        $pattern = self::LOOKUP_NAMES;
        foreach ($names as $name) {
            if (! preg_match('/' . self::LOOKUP_NAMES . '/i', $name->toString())) {
                $pattern .= '|\b' . preg_quote($name->toString(), '/') . '\b';
            }
        }

        return '/' . $pattern . '/i';
    }

    /**
     * Get the PHP that Blade compiles from the directives and echoes in the given text, with each fragment's offset.
     *
     * Directives compile before echoes, as in Blade. Each echo is blanked as it is taken,
     * keeping offsets, so a later echo pattern cannot read it again.
     *
     * @return list<array{string, int}>
     */
    private function textFragments(string $html): array
    {
        $fragments = [];

        foreach ($this->bladeScanner->directives($html) as [$name, $arguments, $offset]) {
            $fragments[] = [$this->directiveCode($name, $arguments), $offset];
        }

        foreach (self::ECHO_REGEXES as $pattern) {
            foreach ($this->bladeScanner->take($pattern, $html) as $match) {
                if ($match[1][0] === null) {
                    $fragments[] = ["<?php echo {$match[2][0]};", $match[2][1]];
                }
            }
        }

        return $fragments;
    }

    /**
     * Get the PHP that runs a built-in directive's arguments.
     *
     * Built-in directives run their arguments as PHP: @lang and @choice compile to the
     * translator's get() and choice() methods, and loop headers keep their own syntax.
     */
    private function directiveCode(string $name, string $arguments): string
    {
        return match (strtolower($name)) {
            'use' => $this->compileUse($arguments),
            'lang' => "<?php \\Hypervel\\Support\\Facades\\Lang::get{$arguments};",
            'choice' => "<?php \\Hypervel\\Support\\Facades\\Lang::choice{$arguments};",
            'for' => "<?php for{$arguments} {}",
            'foreach', 'forelse' => "<?php foreach{$arguments} {}",
            default => "<?php f{$arguments};",
        };
    }

    /**
     * Get the lookups made by PHP from a view.
     *
     * Upstream unescapes each matched key and ignores the other arguments. Parsing the
     * code reads keys exactly as PHP does, skips interpolated keys, and supplies the
     * locale and fallback arguments.
     *
     * @param Stmt[] $statements
     * @param int $lineOffset the number of view lines before the code's first line
     * @return list<TranslationLookup>
     */
    private function lookups(array $statements, int $lineOffset, ?NameContext $context): array
    {
        $lookups = [];

        foreach ((new NodeFinder)->findInstanceOf($statements, CallLike::class) as $call) {
            // PHPStan turns a first-class callable into its own node, but views are parsed directly.
            if ($call->isFirstClassCallable()) {
                continue;
            }

            $name = match (true) {
                $call instanceof FuncCall && $call->name instanceof Name => $this->resolvedName($call->name, Stmt\Use_::TYPE_FUNCTION, $context),
                $call instanceof StaticCall && $call->class instanceof Name && $call->name instanceof Identifier => "{$this->resolvedName($call->class, Stmt\Use_::TYPE_NORMAL, $context)}::{$call->name->toLowerString()}",
                default => null,
            };

            $operation = match ($name) {
                '__', 'trans' => [false, false],
                'trans_choice', 'hypervel\support\facades\lang::choice' => [true, false],
                'hypervel\support\facades\lang::get',
                'hypervel\support\facades\lang::string',
                'hypervel\support\facades\lang::array' => [false, true],
                default => null,
            };

            if ($operation === null) {
                continue;
            }

            $lookup = $this->translationLookup($call, choice: $operation[0], acceptsFallback: $operation[1], scope: null);

            if ($lookup !== null) {
                $lookup['line'] = $lineOffset + $call->getStartLine();
                $lookups[] = $lookup;
            }
        }

        return $lookups;
    }

    /**
     * Resolve a fragment's name using imports declared earlier in the view.
     *
     * @param Stmt\Use_::TYPE_FUNCTION|Stmt\Use_::TYPE_NORMAL $type
     */
    private function resolvedName(Name $name, int $type, ?NameContext $context): string
    {
        $original = $name->getAttribute('originalName');

        if ($context === null || ! $original instanceof Name) {
            return $name->toLowerString();
        }

        return ($context->getResolvedName($original, $type) ?? $name)->toLowerString();
    }
}
