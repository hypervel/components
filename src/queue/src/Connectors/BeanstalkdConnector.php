<?php

declare(strict_types=1);

namespace Hypervel\Queue\Connectors;

use Hypervel\Queue\BeanstalkdQueue;
use Hypervel\Queue\Queue;
use Hypervel\Support\Arr;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\Timeout;
use SensitiveParameter;

class BeanstalkdConnector implements ConnectorInterface
{
    /**
     * Establish a queue connection.
     */
    public function connect(#[SensitiveParameter] array $config): Queue
    {
        return new BeanstalkdQueue(
            $this->pheanstalk($config),
            $config['queue'],
            $config['retry_after'] ?? Pheanstalk::DEFAULT_TTR,
            $config['block_for'] ?? 0,
            Arr::get($config, 'after_commit', true)
        );
    }

    /**
     * Create a Pheanstalk instance.
     *
     * @param array<string, mixed> $config
     */
    protected function pheanstalk(#[SensitiveParameter] array $config): Pheanstalk
    {
        $timeout = $config['timeout'] ?? null;

        return Pheanstalk::create(
            $config['host'],
            $config['port'],
            $timeout === null ? null : new Timeout($timeout),
        );
    }
}
