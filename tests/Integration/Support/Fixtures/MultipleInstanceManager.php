<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Support\Fixtures;

use Hypervel\Support\MultipleInstanceManager as BaseMultipleInstanceManager;
use InvalidArgumentException;
use SensitiveParameter;

class MultipleInstanceManager extends BaseMultipleInstanceManager
{
    protected string $defaultInstance = 'foo';

    protected function createDriver(string $driver, #[SensitiveParameter] array $config): object
    {
        return match ($driver) {
            'foo', 'bar', 'mysql_database-connection' => (object) ['config' => $config],
            default => throw new InvalidArgumentException("Unknown driver [{$driver}]."),
        };
    }

    /**
     * Get the default instance name.
     */
    public function getDefaultInstance(): string
    {
        return $this->defaultInstance;
    }

    /**
     * Set the default instance name.
     */
    public function setDefaultInstance(string $name): void
    {
        $this->defaultInstance = $name;
    }

    /**
     * Get the instance specific configuration.
     */
    public function getInstanceConfig(string $name): array
    {
        return match ($name) {
            'foo' => [
                'driver' => 'foo',
                'foo-option' => 'option-value',
            ],
            'bar' => [
                'driver' => 'bar',
                'bar-option' => 'option-value',
            ],
            'mysql_database-connection' => [
                'driver' => 'mysql_database-connection',
                'mysql_database-connection-option' => 'option-value',
            ],
            'custom' => [
                'driver' => 'custom',
            ],
            'configured' => $this->config->array('instances.configured'),
            default => [],
        };
    }
}
