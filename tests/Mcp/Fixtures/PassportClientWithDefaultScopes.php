<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Fixtures;

class PassportClientWithDefaultScopes extends PassportClient
{
    protected array $attributes = ['scopes' => '[]'];
}
