<?php

declare(strict_types=1);

namespace Hypervel\Tools;

use InvalidArgumentException;
use PhpCsFixer\ConfigInterface;
use PhpToken;
use RuntimeException;
use Throwable;

use function array_diff;
use function array_filter;
use function array_flip;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_pop;
use function array_push;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function end;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function get_defined_functions;
use function implode;
use function is_array;
use function is_file;
use function ksort;
use function ltrim;
use function realpath;
use function rtrim;
use function sort;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

class NativeFunctionsSync
{
    public const FUNCTIONS_PATH = 'bin/native-functions/functions.php';

    public const EXCLUDED_PATH = 'bin/native-functions/excluded.php';

    /**
     * String tokens whose contents may hold PHP code.
     */
    protected const STRING_TOKENS = [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE];

    /**
     * Generate or check the native function lists.
     */
    public function run(string $root, bool $check, bool $functions, bool $runtime): int
    {
        $current = $this->readList($root, self::FUNCTIONS_PATH, required: $check || ! $functions);
        $names = $functions ? $this->normalize([...$current, ...get_defined_functions()['internal']]) : $this->normalize($current);
        $expected = [self::FUNCTIONS_PATH => $this->render($names, [], '--functions')];

        // The fixer config requires both lists, so write them before loading it.
        if ($check && ! is_file($root . '/' . self::EXCLUDED_PATH)) {
            throw new RuntimeException('Missing ' . self::EXCLUDED_PATH . '. Run composer sync:native-functions.');
        }

        if (! $check) {
            $this->write($root, self::FUNCTIONS_PATH, $expected[self::FUNCTIONS_PATH]);

            if (! is_file($root . '/' . self::EXCLUDED_PATH)) {
                $this->write($root, self::EXCLUDED_PATH, $this->render([], [], ''));
            }
        }

        [$excluded, $bypasses] = $this->scan($root, array_flip($names));
        $expected[self::EXCLUDED_PATH] = $this->render(array_keys($excluded), $excluded, '');

        $failed = false;

        if ($check && $runtime) {
            foreach (array_diff($this->normalize(get_defined_functions()['internal']), $names) as $name) {
                fwrite(STDERR, 'Missing from ' . self::FUNCTIONS_PATH . ": {$name}\n");
                $failed = true;
            }
        }

        foreach ($expected as $relative => $contents) {
            $path = $root . '/' . $relative;
            $existing = is_file($path) ? file_get_contents($path) : null;

            if ($existing === $contents) {
                continue;
            }

            if ($check) {
                fwrite(STDERR, "Out of sync: {$relative}\n");

                if ($relative === self::EXCLUDED_PATH) {
                    $this->reportExclusionDrift($root, array_keys($excluded));
                }

                $failed = true;

                continue;
            }

            $this->write($root, $relative, $contents);
        }

        // The fixer never removes an import or a leading backslash, so these need a manual fix.
        foreach ($bypasses as $bypass) {
            fwrite(STDERR, "Bypassed replacement: {$bypass}\n");
            $failed = true;
        }

        if ($check || $failed) {
            return $failed ? 1 : 0;
        }

        fwrite(STDOUT, 'Native function lists are up to date (' . count($names) . ' functions, ' . count($excluded) . " excluded).\n");

        return 0;
    }

    /**
     * Scan the fixer's scope for native names that namespaced functions also declare.
     *
     * Importing or qualifying such a name would bypass the namespaced function, so the name is
     * excluded. Test files are also scanned inside string literals, because tests pass code that
     * replaces native functions to child processes. A call in the same namespace that is already
     * imported or qualified is returned as a bypass, unless it is in a file that declares the
     * replacement, where it delegates to the native function.
     *
     * @param array<string, int> $native
     * @return array{array<string, list<string>>, list<string>}
     */
    protected function scan(string $root, array $native): array
    {
        $config = require $root . '/.php-cs-fixer.php';

        if (! $config instanceof ConfigInterface) {
            throw new RuntimeException('.php-cs-fixer.php must return a php-cs-fixer configuration.');
        }

        $base = realpath($root) . DIRECTORY_SEPARATOR;
        $declarations = [];
        $labels = [];
        $bindings = [];

        foreach ($config->getFinder() as $file) {
            $relative = str_replace('\\', '/', substr((string) $file->getRealPath(), strlen($base)));
            $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
            $declared = $this->declaredFunctions($tokens);

            if (str_starts_with($relative, 'tests/')) {
                foreach ($tokens as $token) {
                    if ($token->is(self::STRING_TOKENS) && str_contains($token->text, 'namespace')) {
                        $code = $token->is(T_CONSTANT_ENCAPSED_STRING) ? substr($token->text, 1, -1) : $token->text;
                        array_push($declared, ...$this->declaredFunctions(PhpToken::tokenize('<?php ' . $code)));
                    }
                }
            }

            foreach ($declared as $qualified) {
                $key = strtolower($qualified);

                if (isset($native[$this->shortName($key)])) {
                    $declarations[$key][$relative] = $relative;
                    $labels[$key] = $qualified;
                }
            }

            foreach ($this->globalBindings($tokens) as [$key, $line, $binding]) {
                $bindings[] = [$key, $relative, "{$relative}:{$line} {$binding}"];
            }
        }

        $excluded = [];

        foreach ($declarations as $key => $files) {
            $excluded[$this->shortName($key)] = [...($excluded[$this->shortName($key)] ?? []), ...$files];
        }

        ksort($excluded);

        $bypasses = [];

        foreach ($bindings as [$key, $relative, $binding]) {
            if (isset($declarations[$key]) && ! isset($declarations[$key][$relative])) {
                $bypasses[] = "{$binding}, so {$labels[$key]}() in " . implode(', ', $declarations[$key]) . ' never runs there.';
            }
        }

        return [array_map(static function (array $files): array {
            sort($files);

            return $files;
        }, $excluded), $bypasses];
    }

