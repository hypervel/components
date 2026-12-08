<?php

declare(strict_types=1);

namespace Hypervel\Encryption;

use Hypervel\Encryption\Commands\KeyGenerateCommand;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use SensitiveParameter;

use function array_map;
use function base64_decode;
use function class_exists;

class EncryptionServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->registerEncrypter();
        $this->registerSerializableClosureSecurityKey();

        $this->commands([
            KeyGenerateCommand::class,
        ]);
    }

    /**
     * Register the encrypter.
     */
    protected function registerEncrypter(): void
    {
        $this->app->singleton('encrypter', function ($app) {
            $config = $app->make('config');
            $appConfig = $config->array('app');

            return (new Encrypter($this->parseKey($appConfig), $config->string('app.cipher')))
                ->previousKeys(array_map(
                    fn (#[SensitiveParameter] string $key) => $this->parseKey(['key' => $key]),
                    $config->array('app.previous_keys')
                ));
        });
    }

    /**
     * Configure Serializable Closure signing for security.
     */
    protected function registerSerializableClosureSecurityKey(): void
    {
        $config = $this->app->make('config')->array('app');

        if (! class_exists(SerializableClosure::class)) {
            return;
        }

        SerializableClosure::setSecretKey(
            empty($config['key']) ? null : $this->parseKey($config)
        );
    }

    /**
     * Parse the encryption key.
     *
     * @param array<string, mixed> $config
     */
    protected function parseKey(#[SensitiveParameter] array $config): string
    {
        if (Str::startsWith($key = $this->key($config), $prefix = 'base64:')) {
            $key = base64_decode(Str::after($key, $prefix));
        }

        return $key;
    }

    /**
     * Extract the encryption key from the given configuration.
     *
     * @param array<string, mixed> $config
     *
     * @throws MissingAppKeyException
     */
    protected function key(#[SensitiveParameter] array $config): string
    {
        return tap($config['key'] ?? null, function ($key) {
            if (empty($key)) {
                throw new MissingAppKeyException;
            }
        });
    }
}
