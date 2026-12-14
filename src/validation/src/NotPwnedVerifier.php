<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Exception;
use Hypervel\Contracts\Validation\UncompromisedVerifier;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Client\Factory as HttpClientFactory;
use Hypervel\Support\Collection;
use Hypervel\Support\Stringable;

use function explode;
use function sha1;
use function str_contains;
use function strtoupper;
use function substr;

class NotPwnedVerifier implements UncompromisedVerifier
{
    /**
     * Create a new uncompromised verifier.
     *
     * @param HttpClientFactory $factory the HTTP factory instance
     * @param int $timeout the number of seconds the request can run before timing out
     */
    public function __construct(
        protected HttpClientFactory $factory,
        protected int $timeout = 30
    ) {
    }

    /**
     * Verify that the given data has not been compromised in public breaches.
     */
    public function verify(array $data): bool
    {
        $value = $data['value'];
        $threshold = $data['threshold'];

        if (empty($value = (string) $value)) {
            return false;
        }

        [$hash, $hashPrefix] = $this->getHash($value);

        return ! $this->search($hashPrefix)
            ->contains(function ($line) use ($hash, $hashPrefix, $threshold) {
                [$hashSuffix, $count] = explode(':', $line);

                return $hashPrefix . $hashSuffix === $hash && $count > $threshold;
            });
    }

    /**
     * Get the hash and its first 5 chars.
     *
     * @return array{string, string}
     */
    protected function getHash(string $value): array
    {
        $hash = strtoupper(sha1($value));

        $hashPrefix = substr($hash, 0, 5);

        return [$hash, $hashPrefix];
    }

    /**
     * Search by the given hash prefix and returns all occurrences of leaked passwords.
     *
     * @return Collection<int, string>
     */
    protected function search(string $hashPrefix): Collection
    {
        try {
            $response = $this->factory->withHeaders([
                'Add-Padding' => 'true',
            ])->timeout($this->timeout)->get(
                'https://api.pwnedpasswords.com/range/' . $hashPrefix
            );
        } catch (Exception $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            report($e);
        }

        $body = (isset($response) && $response->successful())
            ? $response->body()
            : '';

        return (new Stringable($body))->trim()->explode("\n")->filter(function ($line) {
            return str_contains($line, ':');
        });
    }
}
