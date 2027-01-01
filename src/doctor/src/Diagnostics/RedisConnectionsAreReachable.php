<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Details;
use Hypervel\Doctor\Support\RedisConnections;
use Throwable;

use function array_keys;

#[DiagnosticMetadata(group: 'redis', name: 'Redis connects')]
final class RedisConnectionsAreReachable extends Diagnostic
{
    public function __construct(
        private readonly RedisConnections $redisConnections,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'not-configured' => 'No active driver selects a Redis connection.',
            'unreachable' => Message::make(
                summary: 'One or more Redis settings are invalid or a selected connection is unreachable.',
                remediation: 'Check Redis host, port, credentials, and client configuration.',
            )->link(Link::docs('redis', 'configuration')),
            'reachable' => 'The application can reach every Redis connection selected by configuration or registered queue routes.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        [$connections, $failures] = $this->redisConnections->resolve();

        if ($connections === [] && $failures === []) {
            return $this->skip('not-configured');
        }

        foreach (array_keys($connections) as $name) {
            $connection = (string) $name;

            try {
                $this->redisConnections->ensureReachable($connection, includeName: false);
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                $failures[$connection] = $e->getMessage();
            }
        }

        if ($failures !== []) {
            return $this->fail('unreachable')
                ->withDetails(Details::failures($failures));
        }

        return $this->pass('reachable');
    }
}
