<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Providers;

use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use SensitiveParameter;

abstract class Provider
{
    public const string ALGO_HS256 = 'HS256';

    public const string ALGO_HS384 = 'HS384';

    public const string ALGO_HS512 = 'HS512';

    public const string ALGO_RS256 = 'RS256';

    public const string ALGO_RS384 = 'RS384';

    public const string ALGO_RS512 = 'RS512';

    public const string ALGO_ES256 = 'ES256';

    public const string ALGO_ES384 = 'ES384';

    public const string ALGO_ES512 = 'ES512';

    /**
     * Constructor.
     *
     * @param array<string, ?string> $keys
     */
    public function __construct(
        #[SensitiveParameter]
        protected string $secret,
        protected string $algo,
        #[SensitiveParameter]
        protected array $keys
    ) {
    }

    /**
     * Set the algorithm used to sign the token.
     *
     * On a provider cached by the shared JwtManager, runtime mutation
     * affects every subsequent request and races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setAlgo(string $algo): static
    {
        $this->algo = $algo;
        $this->onConfigurationChanged();

        return $this;
    }

    /**
     * Get the algorithm used to sign the token.
     */
    public function getAlgo(): string
    {
        return $this->algo;
    }

    /**
     * Set the secret used to sign the token.
     *
     * On a provider cached by the shared JwtManager, runtime mutation
     * affects every subsequent request and races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setSecret(#[SensitiveParameter] string $secret): static
    {
        $this->secret = $secret;
        $this->onConfigurationChanged();

        return $this;
    }

    /**
     * Get the secret used to sign the token.
     */
    public function getSecret(): string
    {
        return $this->secret;
    }

    /**
     * Set the keys used to sign the token.
     *
     * On a provider cached by the shared JwtManager, runtime mutation
     * affects every subsequent request and races across coroutines.
     *
     * @param array<string, ?string> $keys
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setKeys(#[SensitiveParameter] array $keys): static
    {
        $this->keys = $keys;
        $this->onConfigurationChanged();

        return $this;
    }

    /**
     * Get the array of keys used to sign tokens with an asymmetric algorithm.
     *
     * @return array<string, ?string>
     */
    public function getKeys(): array
    {
        return $this->keys;
    }

    /**
     * Get the public key used to sign tokens with an asymmetric algorithm.
     */
    public function getPublicKey(): ?string
    {
        return Arr::get($this->keys, 'public');
    }

    /**
     * Get the private key used to sign tokens with an asymmetric algorithm.
     */
    public function getPrivateKey(): ?string
    {
        return Arr::get($this->keys, 'private');
    }

    /**
     * Get the passphrase used to sign tokens
     * with an asymmetric algorithm.
     */
    public function getPassphrase(): ?string
    {
        return Arr::get($this->keys, 'passphrase');
    }

    /**
     * Get the key used to sign the tokens.
     */
    protected function getSigningKey(): mixed
    {
        return $this->isAsymmetric() ? $this->getPrivateKey() : $this->getSecret();
    }

    /**
     * Get the key used to verify the tokens.
     */
    protected function getVerificationKey(): mixed
    {
        return $this->isAsymmetric() ? $this->getPublicKey() : $this->getSecret();
    }

    /**
     * Determine if the algorithm is asymmetric, and thus requires a public/private key combo.
     */
    abstract protected function isAsymmetric(): bool;

    /**
     * Hook fired after any of algo/secret/keys is mutated.
     *
     * Subclasses that cache derived state (signers, configuration objects)
     * override this to invalidate it so the new values take effect on next use.
     */
    protected function onConfigurationChanged(): void
    {
    }
}
