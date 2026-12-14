<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Rules;

use Hypervel\Container\Container;
use Hypervel\DomainParser\DomainParser;
use Hypervel\DomainParser\Rules\DomainRule;
use Hypervel\Tests\TestCase;
use Pdp\Rules;
use Pdp\TopLevelDomains;

use function dirname;

abstract class DomainRuleTestCase extends TestCase
{
    protected DomainParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new DomainParser(
            Rules::fromString($this->fixture('public_suffix_list.dat')),
            TopLevelDomains::fromString(
                $this->fixture('tlds-alpha-by-domain.txt'),
            ),
        );
    }

    /**
     * Assert a value passes a domain rule.
     */
    protected function assertPasses(
        DomainRule $rule,
        mixed $value,
    ): void {
        $failed = false;

        $rule->validate(
            'domain',
            $value,
            function () use (&$failed): void {
                $failed = true;
            },
        );

        $this->assertFalse($failed);
    }

    /**
     * Assert a value fails a domain rule with an exact message.
     */
    protected function assertFails(
        DomainRule $rule,
        mixed $value,
        string $message,
    ): void {
        $actual = null;

        $rule->validate(
            'domain',
            $value,
            function (string $message) use (&$actual): void {
                $actual = $message;
            },
        );

        $this->assertSame($message, $actual);
    }

    /**
     * Bind the parser used by zero-argument rules.
     */
    protected function bindParser(): void
    {
        Container::getInstance()->instance(
            DomainParser::class,
            $this->parser,
        );
    }

    /**
     * Read a domain-resource fixture.
     */
    protected function fixture(string $filename): string
    {
        return (string) file_get_contents(
            dirname(__DIR__) . '/Fixtures/' . $filename,
        );
    }
}
