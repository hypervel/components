<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Contracts;

use SensitiveParameter;

interface ProviderContract
{
    /**
     * Create a JSON Web Token.
     *
     * @param array<string, mixed> $payload
     */
    public function encode(array $payload): string;

    /**
     * Decode a JSON Web Token.
     *
     * @return array<string, mixed>
     */
    public function decode(#[SensitiveParameter] string $token): array;
}
