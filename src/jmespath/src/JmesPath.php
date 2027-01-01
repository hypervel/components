<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;

use function array_key_first;
use function hash;
use function random_int;
use function strlen;

/**
 * Compiles expressions with the configured defaults and registered functions,
 * keeping recently used ones for the worker's lifetime within an estimated
 * memory budget. Cache operations never yield, so coroutines sharing the
 * service always see a consistent cache.
 */
final class JmesPath
{
    /**
     * The limits applied when an expression is compiled without its own.
     */
    private readonly ExpressionLimits $limits;

    /**
     * The work units a search may spend when it is given no budget.
     */
    private readonly int $workUnits;

    /**
     * The estimated bytes the cached expressions may retain.
     */
    private readonly int $capacity;

    /**
     * The functions expressions may call.
     */
    private ExpressionFunctions $functions;

    /**
     * The seed that keeps cache keys unpredictable.
     */
    private readonly int $seed;

    /**
     * The cached expressions by key, from least to most recently used.
     *
     * @var array<string, Expression>
     */
    private array $expressions = [];

    /**
     * The estimated bytes the cached expressions retain.
     */
    private int $weight = 0;

    /**
     * Create a JMESPath service.
     */
    public function __construct(Repository $config)
    {
        $this->limits = new ExpressionLimits(
            $config->integer('jmespath.limits.bytes'),
            $config->integer('jmespath.limits.nodes'),
            $config->integer('jmespath.limits.depth'),
        );
        $this->workUnits = $config->integer('jmespath.work_units');
        $this->capacity = $config->integer('jmespath.cache.bytes');

        if ($this->workUnits < 1) {
            throw new InvalidArgumentException('The jmespath.work_units setting must be at least 1.');
        }

        if ($this->capacity < 0) {
            throw new InvalidArgumentException('The jmespath.cache.bytes setting must be 0 or greater.');
        }

        $this->functions = new ExpressionFunctions;
        $this->seed = random_int(1, PHP_INT_MAX);
    }

    /**
     * Compile an expression with the registered functions, reusing a cached compilation.
     *
     * @param null|ExpressionLimits $limits The limits to apply, or null for the configured limits
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     *
     * @throws InvalidExpressionException
     */
    public function compile(string $source, ?ExpressionLimits $limits = null, bool $associative = false): Expression
    {
        $limits ??= $this->limits;

        // Compiling rejects an oversized source before scanning it, so the cache
        // must not hash it first.
        if (strlen($source) > $limits->bytes) {
            return Expression::compile($source, $limits, $associative, $this->functions, $this->workUnits);
        }

        $key = $this->key(
            "compile:{$limits->bytes}:{$limits->nodes}:{$limits->depth}:" . (int) $associative,
            $source,
        );

        return $this->cached($key)
            ?? $this->remember($key, Expression::compile($source, $limits, $associative, $this->functions, $this->workUnits));
    }

    /**
     * Restore an expression from an AST that compile() produced with the same mode, reusing a cached restore.
     *
     * The AST is trusted and not checked again; untrusted expressions go through compile().
     *
     * @param array<string, mixed> $ast
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     */
    public function restore(string $source, array $ast, bool $associative = false): Expression
    {
        $key = $this->key('restore:' . (int) $associative, $source);
        $expression = $this->cached($key);

        // Execution follows the AST rather than the source, so a cached restore
        // serves only the same tree, and a different one replaces it.
        if ($expression?->hasAst($ast)) {
            return $expression;
        }

        return $this->remember($key, Expression::fromAst($source, $ast, $associative, $this->functions, $this->workUnits));
    }

    /**
     * Search JSON data with an expression compiled with the configured limits.
     *
     * @param null|int $workUnits The work budget, or null for the configured budget
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     *
     * @throws InvalidExpressionException
     * @throws EvaluationException
     */
    public function search(string $expression, mixed $data, ?int $workUnits = null, bool $associative = false): mixed
    {
        return $this->compile($expression, associative: $associative)->search($data, $workUnits);
    }

    /**
     * Return the problems that prevent an expression from compiling, or an empty list.
     *
     * @param null|ExpressionLimits $limits The limits to apply, or null for the configured limits
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     * @return list<string>
     */
    public function validate(string $source, ?ExpressionLimits $limits = null, bool $associative = false): array
    {
        try {
            $this->compile($source, $limits, $associative);
        } catch (InvalidExpressionException $exception) {
            return $exception->messages();
        }

        return [];
    }

    /**
     * Return the functions expressions may call.
     */
    public function functions(): ExpressionFunctions
    {
        return $this->functions;
    }

    /**
     * Register a function for the expressions compiled and restored from now on.
     *
     * On the shared service, registering a function changes what concurrent
     * requests compile with and clears their cached expressions.
     *
     * @param list<string> $arguments The type of each argument, such as "string", "array[number]" or "object..."
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $name, array $arguments, Closure $callback): void
    {
        $this->functions = $this->functions->with(new ExpressionFunction($name, $arguments, $callback));
        $this->expressions = [];
        $this->weight = 0;
    }

    /**
     * Return a cached expression, marking it as the most recently used.
     */
    private function cached(string $key): ?Expression
    {
        if (! isset($this->expressions[$key])) {
            return null;
        }

        $expression = $this->expressions[$key];
        unset($this->expressions[$key]);

        return $this->expressions[$key] = $expression;
    }

    /**
     * Cache an expression, evicting the least recently used ones until it fits.
     *
     * An expression larger than the whole cache is returned without being cached.
     */
    private function remember(string $key, Expression $expression): Expression
    {
        if (isset($this->expressions[$key])) {
            $this->weight -= $this->expressions[$key]->weight();
            unset($this->expressions[$key]);
        }

        $weight = $expression->weight();

        if ($weight > $this->capacity) {
            return $expression;
        }

        while ($this->weight + $weight > $this->capacity) {
            $oldest = array_key_first($this->expressions);
            // @phpstan-ignore offsetAccess.invalidOffset (the cache holds an expression while it is over capacity)
            $this->weight -= $this->expressions[$oldest]->weight();
            // @phpstan-ignore offsetAccess.invalidOffset (the cache holds an expression while it is over capacity)
            unset($this->expressions[$oldest]);
        }

        $this->weight += $weight;

        return $this->expressions[$key] = $expression;
    }

    /**
     * Return the cache key for an expression's source.
     *
     * Sources are user input, so a seeded hash keeps the cache's array keys
     * from being chosen to collide.
     */
    private function key(string $prefix, string $source): string
    {
        return hash('xxh128', "{$prefix}:{$source}", false, ['seed' => $this->seed]);
    }
}
