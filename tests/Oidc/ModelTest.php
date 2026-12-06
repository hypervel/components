<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Oidc\AuthCode;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\DeviceCode;
use Hypervel\Oidc\RefreshToken;
use Hypervel\Oidc\RefreshTokenFamily;
use Hypervel\Oidc\Token;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ModelTest extends TestCase
{
    #[TestWith([AuthCode::class])]
    #[TestWith([DeviceCode::class])]
    #[TestWith([Token::class])]
    #[TestWith([RefreshToken::class])]
    #[TestWith([RefreshTokenFamily::class])]
    public function testCredentialContextSurvivesJsonPersistence(string $class): void
    {
        /** @var Model $model */
        $model = new $class;
        $model->setConnection('testing');
        $context = ['sub' => 'subject', 'claims' => ['userinfo' => ['email' => ['essential' => true]]]];
        $model->setAttribute('oidc', $context);
        $model->setAttribute('revoked', false);

        $restored = $model->newFromBuilder($model->getAttributes());

        $this->assertSame($context, $restored->getAttribute('oidc'));
        $this->assertFalse($restored->getAttribute('revoked'));
        $restored->setAttribute('oidc', null);
        $this->assertNull($restored->getAttribute('oidc'));
    }

    public function testClientMetadataRetainsPassportCastsAndApplicationDefaults(): void
    {
        $client = new Client;
        $this->assertSame('public', $client->subject_type);
        $this->assertSame('RS256', $client->id_token_signed_response_alg);
        $this->assertFalse($client->require_auth_time);
        $this->assertFalse($client->backchannel_logout_session_required);
        $this->assertSame('pairwise', (new PairwiseOidcClient)->subject_type);

        $client->setRawAttributes([
            'redirect_uris' => '["https://app.example/callback"]',
            'post_logout_redirect_uris' => '["https://app.example/signed-out"]',
            'require_auth_time' => 1,
        ]);
        $this->assertSame(['https://app.example/callback'], $client->redirect_uris);
        $this->assertSame(['https://app.example/signed-out'], $client->post_logout_redirect_uris);
        $this->assertTrue($client->require_auth_time);
    }
}

class PairwiseOidcClient extends Client
{
    protected array $attributes = ['subject_type' => 'pairwise'];
}