    /**
     * Return the qualified names of functions declared inside a non-global namespace.
     *
     * Methods, closures and `use function` imports are not declarations. A named function
     * declared inside a method body is, because PHP declares it in the namespace when the method
     * runs.
     *
     * @param list<PhpToken> $tokens
     * @return list<string>
     */
    protected function declaredFunctions(array $tokens): array
    {
        $tokens = $this->codeTokens($tokens);
        $names = [];
        $namespace = '';
        $depth = 0;
        $parentheses = 0;
        $classDepths = [];
        // The parenthesis depth of each class keyword whose body has not opened yet. An anonymous
        // class body opens only after its constructor arguments, which may contain closures.
        $pendingClasses = [];
        $inUse = false;

        foreach ($tokens as $index => $token) {
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if ($token->is(T_NAMESPACE) && $next !== null && $next->is([T_STRING, T_NAME_QUALIFIED, '{'])) {
                $namespace = $next->is('{') ? '' : $next->text;
            } elseif ($token->is(T_USE) && ! $previous?->is(')')) {
                $inUse = true;
            } elseif ($token->is(';')) {
                $inUse = false;
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && ! $previous?->is(T_DOUBLE_COLON)) {
                $pendingClasses[] = $parentheses;
            } elseif ($token->is('(')) {
                ++$parentheses;
            } elseif ($token->is(')')) {
                --$parentheses;
            } elseif ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;

                if ($pendingClasses !== [] && end($pendingClasses) === $parentheses) {
                    array_pop($pendingClasses);
                    $classDepths[] = $depth;
                }
            } elseif ($token->is('}')) {
                if (end($classDepths) === $depth) {
                    array_pop($classDepths);
                }

                --$depth;
            } elseif ($token->is(T_FUNCTION) && $namespace !== '' && ! $inUse && ($classDepths === [] || $depth > end($classDepths))) {
                $name = $next?->is('&') ? ($tokens[$index + 2] ?? null) : $next;

                if ($name?->is(T_STRING)) {
                    $names[] = $namespace . '\\' . $name->text;
                }
            }
        }

