<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Mcp\Enums\ErrorCode;
use Hypervel\Mcp\Enums\MetaKey;
use Hypervel\Mcp\Enums\ProtocolVersion;
use Hypervel\Mcp\Enums\RequestHeader;
use Hypervel\Mcp\Transport\HeaderValue;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Symfony\Component\HttpFoundation\Response;

use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function trim;

class ValidateMcpHeaders
{
    /**
     * Handle an incoming request.
     *
     * @param Closure(Request): (Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $body = json_decode((string) $request->getContent(), true);

        if (! is_array($body) || (! is_int($body['id'] ?? null) && ! is_string($body['id'] ?? null)) || ! is_string($body['method'] ?? null)) {
            return $next($request);
        }

        $message = new JsonRpcRequest(
            id: $body['id'],
            method: $body['method'],
            params: is_array($body['params'] ?? null) ? $body['params'] : [],
        );

        if ($message->isLegacy()) {
            if (($response = $this->unsupportedLegacyVersion($request, $body['id'])) !== null) {
                return $response;
            }

            // Legacy clients omit method and name headers, but any header present must still match the body.
            $mismatch = $this->mismatch($request, RequestHeader::METHOD, $message->method, false)
                ?? $this->mismatch($request, RequestHeader::NAME, $message->name(), false);
        } else {
            $mismatch = $this->mismatch($request, RequestHeader::PROTOCOL_VERSION, $message->meta()[MetaKey::PROTOCOL_VERSION->value] ?? null, true)
                ?? $this->mismatch($request, RequestHeader::METHOD, $message->method, true)
                ?? $this->mismatch($request, RequestHeader::NAME, $message->name(), $message->requiresName());
        }

        if ($mismatch === null) {
            return $next($request);
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $body['id'],
            'error' => [
                'code' => ErrorCode::HEADER_MISMATCH->value,
                'message' => $mismatch,
            ],
        ], 400);
    }

    /**
     * Validate the version on a request without modern metadata.
     *
     * Legacy clients never send the method and name headers, but they do send
     * the negotiated protocol version after the handshake.
     */
    protected function unsupportedLegacyVersion(Request $request, mixed $id): ?Response
    {
        $version = $request->header(RequestHeader::PROTOCOL_VERSION->value);

        if (is_string($version)) {
            $version = trim($version, " \t");
        }

        if (! is_string($version) || $version === '' || in_array($version, ProtocolVersion::initializeSupported(), true)) {
            return null;
        }

        if (in_array($version, ProtocolVersion::serverSupported(), true)) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => [
                    'code' => ErrorCode::INVALID_PARAMS->value,
                    'message' => 'Invalid params: The request [_meta] is missing the required [' . MetaKey::PROTOCOL_VERSION->value . '] member.',
                ],
            ], 400);
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => ErrorCode::UNSUPPORTED_PROTOCOL_VERSION->value,
                'message' => 'Unsupported protocol version',
                'data' => [
                    'supported' => ProtocolVersion::initializeSupported(),
                    'requested' => $this->printable(new HeaderValue($version)),
                ],
            ],
        ], 400);
    }

    /**
     * Describe a missing or mismatched protocol header.
     */
    protected function mismatch(Request $request, RequestHeader $header, mixed $expected, bool $required): ?string
    {
        $value = $request->header($header->value);

        if (is_string($value)) {
            $value = trim($value, " \t");
        }

        if (! is_string($value) || $value === '') {
            return $required ? "Header mismatch: The [{$header->value}] header is required." : null;
        }

        if (! HeaderValue::isSafe($value)) {
            return "Header mismatch: The [{$header->value}] header value contains invalid characters.";
        }

        $headerValue = $header === RequestHeader::NAME
            ? HeaderValue::fromHeader($value)
            : new HeaderValue($value);

        if (! is_string($expected) || $headerValue->matches($expected)) {
            return null;
        }

        return "Header mismatch: The [{$header->value}] header value [{$this->printable($headerValue)}] does not match the request body value [{$expected}].";
    }

    /**
     * Get a header value that is safe to show in an error message.
     */
    protected function printable(HeaderValue $value): string
    {
        return preg_match('/\A\P{Cc}*\z/u', $value->value) === 1 ? $value->value : (string) $value;
    }
}
