<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use GuzzleHttp\Client;
use Hypervel\Support\Env;

use function bin2hex;
use function json_decode;
use function random_bytes;

trait InteractsWithMailpit
{
    protected string $mailpitDomain;

    private Client $mailpitClient;

    /**
     * Configure the SMTP mailer and give this test its own recipient domain.
     */
    protected function setUpInteractsWithMailpit(): void
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        $host = Env::get('MAILPIT_HOST');

        if ($host === null) {
            $this->markTestSkipped('Set MAILPIT_HOST to run Mailpit integration tests.');
        }

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        $smtpPort = (int) Env::get('MAILPIT_SMTP_PORT', 1025);
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        $httpPort = (int) Env::get('MAILPIT_HTTP_PORT', 8025);

        $this->app->make('config')->set([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => $host, 'port' => $smtpPort, 'timeout' => 5],
        ]);

        $this->mailpitDomain = bin2hex(random_bytes(8)) . '.hypervel.test';
        $this->mailpitClient = new Client(['base_uri' => "http://{$host}:{$httpPort}/api/v1/", 'timeout' => 5]);
    }

    /**
     * Retrieve the messages sent to this test's recipient domain.
     *
     * @return list<array<string, mixed>>
     */
    protected function mailpitMessages(): array
    {
        // Mailpit returns only the first 50 matches by default.
        $response = $this->mailpitClient->get('search', [
            'query' => ['query' => 'to:' . $this->mailpitDomain, 'limit' => PHP_INT_MAX],
        ]);
        $search = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $messages = [];

        foreach ($search['messages'] as $summary) {
            $response = $this->mailpitClient->get('message/' . $summary['ID']);
            $messages[] = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $messages;
    }

    /**
     * Delete the messages sent to this test's recipient domain.
     */
    protected function tearDownInteractsWithMailpit(): void
    {
        $this->mailpitClient->delete('search', ['query' => ['query' => 'to:' . $this->mailpitDomain]]);
    }
}
