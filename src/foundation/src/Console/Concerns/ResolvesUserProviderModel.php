<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console\Concerns;

use Hypervel\Auth\AuthConfig;

trait ResolvesUserProviderModel
{
    protected function userProviderModel(?string $guard = null): string
    {
        $config = $this->hypervel->make('config');
        $guard ??= $config->nullableString('auth.defaults.guard', null);
        $provider = $guard === null ? null : AuthConfig::guardString($config, $guard, 'provider');

        if ($guard !== null && $provider === null && AuthConfig::guard($config, $guard) === null) {
            $this->fail("Auth guard [{$guard}] is not defined.");
        }

        $model = $provider === null ? null : AuthConfig::providerModel($config, $provider);

        return $model ?? $this->modelNamespace() . 'User';
    }
}
