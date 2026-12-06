<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\DomainParser\Rules\DomainName;
use Stringable;

class DomainNameTest extends DomainRuleTestCase
{
    /**
     * Assert valid domain names pass with direct parser injection.
     */
    public function testValidDomainNamePasses(): void
    {
        $this->assertPasses(new DomainName($this->parser), 'localhost');
        $this->assertPasses(
            new DomainName($this->parser),
            '*.example.com',
        );
        $this->assertPasses(
            new DomainName($this->parser),
            '_service.example.com',
        );
        $this->assertPasses(
            new DomainName($this->parser),
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'example.com';
                }
            },
        );
    }

    /**
     * Assert invalid values fail with the exact message.
     */
    public function testInvalidValuesFail(): void
    {
        $rule = new DomainName($this->parser);
        $message = 'The :attribute must be a valid domain name.';

        $this->assertFails($rule, 'bad..label', $message);
        $this->assertFails($rule, 123, $message);
    }

    /**
     * Assert zero-argument construction resolves the parser.
     */
    public function testParserResolvesFromContainer(): void
    {
        $this->bindParser();

        $this->assertPasses(new DomainName, 'example.com');
    }
}
