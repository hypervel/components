<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\DomainParser\Rules\Hostname;
use Stringable;

class HostnameTest extends DomainRuleTestCase
{
    /**
     * Assert valid hostnames pass without requiring a known suffix.
     */
    public function testValidHostnamesPass(): void
    {
        $this->assertPasses(
            new Hostname($this->parser),
            'example.internal',
        );
        $this->assertPasses(
            new Hostname($this->parser),
            new class implements Stringable {
                public function __toString(): string
                {
                    return 'www.bücher.de.';
                }
            },
        );
    }

    /**
     * Assert non-hostname values fail with the exact message.
     */
    public function testInvalidValuesFail(): void
    {
        $rule = new Hostname($this->parser);
        $message = 'The :attribute must be a valid hostname.';

        $this->assertFails($rule, '*.example.com', $message);
        $this->assertFails($rule, '_service.example.com', $message);
        $this->assertFails($rule, '-bad.example.com', $message);
        $this->assertFails($rule, 'bad-.example.com', $message);
        $this->assertFails($rule, '127.1', $message);
        $this->assertFails($rule, '2130706433', $message);
        $this->assertFails($rule, '0x7f000001', $message);
        $this->assertFails($rule, '0177.0.0.1', $message);
        $this->assertFails($rule, '1.2.3.4.5', $message);
        $this->assertFails($rule, 'example.123', $message);
        $this->assertFails($rule, '0x', $message);
        $this->assertFails($rule, 'example.0x', $message);
        $this->assertFails($rule, 123, $message);
    }

    /**
     * Assert zero-argument construction resolves the parser.
     */
    public function testParserResolvesFromContainer(): void
    {
        $this->bindParser();

        $this->assertPasses(new Hostname, 'example.com');
    }
}
