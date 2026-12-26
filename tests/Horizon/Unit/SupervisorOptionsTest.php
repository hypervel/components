<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Horizon\SupervisorOptions;
use Hypervel\Tests\Horizon\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SupervisorOptionsTest extends UnitTestCase
{
    #[DataProvider('queuesResolvedFromTheConnection')]
    public function testFromArrayKeepsTheConnectionQueueWhenNoneIsGiven(?string $queue): void
    {
        $container = new Container;
        $container->instance('config', new ConfigRepository([
            'queue' => ['connections' => ['redis' => ['queue' => 'emails']]],
        ]));
        Container::setInstance($container);

        $options = SupervisorOptions::fromArray([
            'name' => 'supervisor-1',
            'connection' => 'redis',
            'queue' => $queue,
            'maxProcesses' => 3,
        ]);

        $this->assertSame('emails', $options->queue);
        $this->assertSame(3, $options->maxProcesses);
    }

    /**
     * @return array<string, array{null|string}>
     */
    public static function queuesResolvedFromTheConnection(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
        ];
    }

    public function testFromArrayKeepsAGivenQueue(): void
    {
        $options = SupervisorOptions::fromArray([
            'name' => 'supervisor-1',
            'connection' => 'redis',
            'queue' => 'high,low',
        ]);

        $this->assertSame('high,low', $options->queue);
    }
}
