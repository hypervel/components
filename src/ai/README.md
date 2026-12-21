# Hypervel AI SDK

Official AI SDK for building agents, tools, embeddings, and streaming workflows in Hypervel.

- Documentation: https://hypervel.org/docs/ai-sdk
- Differences from upstream: [DIFFERENCES.md](DIFFERENCES.md)
- Upstream: https://github.com/laravel/ai

This package is published as a read-only subtree split. Submit issues and pull requests to [hypervel/components](https://github.com/hypervel/components).

## Known Issues

Bedrock streaming is affected by two AWS SDK decoder issues. A valid stream can fail with a checksum error when an event's checksum arrives in parts ([#3371](https://github.com/aws/aws-sdk-php/issues/3371)). The final event can also be lost ([#3374](https://github.com/aws/aws-sdk-php/issues/3374)): token usage then reads zero, or an AWS error sent as the last event is reported as an incomplete stream. These limitations remain until the supported AWS SDK version includes the fixes.

Like Laravel AI, nested objects in tool arguments can lose their JSON type when decoded to PHP arrays: `{"options":{}}` can become `{"options":[]}`. This can fail validation in MCP or Vercel integrations that require an object. This behavior is retained for now; upstream reports and fixes will be considered during normal syncs.
