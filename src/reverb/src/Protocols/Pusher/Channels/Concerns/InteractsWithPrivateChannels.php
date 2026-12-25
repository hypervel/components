<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher\Channels\Concerns;

use Hypervel\Reverb\Contracts\Connection;
use Hypervel\Reverb\Protocols\Pusher\Exceptions\ConnectionUnauthorized;

use function count;
use function explode;
use function hash_equals;
use function hash_hmac;

trait InteractsWithPrivateChannels
{
    /**
     * Subscribe to the given channel.
     */
    public function subscribe(Connection $connection, ?string $auth = null, ?string $data = null, ?string $userId = null): void
    {
        $this->verify($connection, $auth, $data);

        $result = $this->subscribeToChannel(
            $connection,
            $this->decodeSubscriptionData($data),
            $userId,
        );

        if ($result !== null) {
            $this->afterSubscribed($connection, $result);
        }
    }

    /**
     * Determine whether the given authentication token is valid.
     */
    protected function verify(Connection $connection, ?string $auth = null, ?string $data = null): bool
    {
        if ($auth === null) {
            throw new ConnectionUnauthorized;
        }

        $signature = "{$connection->id()}:{$this->name()}";

        if ($data) {
            $signature .= ":{$data}";
        }

        // The token is "key:signature". The key is checked too, so a token signed for another
        // application is refused even when the two applications share a secret.
        $token = explode(':', $auth, 2);

        if (count($token) !== 2
            || ! hash_equals($connection->app()->key(), $token[0])
            || ! hash_equals(hash_hmac('sha256', $signature, $connection->app()->secret()), $token[1])) {
            throw new ConnectionUnauthorized;
        }

        return true;
    }
}
