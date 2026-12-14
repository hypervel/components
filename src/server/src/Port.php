<?php

declare(strict_types=1);

namespace Hypervel\Server;

use Closure;
use Hypervel\Server\Exceptions\InvalidArgumentException;
use Swoole\Constant;

use function array_merge;

class Port
{
    protected string $name = 'http';

    protected int $type = ServerInterface::SERVER_HTTP;

    protected string $host = '0.0.0.0';

    protected int $port = 8000;

    protected int $sockType = SWOOLE_SOCK_TCP;

    /** @var array<string, array{string, string}|Closure> */
    protected array $callbacks = [];

    /** @var array<string, mixed> */
    protected array $settings = [];

    /**
     * Build a port instance from a configuration array.
     *
     * @param array<string, mixed> $config
     */
    public static function build(array $config): static
    {
        $config = self::filter($config);

        $port = new static;
        isset($config['name']) && $port->setName($config['name']);
        isset($config['type']) && $port->setType($config['type']);
        isset($config['host']) && $port->setHost($config['host']);
        isset($config['port']) && $port->setPort($config['port']);
        isset($config['sock_type']) && $port->setSockType($config['sock_type']);
        isset($config['callbacks']) && $port->setCallbacks($config['callbacks']);
        isset($config['settings']) && $port->setSettings($config['settings']);

        return $port;
    }

    /**
     * Get the server name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Set the server name.
     */
    public function setName(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Get the server type.
     */
    public function getType(): int
    {
        return $this->type;
    }

    /**
     * Set the server type.
     */
    public function setType(int $type): static
    {
        $this->type = $type;
        return $this;
    }

    /**
     * Get the server host.
     */
    public function getHost(): string
    {
        return $this->host;
    }

    /**
     * Set the server host.
     */
    public function setHost(string $host): static
    {
        $this->host = $host;
        return $this;
    }

    /**
     * Get the server port.
     */
    public function getPort(): int
    {
        return $this->port;
    }

    /**
     * Set the server port.
     */
    public function setPort(int $port): static
    {
        $this->port = $port;
        return $this;
    }

    /**
     * Get the socket type.
     */
    public function getSockType(): int
    {
        return $this->sockType;
    }

    /**
     * Set the socket type.
     */
    public function setSockType(int $sockType): static
    {
        $this->sockType = $sockType;
        return $this;
    }

    /**
     * Get the server callbacks.
     *
     * @return array<string, array{string, string}|Closure>
     */
    public function getCallbacks(): array
    {
        return $this->callbacks;
    }

    /**
     * Set the server callbacks.
     *
     * @param array<string, array{string, string}|Closure> $callbacks
     */
    public function setCallbacks(array $callbacks): static
    {
        $this->callbacks = $callbacks;
        return $this;
    }

    /**
     * Get the server settings.
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return $this->settings;
    }

    /**
     * Set the server settings.
     *
     * @param array<string, mixed> $settings
     */
    public function setSettings(array $settings): static
    {
        if (! empty($settings[Constant::OPTION_EVENT_OBJECT])) {
            throw new InvalidArgumentException(
                "Swoole event_object is not supported on server port '{$this->name}'; use Hypervel lifecycle events instead."
            );
        }

        $this->settings = $settings;
        return $this;
    }

    /**
     * Apply default settings for base server type.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function filter(array $config): array
    {
        if ((int) ($config['type'] ?? ServerInterface::SERVER_HTTP) === ServerInterface::SERVER_BASE) {
            $default = [
                'open_http2_protocol' => false,
                'open_http_protocol' => false,
            ];

            $config['settings'] = array_merge($default, $config['settings'] ?? []);
        }

        return $config;
    }
}
