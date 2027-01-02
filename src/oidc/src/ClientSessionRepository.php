<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Passport\Client;
use Hypervel\Passport\Token;
use Hypervel\Support\Facades\Date;
use RuntimeException;

class ClientSessionRepository
{
    protected const int BATCH_SIZE = 100;

    /**
     * Create the client session repository.
     */
    public function __construct(protected BackChannelLogoutDispatcher $logout)
    {
    }

    /**
     * Record participation inside authorization's credential transaction.
     *
     * @param array{id: string, provider: string, user_id: string, expires_at: int} $browser
     * @param array<string, mixed> $identity
     */
    public function record(array $browser, string $guard, Client $client, array $identity): ClientSession
    {
        $attributes = ['sid' => $identity['sid'], 'client_id' => (string) $client->getKey()];
        $query = Oidc::clientSession()->newQuery()->requireWriter();
        $session = (clone $query)->where($attributes)->first();

        // Insert before locking a missing key; recovery must see commits newer than this transaction's snapshot.
        $session ??= (clone $query)->lockForUpdate()->createOrFirst($attributes, [
            'browser_id' => $browser['id'],
            'guard' => $guard,
            'provider' => $browser['provider'],
            'user_id' => $browser['user_id'],
            'subject' => $identity['sub'],
            'issuer' => $identity['iss'],
            'audience' => $identity['aud'],
            'expires_at' => Date::createFromTimestamp($browser['expires_at']),
        ]);

        if (! $session->exists) {
            throw new RuntimeException('OIDC client session persistence was canceled.');
        }

        $session->subject = $identity['sub'];

        if (! $session->save()) {
            throw new RuntimeException('OIDC client session persistence was canceled.');
        }

        return $session;
    }

    /**
     * Serialize initial code redemption with logout without recreating ended participation.
     */
    public function ensureActive(Token $token): void
    {
        $session = Oidc::clientSession()->newQuery()
            ->requireWriter()
            ->whereKey($token->getAttribute('oidc')['client_session_id'])
            ->where('client_id', $token->client_id)
            ->lockForUpdate()->first();

        if ($session === null || $session->expires_at->lessThanOrEqualTo(Date::now())) {
            throw new IdentityUnavailableException('The browser session that authorized this code has ended.');
        }
    }

    /**
     * End only the trusted browser identity belonging to the affected guard.
     */
    public function endBrowser(string $browserId, string $guard): int
    {
        return $this->end(Oidc::clientSession()->newQuery()->where(['browser_id' => $browserId, 'guard' => $guard]));
    }

    /**
     * End other browser sessions for an authenticated identity, retaining the current browser.
     */
    public function endOtherBrowsers(string $provider, string $userId, string $guard, ?string $currentBrowserId): int
    {
        $query = Oidc::clientSession()->newQuery()->where(['provider' => $provider, 'user_id' => $userId, 'guard' => $guard]);

        if ($currentBrowserId !== null) {
            $query->where('browser_id', '!=', $currentBrowserId);
        }

        return $this->end($query);
    }

    /**
     * Notify relying parties before discarding expired participation.
     */
    public function prune(): int
    {
        return $this->end(Oidc::clientSession()->newQuery()->where('expires_at', '<=', Date::now()));
    }

    /**
     * Bound memory and transaction size while serializing deletion with code redemption.
     *
     * @param Builder<ClientSession> $query
     */
    protected function end(Builder $query): int
    {
        $connection = $query->requireWriter()->getConnection();
        $count = 0;

        do {
            $removed = $connection->transaction(function () use ($query): int {
                $sessions = (clone $query)
                    ->with(['client' => static fn (Relation $relation): Builder => $relation->getQuery()->requireWriter()])
                    ->limit(static::BATCH_SIZE)->lockForUpdate()->get();

                foreach ($sessions as $session) {
                    $this->logout->dispatch($session);
                }

                return $sessions->isEmpty() ? 0 : (clone $query)->whereKey($sessions->modelKeys())->delete();
            });
            $count += $removed;
        } while ($removed === static::BATCH_SIZE);

        return $count;
    }
}
