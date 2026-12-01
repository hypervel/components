<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

enum OAuthFlow: string
{
    case AuthorizationCode = 'authorizationCode';
    case ClientCredentials = 'clientCredentials';
}
