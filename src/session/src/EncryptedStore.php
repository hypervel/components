<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Contracts\Encryption\Encrypter as EncrypterContract;
use Hypervel\Support\Redactor;
use SessionHandlerInterface;

use function serialize;

class EncryptedStore extends Store
{
    public function __construct(
        string $name,
        SessionHandlerInterface $handler,
        protected EncrypterContract $encrypter,
        ?string $id = null,
        string $serialization = 'php',
        Redactor $redactor = new Redactor,
    ) {
        parent::__construct($name, $handler, $id, $serialization, $redactor);
    }

    /**
     * Prepare the raw string data from the session for unserialization.
     */
    protected function prepareForUnserialize(string $data): string
    {
        try {
            return $this->encrypter->decrypt($data);
        } catch (DecryptException) {
            return $this->serialization === 'json' ? '[]' : serialize([]);
        }
    }

    /**
     * Prepare the serialized session data for storage.
     */
    protected function prepareForStorage(string $data): string
    {
        return $this->encrypter->encrypt($data);
    }

    /**
     * Get the encrypter instance.
     */
    public function getEncrypter(): EncrypterContract
    {
        return $this->encrypter;
    }
}
