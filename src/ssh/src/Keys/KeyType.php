<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Keys;

enum KeyType: string
{
    case Ed25519 = 'ed25519';
    case Rsa = 'rsa';
    case Ecdsa = 'ecdsa';
}
