<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\DomainParser\Rules\KnownSuffix;
use Stringable;

class KnownSuffixTest extends DomainRuleTestCase
{
    /**
     * Assert known suffixes pass with direct parser injection.
     */
    public function testKnownSuffixPasses(): void
    {
        $this->assertPasses(
            new KnownSuffix($this->parser),
            'shop.blogspot.com',
        );
        $this->assertPasses(
            new KnownSuffix($this->parser),
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'example.com';
                }
            },
        );
    }

    /**
     * Assert unknown and non-string values fail with the exact message.
     */
    public function testInvalidValuesFail(): void
    {
        $rule = new KnownSuffix($this->parser);
        $message = 'The :attribute must have a known public suffix.';

        $this->assertFails($rule, 'localhost', $message);
        $this->assertFails($rule, 123, $message);
    }

    /**
     * Assert zero-argument construction resolves the parser.
     */
    public function testParserResolvesFromContainer(): void
    {
        $this->bindParser();

        $this->assertPasses(new KnownSuffix, 'example.com');
    }
}
