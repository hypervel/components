<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Oidc\Jobs\SendBackChannelLogout;

class BackChannelLogoutDispatcher
{
    /**
     * Create the back-channel logout dispatcher.
     */
    public function __construct(protected Dispatcher $bus, protected Repository $config)
    {
    }

    /**
     * Preserve delivery data before deleting participation, without serializing credentials.
     */
    public function dispatch(ClientSession $session): void
    {
        $client = $session->client;
        $url = $client?->getAttribute('backchannel_logout_uri');

        if ($url === null) {
            return;
        }

        $job = $this->makeJob($session, $url)
            ->onConnection($this->config->nullableString('oidc.logout_connection'))
            ->onQueue($this->config->nullableString('oidc.logout_queue'))
            ->afterCommit();
        $this->bus->dispatch($job);
    }

    /**
     * Allow an integration to carry its normal trusted queue context.
     */
    protected function makeJob(ClientSession $session, string $url): SendBackChannelLogout
    {
        return new SendBackChannelLogout($session->issuer, $session->client_id, $session->subject, $session->sid, $url);
    }
}
