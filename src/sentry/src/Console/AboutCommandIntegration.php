<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Console;

use Hypervel\Sentry\Version;
use Sentry\Client;
use Sentry\State\HubInterface;

use function number_format;

class AboutCommandIntegration
{
    /**
     * Get the Sentry details for the `about` command.
     *
     * @return array<string, string>
     */
    public function __invoke(HubInterface $hub): array
    {
        $client = $hub->getClient();

        if ($client === null) {
            return [
                'Enabled' => '<fg=red;options=bold>NOT CONFIGURED</>',
                'Hypervel SDK Version' => Version::getSdkVersion(),
                'PHP SDK Version' => Client::SDK_VERSION,
            ];
        }

        $options = $client->getOptions();

        // Note: order is not important since Hypervel orders these alphabetically
        return [
            'Enabled' => $options->getDsn() ? '<fg=green;options=bold>YES</>' : '<fg=red;options=bold>MISSING DSN</>',
            'Environment' => $options->getEnvironment() ?: '<fg=yellow;options=bold>NOT SET</>',
            'Hypervel SDK Version' => Version::getSdkVersion(),
            'PHP SDK Version' => Client::SDK_VERSION,
            'Release' => $options->getRelease() ?: '<fg=yellow;options=bold>NOT SET</>',
            'Continuous Profile Lifecycle' => $options->getProfileLifecycle(),
            'Sample Rate Continuous Profiling' => $this->formatSampleRate($options->getProfileSessionSampleRate()),
            'Sample Rate Errors' => $this->formatSampleRate($options->getSampleRate()),
            'Sample Rate Performance Monitoring' => $this->formatSampleRate($options->getTracesSampleRate(), $options->getTracesSampler() !== null),
            'Sample Rate Profiling' => $this->formatSampleRate($options->getProfilesSampleRate(), $options->getProfilesSampler() !== null),
        ];
    }

    /**
     * Format a sample rate for display.
     */
    private function formatSampleRate(?float $sampleRate, bool $hasSamplerCallback = false): string
    {
        if ($hasSamplerCallback) {
            return '<fg=green;options=bold>CUSTOM SAMPLER</>';
        }

        if ($sampleRate === null) {
            return '<fg=yellow;options=bold>NOT SET</>';
        }

        return number_format($sampleRate * 100) . '%';
    }
}
