<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\DomainParser\Rules\IanaSuffix;
use Stringable;

class IanaSuffixTest extends DomainRuleTestCase
{
    /**
     * Assert IANA suffixes pass with direct parser injection.
     */
    public function testIanaSuffixPasses(): void
    {
        $this->assertPasses(
            new IanaSuffix($this->parser),
            'shop.blogspot.com',
        );
        $this->assertPasses(
            new IanaSuffix($this->parser),
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'example.com';
                }
            },
        );
    }

    /**
     * Assert non-IANA and non-string values fail with the exact message.
     */
    public function testInvalidValuesFail(): void
    {
        $rule = new IanaSuffix($this->parser);
        $message = 'The :attribute must have an IANA top-level domain.';

        $this->assertFails($rule, 'example.internal', $message);
        $this->assertFails($rule, 123, $message);
    }

    /**
     * Assert zero-argument construction resolves the parser.
     */
    public function testParserResolvesFromContainer(): void
    {
        $this->bindParser();

        $this->assertPasses(new IanaSuffix, 'example.com');
    }
}
