<?php

declare(strict_types=1);
use Hypervel\Support\Facades\Exceptions;

Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'reported');
Exceptions::assertNotReported(fn (LogicException $e): bool => $e->getMessage() === 'ignored');
