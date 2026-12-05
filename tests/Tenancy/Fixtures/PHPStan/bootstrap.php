<?php

declare(strict_types=1);

use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Oidc\Oidc;
use Hypervel\Passport\Passport;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\AuthCode;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\ClientSession;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\DeviceCode;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\RefreshToken;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\RefreshTokenFamily;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\SharedClient;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\Token;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Consent;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SanctumToken;
use Hypervel\Tests\Tenancy\Fixtures\PHPStan\AnalysisServiceProvider;

// Root discovery leaves Tenancy disabled. Select the tenant-aware models before
// the analysis application boots and registers their optional migrations.
Sanctum::usePersonalAccessTokenModel(SanctumToken::class);
Passport::useClientModel(SharedClient::class);
Passport::useTokenModel(Token::class);
Passport::useAuthCodeModel(AuthCode::class);
Passport::useDeviceCodeModel(DeviceCode::class);
Passport::useRefreshTokenModel(RefreshToken::class);
Passport::useRefreshTokenFamilyModel(RefreshTokenFamily::class);
Passport::useConsentModel(Consent::class);
Oidc::useClientSessionModel(ClientSession::class);

RegisterProviders::merge([TenancyServiceProvider::class, AnalysisServiceProvider::class]);