        return $names;
    }

    /**
     * Return the calls in a non-global namespace that are bound to a global function.
     *
     * A `use function` import of a global name and a fully qualified call both skip the namespace
     * fallback. Each binding is keyed by the lowercase namespaced function it bypasses.
     *
     * @param list<PhpToken> $tokens
     * @return list<array{string, int, string}>
     */
    protected function globalBindings(array $tokens): array
    {
        $tokens = $this->codeTokens($tokens);
        $bindings = [];
        $namespace = '';

        foreach ($tokens as $index => $token) {
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if ($token->is(T_NAMESPACE) && $next !== null && $next->is([T_STRING, T_NAME_QUALIFIED, '{'])) {
                $namespace = $next->is('{') ? '' : $next->text;
            } elseif ($namespace === '') {
                continue;
            } elseif ($token->is(T_USE) && $next?->is(T_FUNCTION)) {
                foreach ($this->importedGlobalFunctions($tokens, $index + 2) as $name) {
                    $function = ltrim($name->text, '\\');
                    $bindings[] = [strtolower($namespace . '\\' . $function), $name->line, "imports {$function}"];
                }
            } elseif ($token->is(T_NAME_FULLY_QUALIFIED) && substr_count($token->text, '\\') === 1 && $next?->is('(') && ! $previous?->is(T_NEW)) {
                $bindings[] = [strtolower($namespace . $token->text), $token->line, "calls {$token->text}"];
            }
        }

        return $bindings;
    }

    /**
     * Return the global function names a `use function` statement imports.
     *
     * A statement may list several names, and an alias after `as` is not an imported name. A
     * group import always names a namespace prefix, so it never imports a global function.
     *
     * @param list<PhpToken> $tokens
     * @return list<PhpToken>
     */
    protected function importedGlobalFunctions(array $tokens, int $start): array
    {
        $names = [];

        for ($index = $start; isset($tokens[$index]) && ! $tokens[$index]->is(';'); ++$index) {
            if ($tokens[$index]->is('{')) {
                return [];
            }

            $global = $tokens[$index]->is(T_STRING)
                || ($tokens[$index]->is(T_NAME_FULLY_QUALIFIED) && substr_count($tokens[$index]->text, '\\') === 1);

            if ($global && ! $tokens[$index - 1]->is(T_AS)) {
                $names[] = $tokens[$index];
            }
        }

        return $names;
    }

    /**
     * Return the tokens that are PHP code.
     *
     * String content and inline HTML are dropped, because `PhpToken::is()` compares text and
     * would match a `}` or `(` inside them as punctuation.
     *
     * @param list<PhpToken> $tokens
     * @return list<PhpToken>
     */
    protected function codeTokens(array $tokens): array
    {
        return array_values(array_filter(
            $tokens,
            static fn (PhpToken $token): bool => ! $token->isIgnorable() && ! $token->is([T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML]),
        ));
    }

    /**
     * Return the unqualified part of a namespaced function name.
     */
    protected function shortName(string $qualified): string
    {
        return substr($qualified, strrpos($qualified, '\\') + 1);
    }

    /**
     * Report which excluded names are missing from or stale in the committed list.
     *
     * @param list<string> $expected
     */
    protected function reportExclusionDrift(string $root, array $expected): void
    {
        $committed = is_file($root . '/' . self::EXCLUDED_PATH) ? $this->readList($root, self::EXCLUDED_PATH, required: true) : [];

        foreach (array_diff($expected, $committed) as $name) {
            fwrite(STDERR, "  Missing exclusion: {$name}\n");
        }

        foreach (array_diff($committed, $expected) as $name) {
            fwrite(STDERR, "  Stale exclusion: {$name}\n");
        }
    }

    /**
     * Read a generated list of function names.
     *
     * @return list<string>
     */
    protected function readList(string $root, string $relative, bool $required): array
    {
        $path = $root . '/' . $relative;

        if (! is_file($path)) {
            if ($required) {
                throw new RuntimeException("Missing {$relative}. Run php bin/native-functions/sync.php --functions in a supported runtime.");
            }

            return [];
        }

        $names = require $path;

        if (! is_array($names) || ! array_is_list($names) || array_filter($names, 'is_string') !== $names) {
            throw new InvalidArgumentException("{$relative} must return a list of function names.");
        }

        return $names;
    }

    /**
     * Sort and deduplicate lowercase function names.
     *
     * @param array<int, string> $names
     * @return list<string>
     */
    protected function normalize(array $names): array
    {
        $names = array_unique(array_map('strtolower', $names));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Render a list file.
     *
     * @param list<string> $names
     * @param array<string, list<string>> $sources
     */
    protected function render(array $names, array $sources, string $arguments): string
    {
        $command = trim('bin/native-functions/sync.php ' . $arguments);
        $lines = array_map(
            static fn (string $name): string => "    '{$name}'," . (isset($sources[$name]) ? ' // ' . implode(', ', $sources[$name]) : ''),
            $names,
        );

        return "<?php\n\ndeclare(strict_types=1);\n\n// Generated by {$command}. Do not edit.\n\nreturn [\n"
            . implode('', array_map(static fn (string $line): string => $line . "\n", $lines))
            . "];\n";
    }

    /**
     * Write a generated file when its contents changed.
     */
    protected function write(string $root, string $relative, string $contents): void
    {
        $path = $root . '/' . $relative;

        if (is_file($path) && file_get_contents($path) === $contents) {
            return;
        }

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException("Unable to write {$relative}.");
        }

        fwrite(STDOUT, "Updated: {$relative}\n");
    }
}

$root = dirname(__DIR__, 2);
$check = false;
$functions = false;
$runtime = false;

try {
    foreach (array_slice($GLOBALS['argv'], 1) as $argument) {
        if ($argument === '--check') {
            $check = true;
        } elseif ($argument === '--functions') {
            $functions = true;
        } elseif ($argument === '--runtime') {
            $runtime = true;
        } elseif (str_starts_with($argument, '--root=')) {
            $root = rtrim(substr($argument, strlen('--root=')), '/');
        } else {
            throw new InvalidArgumentException("Unknown argument: {$argument}");
        }
    }

    if ($check && $functions) {
        throw new InvalidArgumentException('--functions updates the function list and cannot be combined with --check.');
    }

    if ($runtime && ! $check) {
        throw new InvalidArgumentException('--runtime is only valid with --check.');
    }

    $status = (new NativeFunctionsSync)->run($root, $check, $functions, $runtime);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\nAt: " . $exception->getFile() . ':' . $exception->getLine() . "\n");
    $status = 1;
}

if ($status !== 0) {
    fwrite(STDERR, <<<'TEXT'

Read bin/native-functions/README.md before fixing this failure.
From the repository root, run composer sync:native-functions, review and commit
the generated changes, then run composer lint:fix. Do not hand-edit the lists.

TEXT);
}

exit($status);
