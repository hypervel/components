<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Schema;

class ParseContext
{
    public private(set) bool $failed = false;

    /**
     * Describe one tag resolution without retaining its document or source.
     *
     * @param null|array{int, int} $range
     * @param null|Closure(Diagnostic): void $onError
     */
    public function __construct(
        public readonly Schema $schema,
        public readonly Version $version = Version::Yaml12,
        public readonly bool $atKey = false,
        public readonly ?array $range = null,
        private readonly ?Closure $onError = null,
    ) {
    }

    /**
     * Record invalid tag input at the owning token's location.
     */
    public function error(string $message, string $code = 'TAG_RESOLVE_FAILED'): void
    {
        $this->failed = true;
        $this->report(new Diagnostic($code, $message, $this->range));
    }

    /**
     * Report a recoverable tag warning without invalidating the resolved value.
     */
    public function warning(string $message, string $code = 'TAG_RESOLVE_FAILED'): void
    {
        $this->report(new Diagnostic($code, $message, $this->range, Severity::Warning));
    }

    /**
     * Deliver diagnostics without wrapping exceptions from application callbacks.
     */
    private function report(Diagnostic $diagnostic): void
    {
        if ($this->onError !== null) {
            ($this->onError)($diagnostic);
        } elseif ($diagnostic->severity === Severity::Error) {
            throw new ParseException($diagnostic);
        }
    }
}
