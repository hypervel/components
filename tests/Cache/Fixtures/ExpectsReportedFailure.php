<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Fixtures;

use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use JMac\Testing\Double;
use JMac\Testing\Matching\Argument;
use RuntimeException;

trait ExpectsReportedFailure
{
    private function expectReportedFailure(string $message): RuntimeException
    {
        $failure = new RuntimeException($message);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($failure));
        Container::getInstance()->instance(ExceptionHandler::class, $handler);

        return $failure;
    }
}
