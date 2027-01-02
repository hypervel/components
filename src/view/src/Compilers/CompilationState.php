<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use LogicException;

use function hash;

/** @internal */
final class CompilationState implements NonCopyableContext
{
    public const string CONTEXT_KEY = '__view.compilation';

    /** @var array<string, string> */
    public array $rawBlocks = [];

    /** @var list<string> */
    public array $footers = [];

    public string $lastSection = '';

    public bool $firstCase = false;

    public readonly string $prefix;

    public int $forelseDepth = 0;

    private int $childIndex = 0;

    private int $onceIndex = 0;

    private readonly string $identity;

    public function __construct(
        string $source,
        public readonly ?string $path,
        public readonly ?self $enclosing = null,
    ) {
        $this->identity = $path ?? $enclosing->identity ?? hash('xxh128', $source);

        // Hooks can insert sibling compilations into the same PHP scope before the outer tags are parsed.
        $this->prefix = $enclosing === null ? '' : $enclosing->prefix . ++$enclosing->childIndex . '_';
    }

    public function nextOnceId(): string
    {
        if ($this->enclosing !== null) {
            return $this->enclosing->nextOnceId();
        }

        return hash('xxh128', $this->identity . "\0" . ++$this->onceIndex);
    }

    public static function current(): self
    {
        return self::existing() ?? throw new LogicException('Use BladeCompiler::compileString() to compile a template.');
    }

    public static function existing(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }
}
