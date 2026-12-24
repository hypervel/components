<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Context\CoroutineContext;
use Hypervel\Support\Number;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

class NumberNonCoroutineTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    #[RequiresPhpExtension('intl')]
    public function testFormattersAreNotKeptOutsideACoroutine(): void
    {
        $context = CoroutineContext::getContainer();

        $this->assertSame('123.456', Number::format(123456, locale: 'de'));
        $this->assertSame('$1.00', Number::currency(1, 'USD'));
        $this->assertSame($context, CoroutineContext::getContainer());
    }
}
