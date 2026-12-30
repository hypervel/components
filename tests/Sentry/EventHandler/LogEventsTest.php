<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\EventHandler;

use Hypervel\Log\Events\MessageLogged;
use Hypervel\Tests\Sentry\TestCase;

class LogEventsTest extends TestCase
{
    public function testHypervelLogsAreRecordedWhenEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.logs' => true,
        ]);

        $this->assertTrue($this->app->make('config')->boolean('sentry.breadcrumbs.logs'));

        $this->dispatchHypervelEvent(new MessageLogged(
            $level = 'debug',
            $message = 'test message',
            ['password' => 'private-password', 'email' => 'private-email']
        ));

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertSame($level, $lastBreadcrumb->getLevel());
        $this->assertSame($message, $lastBreadcrumb->getMessage());
        $this->assertSame([], $lastBreadcrumb->getMetadata());
    }

    public function testHypervelLogsAreRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.logs' => false,
        ]);

        $this->assertFalse($this->app->make('config')->boolean('sentry.breadcrumbs.logs'));

        $this->dispatchHypervelEvent(new MessageLogged('debug', 'test message'));

        $this->assertEmpty($this->getCurrentSentryBreadcrumbs());
    }
}
