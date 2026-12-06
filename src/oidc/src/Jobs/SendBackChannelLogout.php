<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Jobs;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Http\Client\Factory;
use Hypervel\Oidc\LogoutTokenFactory;
use Hypervel\Passport\Http\HttpsDestinationPolicy;
use Hypervel\Queue\Attributes\Backoff;
use Hypervel\Queue\Attributes\Tries;
use LengthException;

use function in_array;
use function strlen;

#[Tries(4)]
#[Backoff([10, 60, 300])]
class SendBackChannelLogout implements ShouldQueue
{
    use Queueable;

    /**
     * Create the back-channel logout delivery job.
     */
    public function __construct(
        public readonly string $issuer,
        public readonly string $clientId,
        public readonly string $subject,
        public readonly string $sessionId,
        public readonly string $url,
    ) {
    }

    /**
     * Re-sign on each attempt and never forward the token through an HTTP redirect.
     */
    public function handle(LogoutTokenFactory $tokens, Factory $http, HttpsDestinationPolicy $destinations): void
    {
        $token = $tokens->make($this->issuer, $this->clientId, $this->subject, $this->sessionId);
        $buffer = Utils::streamFor();
        $sink = FnStream::decorate($buffer, [
            'write' => static function (string $data) use ($buffer): int {
                if ($buffer->getSize() + strlen($data) > 65536) {
                    throw new LengthException('The logout response exceeds the maximum size.');
                }

                return $buffer->write($data);
            },
        ]);
        $response = null;

        try {
            $response = $http->asForm()
                ->withDestinationPolicy($destinations)
                ->withoutRedirecting()
                ->connectTimeout(2)
                ->timeout(5)
                ->withOptions(['sink' => $sink])
                ->post($this->url, ['logout_token' => $token]);

            if (($response->clientError() && ! in_array($response->status(), [408, 429], true)) || $response->redirect()) {
                $this->fail($response->toException() ?? 'The logout endpoint returned a redirect.');

                return;
            }

            $response->throw();
        } finally {
            $response?->close();
            $sink->close();
        }
    }
}
