<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Sentry\SentryConfig;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Support\Env;
use Hypervel\Support\EnvFile;
use Hypervel\Support\Str;
use Throwable;

use function array_keys;
use function is_string;

class PublishCommand extends Command
{
    protected ?string $signature = <<<'COMMAND'
sentry:publish
    { --dsn= : The DSN to configure }
    { --without-test : Do not send a test event }
    { --with-send-default-pii : Include information such as request headers, IP address and the authenticated user to events collected by the SDK }
    { --without-performance-monitoring : Do not enable performance monitoring }
COMMAND;

    protected string $description = 'Publish and configure the Sentry config.';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $files): int
    {
        $testArguments = [];
        $settings = [];

        $dsn = $this->option('dsn');
        if ($this->input->hasParameterOption('--dsn', true) && SentryConfig::tryParseDsn($dsn) === null) {
            $this->fail('Provide a valid DSN with --dsn.');
        }

        $path = $this->hypervel->environmentFilePath();
        try {
            $file = new EnvFile($files, $path);
        } catch (FileNotFoundException) {
            $file = null;
        }

        if ($dsn === null && ! $file?->hasValue('SENTRY_HYPERVEL_DSN')) {
            $dsn = $this->askForDsnInput();
            if ($dsn === '') {
                $this->fail('Please provide a valid DSN using the `--dsn` option or setting `SENTRY_HYPERVEL_DSN` in your `.env` file!');
            }
        }

        if ($dsn !== null) {
            $settings['SENTRY_HYPERVEL_DSN'] = $dsn;
            $testArguments['--dsn'] = $dsn;
        }

        $sendDefaultPii = $this->confirm(
            "Do you want to include information such as request headers, IP address and the authenticated user to events collected by the SDK?\n You can read more about this on https://docs.sentry.io/platforms/php/guides/laravel/data-management/data-collected/",
            $this->option('with-send-default-pii') === true
        );

        if ($sendDefaultPii) {
            $settings['SENTRY_SEND_DEFAULT_PII'] = 'true';
        } elseif ($file?->hasValue('SENTRY_SEND_DEFAULT_PII')) {
            $settings['SENTRY_SEND_DEFAULT_PII'] = 'false';
        }

        $testCommandPrompt = 'Do you want to send a test event to Sentry?';

        if ($this->confirm('Enable Performance Monitoring?', ! $this->option('without-performance-monitoring'))) {
            $testCommandPrompt = 'Do you want to send a test event & transaction to Sentry?';

            $settings['SENTRY_TRACES_SAMPLE_RATE'] = '1.0';

            $testArguments['--transaction'] = true;
        } elseif ($file?->hasValue('SENTRY_TRACES_SAMPLE_RATE')) {
            $settings['SENTRY_TRACES_SAMPLE_RATE'] = '0';
        }

        if ($this->confirm($testCommandPrompt, ! $this->option('without-test'))
            && $this->call('sentry:test', $testArguments) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->info('Publishing Sentry config...');
        if ($this->call('vendor:publish', ['--provider' => SentryServiceProvider::class]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->setEnvValues($settings, $path) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Write the given values to the `.env` file.
     *
     * @param array<string, string> $values
     */
    private function setEnvValues(array $values, string $envFilePath): bool
    {
        try {
            Env::writeVariables($values, $envFilePath, overwrite: true);
        } catch (Throwable $exception) {
            $this->error("Updating the `.env` file failed: {$exception->getMessage()}");

            return false;
        }

        foreach (array_keys($values) as $envKey) {
            $this->info("Set {$envKey} in your `.env` file.");
        }

        return true;
    }

    /**
     * Ask the user for a valid DSN.
     */
    private function askForDsnInput(): string
    {
        if ($this->option('no-interaction')) {
            return '';
        }

        while (true) {
            $this->info('');

            $this->question('Please paste the DSN here');

            $dsn = $this->ask('DSN');
            if (! is_string($dsn)) {
                return '';
            }

            $dsn = Str::chopStart($dsn, ['SENTRY_HYPERVEL_DSN=', 'SENTRY_DSN=']);

            if (SentryConfig::tryParseDsn($dsn) !== null) {
                return $dsn;
            }

            $this->error('The DSN is not valid, please make sure to paste a valid DSN!');
        }
    }
}
