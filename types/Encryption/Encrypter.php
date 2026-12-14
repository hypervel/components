<?php

declare(strict_types=1);

use Hypervel\Contracts\Encryption\Encrypter as EncrypterContract;
use Hypervel\Contracts\Encryption\StringEncrypter;
use Hypervel\Encryption\Encrypter;
use Hypervel\Support\Facades\Crypt;

use function PHPStan\Testing\assertType;

function acceptStringEncrypter(StringEncrypter $encrypter): string
{
    return $encrypter->encryptString('secret');
}

function assertEncrypterContractTypes(
    EncrypterContract $contract,
    Encrypter $concrete,
    string $payload,
    bool $unserialize,
): void {
    assertType('string', acceptStringEncrypter($contract));
    assertType('string', $contract->encryptString('secret'));
    assertType('string', $contract->decryptString($payload));

    assertType('mixed', $contract->decrypt($payload));
    assertType('mixed', $contract->decrypt($payload, true));
    assertType('string', $contract->decrypt($payload, false));
    assertType('mixed', $contract->decrypt($payload, $unserialize));

    assertType('non-empty-list<string>', $contract->getAllKeys());
    assertType('list<string>', $contract->getPreviousKeys());

    assertType('mixed', $concrete->decrypt($payload));
    assertType('string', $concrete->decrypt($payload, false));
    assertType('non-empty-list<string>', $concrete->getAllKeys());
    assertType('list<string>', $concrete->getPreviousKeys());

    assertType('mixed', Crypt::decrypt($payload));
    assertType('string', Crypt::decrypt($payload, false));
    assertType('array<int, string>', Crypt::getAllKeys());
    assertType('array<int, string>', Crypt::getPreviousKeys());

    assertType('mixed', decrypt($payload));
    assertType('string', decrypt($payload, false));
}
