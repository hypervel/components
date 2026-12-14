<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Contracts;

use Closure;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

interface Transport
{
    /**
     * Register the incoming message handler.
     */
    public function onReceive(Closure $handler): void;

    /**
     * Run the transport.
     *
     * Implementations return a response or nothing, which no native return type can cover.
     *
     * @return SymfonyResponse|void
     */
    public function run();

    /**
     * Send an encoded protocol message.
     */
    public function send(string $message): void;

    /**
     * Send messages produced by a streaming callback.
     */
    public function stream(Closure $stream): void;
}
