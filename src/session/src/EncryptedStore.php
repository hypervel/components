<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Contracts\Encryption\Encrypter as EncrypterContract;
use SessionHandlerInterface;

use function json_encode;
use function serialize;

class EncryptedStore extends Store
{
    /**
     * The encrypter instance.
     */
    protected EncrypterContract $encrypter;

    /**
     * Create a new session instance.
     */
    public function __construct(string $name, SessionHandlerInterface $handler, EncrypterContract $encrypter, ?string $id = null, string $serialization = 'php')
    {
        $this->encrypter = $encrypter;

        parent::__construct($name, $handler, $id, $serialization);
    }

    /**
     * Prepare the raw string data from the session for unserialization.
     */
    protected function prepareForUnserialize(string $data): string
    {
        try {
            return $this->encrypter->decrypt($data);
        } catch (DecryptException) {
            return $this->serialization === 'json' ? json_encode([]) : serialize([]);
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
