<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc\Fixtures\Conformance;

use Hypervel\Contracts\Auth\MustVerifyEmail;
use Hypervel\Passport\Token;
use Hypervel\Tests\Oidc\Fixtures\User as BaseUser;

class User extends BaseUser implements MustVerifyEmail
{
    /**
     * Supply a complete, deterministic profile for the conformance fixture.
     *
     * @return array<string, mixed>
     */
    public function getOidcClaims(Token $token): array
    {
        return [
            ...parent::getOidcClaims($token),
            'given_name' => 'Taylor',
            'family_name' => 'Example',
            'middle_name' => 'Test',
            'nickname' => 'Taylor',
            'preferred_username' => 'taylor',
            'profile' => 'https://example.com/taylor',
            'picture' => 'https://example.com/taylor.png',
            'website' => 'https://example.com',
            'gender' => 'unspecified',
            'birthdate' => '1990-01-01',
            'zoneinfo' => 'Etc/UTC',
            'locale' => 'en-US',
            'updated_at' => $this->updated_at->getTimestamp(),
            'address' => [
                'formatted' => "1 Example Street\nExample City, CA 90210\nUS",
                'street_address' => '1 Example Street',
                'locality' => 'Example City',
                'region' => 'CA',
                'postal_code' => '90210',
                'country' => 'US',
            ],
            'phone_number' => '+1 202-555-0100',
            'phone_number_verified' => true,
        ];
    }
}
