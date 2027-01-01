<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Builder;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Session\SessionManager;
use RuntimeException;
use Throwable;

use function is_dir;
use function is_writable;
use function sprintf;

#[DiagnosticMetadata(group: 'session', name: 'Session connects')]
final class SessionDriverIsReachable extends Diagnostic
{
    public function __construct(
        private readonly Repository $config,
        private readonly Configured $configured,
        private readonly RedisConnections $redisConnections,
        private readonly DatabaseManager $database,
        private readonly SessionManager $sessions,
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
            'not-configured' => 'The application does not have a default session driver configured.',
            'unreachable' => Message::make(
                summary: 'The application cannot reach the default session driver [{driver}].',
                remediation: 'Check SESSION_DRIVER and the backing session store configuration.',
            )->link(Link::docs('session', 'configuration')),
            'reachable' => 'The application can reach the default session driver.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $driver = $this->configured->string('session.driver');

        if ($driver === null) {
            return $this->skip('not-configured');
        }

        try {
            $this->probe($driver);
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            return $this->fail('unreachable', ['driver' => $driver])
                ->withDetails($e->getMessage());
        }

        return $this->pass('reachable');
    }

    /**
     * Probe the session driver.
     */
    private function probe(string $driver): void
    {
        match ($driver) {
            'array', 'cookie' => null,
            'file', 'native' => $this->probeFileSessions(),
            'database' => $this->probeDatabaseSessions(),
            'redis' => $this->redisConnections->ensureReachable($this->redisConnections->name('session.connection')),
            default => $this->probeSessionManager(),
        };
    }

    /**
     * Probe file-backed sessions.
     */
    private function probeFileSessions(): void
    {
        $path = $this->configured->string('session.files');

        if ($path === null) {
            throw new RuntimeException('The session file path is not configured.');
        }

        if (! is_dir($path) || ! is_writable($path)) {
            throw new RuntimeException(sprintf('The session file path [%s] is not writable.', $path));
        }
    }

    /**
     * Probe database-backed sessions.
     */
    private function probeDatabaseSessions(): void
    {
        $table = $this->configured->string('session.table');

        if ($table === null) {
            throw new RuntimeException('The database session table is not configured.');
        }

        if (! $this->schema()->hasTable($table)) {
            throw new RuntimeException(sprintf('The [%s] session table does not exist.', $table));
        }
    }

    /**
     * Get the schema builder for the session connection.
     */
    private function schema(): Builder
    {
        $connection = $this->config->nullableString('session.connection') ?? $this->database->getDefaultConnection();

        return $this->database->connection(ConnectionName::requireWritable($connection))->getSchemaBuilder();
    }

    /**
     * Resolve custom session drivers through Hypervel's session manager.
     */
    private function probeSessionManager(): void
    {
        $this->sessions->driver();
    }
}
