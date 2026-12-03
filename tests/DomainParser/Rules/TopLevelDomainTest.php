<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\DomainParser\Rules\TopLevelDomain;
use Stringable;

class TopLevelDomainTest extends DomainRuleTestCase
{
    /**
     * Assert exact top-level domains pass with direct parser injection.
     */
    public function testTopLevelDomainPasses(): void
    {
        $this->assertPasses(
            new TopLevelDomain($this->parser),
            'com',
        );
        $this->assertPasses(
            new TopLevelDomain($this->parser),
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'рф';
                }
            },
        );
    }

    /**
     * Assert non-TLD and non-string values fail with the exact message.
     */
    public function testInvalidValuesFail(): void
    {
        $rule = new TopLevelDomain($this->parser);
        $message = 'The :attribute must be a valid top-level domain.';

        $this->assertFails($rule, 'example.com', $message);
        $this->assertFails($rule, 123, $message);
    }

    /**
     * Assert zero-argument construction resolves the parser.
     */
    public function testParserResolvesFromContainer(): void
    {
        $this->bindParser();

        $this->assertPasses(new TopLevelDomain, 'com');
    }
}
