<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser;

use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

use function dirname;

class DomainParserConfigTest extends TestCase
{
    public function testDisablesUpdatesAndKeepsAZeroInterval(): void
    {
        $config = $this->config(['DOMAIN_PARSER_UPDATES_ENABLED' => 'off', 'DOMAIN_PARSER_RELOAD_CHECK_SECONDS' => '0']);

        $this->assertFalse($config['updates']['enabled']);
        $this->assertSame(0, $config['reload_check_seconds']);
    }

    #[TestWith(['DOMAIN_PARSER_UPDATES_ENABLED', 'sometimes', 'DOMAIN_PARSER_UPDATES_ENABLED must be a boolean.'])]
    #[TestWith(['DOMAIN_PARSER_RELOAD_CHECK_SECONDS', 'five', 'DOMAIN_PARSER_RELOAD_CHECK_SECONDS must be a non-negative integer.'])]
    #[TestWith(['DOMAIN_PARSER_RELOAD_CHECK_SECONDS', '-1', 'DOMAIN_PARSER_RELOAD_CHECK_SECONDS must be a non-negative integer.'])]
    public function testRejectsMalformedEnvironmentValues(string $variable, string $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->config([$variable => $value]);
    }

    /**
     * Load the shipped configuration with the given environment values.
     *
     * @param array<string, string> $environment
     * @return array{reload_check_seconds: int, updates: array{enabled: bool, schedule: string}}
     */
    private function config(array $environment): array
    {
        return $this->withEnvironmentValues(
            $environment,
            static fn (): array => require dirname(__DIR__, 2) . '/src/domain-parser/config/domain-parser.php',
        );
    }
}
