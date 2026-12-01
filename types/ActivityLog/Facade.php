<?php

declare(strict_types=1);

namespace Hypervel\Types\ActivityLog;

use Hypervel\ActivityLog\Facades\ActivityLog;
use Hypervel\ActivityLog\Support\ActivityLogger;

use function PHPStan\Testing\assertType;

assertType('Hypervel\ActivityLog\Support\ActivityLogger|Hypervel\Support\HigherOrderWhenProxy<Hypervel\ActivityLog\Support\ActivityLogger, bool>', ActivityLog::when(true));
assertType(ActivityLogger::class, ActivityLog::when(true, fn ($logger): ActivityLogger => $logger->event('created')));
assertType('42', ActivityLog::withoutLogging(fn (): int => 42));
assertType('42', ActivityLog::defaultCauser(null, fn (): int => 42));
