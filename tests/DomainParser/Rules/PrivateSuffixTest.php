<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\DomainParser\Rules\PrivateSuffix;
use Stringable;

class PrivateSuffixTest extends DomainRuleTestCase
{
    /**
     * Assert private suffixes pass with direct parser injection.
     */
    public function testPrivateSuffixPasses(): void
    {
        $this->assertPasses(
            new PrivateSuffix($this->parser),
            'shop.blogspot.com',
        );
        $this->assertPasses(
            new PrivateSuffix($this->parser),
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'www.blogspot.com';
                }
            },
        );
    }

    /**
     * Assert non-private and non-string values fail with the exact message.
     */
    public function testInvalidValuesFail(): void
    {
        $rule = new PrivateSuffix($this->parser);
        $message = 'The :attribute must have a private suffix listed in the Public Suffix List.';

        $this->assertFails($rule, 'example.com', $message);
        $this->assertFails($rule, 123, $message);
    }

    /**
     * Assert zero-argument construction resolves the parser.
     */
    public function testParserResolvesFromContainer(): void
    {
        $this->bindParser();

        $this->assertPasses(new PrivateSuffix, 'shop.blogspot.com');
    }
}
