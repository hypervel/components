<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Fixtures;

use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\KeyGenerator;

class SigningKey
{
    protected static ?ParsedKey $key = null;

    /**
     * Reuse immutable test signing material across protocol tests.
     */
    public static function get(): ParsedKey
    {
        return self::$key ??= ParsedKey::fromPrivateKey((new KeyGenerator)->generate(2048)['private']);
    }
}
