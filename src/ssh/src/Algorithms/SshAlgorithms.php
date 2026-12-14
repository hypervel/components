<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Algorithms;

use InvalidArgumentException;
use UnitEnum;

use function array_filter;
use function array_key_exists;
use function array_map;
use function hash;
use function Hypervel\Support\enum_value;
use function implode;
use function is_array;
use function is_string;
use function json_encode;
use function str_contains;

class SshAlgorithms
{
    protected ?string $keyExchange = null;

    protected ?string $hostKeys = null;

    protected ?string $clientToServerCiphers = null;

    protected ?string $serverToClientCiphers = null;

    protected ?string $clientToServerMacs = null;

    protected ?string $serverToClientMacs = null;

    protected ?string $clientToServerCompression = null;

    protected ?string $serverToClientCompression = null;

    /**
     * Create an algorithm policy from config.
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): ?static
    {
        if ($config === []) {
            return null;
        }

        $algorithms = new static;

        if (array_key_exists('kex', $config)) {
            $algorithms->rawKeyExchange($algorithms->configList($config['kex'], 'kex'));
        }

        if (array_key_exists('hostkey', $config)) {
            $algorithms->rawHostKeys($algorithms->configList($config['hostkey'], 'hostkey'));
        }

        if (array_key_exists('ciphers', $config)) {
            $algorithms->rawCiphers($algorithms->configList($config['ciphers'], 'ciphers'));
        }

        if (array_key_exists('macs', $config)) {
            $algorithms->rawMacs($algorithms->configList($config['macs'], 'macs'));
        }

        if (array_key_exists('compression', $config)) {
            $algorithms->rawCompression($algorithms->configList($config['compression'], 'compression'));
        }

        $algorithms->applyDirectionalConfig($config, 'client_to_server');
        $algorithms->applyDirectionalConfig($config, 'server_to_client');

        return $algorithms;
    }

    /**
     * Set key-exchange algorithms.
     */
    public function keyExchange(KeyExchange|string ...$algorithms): static
    {
        $this->keyExchange = $this->tokens($algorithms);

        return $this;
    }

    /**
     * Set host-key algorithms.
     */
    public function hostKeys(HostKeyType|string ...$algorithms): static
    {
        $this->hostKeys = $this->tokens($algorithms);

        return $this;
    }

    /**
     * Set ciphers in both directions.
     */
    public function ciphers(Cipher|string ...$ciphers): static
    {
        $this->clientToServerCiphers = $this->tokens($ciphers);
        $this->serverToClientCiphers = $this->clientToServerCiphers;

        return $this;
    }

    /**
     * Set MACs in both directions.
     */
    public function macs(Mac|string ...$macs): static
    {
        $this->clientToServerMacs = $this->tokens($macs);
        $this->serverToClientMacs = $this->clientToServerMacs;

        return $this;
    }

    /**
     * Set compression algorithms in both directions.
     */
    public function compression(Compression|string ...$compression): static
    {
        $this->clientToServerCompression = $this->tokens($compression);
        $this->serverToClientCompression = $this->clientToServerCompression;

        return $this;
    }

    /**
     * Set client-to-server directional algorithms.
     *
     * @param null|array<int, Cipher|string> $ciphers
     * @param null|array<int, Mac|string> $macs
     * @param null|array<int, Compression|string> $compression
     */
    public function clientToServer(?array $ciphers = null, ?array $macs = null, ?array $compression = null): static
    {
        if ($ciphers !== null) {
            $this->clientToServerCiphers = $this->tokens($ciphers);
        }

        if ($macs !== null) {
            $this->clientToServerMacs = $this->tokens($macs);
        }

        if ($compression !== null) {
            $this->clientToServerCompression = $this->tokens($compression);
        }

        return $this;
    }

    /**
     * Set server-to-client directional algorithms.
     *
     * @param null|array<int, Cipher|string> $ciphers
     * @param null|array<int, Mac|string> $macs
     * @param null|array<int, Compression|string> $compression
     */
    public function serverToClient(?array $ciphers = null, ?array $macs = null, ?array $compression = null): static
    {
        if ($ciphers !== null) {
            $this->serverToClientCiphers = $this->tokens($ciphers);
        }

        if ($macs !== null) {
            $this->serverToClientMacs = $this->tokens($macs);
        }

        if ($compression !== null) {
            $this->serverToClientCompression = $this->tokens($compression);
        }

        return $this;
    }

    /**
     * Set a raw key-exchange algorithm list.
     */
    public function rawKeyExchange(string $algorithms): static
    {
        $this->keyExchange = $algorithms;

        return $this;
    }

    /**
     * Set a raw host-key algorithm list.
     */
    public function rawHostKeys(string $algorithms): static
    {
        $this->hostKeys = $algorithms;

        return $this;
    }

