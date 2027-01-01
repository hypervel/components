<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use Closure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Stringable;
use Hypervel\View\Compilers\CompilationState;
use RuntimeException;

use function call_user_func;
use function html_entity_decode;
use function implode;
use function is_iterable;
use function is_object;
use function preg_last_error_msg;
use function preg_match_all;
use function preg_replace_callback;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function strlen;
use function strtr;
use function substr;
use function var_export;

trait CompilesEchos
{
    /**
     * Custom rendering callbacks for stringable objects.
     *
     * @var array<string, callable>
     */
    protected array $echoHandlers = [];

    /**
     * Add a handler to be executed before echoing a given class.
     *
     * The handler persists on the singleton BladeCompiler for the worker
     * lifetime and applies to every subsequent rendered echo.
     */
    #[BootOnly(whenShared: true)]
    public function stringable(Closure|string $class, ?callable $handler = null): void
    {
        if ($class instanceof Closure) {
            [$class, $handler] = [$this->firstClosureParameterType($class), $class];
        }

        // @phpstan-ignore assign.propertyType (a class name comes with its handler)
        $this->echoHandlers[$class] = $handler;
    }

    /**
     * Compile Blade echos into valid PHP.
     */
    public function compileEchos(string $value): string
    {
        foreach ($this->getEchoMethods() as $method) {
            $value = $this->{$method}($value);
        }

        return $value;
    }

    /** @internal Build a raw string expression. Only the HTML writer escapes attribute values. */
    public function attributeExpression(string $source): string
    {
        $parts = [];
        $start = 0;

        if (str_contains($source, '{')) {
            $pattern = '/(@)?(?|{!!\s*(.+?)\s*!!}|{{{\s*(.+?)\s*}}}|{{\s*(.+?)\s*}})/s';

            if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                throw new RuntimeException(preg_last_error_msg());
            }

            foreach ($matches as [[$echo, $offset], [$escaped], [$expression]]) {
                if ($start < $offset) {
                    $parts[] = $this->attributeLiteral(substr($source, $start, $offset - $start));
                }

                $parts[] = $escaped === ''
                    ? '\Hypervel\View\ComponentAttributeBag::valueText(' . $this->wrapInEchoHandler($expression) . ')'
                    : $this->attributeLiteral(substr($echo, 1));
                $start = $offset + strlen($echo);
            }
        }

        if ($start < strlen($source) || $parts === []) {
            $parts[] = $this->attributeLiteral(substr($source, $start));
        }

        return implode('.', $parts);
    }

    private function attributeLiteral(string $text): string
    {
        // Quote the original text, including verbatim blocks passed in by an enclosing hook.
        if (str_contains($text, '@__raw_block_')) {
            for ($state = CompilationState::current(); $state !== null; $state = $state->enclosing) {
                $text = strtr($text, $state->rawBlocks);
            }
        }

        return var_export(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
    }

    /**
     * Get the echo methods in the proper order for compilation.
     *
     * @return array<string>
     */
    protected function getEchoMethods(): array
    {
        return [
            'compileRawEchos',
            'compileEscapedEchos',
            'compileRegularEchos',
        ];
    }

    /**
     * Compile the "raw" echo statements.
     */
    protected function compileRawEchos(string $value): string
    {
        $pattern = sprintf('/(@)?%s\s*(.+?)\s*%s(\r?\n)?/s', $this->rawTags[0], $this->rawTags[1]);

        $callback = function ($matches) {
            $whitespace = empty($matches[3]) ? '' : $matches[3] . $matches[3];

            return $matches[1]
                ? substr($matches[0], 1)
                : "<?php echo {$this->wrapInEchoHandler($matches[2])}; ?>{$whitespace}";
        };

        return preg_replace_callback($pattern, $callback, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Compile the "regular" echo statements.
     */
    protected function compileRegularEchos(string $value): string
    {
        $pattern = sprintf('/(@)?%s\s*(.+?)\s*%s(\r?\n)?/s', $this->contentTags[0], $this->contentTags[1]);

        $callback = function ($matches) {
            $whitespace = empty($matches[3]) ? '' : $matches[3] . $matches[3];

            $wrapped = sprintf($this->getEchoFormat(), $this->wrapInEchoHandler($matches[2]));

            return $matches[1] ? substr($matches[0], 1) : "<?php echo {$wrapped}; ?>{$whitespace}";
        };

        return preg_replace_callback($pattern, $callback, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Compile the escaped echo statements.
     */
    protected function compileEscapedEchos(string $value): string
    {
        $pattern = sprintf('/(@)?%s\s*(.+?)\s*%s(\r?\n)?/s', $this->escapedTags[0], $this->escapedTags[1]);

        $callback = function ($matches) {
            $whitespace = empty($matches[3]) ? '' : $matches[3] . $matches[3];

            return $matches[1]
                ? $matches[0]
                : "<?php echo e({$this->wrapInEchoHandler($matches[2])}); ?>{$whitespace}";
        };

        return preg_replace_callback($pattern, $callback, $value) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Add an instance of the blade echo handler to the start of the compiled string.
     */
    protected function addBladeCompilerVariable(string $result): string
    {
        return "<?php \$__bladeCompiler = app('blade.compiler'); ?>" . $result;
    }

    /**
     * Wrap the echoable value in an echo handler if applicable.
     */
    protected function wrapInEchoHandler(string $value): string
    {
        $value = (new Stringable($value))
            ->trim()
            ->when(str_ends_with($value, ';'), function ($str) {
                return $str->beforeLast(';');
            });

        return empty($this->echoHandlers) ? (string) $value : '$__bladeCompiler->applyEchoHandler(' . $value . ')';
    }

    /**
     * Apply the echo handler for the value if it exists.
     */
    public function applyEchoHandler(mixed $value): mixed
    {
        if (is_object($value) && isset($this->echoHandlers[$value::class])) {
            return call_user_func($this->echoHandlers[$value::class], $value);
        }

        if (is_iterable($value) && isset($this->echoHandlers['iterable'])) {
            return call_user_func($this->echoHandlers['iterable'], $value);
        }

        return $value;
    }
}
