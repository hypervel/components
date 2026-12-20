# Hypervel Engine

Swoole-powered coroutine engine primitives for sockets, channels, signals, and barriers in Hypervel.

This package is published as a read-only subtree split. Submit issues and pull requests to [hypervel/components](https://github.com/hypervel/components).

## Architecture

Hypervel supports Swoole only. Its HTTP, WebSocket, and Reverb servers use the Swoole-specific request and response bridges from `hypervel/http-server`; Hyperf's interchangeable Swoole/Swow HTTP server and response-emitter portability layer is intentionally not part of Engine.