    /**
     * Set a raw cipher algorithm list in both directions.
     */
    public function rawCiphers(string $algorithms): static
    {
        $this->clientToServerCiphers = $algorithms;
        $this->serverToClientCiphers = $algorithms;

        return $this;
    }

    /**
     * Set a raw MAC algorithm list in both directions.
     */
    public function rawMacs(string $algorithms): static
    {
        $this->clientToServerMacs = $algorithms;
        $this->serverToClientMacs = $algorithms;

        return $this;
    }

    /**
     * Set a raw compression algorithm list in both directions.
     */
    public function rawCompression(string $algorithms): static
    {
        $this->clientToServerCompression = $algorithms;
        $this->serverToClientCompression = $algorithms;

        return $this;
    }

    /**
     * Build the ext-ssh2 methods array.
     *
     * @return array<string, mixed>
     */
    public function toMethodsArray(): array
    {
        $methods = [];

        if ($this->keyExchange !== null) {
            $methods['kex'] = $this->keyExchange;
        }

        if ($this->hostKeys !== null) {
            $methods['hostkey'] = $this->hostKeys;
        }

        $clientToServer = array_filter([
            'crypt' => $this->clientToServerCiphers,
            'mac' => $this->clientToServerMacs,
            'comp' => $this->clientToServerCompression,
        ], fn (?string $value) => $value !== null);

        if ($clientToServer !== []) {
            $methods['client_to_server'] = $clientToServer;
        }

        $serverToClient = array_filter([
            'crypt' => $this->serverToClientCiphers,
            'mac' => $this->serverToClientMacs,
            'comp' => $this->serverToClientCompression,
        ], fn (?string $value) => $value !== null);

        if ($serverToClient !== []) {
            $methods['server_to_client'] = $serverToClient;
        }

        return $methods;
    }

    /**
     * Get a stable cache key for this policy.
     */
    public function cacheKey(): string
    {
        return hash('sha256', json_encode($this->toMethodsArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * Normalize algorithm tokens to an ext-ssh2 comma list.
     *
     * @param array<int, string|UnitEnum> $tokens
     */
    protected function tokens(array $tokens): string
    {
        return implode(',', array_map(fn (UnitEnum|string $token) => $this->token($token), $tokens));
    }

    /**
     * Normalize a single algorithm token.
     */
    protected function token(UnitEnum|string $token): string
    {
        $value = (string) enum_value($token);

        if (str_contains($value, ',')) {
            throw new InvalidArgumentException('SSH algorithm tokens must not contain commas. Use the raw methods to pass a pre-built algorithm list.');
        }

        return $value;
    }

    /**
     * Apply directional ext-ssh2 config values.
     *
     * @param array<string, mixed> $config
     */
    protected function applyDirectionalConfig(array $config, string $direction): void
    {
        if (! array_key_exists($direction, $config)) {
            return;
        }

        if (! is_array($config[$direction])) {
            throw new InvalidArgumentException("SSH algorithms config [{$direction}] must be an array.");
        }

        $directionConfig = $config[$direction];
        $ciphers = array_key_exists('crypt', $directionConfig)
            ? $this->configList($directionConfig['crypt'], "{$direction}.crypt")
            : null;
        $macs = array_key_exists('mac', $directionConfig)
            ? $this->configList($directionConfig['mac'], "{$direction}.mac")
            : null;
        $compression = array_key_exists('comp', $directionConfig)
            ? $this->configList($directionConfig['comp'], "{$direction}.comp")
            : null;

        if ($direction === 'client_to_server') {
            $this->clientToServerCiphers = $ciphers ?? $this->clientToServerCiphers;
            $this->clientToServerMacs = $macs ?? $this->clientToServerMacs;
            $this->clientToServerCompression = $compression ?? $this->clientToServerCompression;

            return;
        }

        $this->serverToClientCiphers = $ciphers ?? $this->serverToClientCiphers;
        $this->serverToClientMacs = $macs ?? $this->serverToClientMacs;
        $this->serverToClientCompression = $compression ?? $this->serverToClientCompression;
    }

    /**
     * Normalize a config algorithm list.
     */
    protected function configList(mixed $value, string $key): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            $tokens = [];

            foreach ($value as $token) {
                if (! is_string($token)) {
                    throw new InvalidArgumentException("SSH algorithms config [{$key}] must contain only strings.");
                }

                if (str_contains($token, ',')) {
                    throw new InvalidArgumentException("SSH algorithms config [{$key}] tokens must not contain commas.");
                }

                $tokens[] = $token;
            }

            return implode(',', $tokens);
        }

        throw new InvalidArgumentException("SSH algorithms config [{$key}] must be a string or an array of strings.");
    }
}
