<?php

declare(strict_types=1);

namespace Hypervel\Passport\Exceptions;

use League\OAuth2\Server\Exception\OAuthServerException as LeagueException;

/**
 * The client's redirect can no longer be used to deliver the authorization error.
 *
 * @internal
 */
class ClientAuthorizationException extends LeagueException
{
}
