<?php

declare(strict_types=1);

namespace Hypervel\Log\Processors;

use Hypervel\Log\LogState;
use Monolog\LogRecord;
use Monolog\Processor\UidProcessor as MonologUidProcessor;
use Override;
use WeakMap;

use function bin2hex;
use function ceil;
use function random_bytes;
use function substr;

class UidProcessor extends MonologUidProcessor
{
    /**
     * Create a processor with the given identifier length.
     *
     * @param int<1, 32> $length
     */
    public function __construct(
        private readonly int $length = 7
    ) {
        parent::__construct($length);
    }

    #[Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['uid'] = $this->getUid();

        return $record;
    }

    #[Override]
    public function getUid(): string
    {
        $state = LogState::current();
        $state->identifiers ??= new WeakMap;

        return $state->identifiers[$this] ??= $this->generateUid();
    }

    #[Override]
    public function reset(): void
    {
        if ($identifiers = LogState::existing()?->identifiers) {
            unset($identifiers[$this]);
        }
    }

    private function generateUid(): string
    {
        return substr(bin2hex(random_bytes((int) ceil($this->length / 2))), 0, $this->length);
    }
}
