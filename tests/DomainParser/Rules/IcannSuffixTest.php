<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\DomainParser\Rules\IcannSuffix;
use Stringable;

class IcannSuffixTest extends DomainRuleTestCase
{
    /**
     * Assert ICANN suffixes pass with direct parser injection.
     */
    public function testIcannSuffixPasses(): void
    {
        $this->assertPasses(
            new IcannSuffix($this->parser),
            'example.co.uk',
        );
        $this->assertPasses(
            new IcannSuffix($this->parser),
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'example.com';
                }
            },
        );
    }

    /**
     * Assert non-ICANN and non-string values fail with the exact message.
     */
    public function testInvalidValuesFail(): void
    {
        $rule = new IcannSuffix($this->parser);
        $message = 'The :attribute must have an ICANN public suffix.';

        $this->assertFails($rule, 'example.internal', $message);
        $this->assertFails($rule, 123, $message);
    }

    /**
     * Assert zero-argument construction resolves the parser.
     */
    public function testParserResolvesFromContainer(): void
    {
        $this->bindParser();

        $this->assertPasses(new IcannSuffix, 'example.com');
    }
}
